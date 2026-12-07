//! ErpQu Multi-UoM Stock Ledger, FIFO / Moving Average Valuation, Deadlock-Free ATP Reservation,
//! Perpetual GL Bridge Execution, and Backdated Cost Reposting Engine.

use chrono::{DateTime, NaiveDate, NaiveTime, TimeZone, Utc};
use erpqu_db_rls::{RlsGuardError, RlsTransaction};
use erpqu_decimal::{to_base_qty, MathError};
use erpqu_gl_engine::{
    post_accounting_voucher_in_tx, reverse_accounting_voucher_in_tx, DeterminationQuery,
    GlEngineError, PostVoucherCommand,
};
use rust_decimal::{Decimal, RoundingStrategy};
use serde::{Deserialize, Serialize};
use thiserror::Error;
use uuid::Uuid;

#[derive(Debug, Error)]
pub enum StockEngineError {
    #[error("RLS / Transaction guard error: {0}")]
    Rls(#[from] RlsGuardError),
    #[error("SQL execution error: {0}")]
    Sql(#[from] sqlx::Error),
    #[error("Decimal math error: {0}")]
    Math(#[from] MathError),
    #[error("Perpetual GL posting error: {0}")]
    Gl(#[from] GlEngineError),
    #[error("Stock Document {0} not found")]
    DocumentNotFound(Uuid),
    #[error("Stock Document {doc_no} cannot be posted from status '{status}'")]
    InvalidDocumentStatus { doc_no: String, status: String },
    #[error("Stock Document {0} has zero lines")]
    EmptyDocumentLines(String),
    #[error("Missing required warehouse assignment for stock document {0}")]
    MissingWarehouse(String),
    #[error("Quantity must be strictly positive, got {0}")]
    NonPositiveQuantity(Decimal),
    #[error("Negative stock prohibited for item {item_id} in warehouse {warehouse_id} (available: {available}, requested: {requested})")]
    InsufficientStock {
        warehouse_id: Uuid,
        item_id: Uuid,
        available: Decimal,
        requested: Decimal,
    },
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct StockPostingSummary {
    pub document_id: Uuid,
    pub doc_no: String,
    pub new_status: String,
    pub gl_posted: bool,
    pub stock_ledger_entry_ids: Vec<Uuid>,
    pub gl_entry_ids: Vec<Uuid>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct AtpLineInput {
    pub warehouse_id: Uuid,
    pub item_id: Uuid,
    pub batch_no: String,
    pub base_qty_requested: Decimal,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct AtpShortage {
    pub warehouse_id: Uuid,
    pub item_id: Uuid,
    pub requested_base_qty: Decimal,
    pub available_base_qty: Decimal,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct AtpReservationOutcome {
    pub reserved: bool,
    pub reservation_ids: Vec<Uuid>,
    pub shortages: Vec<AtpShortage>,
}

/// Computes new Moving Weighted Average cost in Base UoM upon goods receipt.
pub fn compute_moving_average_receipt(
    current_base_qty: Decimal,
    current_avg_cost: Decimal,
    incoming_base_qty: Decimal,
    incoming_base_cost: Decimal,
) -> Result<Decimal, StockEngineError> {
    if incoming_base_qty <= Decimal::ZERO {
        return Err(StockEngineError::NonPositiveQuantity(incoming_base_qty));
    }
    let existing_val = (current_base_qty * current_avg_cost).max(Decimal::ZERO);
    let incoming_val = incoming_base_qty * incoming_base_cost;
    let total_qty = current_base_qty + incoming_base_qty;

    if total_qty <= Decimal::ZERO {
        return Ok(incoming_base_cost);
    }
    let avg = (existing_val + incoming_val) / total_qty;
    Ok(avg.round_dp_with_strategy(6, RoundingStrategy::MidpointAwayFromZero))
}

fn combine_posting_dt(date: NaiveDate, time: NaiveTime) -> DateTime<Utc> {
    Utc.from_utc_datetime(&date.and_time(time))
}

/// Atomically posts a Stock Document (`GOODS_RECEIPT`, `DELIVERY_ORDER`, `OPENING_STOCK`, `STOCK_OPNAME_ADJ`, etc.)
/// and optionally triggers Perpetual Inventory GL Entries inside the EXACT SAME PostgreSQL transaction!
pub async fn post_stock_document_in_tx(
    rls_tx: &mut RlsTransaction<'_>,
    stock_document_id: Uuid,
    idempotency_key: &str,
    post_accounting_gl: bool,
) -> Result<StockPostingSummary, StockEngineError> {
    if let Some(cached) = rls_tx
        .get_idempotent_response::<StockPostingSummary>(idempotency_key)
        .await?
    {
        return Ok(cached);
    }

    #[derive(sqlx::FromRow)]
    struct DocHeaderRow {
        branch_id: Uuid,
        doc_no: String,
        doc_type: String,
        status: String,
        posting_date: NaiveDate,
        posting_time: NaiveTime,
        source_warehouse_id: Option<Uuid>,
        target_warehouse_id: Option<Uuid>,
    }

    // 1. Lock Stock Document Header FOR UPDATE
    let header: DocHeaderRow = sqlx::query_as(
        r#"
        SELECT
            branch_id, doc_no, doc_type, status, posting_date, posting_time,
            source_warehouse_id, target_warehouse_id
        FROM inventory.stock_documents
        WHERE company_id = $1 AND id = $2
        FOR UPDATE
        "#,
    )
    .bind(rls_tx.ctx.company_id)
    .bind(stock_document_id)
    .fetch_optional(&mut *rls_tx.tx)
    .await?
    .ok_or(StockEngineError::DocumentNotFound(stock_document_id))?;

    if header.status != "DRAFT" && header.status != "SUBMITTED" {
        return Err(StockEngineError::InvalidDocumentStatus {
            doc_no: header.doc_no,
            status: header.status,
        });
    }

    // 2. Read Company Costing Method & Base Currency
    let (costing_method, base_currency): (String, String) =
        sqlx::query_as("SELECT costing_method, base_currency FROM kernel.companies WHERE id = $1")
            .bind(rls_tx.ctx.company_id)
            .fetch_one(&mut *rls_tx.tx)
            .await?;

    // 3. Load Document Lines ordered deterministically by `item_id` (Prevents Row-Lock Deadlocks!)
    #[derive(sqlx::FromRow)]
    struct DocLineRow {
        item_id: Uuid,
        category_id: Uuid,
        uom_id: Uuid,
        conversion_factor: Decimal,
        qty: Decimal,
        unit_cost: Decimal,
        location_id: Option<Uuid>,
        batch_no: String,
        expiry_date: Option<NaiveDate>,
    }

    let lines: Vec<DocLineRow> = sqlx::query_as(
        r#"
        SELECT
            l.item_id, i.category_id, l.uom_id, l.conversion_factor,
            l.qty, l.unit_cost, l.location_id, l.batch_no, l.expiry_date
        FROM inventory.stock_document_lines l
        JOIN master.items i ON i.id = l.item_id
        WHERE l.document_id = $1
        ORDER BY l.item_id ASC, l.line_no ASC
        "#,
    )
    .bind(stock_document_id)
    .fetch_all(&mut *rls_tx.tx)
    .await?;

    if lines.is_empty() {
        return Err(StockEngineError::EmptyDocumentLines(header.doc_no));
    }

    let is_incoming = matches!(
        header.doc_type.as_str(),
        "GOODS_RECEIPT" | "SALES_RETURN" | "TRANSFER_IN" | "OPENING_STOCK"
    );

    let active_warehouse_id = if is_incoming {
        header.target_warehouse_id
    } else {
        header.source_warehouse_id.or(header.target_warehouse_id)
    }
    .ok_or_else(|| StockEngineError::MissingWarehouse(header.doc_no.clone()))?;

    let (allow_negative,): (bool,) =
        sqlx::query_as("SELECT allow_negative FROM inventory.warehouses WHERE id = $1")
            .bind(active_warehouse_id)
            .fetch_one(&mut *rls_tx.tx)
            .await?;

    let posting_dt = combine_posting_dt(header.posting_date, header.posting_time);

    let mut ledger_ids = Vec::with_capacity(lines.len());
    let mut gl_lines: Vec<DeterminationQuery> = Vec::new();

    for line in lines {
        let base_qty = to_base_qty(line.qty, line.conversion_factor)?;

        // Ensure balance row exists, then lock FOR UPDATE
        sqlx::query(
            r#"
            INSERT INTO inventory.stock_balances (
                tenant_id, company_id, warehouse_id, item_id, batch_no, expiry_date
            )
            VALUES ($1, $2, $3, $4, $5, $6)
            ON CONFLICT (tenant_id, warehouse_id, item_id, batch_no) DO NOTHING
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(rls_tx.ctx.company_id)
        .bind(active_warehouse_id)
        .bind(line.item_id)
        .bind(&line.batch_no)
        .bind(line.expiry_date)
        .execute(&mut *rls_tx.tx)
        .await?;

        let (curr_qty, curr_avg_cost, curr_value): (Decimal, Decimal, Decimal) = sqlx::query_as(
            r#"
            SELECT qty_on_hand, moving_avg_cost, stock_value
            FROM inventory.stock_balances
            WHERE tenant_id = $1 AND warehouse_id = $2 AND item_id = $3 AND batch_no = $4
            FOR UPDATE
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(active_warehouse_id)
        .bind(line.item_id)
        .bind(&line.batch_no)
        .fetch_one(&mut *rls_tx.tx)
        .await?;

        let (base_qty_change, incoming_rate_base, new_avg_cost, stock_value_diff) = if is_incoming {
            // Convert unit_cost (which is per transaction UoM) into Base UoM unit cost!
            let total_line_cost = line.qty * line.unit_cost;
            let unit_cost_base = (total_line_cost / base_qty)
                .round_dp_with_strategy(6, RoundingStrategy::MidpointAwayFromZero);

            let updated_avg =
                compute_moving_average_receipt(curr_qty, curr_avg_cost, base_qty, unit_cost_base)?;
            let val_diff =
                total_line_cost.round_dp_with_strategy(4, RoundingStrategy::MidpointAwayFromZero);

            // Always create FIFO layer for auditability & FIFO companies
            sqlx::query(
                r#"
                INSERT INTO inventory.fifo_layers (
                    tenant_id, company_id, warehouse_id, item_id, batch_no,
                    receipt_doc_id, layer_datetime, initial_base_qty, remaining_base_qty, unit_cost_base
                )
                VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $8, $9)
                "#,
            )
            .bind(rls_tx.ctx.tenant_id)
            .bind(rls_tx.ctx.company_id)
            .bind(active_warehouse_id)
            .bind(line.item_id)
            .bind(&line.batch_no)
            .bind(stock_document_id)
            .bind(posting_dt)
            .bind(base_qty)
            .bind(unit_cost_base)
            .execute(&mut *rls_tx.tx)
            .await?;

            // Detect backdated receipt -> enqueue automatic valuation reposting!
            let (has_later_tx,): (bool,) = sqlx::query_as(
                r#"
                SELECT EXISTS (
                    SELECT 1 FROM inventory.stock_ledger_entries
                    WHERE tenant_id = $1
                      AND warehouse_id = $2
                      AND item_id = $3
                      AND posting_datetime > $4
                      AND is_reversal = FALSE
                )
                "#,
            )
            .bind(rls_tx.ctx.tenant_id)
            .bind(active_warehouse_id)
            .bind(line.item_id)
            .bind(posting_dt)
            .fetch_one(&mut *rls_tx.tx)
            .await?;

            if has_later_tx {
                sqlx::query(
                    r#"
                    INSERT INTO inventory.valuation_repost_queue (
                        tenant_id, company_id, warehouse_id, item_id,
                        repost_from_dt, trigger_doctype, trigger_voucher_id
                    )
                    VALUES ($1, $2, $3, $4, $5, 'inventory.stock_document', $6)
                    "#,
                )
                .bind(rls_tx.ctx.tenant_id)
                .bind(rls_tx.ctx.company_id)
                .bind(active_warehouse_id)
                .bind(line.item_id)
                .bind(posting_dt)
                .bind(stock_document_id)
                .execute(&mut *rls_tx.tx)
                .await?;
            }

            (base_qty, unit_cost_base, updated_avg, val_diff)
        } else {
            // Outgoing issue (Delivery Order, Transfer Out, Purchase Return, negative Opname)
            if !allow_negative && curr_qty < base_qty {
                return Err(StockEngineError::InsufficientStock {
                    warehouse_id: active_warehouse_id,
                    item_id: line.item_id,
                    available: curr_qty,
                    requested: base_qty,
                });
            }

            let issue_cost_total = if costing_method == "FIFO" && !allow_negative {
                // Consume oldest FIFO layers FOR UPDATE
                let open_layers: Vec<(Uuid, Decimal, Decimal)> = sqlx::query_as(
                    r#"
                    SELECT id, remaining_base_qty, unit_cost_base
                    FROM inventory.fifo_layers
                    WHERE tenant_id = $1
                      AND warehouse_id = $2
                      AND item_id = $3
                      AND batch_no = $4
                      AND remaining_base_qty > 0
                    ORDER BY layer_datetime ASC, id ASC
                    FOR UPDATE
                    "#,
                )
                .bind(rls_tx.ctx.tenant_id)
                .bind(active_warehouse_id)
                .bind(line.item_id)
                .bind(&line.batch_no)
                .fetch_all(&mut *rls_tx.tx)
                .await?;

                let mut rem = base_qty;
                let mut cost_acc = Decimal::ZERO;
                for (layer_id, layer_rem, layer_cost) in open_layers {
                    if rem <= Decimal::ZERO {
                        break;
                    }
                    let take = rem.min(layer_rem);
                    cost_acc += take * layer_cost;
                    rem -= take;

                    sqlx::query(
                        "UPDATE inventory.fifo_layers SET remaining_base_qty = remaining_base_qty - $2 WHERE id = $1",
                    )
                    .bind(layer_id)
                    .bind(take)
                    .execute(&mut *rls_tx.tx)
                    .await?;
                }
                if rem > Decimal::ZERO {
                    // Fallback for any residual uncovered by FIFO layer (e.g. legacy opening)
                    cost_acc += rem * curr_avg_cost;
                }
                cost_acc.round_dp_with_strategy(4, RoundingStrategy::MidpointAwayFromZero)
            } else {
                (base_qty * curr_avg_cost)
                    .round_dp_with_strategy(4, RoundingStrategy::MidpointAwayFromZero)
            };

            let effective_rate = (issue_cost_total / base_qty)
                .round_dp_with_strategy(6, RoundingStrategy::MidpointAwayFromZero);

            (-base_qty, Decimal::ZERO, effective_rate, -issue_cost_total)
        };

        let new_qty = curr_qty + base_qty_change;
        let new_stock_value = (curr_value + stock_value_diff).max(Decimal::ZERO);
        let stored_avg = if new_qty > Decimal::ZERO {
            if is_incoming {
                new_avg_cost
            } else {
                (new_stock_value / new_qty)
                    .round_dp_with_strategy(6, RoundingStrategy::MidpointAwayFromZero)
            }
        } else {
            curr_avg_cost
        };

        sqlx::query(
            r#"
            UPDATE inventory.stock_balances
            SET qty_on_hand = $5,
                moving_avg_cost = $6,
                stock_value = $7,
                updated_at = NOW()
            WHERE tenant_id = $1 AND warehouse_id = $2 AND item_id = $3 AND batch_no = $4
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(active_warehouse_id)
        .bind(line.item_id)
        .bind(&line.batch_no)
        .bind(new_qty)
        .bind(stored_avg)
        .bind(new_stock_value)
        .execute(&mut *rls_tx.tx)
        .await?;

        let (sle_id,): (Uuid,) = sqlx::query_as(
            r#"
            INSERT INTO inventory.stock_ledger_entries (
                tenant_id, company_id, warehouse_id, location_id, item_id, batch_no,
                posting_date, posting_datetime, voucher_doctype, voucher_id, voucher_no,
                tx_uom_id, tx_qty, base_qty_change, qty_after_tx,
                incoming_rate_base, valuation_rate_base, stock_value_diff, is_reversal
            )
            VALUES (
                $1, $2, $3, $4, $5, $6,
                $7, $8, 'inventory.stock_document', $9, $10,
                $11, $12, $13, $14,
                $15, $16, $17, FALSE
            )
            RETURNING id
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(rls_tx.ctx.company_id)
        .bind(active_warehouse_id)
        .bind(line.location_id)
        .bind(line.item_id)
        .bind(&line.batch_no)
        .bind(header.posting_date)
        .bind(posting_dt)
        .bind(stock_document_id)
        .bind(&header.doc_no)
        .bind(line.uom_id)
        .bind(line.qty)
        .bind(base_qty_change)
        .bind(new_qty)
        .bind(incoming_rate_base)
        .bind(stored_avg)
        .bind(stock_value_diff)
        .fetch_one(&mut *rls_tx.tx)
        .await?;

        ledger_ids.push(sle_id);

        // Prepare Perpetual Accounting GL Lines when `bridge.inventory_accounting` is active!
        let abs_val = stock_value_diff.abs();
        if post_accounting_gl && abs_val > Decimal::ZERO {
            let contra_event_key = match header.doc_type.as_str() {
                "GOODS_RECEIPT" | "PURCHASE_RETURN" => "GRIR_CLEARING",
                "DELIVERY_ORDER" | "SALES_RETURN" => "COGS",
                _ => "STOCK_ADJUSTMENT",
            };

            if stock_value_diff > Decimal::ZERO {
                // Debit Inventory Asset, Credit Contra (GR/IR Clearing or Stock Adjustment)
                gl_lines.push(DeterminationQuery {
                    event_key: "INVENTORY_ASSET".to_string(),
                    explicit_account_id: None,
                    branch_id: Some(header.branch_id),
                    warehouse_id: Some(active_warehouse_id),
                    item_category_id: Some(line.category_id),
                    partner_group: None,
                    payment_method: None,
                    cost_center_id: None,
                    party_type: None,
                    party_id: None,
                    currency: base_currency.clone(),
                    exchange_rate: Decimal::ONE,
                    debit_tx: abs_val,
                    credit_tx: Decimal::ZERO,
                });
                gl_lines.push(DeterminationQuery {
                    event_key: contra_event_key.to_string(),
                    explicit_account_id: None,
                    branch_id: Some(header.branch_id),
                    warehouse_id: Some(active_warehouse_id),
                    item_category_id: Some(line.category_id),
                    partner_group: None,
                    payment_method: None,
                    cost_center_id: None,
                    party_type: None,
                    party_id: None,
                    currency: base_currency.clone(),
                    exchange_rate: Decimal::ONE,
                    debit_tx: Decimal::ZERO,
                    credit_tx: abs_val,
                });
            } else {
                // Debit Contra (COGS / GRIR / Adjustment), Credit Inventory Asset
                gl_lines.push(DeterminationQuery {
                    event_key: contra_event_key.to_string(),
                    explicit_account_id: None,
                    branch_id: Some(header.branch_id),
                    warehouse_id: Some(active_warehouse_id),
                    item_category_id: Some(line.category_id),
                    partner_group: None,
                    payment_method: None,
                    cost_center_id: None,
                    party_type: None,
                    party_id: None,
                    currency: base_currency.clone(),
                    exchange_rate: Decimal::ONE,
                    debit_tx: abs_val,
                    credit_tx: Decimal::ZERO,
                });
                gl_lines.push(DeterminationQuery {
                    event_key: "INVENTORY_ASSET".to_string(),
                    explicit_account_id: None,
                    branch_id: Some(header.branch_id),
                    warehouse_id: Some(active_warehouse_id),
                    item_category_id: Some(line.category_id),
                    partner_group: None,
                    payment_method: None,
                    cost_center_id: None,
                    party_type: None,
                    party_id: None,
                    currency: base_currency.clone(),
                    exchange_rate: Decimal::ONE,
                    debit_tx: Decimal::ZERO,
                    credit_tx: abs_val,
                });
            }
        }
    }

    // 4. Execute Perpetual GL Posting inside the SAME transaction if active
    let mut gl_ids = Vec::new();
    let mut did_post_gl = false;
    if post_accounting_gl && !gl_lines.is_empty() {
        let gl_cmd = PostVoucherCommand {
            voucher_doctype: "inventory.stock_document".to_string(),
            voucher_id: stock_document_id,
            voucher_no: header.doc_no.clone(),
            posting_date: header.posting_date,
            idempotency_key: format!("{}:gl", idempotency_key),
            lines: gl_lines,
        };
        let gl_res = post_accounting_voucher_in_tx(rls_tx, &gl_cmd).await?;
        gl_ids = gl_res.gl_entry_ids;
        did_post_gl = true;
    }

    // 5. Mark Stock Document POSTED
    sqlx::query(
        r#"
        UPDATE inventory.stock_documents
        SET status = 'POSTED',
            gl_posted = $2,
            posted_by = $3,
            posted_at = NOW()
        WHERE id = $1
        "#,
    )
    .bind(stock_document_id)
    .bind(did_post_gl)
    .bind(rls_tx.ctx.actor_user_id)
    .execute(&mut *rls_tx.tx)
    .await?;

    let summary = StockPostingSummary {
        document_id: stock_document_id,
        doc_no: header.doc_no,
        new_status: "POSTED".to_string(),
        gl_posted: did_post_gl,
        stock_ledger_entry_ids: ledger_ids,
        gl_entry_ids: gl_ids,
    };

    rls_tx
        .record_idempotent_response(idempotency_key, "stock.post_document", &summary)
        .await?;

    let outbox_key = format!("stock.posted:{}", stock_document_id);
    rls_tx
        .emit_outbox_event(
            "inventory.stock_document.posted",
            "inventory.stock_document",
            stock_document_id,
            &outbox_key,
            &summary,
        )
        .await?;

    Ok(summary)
}

/// Atomically cancels a POSTED Stock Document with exact stock balance & GL reversals.
pub async fn reverse_stock_document_in_tx(
    rls_tx: &mut RlsTransaction<'_>,
    stock_document_id: Uuid,
    reversal_date: NaiveDate,
    idempotency_key: &str,
    reverse_accounting_gl: bool,
) -> Result<StockPostingSummary, StockEngineError> {
    if let Some(cached) = rls_tx
        .get_idempotent_response::<StockPostingSummary>(idempotency_key)
        .await?
    {
        return Ok(cached);
    }

    let (doc_no, status, was_gl_posted): (String, String, bool) = sqlx::query_as(
        "SELECT doc_no, status, gl_posted FROM inventory.stock_documents WHERE company_id = $1 AND id = $2 FOR UPDATE",
    )
    .bind(rls_tx.ctx.company_id)
    .bind(stock_document_id)
    .fetch_optional(&mut *rls_tx.tx)
    .await?
    .ok_or(StockEngineError::DocumentNotFound(stock_document_id))?;

    if status != "POSTED" {
        return Err(StockEngineError::InvalidDocumentStatus { doc_no, status });
    }

    #[derive(sqlx::FromRow)]
    struct OrigSle {
        warehouse_id: Uuid,
        location_id: Option<Uuid>,
        item_id: Uuid,
        batch_no: String,
        tx_uom_id: Uuid,
        tx_qty: Decimal,
        base_qty_change: Decimal,
        valuation_rate_base: Decimal,
        stock_value_diff: Decimal,
    }

    let orig_entries: Vec<OrigSle> = sqlx::query_as(
        r#"
        SELECT
            warehouse_id, location_id, item_id, batch_no,
            tx_uom_id, tx_qty, base_qty_change, valuation_rate_base, stock_value_diff
        FROM inventory.stock_ledger_entries
        WHERE company_id = $1
          AND voucher_doctype = 'inventory.stock_document'
          AND voucher_id = $2
          AND is_reversal = FALSE
        ORDER BY item_id ASC
        "#,
    )
    .bind(rls_tx.ctx.company_id)
    .bind(stock_document_id)
    .fetch_all(&mut *rls_tx.tx)
    .await?;

    let mut rev_sle_ids = Vec::with_capacity(orig_entries.len());
    let now_dt = Utc::now();

    for orig in orig_entries {
        let rev_qty_change = -orig.base_qty_change;
        let rev_val_diff = -orig.stock_value_diff;

        let (curr_qty, curr_val): (Decimal, Decimal) = sqlx::query_as(
            r#"
            SELECT qty_on_hand, stock_value
            FROM inventory.stock_balances
            WHERE tenant_id = $1 AND warehouse_id = $2 AND item_id = $3 AND batch_no = $4
            FOR UPDATE
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(orig.warehouse_id)
        .bind(orig.item_id)
        .bind(&orig.batch_no)
        .fetch_one(&mut *rls_tx.tx)
        .await?;

        let new_qty = curr_qty + rev_qty_change;
        let new_val = (curr_val + rev_val_diff).max(Decimal::ZERO);

        sqlx::query(
            r#"
            UPDATE inventory.stock_balances
            SET qty_on_hand = $5, stock_value = $6, updated_at = NOW()
            WHERE tenant_id = $1 AND warehouse_id = $2 AND item_id = $3 AND batch_no = $4
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(orig.warehouse_id)
        .bind(orig.item_id)
        .bind(&orig.batch_no)
        .bind(new_qty)
        .bind(new_val)
        .execute(&mut *rls_tx.tx)
        .await?;

        let (rev_id,): (Uuid,) = sqlx::query_as(
            r#"
            INSERT INTO inventory.stock_ledger_entries (
                tenant_id, company_id, warehouse_id, location_id, item_id, batch_no,
                posting_date, posting_datetime, voucher_doctype, voucher_id, voucher_no,
                tx_uom_id, tx_qty, base_qty_change, qty_after_tx,
                incoming_rate_base, valuation_rate_base, stock_value_diff, is_reversal
            )
            VALUES (
                $1, $2, $3, $4, $5, $6,
                $7, $8, 'inventory.stock_document', $9, $10,
                $11, $12, $13, $14,
                0, $15, $16, TRUE
            )
            RETURNING id
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(rls_tx.ctx.company_id)
        .bind(orig.warehouse_id)
        .bind(orig.location_id)
        .bind(orig.item_id)
        .bind(&orig.batch_no)
        .bind(reversal_date)
        .bind(now_dt)
        .bind(stock_document_id)
        .bind(format!("{}-REV", doc_no))
        .bind(orig.tx_uom_id)
        .bind(orig.tx_qty)
        .bind(rev_qty_change)
        .bind(new_qty)
        .bind(orig.valuation_rate_base)
        .bind(rev_val_diff)
        .fetch_one(&mut *rls_tx.tx)
        .await?;

        rev_sle_ids.push(rev_id);
    }

    let mut gl_ids = Vec::new();
    if was_gl_posted && reverse_accounting_gl {
        let gl_rev = reverse_accounting_voucher_in_tx(
            rls_tx,
            "inventory.stock_document",
            stock_document_id,
            reversal_date,
            &format!("{}:gl_rev", idempotency_key),
        )
        .await?;
        gl_ids = gl_rev.gl_entry_ids;
    }

    sqlx::query("UPDATE inventory.stock_documents SET status = 'CANCELLED' WHERE id = $1")
        .bind(stock_document_id)
        .execute(&mut *rls_tx.tx)
        .await?;

    let summary = StockPostingSummary {
        document_id: stock_document_id,
        doc_no,
        new_status: "CANCELLED".to_string(),
        gl_posted: !gl_ids.is_empty(),
        stock_ledger_entry_ids: rev_sle_ids,
        gl_entry_ids: gl_ids,
    };

    rls_tx
        .record_idempotent_response(idempotency_key, "stock.reverse_document", &summary)
        .await?;

    Ok(summary)
}

/// Deadlock-free Available-to-Promise (ATP) Stock Reservation for Sales Orders.
pub async fn reserve_atp_stock_in_tx(
    rls_tx: &mut RlsTransaction<'_>,
    source_doctype: &str,
    source_id: Uuid,
    mut lines: Vec<AtpLineInput>,
) -> Result<AtpReservationOutcome, StockEngineError> {
    // Deterministic lock acquisition ordering
    lines.sort_by_key(|l| (l.warehouse_id, l.item_id, l.batch_no.clone()));

    let mut shortages = Vec::new();
    let mut locked_available = Vec::with_capacity(lines.len());

    for line in &lines {
        let row_opt: Option<(Decimal, Decimal)> = sqlx::query_as(
            r#"
            SELECT qty_on_hand, qty_reserved
            FROM inventory.stock_balances
            WHERE tenant_id = $1 AND warehouse_id = $2 AND item_id = $3 AND batch_no = $4
            FOR UPDATE
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(line.warehouse_id)
        .bind(line.item_id)
        .bind(&line.batch_no)
        .fetch_optional(&mut *rls_tx.tx)
        .await?;

        let available = row_opt
            .map(|(on_hand, res)| (on_hand - res).max(Decimal::ZERO))
            .unwrap_or(Decimal::ZERO);

        if available < line.base_qty_requested {
            shortages.push(AtpShortage {
                warehouse_id: line.warehouse_id,
                item_id: line.item_id,
                requested_base_qty: line.base_qty_requested,
                available_base_qty: available,
            });
        }
        locked_available.push(available);
    }

    if !shortages.is_empty() {
        return Ok(AtpReservationOutcome {
            reserved: false,
            reservation_ids: Vec::new(),
            shortages,
        });
    }

    let mut reservation_ids = Vec::with_capacity(lines.len());
    for line in lines {
        sqlx::query(
            r#"
            UPDATE inventory.stock_balances
            SET qty_reserved = qty_reserved + $5, updated_at = NOW()
            WHERE tenant_id = $1 AND warehouse_id = $2 AND item_id = $3 AND batch_no = $4
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(line.warehouse_id)
        .bind(line.item_id)
        .bind(&line.batch_no)
        .bind(line.base_qty_requested)
        .execute(&mut *rls_tx.tx)
        .await?;

        let (res_id,): (Uuid,) = sqlx::query_as(
            r#"
            INSERT INTO inventory.stock_reservations (
                tenant_id, company_id, warehouse_id, item_id, batch_no,
                source_doctype, source_id, reserved_base_qty, status
            )
            VALUES ($1, $2, $3, $4, $5, $6, $7, $8, 'ACTIVE')
            RETURNING id
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(rls_tx.ctx.company_id)
        .bind(line.warehouse_id)
        .bind(line.item_id)
        .bind(&line.batch_no)
        .bind(source_doctype)
        .bind(source_id)
        .bind(line.base_qty_requested)
        .fetch_one(&mut *rls_tx.tx)
        .await?;

        reservation_ids.push(res_id);
    }

    Ok(AtpReservationOutcome {
        reserved: true,
        reservation_ids,
        shortages: Vec::new(),
    })
}

/// Releases active ATP stock reservations for a cancelled or fulfilled Sales Order.
pub async fn release_atp_reservation_in_tx(
    rls_tx: &mut RlsTransaction<'_>,
    source_doctype: &str,
    source_id: Uuid,
) -> Result<u32, StockEngineError> {
    let active_rows: Vec<(Uuid, Uuid, Uuid, String, Decimal, Decimal)> = sqlx::query_as(
        r#"
        SELECT id, warehouse_id, item_id, batch_no, reserved_base_qty, fulfilled_base_qty
        FROM inventory.stock_reservations
        WHERE tenant_id = $1 AND source_doctype = $2 AND source_id = $3 AND status = 'ACTIVE'
        ORDER BY warehouse_id ASC, item_id ASC
        FOR UPDATE
        "#,
    )
    .bind(rls_tx.ctx.tenant_id)
    .bind(source_doctype)
    .bind(source_id)
    .fetch_all(&mut *rls_tx.tx)
    .await?;

    let mut count = 0u32;
    for (res_id, wh_id, item_id, batch_no, reserved, fulfilled) in active_rows {
        let remaining_to_release = (reserved - fulfilled).max(Decimal::ZERO);
        if remaining_to_release > Decimal::ZERO {
            sqlx::query(
                r#"
                UPDATE inventory.stock_balances
                SET qty_reserved = GREATEST(qty_reserved - $5, 0), updated_at = NOW()
                WHERE tenant_id = $1 AND warehouse_id = $2 AND item_id = $3 AND batch_no = $4
                "#,
            )
            .bind(rls_tx.ctx.tenant_id)
            .bind(wh_id)
            .bind(item_id)
            .bind(&batch_no)
            .bind(remaining_to_release)
            .execute(&mut *rls_tx.tx)
            .await?;
        }

        sqlx::query("UPDATE inventory.stock_reservations SET status = 'RELEASED' WHERE id = $1")
            .bind(res_id)
            .execute(&mut *rls_tx.tx)
            .await?;
        count += 1;
    }

    Ok(count)
}

/// High-Speed Backdated Transaction & Landed-Cost Moving-Average Reposting Worker.
pub async fn run_valuation_repost_in_tx(
    rls_tx: &mut RlsTransaction<'_>,
    max_queue_items: u32,
) -> Result<(u32, u32), StockEngineError> {
    let queue_items: Vec<(Uuid, Uuid, Uuid, DateTime<Utc>)> = sqlx::query_as(
        r#"
        SELECT id, warehouse_id, item_id, repost_from_dt
        FROM inventory.valuation_repost_queue
        WHERE company_id = $1 AND status = 'QUEUED'
        ORDER BY repost_from_dt ASC
        LIMIT $2
        FOR UPDATE SKIP LOCKED
        "#,
    )
    .bind(rls_tx.ctx.company_id)
    .bind(max_queue_items as i64)
    .fetch_all(&mut *rls_tx.tx)
    .await?;

    let mut processed = 0u32;
    let mut updated_rows = 0u32;

    for (queue_id, wh_id, item_id, from_dt) in queue_items {
        // Fetch baseline balance immediately prior to `from_dt`
        let prior: Option<(Decimal, Decimal)> = sqlx::query_as(
            r#"
            SELECT qty_after_tx, valuation_rate_base
            FROM inventory.stock_ledger_entries
            WHERE tenant_id = $1 AND warehouse_id = $2 AND item_id = $3
              AND posting_datetime < $4 AND is_reversal = FALSE
            ORDER BY posting_datetime DESC, created_at DESC
            LIMIT 1
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(wh_id)
        .bind(item_id)
        .bind(from_dt)
        .fetch_optional(&mut *rls_tx.tx)
        .await?;

        let (mut running_qty, mut running_avg) = prior.unwrap_or((Decimal::ZERO, Decimal::ZERO));

        let entries: Vec<(Uuid, NaiveDate, Decimal, Decimal)> = sqlx::query_as(
            r#"
            SELECT id, posting_date, base_qty_change, incoming_rate_base
            FROM inventory.stock_ledger_entries
            WHERE tenant_id = $1 AND warehouse_id = $2 AND item_id = $3
              AND posting_datetime >= $4 AND is_reversal = FALSE
            ORDER BY posting_datetime ASC, created_at ASC
            FOR UPDATE
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(wh_id)
        .bind(item_id)
        .bind(from_dt)
        .fetch_all(&mut *rls_tx.tx)
        .await?;

        for (sle_id, p_date, qty_change, in_rate) in entries {
            let val_diff = if qty_change > Decimal::ZERO {
                running_avg =
                    compute_moving_average_receipt(running_qty, running_avg, qty_change, in_rate)?;
                (qty_change * in_rate)
                    .round_dp_with_strategy(4, RoundingStrategy::MidpointAwayFromZero)
            } else {
                (qty_change * running_avg)
                    .round_dp_with_strategy(4, RoundingStrategy::MidpointAwayFromZero)
            };
            running_qty += qty_change;

            sqlx::query(
                r#"
                UPDATE inventory.stock_ledger_entries
                SET qty_after_tx = $3, valuation_rate_base = $4, stock_value_diff = $5
                WHERE id = $1 AND posting_date = $2
                "#,
            )
            .bind(sle_id)
            .bind(p_date)
            .bind(running_qty)
            .bind(running_avg)
            .bind(val_diff)
            .execute(&mut *rls_tx.tx)
            .await?;

            updated_rows += 1;
        }

        let final_value = (running_qty * running_avg)
            .max(Decimal::ZERO)
            .round_dp_with_strategy(4, RoundingStrategy::MidpointAwayFromZero);

        sqlx::query(
            r#"
            UPDATE inventory.stock_balances
            SET qty_on_hand = $4, moving_avg_cost = $5, stock_value = $6, updated_at = NOW()
            WHERE tenant_id = $1 AND warehouse_id = $2 AND item_id = $3 AND batch_no = ''
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(wh_id)
        .bind(item_id)
        .bind(running_qty)
        .bind(running_avg)
        .bind(final_value)
        .execute(&mut *rls_tx.tx)
        .await?;

        sqlx::query(
            "UPDATE inventory.valuation_repost_queue SET status = 'DONE', processed_at = NOW() WHERE id = $1",
        )
        .bind(queue_id)
        .execute(&mut *rls_tx.tx)
        .await?;

        processed += 1;
    }

    Ok((processed, updated_rows))
}
