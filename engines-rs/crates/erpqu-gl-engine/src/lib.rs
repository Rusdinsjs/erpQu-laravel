//! ErpQu Batch `UNNEST` General Ledger Posting, SAP-Style Account Determination Matrix,
//! Exact Reversal, and Historical Invoicing-Lite-to-GL Backfill Engine.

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
    #[error("Unbalanced journal entry: sum(debit)={debit} != sum(credit)={credit}")]
    UnbalancedJournal { debit: Decimal, credit: Decimal },
    #[error("No Account Determination Rule matched event '{event_key}' for company {company_id}")]
    AccountDeterminationMissing { company_id: Uuid, event_key: String },
    #[error("Accounting period for date {0} is closed or permanently locked")]
    ClosedAccountingPeriod(NaiveDate),
    #[error("Chart of Account {0} does not exist in company")]
    AccountNotFound(Uuid),
    #[error("Chart of Account {0} is inactive, frozen, or a group header account")]
    AccountNotPostable(Uuid),
    #[error("No original GL entries found to reverse for voucher ({doctype}, {voucher_id})")]
    NothingToReverse { doctype: String, voucher_id: Uuid },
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

#[derive(Debug, Clone, sqlx::FromRow)]
struct AccountRuleRow {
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

/// Checks that `posting_date` does not fall inside a CLOSED or PERMANENTLY_CLOSED accounting period.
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

    if let Some((status,)) = status_opt {
        if status == "CLOSED" || status == "PERMANENTLY_CLOSED" {
            return Err(GlEngineError::ClosedAccountingPeriod(posting_date));
        }
    }
    Ok(())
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

    // 1. Fiscal Period Gate
    assert_open_period_in_tx(rls_tx, cmd.posting_date).await?;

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
                event_key, branch_id, warehouse_id, item_category_id,
                partner_group, payment_method, target_account_id, default_cost_center
            FROM accounting.account_determination_rules
            WHERE company_id = $1 AND is_active = TRUE AND event_key = ANY($2)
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

            let best = candidates
                .iter()
                .filter_map(|r| score_determination_rule(r, line).map(|s| (s, r)))
                .max_by_key(|(s, _)| *s)
                .map(|(_, r)| (r.target_account_id, r.default_cost_center))
                .ok_or_else(|| GlEngineError::AccountDeterminationMissing {
                    company_id: rls_tx.ctx.company_id,
                    event_key: line.event_key.clone(),
                })?;
            best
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

    // 5. Single-Query Batch COA Validation inside `tx` (Eliminates legacy N+1 & TOCTOU race!)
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

    // 6. Single-Query Batch `UNNEST` Insert into Partitioned `accounting.gl_entries`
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

