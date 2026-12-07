//! ErpQu 100% Append-Only Multi-UoM Stock Ledger, FIFO / Moving Average Valuation,
//! Deadlock-Free ATP Reservation & Partial Fulfillment, Perpetual GL Bridge Execution,
//! Atomic Landed Cost Allocation, and Backdated Cost Reposting Engine.

use chrono::{DateTime, NaiveDate, NaiveTime, TimeZone, Utc};
use erpqu_db_rls::{RlsGuardError, RlsTransaction};
use erpqu_decimal::{to_base_qty, MathError};
use erpqu_gl_engine::{
    post_accounting_voucher_in_tx, reverse_accounting_voucher_in_tx, DeterminationQuery,
    GlEngineError, PostVoucherCommand,
};
use rust_decimal::{Decimal, RoundingStrategy};
use serde::{Deserialize, Serialize};
use std::collections::{BTreeMap, HashMap, VecDeque};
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
    #[error("Cannot reverse receipt {doc_no}: FIFO layer for item {item_id} has already been partially or fully consumed")]
    FifoLayerAlreadyConsumed { doc_no: String, item_id: Uuid },
    #[error("Landed Cost Voucher {0} not found or invalid status")]
    LandedCostInvalid(Uuid),
    #[error("Landed Cost target receipts have no valid posted incoming stock entries")]
    NoEligibleLandedCostReceipts,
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

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct LandedCostPostingSummary {
    pub voucher_id: Uuid,
    pub voucher_no: String,
    pub new_status: String,
    pub gl_posted: bool,
    pub adjustment_sle_ids: Vec<Uuid>,
    pub gl_entry_ids: Vec<Uuid>,
    pub reposted_items: u32,
}

/// Output of a single POS stock deduction line (shared by `pos-sync-gateway` for exact FIFO/MovingAvg + GL).
#[derive(Debug, Clone)]
pub struct PosStockDeductionOutcome {
    pub deducted: bool,
    pub sle_id: Option<Uuid>,
    pub cogs_amount: Decimal,
    pub item_category_id: Uuid,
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

/// Consumes open FIFO layers in chronological order and records exact slices into `inventory.fifo_layer_consumptions`
/// so future document reversals can restore the exact original layers.
#[allow(clippy::too_many_arguments)]
async fn consume_fifo_layers_in_tx(
    rls_tx: &mut RlsTransaction<'_>,
    warehouse_id: Uuid,
    item_id: Uuid,
    batch_no: &str,
    base_qty: Decimal,
    fallback_avg_cost: Decimal,
    consumer_doctype: &str,
    consumer_id: Uuid,
    sle_id: Uuid,
) -> Result<Decimal, StockEngineError> {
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
    .bind(warehouse_id)
    .bind(item_id)
    .bind(batch_no)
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

        sqlx::query(
            r#"
            INSERT INTO inventory.fifo_layer_consumptions (
                tenant_id, company_id, fifo_layer_id, consumer_doctype, consumer_id,
                sle_id, qty_consumed_base, unit_cost_base
            )
            VALUES ($1, $2, $3, $4, $5, $6, $7, $8)
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(rls_tx.ctx.company_id)
        .bind(layer_id)
        .bind(consumer_doctype)
        .bind(consumer_id)
        .bind(sle_id)
        .bind(take)
        .bind(layer_cost)
        .execute(&mut *rls_tx.tx)
        .await?;
    }
    if rem > Decimal::ZERO {
        cost_acc += rem * fallback_avg_cost;
    }

    Ok(cost_acc.round_dp_with_strategy(4, RoundingStrategy::MidpointAwayFromZero))
}

/// Shared non-blocking POS store stock deduction (used by `pos-sync-gateway`).
/// Enforces ATP (`qty_on_hand - qty_reserved >= base_qty`), supports both `MOVING_AVG` & `FIFO`,
/// prevents rounding dust on zero-qty depletion, and returns exact COGS for Perpetual GL posting!
#[allow(clippy::too_many_arguments)]
pub async fn deduct_pos_stock_line_in_tx(
    rls_tx: &mut RlsTransaction<'_>,
    warehouse_id: Uuid,
    item_id: Uuid,
    batch_no: &str,
    tx_uom_id: Uuid,
    tx_qty: Decimal,
    base_qty: Decimal,
    costing_method: &str,
    sold_at: DateTime<Utc>,
    pos_tx_id: Uuid,
    receipt_no: &str,
) -> Result<PosStockDeductionOutcome, StockEngineError> {
    let (category_id,): (Uuid,) =
        sqlx::query_as("SELECT category_id FROM master.items WHERE id = $1")
            .bind(item_id)
            .fetch_one(&mut *rls_tx.tx)
            .await?;

    let bal_opt: Option<(Decimal, Decimal, Decimal, Decimal)> = sqlx::query_as(
        r#"
        SELECT qty_on_hand, qty_reserved, moving_avg_cost, stock_value
        FROM inventory.stock_balances
        WHERE tenant_id = $1 AND warehouse_id = $2 AND item_id = $3 AND batch_no = $4
        FOR UPDATE
        "#,
    )
    .bind(rls_tx.ctx.tenant_id)
    .bind(warehouse_id)
    .bind(item_id)
    .bind(batch_no)
    .fetch_optional(&mut *rls_tx.tx)
    .await?;

    let Some((curr_qty, curr_reserved, curr_avg, curr_val)) = bal_opt else {
        return Ok(PosStockDeductionOutcome {
            deducted: false,
            sle_id: None,
            cogs_amount: Decimal::ZERO,
            item_category_id: category_id,
        });
    };

    // Respect wholesale ATP reservations: POS can only deduct unreserved shelf stock
    let available = curr_qty - curr_reserved;
    if available < base_qty {
        return Ok(PosStockDeductionOutcome {
            deducted: false,
            sle_id: None,
            cogs_amount: Decimal::ZERO,
            item_category_id: category_id,
        });
    }

    let sle_id = Uuid::now_v7();
    let new_qty = curr_qty - base_qty;

    let cogs_amount = if costing_method == "FIFO" {
        consume_fifo_layers_in_tx(
            rls_tx,
            warehouse_id,
            item_id,
            batch_no,
            base_qty,
            curr_avg,
            "pos.transaction",
            pos_tx_id,
            sle_id,
        )
        .await?
    } else if new_qty == Decimal::ZERO {
        // Exact depletion: consume remaining stock_value cleanly (zero rounding dust!)
        curr_val.max(Decimal::ZERO)
    } else {
        (base_qty * curr_avg).round_dp_with_strategy(4, RoundingStrategy::MidpointAwayFromZero)
    };

    let val_diff = -cogs_amount;
    let new_val = curr_val + val_diff;
    let stored_avg = if new_qty > Decimal::ZERO {
        (new_val / new_qty).round_dp_with_strategy(6, RoundingStrategy::MidpointAwayFromZero)
    } else {
        curr_avg
    };

    sqlx::query(
        r#"
        UPDATE inventory.stock_balances
        SET qty_on_hand = $5, moving_avg_cost = $6, stock_value = $7, updated_at = NOW()
        WHERE tenant_id = $1 AND warehouse_id = $2 AND item_id = $3 AND batch_no = $4
        "#,
    )
    .bind(rls_tx.ctx.tenant_id)
    .bind(warehouse_id)
    .bind(item_id)
    .bind(batch_no)
    .bind(new_qty)
    .bind(stored_avg)
    .bind(new_val)
    .execute(&mut *rls_tx.tx)
    .await?;

    sqlx::query(
        r#"
        INSERT INTO inventory.stock_ledger_entries (
            id, tenant_id, company_id, warehouse_id, item_id, batch_no,
            posting_date, posting_datetime, voucher_doctype, voucher_id, voucher_no,
            tx_uom_id, tx_qty, base_qty_change, qty_after_tx,
            incoming_rate_base, valuation_rate_base, stock_value_diff, is_reversal, is_adjustment
        )
        VALUES ($1, $2, $3, $4, $5, $6, $7, $8, 'pos.transaction', $9, $10, $11, $12, $13, $14, 0, $15, $16, FALSE, FALSE)
        "#,
    )
    .bind(sle_id)
    .bind(rls_tx.ctx.tenant_id)
    .bind(rls_tx.ctx.company_id)
    .bind(warehouse_id)
    .bind(item_id)
    .bind(batch_no)
    .bind(sold_at.date_naive())
    .bind(sold_at)
    .bind(pos_tx_id)
    .bind(receipt_no)
    .bind(tx_uom_id)
    .bind(tx_qty)
    .bind(-base_qty)
    .bind(new_qty)
    .bind(stored_avg)
    .bind(val_diff)
    .execute(&mut *rls_tx.tx)
    .await?;

    Ok(PosStockDeductionOutcome {
        deducted: true,
        sle_id: Some(sle_id),
        cogs_amount,
        item_category_id: category_id,
    })
}

/// Atomically posts a Stock Document (`GOODS_RECEIPT`, `DELIVERY_ORDER`, `OPENING_STOCK`, `STOCK_OPNAME_ADJ` IN/OUT, etc.)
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

