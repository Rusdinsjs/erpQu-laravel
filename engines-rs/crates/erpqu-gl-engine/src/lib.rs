//! ErpQu Batch `UNNEST` General Ledger Posting, SAP-Style Account Determination Matrix,
//! Atomic Invoice/Payment Posting, Exact Reversal, and Historical Invoicing-Lite-to-GL Backfill Engine.

use chrono::NaiveDate;
use erpqu_db_rls::{RlsGuardError, RlsTransaction};
use rust_decimal::{Decimal, RoundingStrategy};
use serde::{Deserialize, Serialize};
use std::collections::{HashMap, HashSet};
use thiserror::Error;
use uuid::Uuid;

#[derive(Debug, Error)]
pub enum GlEngineError {
    #[error("RLS / Transaction guard error: {0}")]
    Rls(#[from] RlsGuardError),
    #[error("SQL execution error: {0}")]
    Sql(#[from] sqlx::Error),
    #[error("Posting instruction cannot have zero lines")]
    EmptyPostingLines,
    #[error("Line cannot have negative debit ({debit}) or credit ({credit})")]
    NegativeAmount { debit: Decimal, credit: Decimal },
    #[error("Single GL line cannot have both positive debit ({debit}) and positive credit ({credit})")]
    BothDebitAndCreditOnSameLine { debit: Decimal, credit: Decimal },
    #[error("Unbalanced journal entry: sum(debit)={debit} != sum(credit)={credit}")]
    UnbalancedJournal { debit: Decimal, credit: Decimal },
    #[error("No Account Determination Rule matched event '{event_key}' for company {company_id}")]
    AccountDeterminationMissing { company_id: Uuid, event_key: String },
    #[error("No open accounting period configured for posting date {0}")]
    PeriodNotFound(NaiveDate),
    #[error("Accounting period for date {0} is closed or permanently locked")]
    ClosedAccountingPeriod(NaiveDate),
    #[error("Chart of Account {0} does not exist in company")]
    AccountNotFound(Uuid),
    #[error("Chart of Account {0} is inactive, frozen, or a group header account")]
    AccountNotPostable(Uuid),
    #[error("No original GL entries found to reverse for voucher ({doctype}, {voucher_id})")]
    NothingToReverse { doctype: String, voucher_id: Uuid },
    #[error("Document ({doctype}, {id}) not found in company")]
    DocumentNotFound { doctype: String, id: Uuid },
    #[error("Document {doctype} {doc_no} cannot be posted from status '{status}'")]
    InvalidDocumentStatus {
        doctype: String,
        doc_no: String,
        status: String,
    },
    #[error("Payment allocation ({allocated}) exceeds invoice {invoice_id} outstanding ({outstanding})")]
    AllocationExceedsOutstanding {
        invoice_id: Uuid,
        allocated: Decimal,
        outstanding: Decimal,
    },
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct DeterminationQuery {
    pub event_key: String,
    pub explicit_account_id: Option<Uuid>,
    pub branch_id: Option<Uuid>,
    pub warehouse_id: Option<Uuid>,
    pub item_category_id: Option<Uuid>,
    pub partner_group: Option<String>,
    pub payment_method: Option<String>,
    pub cost_center_id: Option<Uuid>,
    pub party_type: Option<String>,
    pub party_id: Option<Uuid>,
    pub currency: String,
    pub exchange_rate: Decimal,
    pub debit_tx: Decimal,
    pub credit_tx: Decimal,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct PostVoucherCommand {
    pub voucher_doctype: String,
    pub voucher_id: Uuid,
    pub voucher_no: String,
    pub posting_date: NaiveDate,
    pub idempotency_key: String,
    pub lines: Vec<DeterminationQuery>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct GlPostingOutput {
    pub voucher_id: Uuid,
    pub voucher_no: String,
    pub gl_entry_ids: Vec<Uuid>,
    pub total_base_amount: Decimal,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct DocumentGlPostingSummary {
    pub document_id: Uuid,
    pub document_no: String,
    pub new_status: String,
    pub gl_posted: bool,
    pub gl_entry_ids: Vec<Uuid>,
}

#[derive(Debug, Clone, sqlx::FromRow)]
struct AccountRuleRow {
    id: Uuid,
    event_key: String,
    branch_id: Option<Uuid>,
    warehouse_id: Option<Uuid>,
    item_category_id: Option<Uuid>,
    partner_group: Option<String>,
    payment_method: Option<String>,
    target_account_id: Uuid,
    default_cost_center: Option<Uuid>,
}

/// Evaluates SAP-style Account Determination Matrix specificity score.
/// Non-NULL rule dimensions MUST match input; higher specificity weight wins.
fn score_determination_rule(rule: &AccountRuleRow, q: &DeterminationQuery) -> Option<u32> {
    let mut score = 0u32;

    if let Some(rule_branch) = rule.branch_id {
        if q.branch_id == Some(rule_branch) {
            score += 16;
        } else {
            return None;
        }
    }
    if let Some(rule_wh) = rule.warehouse_id {
        if q.warehouse_id == Some(rule_wh) {
            score += 8;
        } else {
            return None;
        }
    }
    if let Some(rule_cat) = rule.item_category_id {
        if q.item_category_id == Some(rule_cat) {
            score += 4;
        } else {
            return None;
        }
    }
    if let Some(ref rule_pg) = rule.partner_group {
        if q.partner_group.as_deref() == Some(rule_pg.as_str()) {
            score += 2;
        } else {
            return None;
        }
    }
    if let Some(ref rule_pm) = rule.payment_method {
        if q.payment_method.as_deref() == Some(rule_pm.as_str()) {
            score += 1;
        } else {
            return None;
        }
    }

    Some(score)
}

/// Fail-closed Fiscal Period Gate: `posting_date` MUST fall inside an `OPEN` accounting period.
pub async fn assert_open_period_in_tx(
    rls_tx: &mut RlsTransaction<'_>,
    posting_date: NaiveDate,
) -> Result<(), GlEngineError> {
    let status_opt: Option<(String,)> = sqlx::query_as(
        r#"
        SELECT period_status
        FROM accounting.accounting_periods
        WHERE company_id = $1 AND $2 BETWEEN start_date AND end_date
        LIMIT 1
        "#,
    )
    .bind(rls_tx.ctx.company_id)
    .bind(posting_date)
    .fetch_optional(&mut *rls_tx.tx)
    .await?;

    match status_opt {
        Some((status,)) if status == "OPEN" => Ok(()),
        Some(_) => Err(GlEngineError::ClosedAccountingPeriod(posting_date)),
        None => Err(GlEngineError::PeriodNotFound(posting_date)),
    }
}

/// Atomically resolves accounts, validates COA & fiscal period in batch (zero N+1 queries),
/// and inserts balanced General Ledger entries via single PostgreSQL `UNNEST`.
pub async fn post_accounting_voucher_in_tx(
    rls_tx: &mut RlsTransaction<'_>,
    cmd: &PostVoucherCommand,
) -> Result<GlPostingOutput, GlEngineError> {
    if let Some(cached) = rls_tx
        .get_idempotent_response::<GlPostingOutput>(&cmd.idempotency_key)
        .await?
    {
        return Ok(cached);
    }

    if cmd.lines.is_empty() {
        return Err(GlEngineError::EmptyPostingLines);
    }

    // 1. Fail-Closed Fiscal Period Gate
    assert_open_period_in_tx(rls_tx, cmd.posting_date).await?;

    // Guard manual Journal Vouchers against double-posting with distinct idempotency keys
    if cmd.voucher_doctype == "accounting.journal" {
        let jv_opt: Option<(String, String)> = sqlx::query_as(
            "SELECT voucher_no, status FROM accounting.journal_vouchers WHERE company_id = $1 AND id = $2 FOR UPDATE",
        )
        .bind(rls_tx.ctx.company_id)
        .bind(cmd.voucher_id)
        .fetch_optional(&mut *rls_tx.tx)
        .await?;

        let (jv_no, jv_status) = jv_opt.ok_or_else(|| GlEngineError::DocumentNotFound {
            doctype: "accounting.journal".to_string(),
            id: cmd.voucher_id,
        })?;

        if jv_status != "DRAFT" && jv_status != "SUBMITTED" {
            return Err(GlEngineError::InvalidDocumentStatus {
                doctype: "accounting.journal".to_string(),
                doc_no: jv_no,
                status: jv_status,
            });
        }
    }

    // 2. Batch-fetch SAP Account Determination Rules for all needed event keys (1 SQL query)
    let needed_events: Vec<String> = cmd
        .lines
        .iter()
        .filter(|l| l.explicit_account_id.is_none())
        .map(|l| l.event_key.clone())
        .collect::<HashSet<_>>()
        .into_iter()
        .collect();

    let mut rules_by_event: HashMap<String, Vec<AccountRuleRow>> = HashMap::new();
    if !needed_events.is_empty() {
        let fetched_rules: Vec<AccountRuleRow> = sqlx::query_as(
            r#"
            SELECT
                id, event_key, branch_id, warehouse_id, item_category_id,
                partner_group, payment_method, target_account_id, default_cost_center
            FROM accounting.account_determination_rules
            WHERE company_id = $1 AND is_active = TRUE AND event_key = ANY($2)
            ORDER BY id ASC
            "#,
        )
        .bind(rls_tx.ctx.company_id)
        .bind(&needed_events)
        .fetch_all(&mut *rls_tx.tx)
        .await?;

        for r in fetched_rules {
            rules_by_event
                .entry(r.event_key.clone())
                .or_default()
                .push(r);
        }
    }

    // 3. Resolve accounts & convert currencies with exact 4-dp fixed-point rounding
    struct PreparedGlRow {
        branch_id: Option<Uuid>,
        cost_center_id: Option<Uuid>,
        account_id: Uuid,
        party_type: Option<String>,
        party_id: Option<Uuid>,
        currency: String,
        exchange_rate: Decimal,
        debit_tx: Decimal,
        credit_tx: Decimal,
        debit_base: Decimal,
        credit_base: Decimal,
    }

    let mut prepared = Vec::with_capacity(cmd.lines.len());
    let mut distinct_accounts = HashSet::new();

    for line in &cmd.lines {
        if line.debit_tx < Decimal::ZERO || line.credit_tx < Decimal::ZERO {
            return Err(GlEngineError::NegativeAmount {
                debit: line.debit_tx,
                credit: line.credit_tx,
            });
        }
        if line.debit_tx > Decimal::ZERO && line.credit_tx > Decimal::ZERO {
            return Err(GlEngineError::BothDebitAndCreditOnSameLine {
                debit: line.debit_tx,
                credit: line.credit_tx,
            });
        }
        if line.debit_tx == Decimal::ZERO && line.credit_tx == Decimal::ZERO {
            continue;
        }

        let (account_id, fallback_cc) = if let Some(explicit_id) = line.explicit_account_id {
            (explicit_id, None)
        } else {
            let candidates = rules_by_event.get(&line.event_key).ok_or_else(|| {
                GlEngineError::AccountDeterminationMissing {
                    company_id: rls_tx.ctx.company_id,
                    event_key: line.event_key.clone(),
                }
            })?;

            // Highest specificity score wins; deterministic tie-break by lowest rule UUID
            candidates
                .iter()
                .filter_map(|r| score_determination_rule(r, line).map(|s| (s, r)))
                .max_by(|(s1, r1), (s2, r2)| s1.cmp(s2).then_with(|| r2.id.cmp(&r1.id)))
                .map(|(_, r)| (r.target_account_id, r.default_cost_center))
                .ok_or_else(|| GlEngineError::AccountDeterminationMissing {
                    company_id: rls_tx.ctx.company_id,
                    event_key: line.event_key.clone(),
                })?
        };

        let rate = if line.exchange_rate <= Decimal::ZERO {
            Decimal::ONE
        } else {
            line.exchange_rate
        };
        let debit_base = (line.debit_tx * rate)
            .round_dp_with_strategy(4, RoundingStrategy::MidpointAwayFromZero);
        let credit_base = (line.credit_tx * rate)
            .round_dp_with_strategy(4, RoundingStrategy::MidpointAwayFromZero);

        distinct_accounts.insert(account_id);
        prepared.push(PreparedGlRow {
            branch_id: line.branch_id.or(rls_tx.ctx.branch_id),
            cost_center_id: line.cost_center_id.or(fallback_cc),
            account_id,
            party_type: line.party_type.clone(),
            party_id: line.party_id,
            currency: if line.currency.is_empty() {
                "IDR".to_string()
            } else {
                line.currency.clone()
            },
            exchange_rate: rate,
            debit_tx: line.debit_tx,
            credit_tx: line.credit_tx,
            debit_base,
            credit_base,
        });
    }

    if prepared.is_empty() {
        return Err(GlEngineError::EmptyPostingLines);
    }

    // 4. Double-Entry Invariant Check: Sum(Debit) == Sum(Credit)
    let total_debit: Decimal = prepared.iter().map(|r| r.debit_base).sum();
    let total_credit: Decimal = prepared.iter().map(|r| r.credit_base).sum();
    if total_debit != total_credit {
        return Err(GlEngineError::UnbalancedJournal {
            debit: total_debit,
            credit: total_credit,
        });
    }

    // 5. Single-Query Batch COA Validation inside `tx`
    let account_vec: Vec<Uuid> = distinct_accounts.into_iter().collect();
    let coa_rows: Vec<(Uuid, bool, bool, bool)> = sqlx::query_as(
        r#"
        SELECT id, is_active, is_group, is_frozen
        FROM accounting.chart_of_accounts
        WHERE company_id = $1 AND id = ANY($2)
        "#,
    )
    .bind(rls_tx.ctx.company_id)
    .bind(&account_vec)
    .fetch_all(&mut *rls_tx.tx)
    .await?;

    let coa_map: HashMap<Uuid, (bool, bool, bool)> = coa_rows
        .into_iter()
        .map(|(id, active, group, frozen)| (id, (active, group, frozen)))
        .collect();

    for acc_id in &account_vec {
        match coa_map.get(acc_id) {
            None => return Err(GlEngineError::AccountNotFound(*acc_id)),
            Some((active, is_group, is_frozen)) => {
                if !active || *is_group || *is_frozen {
                    return Err(GlEngineError::AccountNotPostable(*acc_id));
                }
            }
        }
    }

    // 6. Single-Query Batch `UNNEST` Insert into Append-Only Partitioned `accounting.gl_entries`
    let n = prepared.len();
    let mut col_branch = Vec::with_capacity(n);
    let mut col_cc = Vec::with_capacity(n);
    let mut col_acc = Vec::with_capacity(n);
    let mut col_ptype = Vec::with_capacity(n);
    let mut col_pid = Vec::with_capacity(n);
    let mut col_curr = Vec::with_capacity(n);
    let mut col_rate = Vec::with_capacity(n);
    let mut col_d_tx = Vec::with_capacity(n);
    let mut col_c_tx = Vec::with_capacity(n);
    let mut col_d_base = Vec::with_capacity(n);
    let mut col_c_base = Vec::with_capacity(n);

    for p in prepared {
        col_branch.push(p.branch_id);
        col_cc.push(p.cost_center_id);
        col_acc.push(p.account_id);
        col_ptype.push(p.party_type);
        col_pid.push(p.party_id);
        col_curr.push(p.currency);
        col_rate.push(p.exchange_rate);
        col_d_tx.push(p.debit_tx);
        col_c_tx.push(p.credit_tx);
        col_d_base.push(p.debit_base);
        col_c_base.push(p.credit_base);
    }

    let inserted_rows: Vec<(Uuid,)> = sqlx::query_as(
        r#"
        INSERT INTO accounting.gl_entries (
            tenant_id, company_id, branch_id, cost_center_id, posting_date,
            account_id, party_type, party_id, currency, exchange_rate,
            debit_tx_currency, credit_tx_currency, debit, credit,
            voucher_doctype, voucher_id, voucher_no, is_reversal, created_by
        )
        SELECT
            $1, $2, u.branch_id, u.cost_center_id, $3,
            u.account_id, u.party_type, u.party_id, u.currency, u.exchange_rate,
            u.debit_tx, u.credit_tx, u.debit_base, u.credit_base,
            $4, $5, $6, FALSE, $7
        FROM UNNEST(
            $8::uuid[],
            $9::uuid[],
            $10::uuid[],
            $11::varchar[],
            $12::uuid[],
            $13::char(3)[],
            $14::numeric[],
            $15::numeric[],
            $16::numeric[],
            $17::numeric[],
            $18::numeric[]
        ) AS u(
            branch_id, cost_center_id, account_id, party_type, party_id,
            currency, exchange_rate, debit_tx, credit_tx, debit_base, credit_base
        )
        RETURNING id
        "#,
    )
    .bind(rls_tx.ctx.tenant_id)
    .bind(rls_tx.ctx.company_id)
    .bind(cmd.posting_date)
    .bind(&cmd.voucher_doctype)
    .bind(cmd.voucher_id)
    .bind(&cmd.voucher_no)
    .bind(rls_tx.ctx.actor_user_id)
    .bind(&col_branch)
    .bind(&col_cc)
    .bind(&col_acc)
    .bind(&col_ptype)
    .bind(&col_pid)
    .bind(&col_curr)
    .bind(&col_rate)
    .bind(&col_d_tx)
    .bind(&col_c_tx)
    .bind(&col_d_base)
    .bind(&col_c_base)
    .fetch_all(&mut *rls_tx.tx)
    .await?;

    // Flip `gl_posted = TRUE` scoped strictly by `company_id`
    match cmd.voucher_doctype.as_str() {
        "invoicing.invoice" => {
            sqlx::query("UPDATE invoicing.invoices SET gl_posted = TRUE WHERE company_id = $2 AND id = $1")
                .bind(cmd.voucher_id)
                .bind(rls_tx.ctx.company_id)
                .execute(&mut *rls_tx.tx)
                .await?;
        }
        "invoicing.payment" => {
            sqlx::query("UPDATE invoicing.payment_entries SET gl_posted = TRUE WHERE company_id = $2 AND id = $1")
                .bind(cmd.voucher_id)
                .bind(rls_tx.ctx.company_id)
                .execute(&mut *rls_tx.tx)
                .await?;
        }
        "accounting.journal" => {
            sqlx::query(
                "UPDATE accounting.journal_vouchers SET status = 'POSTED', posted_by = $2, posted_at = NOW() WHERE company_id = $3 AND id = $1",
            )
            .bind(cmd.voucher_id)
            .bind(rls_tx.ctx.actor_user_id)
            .bind(rls_tx.ctx.company_id)
            .execute(&mut *rls_tx.tx)
            .await?;
        }
        _ => {}
    }

    let output = GlPostingOutput {
        voucher_id: cmd.voucher_id,
        voucher_no: cmd.voucher_no.clone(),
        gl_entry_ids: inserted_rows.into_iter().map(|(id,)| id).collect(),
        total_base_amount: total_debit,
    };

    rls_tx
        .record_idempotent_response(&cmd.idempotency_key, "gl.post_voucher", &output)
        .await?;

    let outbox_key = format!("gl.posted:{}:{}", cmd.voucher_doctype, cmd.voucher_id);
    rls_tx
        .emit_outbox_event(
            "accounting.gl.posted",
            &cmd.voucher_doctype,
            cmd.voucher_id,
            &outbox_key,
            &output,
        )
        .await?;

    Ok(output)
}

#[derive(Debug, Clone)]
struct InvoiceAccountingRow {
    branch_id: Uuid,
    invoice_direction: String,
    invoice_kind: String,
    partner_id: Uuid,
    partner_group: String,
    currency: String,
    exchange_rate: Decimal,
    subtotal: Decimal,
    discount_total: Decimal,
    tax_total: Decimal,
    grand_total: Decimal,
}

#[allow(clippy::too_many_arguments)]
fn make_det_line(
    event_key: &str,
    branch_id: Uuid,
    partner_group: Option<String>,
    payment_method: Option<String>,
    party_type: Option<&str>,
    party_id: Option<Uuid>,
    currency: &str,
    exchange_rate: Decimal,
    debit_tx: Decimal,
    credit_tx: Decimal,
) -> DeterminationQuery {
    DeterminationQuery {
        event_key: event_key.to_string(),
        explicit_account_id: None,
        branch_id: Some(branch_id),
        warehouse_id: None,
        item_category_id: None,
        partner_group,
        payment_method,
        cost_center_id: None,
        party_type: party_type.map(ToString::to_string),
        party_id,
        currency: currency.to_string(),
        exchange_rate,
        debit_tx,
        credit_tx,
    }
}

/// Builds balanced SAP Account Determination lines for AR/AP Invoices, Credit Notes, and Debit Notes.
/// Properly distinguishes GR/IR Clearing (Perpetual Inventory P2P) vs Purchase Expense (Non-Inventory / Services).
fn build_invoice_gl_lines(
    inv: &InvoiceAccountingRow,
    use_grir_clearing: bool,
) -> Vec<DeterminationQuery> {
    let net_base = (inv.subtotal - inv.discount_total).max(Decimal::ZERO);
    let is_credit_note = inv.invoice_kind == "CREDIT_NOTE";
    let mut lines = Vec::new();

    if inv.invoice_direction == "AR_SALES" {
        if is_credit_note {
            // AR Credit Note REVERSES standard sales recognition
            lines.push(make_det_line(
                "SALES_REVENUE",
                inv.branch_id,
                Some(inv.partner_group.clone()),
                None,
                None,
                None,
                &inv.currency,
                inv.exchange_rate,
                net_base,
                Decimal::ZERO,
            ));
            if inv.tax_total > Decimal::ZERO {
                lines.push(make_det_line(
                    "OUTPUT_TAX",
                    inv.branch_id,
                    None,
                    None,
                    None,
                    None,
                    &inv.currency,
                    inv.exchange_rate,
                    inv.tax_total,
                    Decimal::ZERO,
                ));
            }
            lines.push(make_det_line(
                "AR_CONTROL",
                inv.branch_id,
                Some(inv.partner_group.clone()),
                None,
                Some("CUSTOMER"),
                Some(inv.partner_id),
                &inv.currency,
                inv.exchange_rate,
                Decimal::ZERO,
                inv.grand_total,
            ));
        } else {
            lines.push(make_det_line(
                "AR_CONTROL",
                inv.branch_id,
                Some(inv.partner_group.clone()),
                None,
                Some("CUSTOMER"),
                Some(inv.partner_id),
                &inv.currency,
                inv.exchange_rate,
                inv.grand_total,
                Decimal::ZERO,
            ));
            lines.push(make_det_line(
                "SALES_REVENUE",
                inv.branch_id,
                Some(inv.partner_group.clone()),
                None,
                None,
                None,
                &inv.currency,
                inv.exchange_rate,
                Decimal::ZERO,
                net_base,
            ));
            if inv.tax_total > Decimal::ZERO {
                lines.push(make_det_line(
                    "OUTPUT_TAX",
                    inv.branch_id,
                    None,
                    None,
                    None,
                    None,
                    &inv.currency,
                    inv.exchange_rate,
                    Decimal::ZERO,
                    inv.tax_total,
                ));
            }
        }
    } else {
        let debit_event = if use_grir_clearing {
            "GRIR_CLEARING"
        } else {
            "PURCHASE_EXPENSE"
        };

        if is_credit_note {
            // AP Credit Note (Vendor Return / Rebate) REVERSES AP Payable & GR/IR/Expense
            lines.push(make_det_line(
                "AP_CONTROL",
                inv.branch_id,
                Some(inv.partner_group.clone()),
                None,
                Some("VENDOR"),
                Some(inv.partner_id),
                &inv.currency,
                inv.exchange_rate,
                inv.grand_total,
                Decimal::ZERO,
            ));
            lines.push(make_det_line(
                debit_event,
                inv.branch_id,
                Some(inv.partner_group.clone()),
                None,
                None,
                None,
                &inv.currency,
                inv.exchange_rate,
                Decimal::ZERO,
                net_base,
            ));
            if inv.tax_total > Decimal::ZERO {
                lines.push(make_det_line(
                    "INPUT_TAX",
                    inv.branch_id,
                    None,
                    None,
                    None,
                    None,
                    &inv.currency,
                    inv.exchange_rate,
                    Decimal::ZERO,
                    inv.tax_total,
                ));
            }
        } else {
            lines.push(make_det_line(
                debit_event,
                inv.branch_id,
                Some(inv.partner_group.clone()),
                None,
                None,
                None,
                &inv.currency,
                inv.exchange_rate,
                net_base,
                Decimal::ZERO,
            ));
            if inv.tax_total > Decimal::ZERO {
                lines.push(make_det_line(
                    "INPUT_TAX",
                    inv.branch_id,
                    None,
                    None,
                    None,
                    None,
                    &inv.currency,
                    inv.exchange_rate,
                    inv.tax_total,
                    Decimal::ZERO,
                ));
            }
            lines.push(make_det_line(
                "AP_CONTROL",
                inv.branch_id,
                Some(inv.partner_group.clone()),
                None,
                Some("VENDOR"),
                Some(inv.partner_id),
                &inv.currency,
                inv.exchange_rate,
                Decimal::ZERO,
                inv.grand_total,
            ));
        }
    }

    lines
}

async fn invoice_has_stock_lines(
    rls_tx: &mut RlsTransaction<'_>,
    invoice_id: Uuid,
) -> Result<bool, GlEngineError> {
    let (has_stock,): (bool,) = sqlx::query_as(
        r#"
        SELECT EXISTS (
            SELECT 1
            FROM invoicing.invoice_lines il
            JOIN master.items i ON i.id = il.item_id
            WHERE il.invoice_id = $1 AND i.item_type = 'STOCK'
        )
        "#,
    )
    .bind(invoice_id)
    .fetch_one(&mut *rls_tx.tx)
    .await?;

    Ok(has_stock)
}

/// Single-Transaction Atomic Invoice Posting Executor (Iron Rule #3 — Zero Split-Brain!).
/// Locks `invoicing.invoices`, optionally posts balanced GL entries, and flips `status = 'POSTED'`
/// in ONE atomic PostgreSQL transaction.
pub async fn post_invoice_in_tx(
    rls_tx: &mut RlsTransaction<'_>,
    invoice_id: Uuid,
    idempotency_key: &str,
    post_accounting_gl: bool,
    inventory_module_enabled: bool,
) -> Result<DocumentGlPostingSummary, GlEngineError> {
    if let Some(cached) = rls_tx
        .get_idempotent_response::<DocumentGlPostingSummary>(idempotency_key)
        .await?
    {
        return Ok(cached);
    }

    #[derive(sqlx::FromRow)]
    struct LockedInvoiceRow {
        id: Uuid,
        branch_id: Uuid,
        invoice_no: String,
        invoice_direction: String,
        invoice_kind: String,
        status: String,
        source_doctype: Option<String>,
        partner_id: Uuid,
        partner_group: String,
        invoice_date: NaiveDate,
        currency: String,
        exchange_rate: Decimal,
        subtotal: Decimal,
        discount_total: Decimal,
        tax_total: Decimal,
        grand_total: Decimal,
    }

    let row: LockedInvoiceRow = sqlx::query_as(
        r#"
        SELECT
            i.id, i.branch_id, i.invoice_no, i.invoice_direction, i.invoice_kind,
            i.status, i.source_doctype, i.partner_id, p.partner_group,
            i.invoice_date, i.currency, i.exchange_rate,
            i.subtotal, i.discount_total, i.tax_total, i.grand_total
        FROM invoicing.invoices i
        JOIN master.partners p ON p.id = i.partner_id
        WHERE i.company_id = $1 AND i.id = $2
        FOR UPDATE OF i
        "#,
    )
    .bind(rls_tx.ctx.company_id)
    .bind(invoice_id)
    .fetch_optional(&mut *rls_tx.tx)
    .await?
    .ok_or(GlEngineError::DocumentNotFound {
        doctype: "invoicing.invoice".to_string(),
        id: invoice_id,
    })?;

    if row.status != "DRAFT" {
        return Err(GlEngineError::InvalidDocumentStatus {
            doctype: "invoicing.invoice".to_string(),
            doc_no: row.invoice_no,
            status: row.status,
        });
    }

    let mut gl_ids = Vec::new();
    let mut did_post_gl = false;

    if post_accounting_gl {
        let use_grir = row.invoice_direction == "AP_PURCHASE"
            && inventory_module_enabled
            && (row.source_doctype.as_deref() == Some("procurement.po")
                || invoice_has_stock_lines(rls_tx, row.id).await?);

        let inv_meta = InvoiceAccountingRow {
            branch_id: row.branch_id,
            invoice_direction: row.invoice_direction.clone(),
            invoice_kind: row.invoice_kind.clone(),
            partner_id: row.partner_id,
            partner_group: row.partner_group.clone(),
            currency: row.currency.clone(),
            exchange_rate: row.exchange_rate,
            subtotal: row.subtotal,
            discount_total: row.discount_total,
            tax_total: row.tax_total,
            grand_total: row.grand_total,
        };

        let gl_lines = build_invoice_gl_lines(&inv_meta, use_grir);
        let gl_cmd = PostVoucherCommand {
            voucher_doctype: "invoicing.invoice".to_string(),
            voucher_id: row.id,
            voucher_no: row.invoice_no.clone(),
            posting_date: row.invoice_date,
            idempotency_key: format!("{idempotency_key}:gl"),
            lines: gl_lines,
        };
        let gl_out = post_accounting_voucher_in_tx(rls_tx, &gl_cmd).await?;
        gl_ids = gl_out.gl_entry_ids;
        did_post_gl = true;
    }

    sqlx::query(
        r#"
        UPDATE invoicing.invoices
        SET status = 'POSTED',
            posted_at = NOW(),
            gl_posted = $3
        WHERE company_id = $1 AND id = $2
        "#,
    )
    .bind(rls_tx.ctx.company_id)
    .bind(row.id)
    .bind(did_post_gl)
    .execute(&mut *rls_tx.tx)
    .await?;

    let summary = DocumentGlPostingSummary {
        document_id: row.id,
        document_no: row.invoice_no,
        new_status: "POSTED".to_string(),
        gl_posted: did_post_gl,
        gl_entry_ids: gl_ids,
    };

    rls_tx
        .record_idempotent_response(idempotency_key, "invoicing.post_invoice", &summary)
        .await?;

    rls_tx
        .emit_outbox_event(
            "invoicing.invoice.posted",
            "invoicing.invoice",
            row.id,
            &format!("inv.posted:{}", row.id),
            &summary,
        )
        .await?;

    Ok(summary)
}

/// Single-Transaction Atomic Payment Posting & Allocation Executor (Iron Rule #3 — Zero Split-Brain!).
/// Locks payment + allocated invoices in deterministic order, updates invoice outstanding amounts,
/// posts multi-currency Cash/Bank vs AR/AP GL if enabled, and flips `status = 'POSTED'` atomically.
pub async fn post_payment_in_tx(
    rls_tx: &mut RlsTransaction<'_>,
    payment_id: Uuid,
    idempotency_key: &str,
    post_accounting_gl: bool,
) -> Result<DocumentGlPostingSummary, GlEngineError> {
    if let Some(cached) = rls_tx
        .get_idempotent_response::<DocumentGlPostingSummary>(idempotency_key)
        .await?
    {
        return Ok(cached);
    }

    #[derive(sqlx::FromRow)]
    struct LockedPaymentRow {
        id: Uuid,
        branch_id: Uuid,
        payment_no: String,
        payment_type: String,
        partner_id: Option<Uuid>,
        partner_group: Option<String>,
        payment_method: String,
        payment_date: NaiveDate,
        currency: String,
        exchange_rate: Decimal,
        amount: Decimal,
        status: String,
    }

    let pay: LockedPaymentRow = sqlx::query_as(
        r#"
        SELECT
            pe.id, pe.branch_id, pe.payment_no, pe.payment_type, pe.partner_id,
            p.partner_group, pe.payment_method, pe.payment_date,
            pe.currency, pe.exchange_rate, pe.amount, pe.status
        FROM invoicing.payment_entries pe
        LEFT JOIN master.partners p ON p.id = pe.partner_id
        WHERE pe.company_id = $1 AND pe.id = $2
        FOR UPDATE OF pe
        "#,
    )
    .bind(rls_tx.ctx.company_id)
    .bind(payment_id)
    .fetch_optional(&mut *rls_tx.tx)
    .await?
    .ok_or(GlEngineError::DocumentNotFound {
        doctype: "invoicing.payment".to_string(),
        id: payment_id,
    })?;

    if pay.status != "DRAFT" {
        return Err(GlEngineError::InvalidDocumentStatus {
            doctype: "invoicing.payment".to_string(),
            doc_no: pay.payment_no,
            status: pay.status,
        });
    }

    // Apply invoice allocations in deterministic `invoice_id ASC` order (deadlock-free!)
    let allocs: Vec<(Uuid, Decimal)> = sqlx::query_as(
        "SELECT invoice_id, allocated_amount FROM invoicing.payment_allocations WHERE payment_id = $1 ORDER BY invoice_id ASC",
    )
    .bind(pay.id)
    .fetch_all(&mut *rls_tx.tx)
    .await?;

    let mut allocated_tx_total = Decimal::ZERO;
    let mut allocated_booked_base_total = Decimal::ZERO;

    for (inv_id, alloc_amt) in allocs {
        let inv_row: Option<(String, String, Decimal, Decimal)> = sqlx::query_as(
            "SELECT invoice_no, status, outstanding_amount, exchange_rate FROM invoicing.invoices WHERE company_id = $1 AND id = $2 FOR UPDATE",
        )
        .bind(rls_tx.ctx.company_id)
        .bind(inv_id)
        .fetch_optional(&mut *rls_tx.tx)
        .await?;

        let (inv_no, inv_status, outstanding, inv_exchange_rate) =
            inv_row.ok_or(GlEngineError::DocumentNotFound {
                doctype: "invoicing.invoice".to_string(),
                id: inv_id,
            })?;

        if inv_status != "POSTED" && inv_status != "PARTIALLY_PAID" {
            return Err(GlEngineError::InvalidDocumentStatus {
                doctype: "invoicing.invoice".to_string(),
                doc_no: inv_no,
                status: inv_status,
            });
        }

        if alloc_amt > outstanding {
            return Err(GlEngineError::AllocationExceedsOutstanding {
                invoice_id: inv_id,
                allocated: alloc_amt,
                outstanding,
            });
        }

        let new_out = (outstanding - alloc_amt)
            .round_dp_with_strategy(4, RoundingStrategy::MidpointAwayFromZero);
        let new_status = if new_out == Decimal::ZERO {
            "PAID"
        } else {
            "PARTIALLY_PAID"
        };

        sqlx::query(
            "UPDATE invoicing.invoices SET outstanding_amount = $3, status = $4 WHERE company_id = $1 AND id = $2",
        )
        .bind(rls_tx.ctx.company_id)
        .bind(inv_id)
        .bind(new_out)
        .bind(new_status)
        .execute(&mut *rls_tx.tx)
        .await?;

        allocated_tx_total += alloc_amt;
        allocated_booked_base_total += (alloc_amt * inv_exchange_rate)
            .round_dp_with_strategy(4, RoundingStrategy::MidpointAwayFromZero);
    }

    let mut gl_ids = Vec::new();
    let mut did_post_gl = false;

    if post_accounting_gl {
        let base_currency: String = sqlx::query_scalar(
            "SELECT base_currency FROM kernel.companies WHERE id = $1",
        )
        .bind(rls_tx.ctx.company_id)
        .fetch_one(&mut *rls_tx.tx)
        .await?;

        let unallocated_tx = (pay.amount - allocated_tx_total).max(Decimal::ZERO);
        let cash_base = (pay.amount * pay.exchange_rate)
            .round_dp_with_strategy(4, RoundingStrategy::MidpointAwayFromZero);
        let control_base = (allocated_booked_base_total
            + (unallocated_tx * pay.exchange_rate)
                .round_dp_with_strategy(4, RoundingStrategy::MidpointAwayFromZero))
        .round_dp_with_strategy(4, RoundingStrategy::MidpointAwayFromZero);
        let fx_diff = (cash_base - control_base)
            .round_dp_with_strategy(4, RoundingStrategy::MidpointAwayFromZero);

        let pg = pay
            .partner_group
            .clone()
            .unwrap_or_else(|| "GENERAL".to_string());

        let mut lines = if pay.payment_type == "RECEIVE_AR" {
            let mut v = vec![make_det_line(
                "CASH_DEFAULT",
                pay.branch_id,
                None,
                Some(pay.payment_method.clone()),
                None,
                None,
                &pay.currency,
                pay.exchange_rate,
                pay.amount,
                Decimal::ZERO,
            )];
            if fx_diff == Decimal::ZERO {
                v.push(make_det_line(
                    "AR_CONTROL",
                    pay.branch_id,
                    Some(pg),
                    None,
                    Some("CUSTOMER"),
                    pay.partner_id,
                    &pay.currency,
                    pay.exchange_rate,
                    Decimal::ZERO,
                    pay.amount,
                ));
            } else {
                v.push(make_det_line(
                    "AR_CONTROL",
                    pay.branch_id,
                    Some(pg),
                    None,
                    Some("CUSTOMER"),
                    pay.partner_id,
                    &base_currency,
                    Decimal::ONE,
                    Decimal::ZERO,
                    control_base,
                ));
                if fx_diff > Decimal::ZERO {
                    // Received MORE base cash than historical AR -> Realized FX Gain (Credit)
                    v.push(make_det_line(
                        "FX_GAIN_LOSS",
                        pay.branch_id,
                        None,
                        None,
                        None,
                        None,
                        &base_currency,
                        Decimal::ONE,
                        Decimal::ZERO,
                        fx_diff,
                    ));
                } else {
                    // Received LESS base cash than historical AR -> Realized FX Loss (Debit)
                    v.push(make_det_line(
                        "FX_GAIN_LOSS",
                        pay.branch_id,
                        None,
                        None,
                        None,
                        None,
                        &base_currency,
                        Decimal::ONE,
                        fx_diff.abs(),
                        Decimal::ZERO,
                    ));
                }
            }
            v
        } else {
            let mut v = Vec::new();
            if fx_diff == Decimal::ZERO {
                v.push(make_det_line(
                    "AP_CONTROL",
                    pay.branch_id,
                    Some(pg),
                    None,
                    Some("VENDOR"),
                    pay.partner_id,
                    &pay.currency,
                    pay.exchange_rate,
                    pay.amount,
                    Decimal::ZERO,
                ));
            } else {
                v.push(make_det_line(
                    "AP_CONTROL",
                    pay.branch_id,
                    Some(pg),
                    None,
                    Some("VENDOR"),
                    pay.partner_id,
                    &base_currency,
                    Decimal::ONE,
                    control_base,
                    Decimal::ZERO,
                ));
                if fx_diff > Decimal::ZERO {
                    // Paid MORE base cash than historical AP -> Realized FX Loss (Debit)
                    v.push(make_det_line(
                        "FX_GAIN_LOSS",
                        pay.branch_id,
                        None,
                        None,
                        None,
                        None,
                        &base_currency,
                        Decimal::ONE,
                        fx_diff,
                        Decimal::ZERO,
                    ));
                } else {
                    // Paid LESS base cash than historical AP -> Realized FX Gain (Credit)
                    v.push(make_det_line(
                        "FX_GAIN_LOSS",
                        pay.branch_id,
                        None,
                        None,
                        None,
                        None,
                        &base_currency,
                        Decimal::ONE,
                        Decimal::ZERO,
                        fx_diff.abs(),
                    ));
                }
            }
            v.push(make_det_line(
                "CASH_DEFAULT",
                pay.branch_id,
                None,
                Some(pay.payment_method.clone()),
                None,
                None,
                &pay.currency,
                pay.exchange_rate,
                Decimal::ZERO,
                pay.amount,
            ));
            v
        };

        // Guard against any edge-case zero lines
        lines.retain(|l| l.debit_tx > Decimal::ZERO || l.credit_tx > Decimal::ZERO);

        let gl_cmd = PostVoucherCommand {
            voucher_doctype: "invoicing.payment".to_string(),
            voucher_id: pay.id,
            voucher_no: pay.payment_no.clone(),
            posting_date: pay.payment_date,
            idempotency_key: format!("{idempotency_key}:gl"),
            lines,
        };
        let gl_out = post_accounting_voucher_in_tx(rls_tx, &gl_cmd).await?;
        gl_ids = gl_out.gl_entry_ids;
        did_post_gl = true;
    }

    sqlx::query(
        "UPDATE invoicing.payment_entries SET status = 'POSTED', gl_posted = $3 WHERE company_id = $1 AND id = $2",
    )
    .bind(rls_tx.ctx.company_id)
    .bind(pay.id)
    .bind(did_post_gl)
    .execute(&mut *rls_tx.tx)
    .await?;

    let summary = DocumentGlPostingSummary {
        document_id: pay.id,
        document_no: pay.payment_no,
        new_status: "POSTED".to_string(),
        gl_posted: did_post_gl,
        gl_entry_ids: gl_ids,
    };

    rls_tx
        .record_idempotent_response(idempotency_key, "invoicing.post_payment", &summary)
        .await?;

    rls_tx
        .emit_outbox_event(
            "invoicing.payment.posted",
            "invoicing.payment",
            pay.id,
            &format!("pay.posted:{}", pay.id),
            &summary,
        )
        .await?;

    Ok(summary)
}

/// Atomically reverses all original GL entries for a cancelled voucher using a single `INSERT ... SELECT`.
pub async fn reverse_accounting_voucher_in_tx(
    rls_tx: &mut RlsTransaction<'_>,
    voucher_doctype: &str,
    voucher_id: Uuid,
    reversal_date: NaiveDate,
    idempotency_key: &str,
) -> Result<GlPostingOutput, GlEngineError> {
    if let Some(cached) = rls_tx
        .get_idempotent_response::<GlPostingOutput>(idempotency_key)
        .await?
    {
        return Ok(cached);
    }

    assert_open_period_in_tx(rls_tx, reversal_date).await?;

    let reversed_rows: Vec<(Uuid, String, Decimal)> = sqlx::query_as(
        r#"
        INSERT INTO accounting.gl_entries (
            tenant_id, company_id, branch_id, cost_center_id, posting_date,
            account_id, party_type, party_id, currency, exchange_rate,
            debit_tx_currency, credit_tx_currency, debit, credit,
            voucher_doctype, voucher_id, voucher_no, is_reversal, reversal_of_gl_id, created_by
        )
        SELECT
            orig.tenant_id,
            orig.company_id,
            orig.branch_id,
            orig.cost_center_id,
            $4,
            orig.account_id,
            orig.party_type,
            orig.party_id,
            orig.currency,
            orig.exchange_rate,
            orig.credit_tx_currency,
            orig.debit_tx_currency,
            orig.credit,
            orig.debit,
            orig.voucher_doctype,
            orig.voucher_id,
            orig.voucher_no || '-REV',
            TRUE,
            orig.id,
            $5
        FROM accounting.gl_entries orig
        WHERE orig.company_id = $1
          AND orig.voucher_doctype = $2
          AND orig.voucher_id = $3
          AND orig.is_reversal = FALSE
          AND NOT EXISTS (
              SELECT 1 FROM accounting.gl_entries r
              WHERE r.company_id = $1
                AND r.voucher_id = $3
                AND r.reversal_of_gl_id = orig.id
          )
        RETURNING id, voucher_no, debit
        "#,
    )
    .bind(rls_tx.ctx.company_id)
    .bind(voucher_doctype)
    .bind(voucher_id)
    .bind(reversal_date)
    .bind(rls_tx.ctx.actor_user_id)
    .fetch_all(&mut *rls_tx.tx)
    .await?;

    if reversed_rows.is_empty() {
        return Err(GlEngineError::NothingToReverse {
            doctype: voucher_doctype.to_string(),
            voucher_id,
        });
    }

    let voucher_no = reversed_rows[0].1.clone();
    let total_base: Decimal = reversed_rows.iter().map(|r| r.2).sum();
    let ids = reversed_rows.into_iter().map(|r| r.0).collect();

    let output = GlPostingOutput {
        voucher_id,
        voucher_no,
        gl_entry_ids: ids,
        total_base_amount: total_base,
    };

    rls_tx
        .record_idempotent_response(idempotency_key, "gl.reverse_voucher", &output)
        .await?;

    Ok(output)
}

/// Historical Upgrade Wizard: Backfills unposted `invoicing.invoices` AND `invoicing.payment_entries`
/// into General Ledger when an SME customer upgrades by purchasing the `accounting` module.
/// Supports true non-locking `dry_run` preview mode.
pub async fn backfill_invoicing_history_in_tx(
    rls_tx: &mut RlsTransaction<'_>,
    from_date: NaiveDate,
    to_date: NaiveDate,
    inventory_module_enabled: bool,
    dry_run: bool,
) -> Result<(u32, u32), GlEngineError> {
    #[derive(sqlx::FromRow)]
    struct UnpostedInv {
        id: Uuid,
        branch_id: Uuid,
        invoice_no: String,
        invoice_direction: String,
        invoice_kind: String,
        source_doctype: Option<String>,
        partner_id: Uuid,
        partner_group: String,
        invoice_date: NaiveDate,
        currency: String,
        exchange_rate: Decimal,
        subtotal: Decimal,
        discount_total: Decimal,
        tax_total: Decimal,
        grand_total: Decimal,
    }

    let invoices: Vec<UnpostedInv> = sqlx::query_as(
        r#"
        SELECT
            i.id, i.branch_id, i.invoice_no, i.invoice_direction, i.invoice_kind,
            i.source_doctype, i.partner_id, p.partner_group, i.invoice_date,
            i.currency, i.exchange_rate, i.subtotal, i.discount_total, i.tax_total, i.grand_total
        FROM invoicing.invoices i
        JOIN master.partners p ON p.id = i.partner_id
        WHERE i.company_id = $1
          AND i.gl_posted = FALSE
          AND i.status IN ('POSTED', 'PARTIALLY_PAID', 'PAID')
          AND i.invoice_date BETWEEN $2 AND $3
        ORDER BY i.invoice_date ASC, i.id ASC
        "#,
    )
    .bind(rls_tx.ctx.company_id)
    .bind(from_date)
    .bind(to_date)
    .fetch_all(&mut *rls_tx.tx)
    .await?;

    #[derive(sqlx::FromRow)]
    struct UnpostedPay {
        id: Uuid,
        branch_id: Uuid,
        payment_no: String,
        payment_type: String,
        partner_id: Option<Uuid>,
        partner_group: Option<String>,
        payment_method: String,
        payment_date: NaiveDate,
        currency: String,
        exchange_rate: Decimal,
        amount: Decimal,
    }

    let payments: Vec<UnpostedPay> = sqlx::query_as(
        r#"
        SELECT
            pe.id, pe.branch_id, pe.payment_no, pe.payment_type, pe.partner_id,
            p.partner_group, pe.payment_method, pe.payment_date,
            pe.currency, pe.exchange_rate, pe.amount
        FROM invoicing.payment_entries pe
        LEFT JOIN master.partners p ON p.id = pe.partner_id
        WHERE pe.company_id = $1
          AND pe.gl_posted = FALSE
          AND pe.status = 'POSTED'
          AND pe.payment_date BETWEEN $2 AND $3
        ORDER BY pe.payment_date ASC, pe.id ASC
        "#,
    )
    .bind(rls_tx.ctx.company_id)
    .bind(from_date)
    .bind(to_date)
    .fetch_all(&mut *rls_tx.tx)
    .await?;

    let mut vouchers_processed = 0u32;
    let mut gl_created = 0u32;

    for inv in invoices {
        let use_grir = inv.invoice_direction == "AP_PURCHASE"
            && inventory_module_enabled
            && (inv.source_doctype.as_deref() == Some("procurement.po")
                || invoice_has_stock_lines(rls_tx, inv.id).await?);

        let inv_meta = InvoiceAccountingRow {
            branch_id: inv.branch_id,
            invoice_direction: inv.invoice_direction,
            invoice_kind: inv.invoice_kind,
            partner_id: inv.partner_id,
            partner_group: inv.partner_group,
            currency: inv.currency,
            exchange_rate: inv.exchange_rate,
            subtotal: inv.subtotal,
            discount_total: inv.discount_total,
            tax_total: inv.tax_total,
            grand_total: inv.grand_total,
        };
        let lines = build_invoice_gl_lines(&inv_meta, use_grir);

        if dry_run {
            assert_open_period_in_tx(rls_tx, inv.invoice_date).await?;
            vouchers_processed += 1;
            gl_created += lines.len() as u32;
            continue;
        }

        let cmd = PostVoucherCommand {
            voucher_doctype: "invoicing.invoice".to_string(),
            voucher_id: inv.id,
            voucher_no: inv.invoice_no,
            posting_date: inv.invoice_date,
            idempotency_key: format!("backfill:invoicing.invoice:{}", inv.id),
            lines,
        };
        let res = post_accounting_voucher_in_tx(rls_tx, &cmd).await?;
        vouchers_processed += 1;
        gl_created += res.gl_entry_ids.len() as u32;
    }

    for pay in payments {
        let pg = pay
            .partner_group
            .unwrap_or_else(|| "GENERAL".to_string());
        let lines = if pay.payment_type == "RECEIVE_AR" {
            vec![
                make_det_line(
                    "CASH_DEFAULT",
                    pay.branch_id,
                    None,
                    Some(pay.payment_method),
                    None,
                    None,
                    &pay.currency,
                    pay.exchange_rate,
                    pay.amount,
                    Decimal::ZERO,
                ),
                make_det_line(
                    "AR_CONTROL",
                    pay.branch_id,
                    Some(pg),
                    None,
                    Some("CUSTOMER"),
                    pay.partner_id,
                    &pay.currency,
                    pay.exchange_rate,
                    Decimal::ZERO,
                    pay.amount,
                ),
            ]
        } else {
            vec![
                make_det_line(
                    "AP_CONTROL",
                    pay.branch_id,
                    Some(pg),
                    None,
                    Some("VENDOR"),
                    pay.partner_id,
                    &pay.currency,
                    pay.exchange_rate,
                    pay.amount,
                    Decimal::ZERO,
                ),
                make_det_line(
                    "CASH_DEFAULT",
                    pay.branch_id,
                    None,
                    Some(pay.payment_method),
                    None,
                    None,
                    &pay.currency,
                    pay.exchange_rate,
                    Decimal::ZERO,
                    pay.amount,
                ),
            ]
        };

        if dry_run {
            assert_open_period_in_tx(rls_tx, pay.payment_date).await?;
            vouchers_processed += 1;
            gl_created += lines.len() as u32;
            continue;
        }

        let cmd = PostVoucherCommand {
            voucher_doctype: "invoicing.payment".to_string(),
            voucher_id: pay.id,
            voucher_no: pay.payment_no,
            posting_date: pay.payment_date,
            idempotency_key: format!("backfill:invoicing.payment:{}", pay.id),
            lines,
        };
        let res = post_accounting_voucher_in_tx(rls_tx, &cmd).await?;
        vouchers_processed += 1;
        gl_created += res.gl_entry_ids.len() as u32;
    }

    Ok((vouchers_processed, gl_created))
}