    // Flip `gl_posted = TRUE` if the source voucher belongs to Invoicing or Journal Vouchers
    match cmd.voucher_doctype.as_str() {
        "invoicing.invoice" => {
            sqlx::query("UPDATE invoicing.invoices SET gl_posted = TRUE WHERE id = $1")
                .bind(cmd.voucher_id)
                .execute(&mut *rls_tx.tx)
                .await?;
        }
        "invoicing.payment" => {
            sqlx::query("UPDATE invoicing.payment_entries SET gl_posted = TRUE WHERE id = $1")
                .bind(cmd.voucher_id)
                .execute(&mut *rls_tx.tx)
                .await?;
        }
        "accounting.journal" => {
            sqlx::query(
                "UPDATE accounting.journal_vouchers SET status = 'POSTED', posted_by = $2, posted_at = NOW() WHERE id = $1",
            )
            .bind(cmd.voucher_id)
            .bind(rls_tx.ctx.actor_user_id)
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

/// Historical Upgrade Wizard: Backfills unposted `invoicing.invoices` (Lite Billing) into General Ledger
/// when an SME customer upgrades by purchasing the `accounting` module.
pub async fn backfill_invoicing_history_in_tx(
    rls_tx: &mut RlsTransaction<'_>,
    from_date: NaiveDate,
    to_date: NaiveDate,
) -> Result<(u32, u32), GlEngineError> {
    #[derive(sqlx::FromRow)]
    struct UnpostedInv {
        id: Uuid,
        branch_id: Uuid,
        invoice_no: String,
        invoice_direction: String,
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
            i.id, i.branch_id, i.invoice_no, i.invoice_direction,
            i.partner_id, p.partner_group, i.invoice_date,
            i.currency, i.exchange_rate, i.subtotal, i.discount_total, i.tax_total, i.grand_total
        FROM invoicing.invoices i
        JOIN master.partners p ON p.id = i.partner_id
        WHERE i.company_id = $1
          AND i.gl_posted = FALSE
          AND i.status IN ('POSTED', 'PARTIALLY_PAID', 'PAID')
          AND i.invoice_date BETWEEN $2 AND $3
        ORDER BY i.invoice_date ASC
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
        let net_revenue_or_purchase = inv.subtotal - inv.discount_total;
        let mut lines = Vec::new();

        if inv.invoice_direction == "AR_SALES" {
            // Debit AR Control
            lines.push(DeterminationQuery {
                event_key: "AR_CONTROL".to_string(),
                explicit_account_id: None,
                branch_id: Some(inv.branch_id),
                warehouse_id: None,
                item_category_id: None,
                partner_group: Some(inv.partner_group.clone()),
                payment_method: None,
                cost_center_id: None,
                party_type: Some("CUSTOMER".to_string()),
                party_id: Some(inv.partner_id),
                currency: inv.currency.clone(),
                exchange_rate: inv.exchange_rate,
                debit_tx: inv.grand_total,
                credit_tx: Decimal::ZERO,
            });
            // Credit Sales Revenue
            lines.push(DeterminationQuery {
                event_key: "SALES_REVENUE".to_string(),
                explicit_account_id: None,
                branch_id: Some(inv.branch_id),
                warehouse_id: None,
                item_category_id: None,
                partner_group: Some(inv.partner_group.clone()),
                payment_method: None,
                cost_center_id: None,
                party_type: None,
                party_id: None,
                currency: inv.currency.clone(),
                exchange_rate: inv.exchange_rate,
                debit_tx: Decimal::ZERO,
                credit_tx: net_revenue_or_purchase,
            });
            if inv.tax_total > Decimal::ZERO {
                lines.push(DeterminationQuery {
                    event_key: "OUTPUT_TAX".to_string(),
                    explicit_account_id: None,
                    branch_id: Some(inv.branch_id),
                    warehouse_id: None,
                    item_category_id: None,
                    partner_group: None,
                    payment_method: None,
                    cost_center_id: None,
                    party_type: None,
                    party_id: None,
                    currency: inv.currency.clone(),
                    exchange_rate: inv.exchange_rate,
                    debit_tx: Decimal::ZERO,
                    credit_tx: inv.tax_total,
                });
            }
        } else {
            // AP Purchase Bill: Debit GR/IR Clearing + Input VAT, Credit AP Control
            lines.push(DeterminationQuery {
                event_key: "GRIR_CLEARING".to_string(),
                explicit_account_id: None,
                branch_id: Some(inv.branch_id),
                warehouse_id: None,
                item_category_id: None,
                partner_group: Some(inv.partner_group.clone()),
                payment_method: None,
                cost_center_id: None,
                party_type: None,
                party_id: None,
                currency: inv.currency.clone(),
                exchange_rate: inv.exchange_rate,
                debit_tx: net_revenue_or_purchase,
                credit_tx: Decimal::ZERO,
            });
            if inv.tax_total > Decimal::ZERO {
                lines.push(DeterminationQuery {
                    event_key: "INPUT_TAX".to_string(),
                    explicit_account_id: None,
                    branch_id: Some(inv.branch_id),
                    warehouse_id: None,
                    item_category_id: None,
                    partner_group: None,
                    payment_method: None,
                    cost_center_id: None,
                    party_type: None,
                    party_id: None,
                    currency: inv.currency.clone(),
                    exchange_rate: inv.exchange_rate,
                    debit_tx: inv.tax_total,
                    credit_tx: Decimal::ZERO,
                });
            }
            lines.push(DeterminationQuery {
                event_key: "AP_CONTROL".to_string(),
                explicit_account_id: None,
                branch_id: Some(inv.branch_id),
                warehouse_id: None,
                item_category_id: None,
                partner_group: Some(inv.partner_group),
                payment_method: None,
                cost_center_id: None,
                party_type: Some("VENDOR".to_string()),
                party_id: Some(inv.partner_id),
                currency: inv.currency,
                exchange_rate: inv.exchange_rate,
                debit_tx: Decimal::ZERO,
                credit_tx: inv.grand_total,
            });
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

    Ok((vouchers_processed, gl_created))
}