    // 3. Load Document Lines ordered deterministically by `(item_id, batch_no, line_no)` (Prevents Row-Lock Deadlocks!)
    #[derive(sqlx::FromRow)]
    struct DocLineRow {
        item_id: Uuid,
        category_id: Uuid,
        uom_id: Uuid,
        conversion_factor: Decimal,
        qty: Decimal,
        unit_cost: Decimal,
        qty_direction: Option<String>,
        location_id: Option<Uuid>,
        batch_no: String,
        expiry_date: Option<NaiveDate>,
    }

    let lines: Vec<DocLineRow> = sqlx::query_as(
        r#"
        SELECT
            l.item_id, i.category_id, l.uom_id, l.conversion_factor,
            l.qty, l.unit_cost, l.qty_direction, l.location_id, l.batch_no, l.expiry_date
        FROM inventory.stock_document_lines l
        JOIN master.items i ON i.id = l.item_id
        WHERE l.document_id = $1
        ORDER BY l.item_id ASC, l.batch_no ASC, l.line_no ASC
        "#,
    )
    .bind(stock_document_id)
    .fetch_all(&mut *rls_tx.tx)
    .await?;

    if lines.is_empty() {
        return Err(StockEngineError::EmptyDocumentLines(header.doc_no));
    }

    let doc_default_incoming = matches!(
        header.doc_type.as_str(),
        "GOODS_RECEIPT" | "SALES_RETURN" | "TRANSFER_IN" | "OPENING_STOCK"
    );

    let posting_dt = combine_posting_dt(header.posting_date, header.posting_time);

    let mut ledger_ids = Vec::with_capacity(lines.len());
    let mut gl_lines: Vec<DeterminationQuery> = Vec::new();
    let mut wh_allow_neg_cache: HashMap<Uuid, bool> = HashMap::new();

    for line in lines {
        let is_incoming = if header.doc_type == "STOCK_OPNAME_ADJ" {
            line.qty_direction.as_deref() == Some("IN")
        } else {
            doc_default_incoming
        };

        let active_warehouse_id = if is_incoming {
            header.target_warehouse_id.or(header.source_warehouse_id)
        } else {
            header.source_warehouse_id.or(header.target_warehouse_id)
        }
        .ok_or_else(|| StockEngineError::MissingWarehouse(header.doc_no.clone()))?;

        let allow_negative = if let Some(&cached) = wh_allow_neg_cache.get(&active_warehouse_id) {
            cached
        } else {
            let (flag,): (bool,) = sqlx::query_as(
                "SELECT allow_negative FROM inventory.warehouses WHERE company_id = $1 AND id = $2",
            )
            .bind(rls_tx.ctx.company_id)
            .bind(active_warehouse_id)
            .fetch_one(&mut *rls_tx.tx)
            .await?;
            wh_allow_neg_cache.insert(active_warehouse_id, flag);
            flag
        };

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

        let sle_id = Uuid::now_v7();

        let (base_qty_change, incoming_rate_base, new_avg_cost, stock_value_diff) = if is_incoming {
            // For SALES_RETURN or STOCK_OPNAME_ADJ (IN), fallback to curr_avg_cost when unit_cost is 0
            // so returns/surpluses never dilute Moving Average cost down toward zero!
            let (total_line_cost, unit_cost_base) = if line.unit_cost == Decimal::ZERO
                && matches!(
                    header.doc_type.as_str(),
                    "SALES_RETURN" | "STOCK_OPNAME_ADJ" | "TRANSFER_IN"
                )
                && curr_avg_cost > Decimal::ZERO
            {
                let total = (base_qty * curr_avg_cost)
                    .round_dp_with_strategy(4, RoundingStrategy::MidpointAwayFromZero);
                (total, curr_avg_cost)
            } else {
                let total = line.qty * line.unit_cost;
                let per_base = (total / base_qty)
                    .round_dp_with_strategy(6, RoundingStrategy::MidpointAwayFromZero);
                (total, per_base)
            };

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

            // Detect backdated receipt -> enqueue batch-aware automatic valuation reposting!
            let (has_later_tx,): (bool,) = sqlx::query_as(
                r#"
                SELECT EXISTS (
                    SELECT 1 FROM inventory.stock_ledger_entries
                    WHERE tenant_id = $1
                      AND warehouse_id = $2
                      AND item_id = $3
                      AND batch_no = $4
                      AND posting_datetime > $5
                      AND is_reversal = FALSE
                      AND is_adjustment = FALSE
                )
                "#,
            )
            .bind(rls_tx.ctx.tenant_id)
            .bind(active_warehouse_id)
            .bind(line.item_id)
            .bind(&line.batch_no)
            .bind(posting_dt)
            .fetch_one(&mut *rls_tx.tx)
            .await?;

            if has_later_tx {
                sqlx::query(
                    r#"
                    INSERT INTO inventory.valuation_repost_queue (
                        tenant_id, company_id, warehouse_id, item_id, batch_no,
                        repost_from_dt, trigger_doctype, trigger_voucher_id
                    )
                    VALUES ($1, $2, $3, $4, $5, $6, 'inventory.stock_document', $7)
                    "#,
                )
                .bind(rls_tx.ctx.tenant_id)
                .bind(rls_tx.ctx.company_id)
                .bind(active_warehouse_id)
                .bind(line.item_id)
                .bind(&line.batch_no)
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

            let expected_new_qty = curr_qty - base_qty;
            let issue_cost_total = if costing_method == "FIFO" && !allow_negative {
                consume_fifo_layers_in_tx(
                    rls_tx,
                    active_warehouse_id,
                    line.item_id,
                    &line.batch_no,
                    base_qty,
                    curr_avg_cost,
                    "inventory.stock_document",
                    stock_document_id,
                    sle_id,
                )
                .await?
            } else if expected_new_qty == Decimal::ZERO && curr_value >= Decimal::ZERO {
                // Exact depletion on Moving Average: eliminate rounding dust so 0 qty == Rp 0.0000 value!
                curr_value
            } else {
                (base_qty * curr_avg_cost)
                    .round_dp_with_strategy(4, RoundingStrategy::MidpointAwayFromZero)
            };

            let effective_rate = (issue_cost_total / base_qty)
                .round_dp_with_strategy(6, RoundingStrategy::MidpointAwayFromZero);

            (-base_qty, Decimal::ZERO, effective_rate, -issue_cost_total)
        };

        let new_qty = curr_qty + base_qty_change;
        // Exact arithmetic without `.max(0)` clamp so Sub-Ledger ALWAYS matches GL to 0.0000 variance!
        let new_stock_value = curr_value + stock_value_diff;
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

        sqlx::query(
            r#"
            INSERT INTO inventory.stock_ledger_entries (
                id, tenant_id, company_id, warehouse_id, location_id, item_id, batch_no,
                posting_date, posting_datetime, voucher_doctype, voucher_id, voucher_no,
                tx_uom_id, tx_qty, base_qty_change, qty_after_tx,
                incoming_rate_base, valuation_rate_base, stock_value_diff, is_reversal, is_adjustment
            )
            VALUES (
                $1, $2, $3, $4, $5, $6, $7,
                $8, $9, 'inventory.stock_document', $10, $11,
                $12, $13, $14, $15,
                $16, $17, $18, FALSE, FALSE
            )
            "#,
        )
        .bind(sle_id)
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
        .execute(&mut *rls_tx.tx)
        .await?;

        ledger_ids.push(sle_id);

        // Prepare Perpetual Accounting GL Lines when `bridge.inventory_accounting` is active!
        let abs_val = stock_value_diff.abs();
        if post_accounting_gl && abs_val > Decimal::ZERO {
            let contra_event_key = match header.doc_type.as_str() {
                "GOODS_RECEIPT" | "PURCHASE_RETURN" => "GRIR_CLEARING",
                "DELIVERY_ORDER" | "SALES_RETURN" => "COGS",
                "TRANSFER_OUT" | "TRANSFER_IN" => "STOCK_IN_TRANSIT",
                _ => "STOCK_ADJUSTMENT",
            };

            if stock_value_diff > Decimal::ZERO {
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
        WHERE company_id = $4 AND id = $1
        "#,
    )
    .bind(stock_document_id)
    .bind(did_post_gl)
    .bind(rls_tx.ctx.actor_user_id)
    .bind(rls_tx.ctx.company_id)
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

/// Atomically cancels a POSTED Stock Document with exact stock balance, FIFO layer restoration,
/// moving average recalculation, allow_negative enforcement, & GL reversals!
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

    let (costing_method,): (String,) =
        sqlx::query_as("SELECT costing_method FROM kernel.companies WHERE id = $1")
            .bind(rls_tx.ctx.company_id)
            .fetch_one(&mut *rls_tx.tx)
            .await?;

    #[derive(sqlx::FromRow)]
    struct OrigSle {
        id: Uuid,
        warehouse_id: Uuid,
        location_id: Option<Uuid>,
        item_id: Uuid,
        batch_no: String,
        posting_datetime: DateTime<Utc>,
        tx_uom_id: Uuid,
        tx_qty: Decimal,
        base_qty_change: Decimal,
        valuation_rate_base: Decimal,
        stock_value_diff: Decimal,
    }

    let orig_entries: Vec<OrigSle> = sqlx::query_as(
        r#"
        SELECT
            id, warehouse_id, location_id, item_id, batch_no, posting_datetime,
            tx_uom_id, tx_qty, base_qty_change, valuation_rate_base, stock_value_diff
        FROM inventory.stock_ledger_entries
        WHERE company_id = $1
          AND voucher_doctype = 'inventory.stock_document'
          AND voucher_id = $2
          AND is_reversal = FALSE
          AND is_adjustment = FALSE
        ORDER BY item_id ASC, batch_no ASC, id ASC
        "#,
    )
    .bind(rls_tx.ctx.company_id)
    .bind(stock_document_id)
    .fetch_all(&mut *rls_tx.tx)
    .await?;

    let mut rev_sle_ids = Vec::with_capacity(orig_entries.len());
    let rev_dt = combine_posting_dt(reversal_date, Utc::now().time());

    for orig in orig_entries {
        let rev_qty_change = -orig.base_qty_change;
        let rev_val_diff = -orig.stock_value_diff;

        let (allow_negative,): (bool,) = sqlx::query_as(
            "SELECT allow_negative FROM inventory.warehouses WHERE company_id = $1 AND id = $2",
        )
        .bind(rls_tx.ctx.company_id)
        .bind(orig.warehouse_id)
        .fetch_one(&mut *rls_tx.tx)
        .await?;

        let (curr_qty, curr_avg, curr_val): (Decimal, Decimal, Decimal) = sqlx::query_as(
            r#"
            SELECT qty_on_hand, moving_avg_cost, stock_value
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

        // Handle FIFO layers accurately on reversal!
        if orig.base_qty_change > Decimal::ZERO {
            // Reversing a receipt: check FIFO layer consumption first so the caller receives the exact root cause
            let layers: Vec<(Uuid, Decimal, Decimal)> = sqlx::query_as(
                r#"
                SELECT id, initial_base_qty, remaining_base_qty
                FROM inventory.fifo_layers
                WHERE tenant_id = $1
                  AND receipt_doc_id = $2
                  AND warehouse_id = $3
                  AND item_id = $4
                  AND batch_no = $5
                FOR UPDATE
                "#,
            )
            .bind(rls_tx.ctx.tenant_id)
            .bind(stock_document_id)
            .bind(orig.warehouse_id)
            .bind(orig.item_id)
            .bind(&orig.batch_no)
            .fetch_all(&mut *rls_tx.tx)
            .await?;

            for (_, init_qty, rem_qty) in &layers {
                if costing_method == "FIFO" && rem_qty < init_qty {
                    return Err(StockEngineError::FifoLayerAlreadyConsumed {
                        doc_no: doc_no.clone(),
                        item_id: orig.item_id,
                    });
                }
            }

            if !allow_negative && new_qty < Decimal::ZERO {
                return Err(StockEngineError::InsufficientStock {
                    warehouse_id: orig.warehouse_id,
                    item_id: orig.item_id,
                    available: curr_qty,
                    requested: orig.base_qty_change.abs(),
                });
            }

            for (layer_id, _, _) in layers {
                sqlx::query("UPDATE inventory.fifo_layers SET remaining_base_qty = 0 WHERE id = $1")
                    .bind(layer_id)
                    .execute(&mut *rls_tx.tx)
                    .await?;
            }
        } else {
            if !allow_negative && new_qty < Decimal::ZERO {
                return Err(StockEngineError::InsufficientStock {
                    warehouse_id: orig.warehouse_id,
                    item_id: orig.item_id,
                    available: curr_qty,
                    requested: orig.base_qty_change.abs(),
                });
            }

            // Reversing an outgoing issue: restore exact consumed FIFO layer quantities!
            let consumptions: Vec<(Uuid, Uuid, Decimal)> = sqlx::query_as(
                r#"
                SELECT id, fifo_layer_id, qty_consumed_base
                FROM inventory.fifo_layer_consumptions
                WHERE tenant_id = $1 AND sle_id = $2 AND is_reversed = FALSE
                FOR UPDATE
                "#,
            )
            .bind(rls_tx.ctx.tenant_id)
            .bind(orig.id)
            .fetch_all(&mut *rls_tx.tx)
            .await?;

            for (cons_id, layer_id, qty_cons) in consumptions {
                sqlx::query(
                    "UPDATE inventory.fifo_layers SET remaining_base_qty = remaining_base_qty + $2 WHERE id = $1",
                )
                .bind(layer_id)
                .bind(qty_cons)
                .execute(&mut *rls_tx.tx)
                .await?;

                sqlx::query(
                    "UPDATE inventory.fifo_layer_consumptions SET is_reversed = TRUE WHERE id = $1",
                )
                .bind(cons_id)
                .execute(&mut *rls_tx.tx)
                .await?;
            }
        }

        // Keep exact value delta (no `.max(0)` clamp) & recompute moving_avg_cost
        let new_val = curr_val + rev_val_diff;
        let new_avg = if new_qty > Decimal::ZERO {
            (new_val / new_qty).round_dp_with_strategy(6, RoundingStrategy::MidpointAwayFromZero)
        } else {
            curr_avg
        };

        sqlx::query(
            r#"
            UPDATE inventory.stock_balances
            SET qty_on_hand = $5, moving_avg_cost = $6, stock_value = $7, updated_at = NOW()
            WHERE tenant_id = $1 AND warehouse_id = $2 AND item_id = $3 AND batch_no = $4
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(orig.warehouse_id)
        .bind(orig.item_id)
        .bind(&orig.batch_no)
        .bind(new_qty)
        .bind(new_avg)
        .bind(new_val)
        .execute(&mut *rls_tx.tx)
        .await?;

        let (rev_id,): (Uuid,) = sqlx::query_as(
            r#"
            INSERT INTO inventory.stock_ledger_entries (
                tenant_id, company_id, warehouse_id, location_id, item_id, batch_no,
                posting_date, posting_datetime, voucher_doctype, voucher_id, voucher_no,
                tx_uom_id, tx_qty, base_qty_change, qty_after_tx,
                incoming_rate_base, valuation_rate_base, stock_value_diff, is_reversal, is_adjustment, adjustment_of_sle_id
            )
            VALUES (
                $1, $2, $3, $4, $5, $6,
                $7, $8, 'inventory.stock_document', $9, $10,
                $11, $12, $13, $14,
                0, $15, $16, TRUE, FALSE, $17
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
        .bind(rev_dt)
        .bind(stock_document_id)
        .bind(format!("{}-REV", doc_no))
        .bind(orig.tx_uom_id)
        .bind(orig.tx_qty)
        .bind(rev_qty_change)
        .bind(new_qty)
        .bind(orig.valuation_rate_base)
        .bind(rev_val_diff)
        .bind(orig.id)
        .fetch_one(&mut *rls_tx.tx)
        .await?;

        rev_sle_ids.push(rev_id);

        // If transactions occurred after the reversed document, enqueue valuation reposting
        let (has_later,): (bool,) = sqlx::query_as(
            r#"
            SELECT EXISTS (
                SELECT 1 FROM inventory.stock_ledger_entries
                WHERE tenant_id = $1 AND warehouse_id = $2 AND item_id = $3 AND batch_no = $4
                  AND posting_datetime > $5 AND id <> $6 AND is_adjustment = FALSE
            )
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(orig.warehouse_id)
        .bind(orig.item_id)
        .bind(&orig.batch_no)
        .bind(orig.posting_datetime)
        .bind(rev_id)
        .fetch_one(&mut *rls_tx.tx)
        .await?;

        if has_later {
            sqlx::query(
                r#"
                INSERT INTO inventory.valuation_repost_queue (
                    tenant_id, company_id, warehouse_id, item_id, batch_no,
                    repost_from_dt, trigger_doctype, trigger_voucher_id
                )
                VALUES ($1, $2, $3, $4, $5, $6, 'inventory.stock_document.reversal', $7)
                "#,
            )
            .bind(rls_tx.ctx.tenant_id)
            .bind(rls_tx.ctx.company_id)
            .bind(orig.warehouse_id)
            .bind(orig.item_id)
            .bind(&orig.batch_no)
            .bind(orig.posting_datetime)
            .bind(stock_document_id)
            .execute(&mut *rls_tx.tx)
            .await?;
        }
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

    sqlx::query(
        "UPDATE inventory.stock_documents SET status = 'CANCELLED' WHERE company_id = $1 AND id = $2",
    )
    .bind(rls_tx.ctx.company_id)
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

/// Deadlock-free & Idempotent Available-to-Promise (ATP) Stock Reservation for Sales Orders.
/// Aggregates duplicate `(warehouse_id, item_id, batch_no)` lines (e.g. Paid + Free Good bonus lines)
/// BEFORE checking stock availability so orders can NEVER over-reserve!
pub async fn reserve_atp_stock_in_tx(
    rls_tx: &mut RlsTransaction<'_>,
    source_doctype: &str,
    source_id: Uuid,
    lines: Vec<AtpLineInput>,
) -> Result<AtpReservationOutcome, StockEngineError> {
    // Idempotency guard: if ACTIVE reservations already exist for this source document, return them!
    let existing_active: Vec<(Uuid,)> = sqlx::query_as(
        r#"
        SELECT id FROM inventory.stock_reservations
        WHERE tenant_id = $1 AND source_doctype = $2 AND source_id = $3 AND status = 'ACTIVE'
        ORDER BY id ASC
        "#,
    )
    .bind(rls_tx.ctx.tenant_id)
    .bind(source_doctype)
    .bind(source_id)
    .fetch_all(&mut *rls_tx.tx)
    .await?;

    if !existing_active.is_empty() {
        return Ok(AtpReservationOutcome {
            reserved: true,
            reservation_ids: existing_active.into_iter().map(|(id,)| id).collect(),
            shortages: Vec::new(),
        });
    }

    // Aggregate duplicate `(warehouse_id, item_id, batch_no)` deterministically in a BTreeMap (lock ordering!)
    let mut aggregated: BTreeMap<(Uuid, Uuid, String), Decimal> = BTreeMap::new();
    for line in lines {
        if line.base_qty_requested <= Decimal::ZERO {
            continue;
        }
        *aggregated
            .entry((line.warehouse_id, line.item_id, line.batch_no))
            .or_insert(Decimal::ZERO) += line.base_qty_requested;
    }

    let mut shortages = Vec::new();
    for ((wh_id, item_id, batch_no), total_req) in &aggregated {
        let row_opt: Option<(Decimal, Decimal)> = sqlx::query_as(
            r#"
            SELECT qty_on_hand, qty_reserved
            FROM inventory.stock_balances
            WHERE tenant_id = $1 AND warehouse_id = $2 AND item_id = $3 AND batch_no = $4
            FOR UPDATE
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(wh_id)
        .bind(item_id)
        .bind(batch_no)
        .fetch_optional(&mut *rls_tx.tx)
        .await?;

        let available = row_opt
            .map(|(on_hand, res)| (on_hand - res).max(Decimal::ZERO))
            .unwrap_or(Decimal::ZERO);

        if available < *total_req {
            shortages.push(AtpShortage {
                warehouse_id: *wh_id,
                item_id: *item_id,
                requested_base_qty: *total_req,
                available_base_qty: available,
            });
        }
    }

    if !shortages.is_empty() {
        return Ok(AtpReservationOutcome {
            reserved: false,
            reservation_ids: Vec::new(),
            shortages,
        });
    }

    let mut reservation_ids = Vec::with_capacity(aggregated.len());
    for ((wh_id, item_id, batch_no), total_req) in aggregated {
        sqlx::query(
            r#"
            UPDATE inventory.stock_balances
            SET qty_reserved = qty_reserved + $5, updated_at = NOW()
            WHERE tenant_id = $1 AND warehouse_id = $2 AND item_id = $3 AND batch_no = $4
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(wh_id)
        .bind(item_id)
        .bind(&batch_no)
        .bind(total_req)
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
        .bind(wh_id)
        .bind(item_id)
        .bind(&batch_no)
        .bind(source_doctype)
        .bind(source_id)
        .bind(total_req)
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

/// Partially or fully fulfills active ATP reservations upon Delivery Order posting.
/// Only releases the exact delivered quantity so partial shipments preserve remaining reservations!
pub async fn fulfill_atp_reservation_in_tx(
    rls_tx: &mut RlsTransaction<'_>,
    source_doctype: &str,
    source_id: Uuid,
    delivered_lines: Vec<AtpLineInput>,
) -> Result<u32, StockEngineError> {
    let mut delivered_map: BTreeMap<(Uuid, Uuid, String), Decimal> = BTreeMap::new();
    for line in delivered_lines {
        if line.base_qty_requested <= Decimal::ZERO {
            continue;
        }
        *delivered_map
            .entry((line.warehouse_id, line.item_id, line.batch_no))
            .or_insert(Decimal::ZERO) += line.base_qty_requested;
    }

    let active_rows: Vec<(Uuid, Uuid, Uuid, String, Decimal, Decimal)> = sqlx::query_as(
        r#"
        SELECT id, warehouse_id, item_id, batch_no, reserved_base_qty, fulfilled_base_qty
        FROM inventory.stock_reservations
        WHERE tenant_id = $1 AND source_doctype = $2 AND source_id = $3 AND status = 'ACTIVE'
        ORDER BY warehouse_id ASC, item_id ASC, batch_no ASC, id ASC
        FOR UPDATE
        "#,
    )
    .bind(rls_tx.ctx.tenant_id)
    .bind(source_doctype)
    .bind(source_id)
    .fetch_all(&mut *rls_tx.tx)
    .await?;

    let mut updated_count = 0u32;
    for (res_id, wh_id, item_id, batch_no, reserved, fulfilled) in active_rows {
        let key = (wh_id, item_id, batch_no.clone());
        let Some(avail_delivered) = delivered_map.get_mut(&key) else {
            continue;
        };
        if *avail_delivered <= Decimal::ZERO {
            continue;
        }

        let remaining_open = (reserved - fulfilled).max(Decimal::ZERO);
        let apply_qty = remaining_open.min(*avail_delivered);
        if apply_qty <= Decimal::ZERO {
            continue;
        }

        *avail_delivered -= apply_qty;
        let new_fulfilled = fulfilled + apply_qty;
        let new_status = if new_fulfilled >= reserved {
            "FULFILLED"
        } else {
            "ACTIVE"
        };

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
        .bind(apply_qty)
        .execute(&mut *rls_tx.tx)
        .await?;

        sqlx::query(
            "UPDATE inventory.stock_reservations SET fulfilled_base_qty = $2, status = $3 WHERE id = $1",
        )
        .bind(res_id)
        .bind(new_fulfilled)
        .bind(new_status)
        .execute(&mut *rls_tx.tx)
        .await?;

        updated_count += 1;
    }

    Ok(updated_count)
}

/// Releases all remaining active ATP stock reservations for a cancelled Sales Order.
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
        ORDER BY warehouse_id ASC, item_id ASC, batch_no ASC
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

/// 100% Append-Only Backdated Transaction & Landed-Cost Valuation Reposting Engine (SAP Material Ledger Style!).
///
/// NEVER executes `UPDATE` on `inventory.stock_ledger_entries`.
/// Instead, replays ALL chronological operational & landed-cost movements (including reversals so
/// cancelled receipts NEVER resurrect!) per `(warehouse_id, item_id, batch_no)` using the company's
/// `costing_method` (`MOVING_AVG` or `FIFO`), computes the exact valuation delta vs recorded ledger sum,
/// appends an immutable valuation adjustment entry (`is_adjustment = TRUE`), updates `stock_balances`,
/// and posts the corresponding balanced COGS ↔ Inventory Asset GL adjustment in the SAME transaction!
pub async fn run_valuation_repost_in_tx(
    rls_tx: &mut RlsTransaction<'_>,
    max_queue_items: u32,
    post_cogs_adjustment_gl: bool,
) -> Result<(u32, u32), StockEngineError> {
    let (costing_method, base_currency): (String, String) =
        sqlx::query_as("SELECT costing_method, base_currency FROM kernel.companies WHERE id = $1")
            .bind(rls_tx.ctx.company_id)
            .fetch_one(&mut *rls_tx.tx)
            .await?;

    let queue_items: Vec<(Uuid, Uuid, Uuid, String)> = sqlx::query_as(
        r#"
        SELECT id, warehouse_id, item_id, batch_no
        FROM inventory.valuation_repost_queue
        WHERE company_id = $1 AND status = 'QUEUED'
        ORDER BY repost_from_dt ASC, id ASC
        LIMIT $2
        FOR UPDATE SKIP LOCKED
        "#,
    )
    .bind(rls_tx.ctx.company_id)
    .bind(max_queue_items as i64)
    .fetch_all(&mut *rls_tx.tx)
    .await?;

    let mut processed = 0u32;
    let mut replayed_rows_total = 0u32;

    #[derive(sqlx::FromRow)]
    struct ReplaySleRow {
        id: Uuid,
        posting_date: NaiveDate,
        voucher_doctype: String,
        tx_uom_id: Uuid,
        base_qty_change: Decimal,
        stock_value_diff: Decimal,
        is_reversal: bool,
        is_adjustment: bool,
        adjustment_of_sle_id: Option<Uuid>,
    }

    for (queue_id, wh_id, item_id, batch_no) in queue_items {
        // Lock balance row FOR UPDATE before reading chronological ledger
        let bal_opt: Option<(Decimal, Decimal)> = sqlx::query_as(
            r#"
            SELECT qty_on_hand, stock_value
            FROM inventory.stock_balances
            WHERE tenant_id = $1 AND warehouse_id = $2 AND item_id = $3 AND batch_no = $4
            FOR UPDATE
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(wh_id)
        .bind(item_id)
        .bind(&batch_no)
        .fetch_optional(&mut *rls_tx.tx)
        .await?;

        if bal_opt.is_none() {
            sqlx::query(
                "UPDATE inventory.valuation_repost_queue SET status = 'DONE', processed_at = NOW() WHERE id = $1",
            )
            .bind(queue_id)
            .execute(&mut *rls_tx.tx)
            .await?;
            processed += 1;
            continue;
        }

        // Fetch ALL chronological entries for this exact `(warehouse_id, item_id, batch_no)`
        let all_entries: Vec<ReplaySleRow> = sqlx::query_as(
            r#"
            SELECT
                id, posting_date, voucher_doctype, tx_uom_id,
                base_qty_change, stock_value_diff, is_reversal, is_adjustment, adjustment_of_sle_id
            FROM inventory.stock_ledger_entries
            WHERE tenant_id = $1
              AND warehouse_id = $2
              AND item_id = $3
              AND batch_no = $4
            ORDER BY posting_datetime ASC, created_at ASC, id ASC
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(wh_id)
        .bind(item_id)
        .bind(&batch_no)
        .fetch_all(&mut *rls_tx.tx)
        .await?;

        if all_entries.is_empty() {
            sqlx::query(
                "UPDATE inventory.valuation_repost_queue SET status = 'DONE', processed_at = NOW() WHERE id = $1",
            )
            .bind(queue_id)
            .execute(&mut *rls_tx.tx)
            .await?;
            processed += 1;
            continue;
        }

        // Current recorded ledger sum (includes ALL prior operational, LCV, reversal & repost rows!)
        let recorded_total_value: Decimal = all_entries.iter().map(|e| e.stock_value_diff).sum();

        // Collect all Landed Cost value adjustments attached to specific receipt SLE IDs
        let mut lcv_by_receipt_sle: HashMap<Uuid, Decimal> = HashMap::new();
        for e in &all_entries {
            if e.is_adjustment && e.voucher_doctype == "procurement.landed_cost" {
                if let Some(target_sle) = e.adjustment_of_sle_id {
                    *lcv_by_receipt_sle.entry(target_sle).or_insert(Decimal::ZERO) +=
                        e.stock_value_diff;
                }
            }
        }

        // Identify SLE IDs that have been explicitly reversed so FIFO/MovingAvg replay cancels them cleanly
        let reversed_orig_ids: HashMap<Uuid, bool> = all_entries
            .iter()
            .filter(|e| e.is_reversal)
            .filter_map(|e| e.adjustment_of_sle_id.map(|orig_id| (orig_id, true)))
            .collect();

        let latest_posting_date = all_entries
            .iter()
            .map(|e| e.posting_date)
            .max()
            .unwrap_or_else(|| Utc::now().date_naive());
        let fallback_uom_id = all_entries[0].tx_uom_id;

        // Replay operational movements chronologically (excluding prior `inventory.valuation_repost` outputs)
        let mut running_qty = Decimal::ZERO;
        let mut running_val = Decimal::ZERO;
        let mut running_avg = Decimal::ZERO;
        let mut fifo_queue: VecDeque<(Decimal, Decimal)> = VecDeque::new(); // (rem_qty, unit_cost_base)
        let mut replayed_count = 0u32;

        for e in &all_entries {
            if e.voucher_doctype == "inventory.valuation_repost" {
                continue;
            }
            if e.is_adjustment && e.voucher_doctype == "procurement.landed_cost" {
                // Already folded into its parent receipt SLE via `lcv_by_receipt_sle` if linked;
                // if unlinked, add directly to running_val
                if e.adjustment_of_sle_id.is_none() {
                    running_val += e.stock_value_diff;
                    if running_qty > Decimal::ZERO {
                        running_avg = (running_val / running_qty)
                            .round_dp_with_strategy(6, RoundingStrategy::MidpointAwayFromZero);
                    }
                }
                continue;
            }

            // Skip matched cancelled pairs (original + its reversal cancel each other 100%!)
            if reversed_orig_ids.contains_key(&e.id) {
                continue;
            }
            if e.is_reversal && e.adjustment_of_sle_id.is_some() {
                continue;
            }

            replayed_count += 1;

            if e.base_qty_change > Decimal::ZERO {
                // Incoming movement (plus any Landed Cost allocated to this exact receipt SLE)
                let added_lcv = lcv_by_receipt_sle
                    .get(&e.id)
                    .copied()
                    .unwrap_or(Decimal::ZERO);
                let eff_val = e.stock_value_diff + added_lcv;
                let eff_rate = (eff_val / e.base_qty_change)
                    .round_dp_with_strategy(6, RoundingStrategy::MidpointAwayFromZero);

                running_qty += e.base_qty_change;
                running_val += eff_val;
                if running_qty > Decimal::ZERO {
                    running_avg = (running_val / running_qty)
                        .round_dp_with_strategy(6, RoundingStrategy::MidpointAwayFromZero);
                }
                fifo_queue.push_back((e.base_qty_change, eff_rate));
            } else if e.base_qty_change < Decimal::ZERO {
                let abs_qty = e.base_qty_change.abs();
                let expected_new_qty = running_qty - abs_qty;

                let issue_cost = if costing_method == "FIFO" {
                    let mut rem = abs_qty;
                    let mut cost = Decimal::ZERO;
                    while rem > Decimal::ZERO {
                        if let Some((front_qty, front_rate)) = fifo_queue.front_mut() {
                            let take = rem.min(*front_qty);
                            cost += take * *front_rate;
                            *front_qty -= take;
                            rem -= take;
                            if *front_qty <= Decimal::ZERO {
                                fifo_queue.pop_front();
                            }
                        } else {
                            cost += rem * running_avg;
                            break;
                        }
                    }
                    cost.round_dp_with_strategy(4, RoundingStrategy::MidpointAwayFromZero)
                } else if expected_new_qty == Decimal::ZERO && running_val >= Decimal::ZERO {
                    running_val
                } else {
                    (abs_qty * running_avg)
                        .round_dp_with_strategy(4, RoundingStrategy::MidpointAwayFromZero)
                };

                running_qty = expected_new_qty;
                running_val -= issue_cost;
                if running_qty > Decimal::ZERO {
                    running_avg = (running_val / running_qty)
                        .round_dp_with_strategy(6, RoundingStrategy::MidpointAwayFromZero);
                }
            }
        }

        let true_final_val =
            running_val.round_dp_with_strategy(4, RoundingStrategy::MidpointAwayFromZero);
        let delta_val = (true_final_val - recorded_total_value)
            .round_dp_with_strategy(4, RoundingStrategy::MidpointAwayFromZero);

        if delta_val != Decimal::ZERO {
            let now_dt = Utc::now();
            let adj_voucher_no = format!("REPOST-{}", queue_id.to_string()[..8].to_uppercase());

            // 100% Append-Only Valuation Adjustment SLE (NEVER UPDATE historical SLEs!)
            sqlx::query(
                r#"
                INSERT INTO inventory.stock_ledger_entries (
                    tenant_id, company_id, warehouse_id, item_id, batch_no,
                    posting_date, posting_datetime, voucher_doctype, voucher_id, voucher_no,
                    tx_uom_id, tx_qty, base_qty_change, qty_after_tx,
                    incoming_rate_base, valuation_rate_base, stock_value_diff, is_reversal, is_adjustment
                )
                VALUES (
                    $1, $2, $3, $4, $5,
                    $6, $7, 'inventory.valuation_repost', $8, $9,
                    $10, 0, 0, $11,
                    0, $12, $13, FALSE, TRUE
                )
                "#,
            )
            .bind(rls_tx.ctx.tenant_id)
            .bind(rls_tx.ctx.company_id)
            .bind(wh_id)
            .bind(item_id)
            .bind(&batch_no)
            .bind(latest_posting_date)
            .bind(now_dt)
            .bind(queue_id)
            .bind(&adj_voucher_no)
            .bind(fallback_uom_id)
            .bind(running_qty)
            .bind(running_avg)
            .bind(delta_val)
            .execute(&mut *rls_tx.tx)
            .await?;

            // Post automatic COGS ↔ Inventory Asset GL adjustment in the EXACT SAME transaction!
            if post_cogs_adjustment_gl {
                let (wh_branch_id,): (Uuid,) =
                    sqlx::query_as("SELECT branch_id FROM inventory.warehouses WHERE id = $1")
                        .bind(wh_id)
                        .fetch_one(&mut *rls_tx.tx)
                        .await?;
                let (item_cat_id,): (Uuid,) =
                    sqlx::query_as("SELECT category_id FROM master.items WHERE id = $1")
                        .bind(item_id)
                        .fetch_one(&mut *rls_tx.tx)
                        .await?;

                let abs_delta = delta_val.abs();
                let gl_lines = if delta_val < Decimal::ZERO {
                    // Inventory value decreased -> COGS increased (Debit COGS / Credit Inventory Asset)
                    vec![
                        DeterminationQuery {
                            event_key: "COGS".to_string(),
                            explicit_account_id: None,
                            branch_id: Some(wh_branch_id),
                            warehouse_id: Some(wh_id),
                            item_category_id: Some(item_cat_id),
                            partner_group: None,
                            payment_method: None,
                            cost_center_id: None,
                            party_type: None,
                            party_id: None,
                            currency: base_currency.clone(),
                            exchange_rate: Decimal::ONE,
                            debit_tx: abs_delta,
                            credit_tx: Decimal::ZERO,
                        },
                        DeterminationQuery {
                            event_key: "INVENTORY_ASSET".to_string(),
                            explicit_account_id: None,
                            branch_id: Some(wh_branch_id),
                            warehouse_id: Some(wh_id),
                            item_category_id: Some(item_cat_id),
                            partner_group: None,
                            payment_method: None,
                            cost_center_id: None,
                            party_type: None,
                            party_id: None,
                            currency: base_currency.clone(),
                            exchange_rate: Decimal::ONE,
                            debit_tx: Decimal::ZERO,
                            credit_tx: abs_delta,
                        },
                    ]
                } else {
                    // Inventory value increased -> COGS decreased (Debit Inventory Asset / Credit COGS)
                    vec![
                        DeterminationQuery {
                            event_key: "INVENTORY_ASSET".to_string(),
                            explicit_account_id: None,
                            branch_id: Some(wh_branch_id),
                            warehouse_id: Some(wh_id),
                            item_category_id: Some(item_cat_id),
                            partner_group: None,
                            payment_method: None,
                            cost_center_id: None,
                            party_type: None,
                            party_id: None,
                            currency: base_currency.clone(),
                            exchange_rate: Decimal::ONE,
                            debit_tx: abs_delta,
                            credit_tx: Decimal::ZERO,
                        },
                        DeterminationQuery {
                            event_key: "COGS".to_string(),
                            explicit_account_id: None,
                            branch_id: Some(wh_branch_id),
                            warehouse_id: Some(wh_id),
                            item_category_id: Some(item_cat_id),
                            partner_group: None,
                            payment_method: None,
                            cost_center_id: None,
                            party_type: None,
                            party_id: None,
                            currency: base_currency.clone(),
                            exchange_rate: Decimal::ONE,
                            debit_tx: Decimal::ZERO,
                            credit_tx: abs_delta,
                        },
                    ]
                };

                let gl_cmd = PostVoucherCommand {
                    voucher_doctype: "inventory.valuation_repost".to_string(),
                    voucher_id: queue_id,
                    voucher_no: adj_voucher_no,
                    posting_date: latest_posting_date,
                    idempotency_key: format!("repost-gl:{queue_id}"),
                    lines: gl_lines,
                };
                post_accounting_voucher_in_tx(rls_tx, &gl_cmd).await?;
            }
        }

        // Update materialized stock balance to exact chronological valuation
        sqlx::query(
            r#"
            UPDATE inventory.stock_balances
            SET qty_on_hand = $5, moving_avg_cost = $6, stock_value = $7, updated_at = NOW()
            WHERE tenant_id = $1 AND warehouse_id = $2 AND item_id = $3 AND batch_no = $4
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(wh_id)
        .bind(item_id)
        .bind(&batch_no)
        .bind(running_qty)
        .bind(running_avg)
        .bind(true_final_val)
        .execute(&mut *rls_tx.tx)
        .await?;

        sqlx::query(
            "UPDATE inventory.valuation_repost_queue SET status = 'DONE', processed_at = NOW() WHERE id = $1",
        )
        .bind(queue_id)
        .execute(&mut *rls_tx.tx)
        .await?;

        processed += 1;
        replayed_rows_total += replayed_count;
    }

    Ok((processed, replayed_rows_total))
}

/// Single-Transaction Atomic Landed Cost Allocation, Append-Only SLE Adjustment,
/// FIFO/MovingAvg Repost & Perpetual GL Posting (Iron Rule #3 — Zero Split-Brain!).
///
/// Properly honors `allocation_method` (`BY_VALUE` or `BY_QTY`), assigns rounding residuals
/// to the last line so `sum(shares) == total_additional_cost`, appends immutable `stock_ledger_entries`
/// rows (`is_adjustment = TRUE`), posts `Debit INVENTORY_ASSET / Credit FREIGHT_CLEARING`,
/// and immediately runs `run_valuation_repost_in_tx` to reallocate COGS for any already-sold units!
pub async fn post_landed_cost_in_tx(
    rls_tx: &mut RlsTransaction<'_>,
    voucher_id: Uuid,
    idempotency_key: &str,
    post_accounting_gl: bool,
) -> Result<LandedCostPostingSummary, StockEngineError> {
    if let Some(cached) = rls_tx
        .get_idempotent_response::<LandedCostPostingSummary>(idempotency_key)
        .await?
    {
        return Ok(cached);
    }

    #[derive(sqlx::FromRow)]
    struct LcvHeaderRow {
        voucher_no: String,
        posting_date: NaiveDate,
        allocation_method: String,
        total_additional_cost: Decimal,
        target_receipt_ids: serde_json::Value,
        status: String,
    }

    let lcv: LcvHeaderRow = sqlx::query_as(
        r#"
        SELECT voucher_no, posting_date, allocation_method, total_additional_cost, target_receipt_ids, status
        FROM procurement.landed_cost_vouchers
        WHERE company_id = $1 AND id = $2
        FOR UPDATE
        "#,
    )
    .bind(rls_tx.ctx.company_id)
    .bind(voucher_id)
    .fetch_optional(&mut *rls_tx.tx)
    .await?
    .ok_or(StockEngineError::LandedCostInvalid(voucher_id))?;

    if lcv.status != "DRAFT" && lcv.status != "SUBMITTED" {
        return Err(StockEngineError::LandedCostInvalid(voucher_id));
    }

    let receipt_ids: Vec<Uuid> = serde_json::from_value(lcv.target_receipt_ids)
        .map_err(|_| StockEngineError::LandedCostInvalid(voucher_id))?;
    if receipt_ids.is_empty() {
        return Err(StockEngineError::NoEligibleLandedCostReceipts);
    }

    let (base_currency,): (String,) =
        sqlx::query_as("SELECT base_currency FROM kernel.companies WHERE id = $1")
            .bind(rls_tx.ctx.company_id)
            .fetch_one(&mut *rls_tx.tx)
            .await?;

    #[derive(sqlx::FromRow)]
    struct ReceiptSleRow {
        id: Uuid,
        voucher_id: Uuid,
        warehouse_id: Uuid,
        branch_id: Uuid,
        item_id: Uuid,
        category_id: Uuid,
        batch_no: String,
        tx_uom_id: Uuid,
        posting_datetime: DateTime<Utc>,
        base_qty_change: Decimal,
        stock_value_diff: Decimal,
    }

    // Only allocate to POSTED (non-cancelled) Goods Receipt SLEs!
    let sle_rows: Vec<ReceiptSleRow> = sqlx::query_as(
        r#"
        SELECT
            sle.id, sle.voucher_id, sle.warehouse_id, sd.branch_id, sle.item_id,
            it.category_id, sle.batch_no, sle.tx_uom_id, sle.posting_datetime,
            sle.base_qty_change, sle.stock_value_diff
        FROM inventory.stock_ledger_entries sle
        JOIN inventory.stock_documents sd ON sd.id = sle.voucher_id AND sd.company_id = sle.company_id
        JOIN master.items it ON it.id = sle.item_id
        WHERE sle.company_id = $1
          AND sle.voucher_doctype = 'inventory.stock_document'
          AND sle.voucher_id = ANY($2)
          AND sd.status = 'POSTED'
          AND sle.is_reversal = FALSE
          AND sle.is_adjustment = FALSE
          AND sle.base_qty_change > 0
        ORDER BY sle.warehouse_id ASC, sle.item_id ASC, sle.batch_no ASC, sle.id ASC
        "#,
    )
    .bind(rls_tx.ctx.company_id)
    .bind(&receipt_ids)
    .fetch_all(&mut *rls_tx.tx)
    .await?;

    if sle_rows.is_empty() {
        return Err(StockEngineError::NoEligibleLandedCostReceipts);
    }

    // Compute denominator strictly according to `allocation_method` (BY_QTY vs BY_VALUE)
    let use_qty = lcv.allocation_method == "BY_QTY";
    let total_weight: Decimal = sle_rows
        .iter()
        .map(|r| {
            if use_qty {
                r.base_qty_change
            } else {
                r.stock_value_diff
            }
        })
        .sum();

    if total_weight <= Decimal::ZERO {
        return Err(StockEngineError::NoEligibleLandedCostReceipts);
    }

    let mut adjustment_sle_ids = Vec::with_capacity(sle_rows.len());
    let mut gl_lines = Vec::new();
    let mut allocated_acc = Decimal::ZERO;
    let total_rows = sle_rows.len();

    for (idx, r) in sle_rows.iter().enumerate() {
        let weight = if use_qty {
            r.base_qty_change
        } else {
            r.stock_value_diff
        };
        // Last line absorbs rounding residual so sum(shares) == total_additional_cost EXACTLY!
        let share = if idx + 1 == total_rows {
            (lcv.total_additional_cost - allocated_acc)
                .round_dp_with_strategy(4, RoundingStrategy::MidpointAwayFromZero)
        } else {
            (lcv.total_additional_cost * weight / total_weight)
                .round_dp_with_strategy(4, RoundingStrategy::MidpointAwayFromZero)
        };
        allocated_acc += share;

        if share <= Decimal::ZERO {
            continue;
        }

        // Lock stock balance & add landed cost value
        let (curr_qty, curr_avg, curr_val): (Decimal, Decimal, Decimal) = sqlx::query_as(
            r#"
            SELECT qty_on_hand, moving_avg_cost, stock_value
            FROM inventory.stock_balances
            WHERE tenant_id = $1 AND warehouse_id = $2 AND item_id = $3 AND batch_no = $4
            FOR UPDATE
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(r.warehouse_id)
        .bind(r.item_id)
        .bind(&r.batch_no)
        .fetch_one(&mut *rls_tx.tx)
        .await?;

        let new_val = curr_val + share;
        let new_avg = if curr_qty > Decimal::ZERO {
            (new_val / curr_qty).round_dp_with_strategy(6, RoundingStrategy::MidpointAwayFromZero)
        } else {
            curr_avg
        };

        sqlx::query(
            r#"
            UPDATE inventory.stock_balances
            SET moving_avg_cost = $5, stock_value = $6, updated_at = NOW()
            WHERE tenant_id = $1 AND warehouse_id = $2 AND item_id = $3 AND batch_no = $4
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(r.warehouse_id)
        .bind(r.item_id)
        .bind(&r.batch_no)
        .bind(new_avg)
        .bind(new_val)
        .execute(&mut *rls_tx.tx)
        .await?;

        // Update matching FIFO layer unit_cost_base proportionally so future FIFO issues carry landed cost!
        let added_per_unit = (share / r.base_qty_change)
            .round_dp_with_strategy(6, RoundingStrategy::MidpointAwayFromZero);
        sqlx::query(
            r#"
            UPDATE inventory.fifo_layers
            SET unit_cost_base = unit_cost_base + $5
            WHERE tenant_id = $1
              AND receipt_doc_id = $2
              AND warehouse_id = $3
              AND item_id = $4
              AND batch_no = $6
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(r.voucher_id)
        .bind(r.warehouse_id)
        .bind(r.item_id)
        .bind(added_per_unit)
        .bind(&r.batch_no)
        .execute(&mut *rls_tx.tx)
        .await?;

        // Append immutable Landed Cost SLE adjustment linked to the original receipt SLE!
        let (adj_sle_id,): (Uuid,) = sqlx::query_as(
            r#"
            INSERT INTO inventory.stock_ledger_entries (
                tenant_id, company_id, warehouse_id, item_id, batch_no,
                posting_date, posting_datetime, voucher_doctype, voucher_id, voucher_no,
                tx_uom_id, tx_qty, base_qty_change, qty_after_tx,
                incoming_rate_base, valuation_rate_base, stock_value_diff,
                is_reversal, is_adjustment, adjustment_of_sle_id
            )
            VALUES (
                $1, $2, $3, $4, $5,
                $6, $7, 'procurement.landed_cost', $8, $9,
                $10, 0, 0, $11,
                $12, $13, $14,
                FALSE, TRUE, $15
            )
            RETURNING id
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(rls_tx.ctx.company_id)
        .bind(r.warehouse_id)
        .bind(r.item_id)
        .bind(&r.batch_no)
        .bind(lcv.posting_date)
        .bind(r.posting_datetime)
        .bind(voucher_id)
        .bind(&lcv.voucher_no)
        .bind(r.tx_uom_id)
        .bind(curr_qty)
        .bind(added_per_unit)
        .bind(new_avg)
        .bind(share)
        .bind(r.id)
        .fetch_one(&mut *rls_tx.tx)
        .await?;

        adjustment_sle_ids.push(adj_sle_id);

        // Enqueue batch-aware repost so any units already sold get exact COGS reallocation!
        sqlx::query(
            r#"
            INSERT INTO inventory.valuation_repost_queue (
                tenant_id, company_id, warehouse_id, item_id, batch_no,
                repost_from_dt, trigger_doctype, trigger_voucher_id
            )
            VALUES ($1, $2, $3, $4, $5, $6, 'procurement.landed_cost', $7)
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(rls_tx.ctx.company_id)
        .bind(r.warehouse_id)
        .bind(r.item_id)
        .bind(&r.batch_no)
        .bind(r.posting_datetime)
        .bind(voucher_id)
        .execute(&mut *rls_tx.tx)
        .await?;

        if post_accounting_gl {
            gl_lines.push(DeterminationQuery {
                event_key: "INVENTORY_ASSET".to_string(),
                explicit_account_id: None,
                branch_id: Some(r.branch_id),
                warehouse_id: Some(r.warehouse_id),
                item_category_id: Some(r.category_id),
                partner_group: None,
                payment_method: None,
                cost_center_id: None,
                party_type: None,
                party_id: None,
                currency: base_currency.clone(),
                exchange_rate: Decimal::ONE,
                debit_tx: share,
                credit_tx: Decimal::ZERO,
            });
            gl_lines.push(DeterminationQuery {
                event_key: "FREIGHT_CLEARING".to_string(),
                explicit_account_id: None,
                branch_id: Some(r.branch_id),
                warehouse_id: Some(r.warehouse_id),
                item_category_id: Some(r.category_id),
                partner_group: None,
                payment_method: None,
                cost_center_id: None,
                party_type: None,
                party_id: None,
                currency: base_currency.clone(),
                exchange_rate: Decimal::ONE,
                debit_tx: Decimal::ZERO,
                credit_tx: share,
            });
        }
    }

    let mut gl_ids = Vec::new();
    let mut did_post_gl = false;
    if post_accounting_gl && !gl_lines.is_empty() {
        let gl_cmd = PostVoucherCommand {
            voucher_doctype: "procurement.landed_cost".to_string(),
            voucher_id,
            voucher_no: lcv.voucher_no.clone(),
            posting_date: lcv.posting_date,
            idempotency_key: format!("{idempotency_key}:gl"),
            lines: gl_lines,
        };
        let gl_res = post_accounting_voucher_in_tx(rls_tx, &gl_cmd).await?;
        gl_ids = gl_res.gl_entry_ids;
        did_post_gl = true;
    }

    // Immediately reallocate COGS for any goods from the target receipts that were already sold!
    let (reposted_items, _) =
        run_valuation_repost_in_tx(rls_tx, (sle_rows.len() as u32).max(10), post_accounting_gl)
            .await?;

    sqlx::query(
        "UPDATE procurement.landed_cost_vouchers SET status = 'POSTED' WHERE company_id = $1 AND id = $2",
    )
    .bind(rls_tx.ctx.company_id)
    .bind(voucher_id)
    .execute(&mut *rls_tx.tx)
    .await?;

    let summary = LandedCostPostingSummary {
        voucher_id,
        voucher_no: lcv.voucher_no,
        new_status: "POSTED".to_string(),
        gl_posted: did_post_gl,
        adjustment_sle_ids,
        gl_entry_ids: gl_ids,
        reposted_items,
    };

    rls_tx
        .record_idempotent_response(idempotency_key, "procurement.post_landed_cost", &summary)
        .await?;

    Ok(summary)
}
