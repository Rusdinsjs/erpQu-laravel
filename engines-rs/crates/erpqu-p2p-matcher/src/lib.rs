//! 2-Way & 3-Way Matching (PO <-> Goods Receipt <-> Vendor Bill) & Maker-Checker SoD Validator.

use erpqu_db_rls::{RlsGuardError, RlsTransaction};
use rust_decimal::Decimal;
use rust_decimal_macros::dec;
use serde::{Deserialize, Serialize};
use thiserror::Error;
use uuid::Uuid;

#[derive(Debug, Error)]
pub enum MatcherError {
    #[error("RLS / Database error: {0}")]
    Rls(#[from] RlsGuardError),
    #[error("SQL query error: {0}")]
    Sql(#[from] sqlx::Error),
    #[error("Purchase Order {0} not found")]
    PurchaseOrderNotFound(Uuid),
    #[error("Vendor Invoice {0} not found")]
    InvoiceNotFound(Uuid),
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct MatchDiscrepancy {
    pub item_id: Option<Uuid>,
    pub code: String,
    pub message: String,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct MatchReport {
    pub matched: bool,
    pub discrepancies: Vec<MatchDiscrepancy>,
}

#[derive(Debug, Clone, Copy)]
pub struct MatchPolicy {
    pub require_goods_receipt: bool,
    pub qty_tolerance_pct: Decimal,
    pub price_tolerance_pct: Decimal,
}

#[derive(Debug, Clone, Copy)]
pub struct LineMatchBenchmark {
    pub item_id: Uuid,
    pub po_qty: Decimal,
    pub received_qty_in_po_uom: Decimal,
    pub already_billed_qty: Decimal,
    pub current_bill_qty: Decimal,
    pub po_unit_price: Decimal,
    pub bill_unit_price: Decimal,
}

#[derive(Debug, Clone, Copy)]
pub struct PurchaseMatchCommand {
    pub invoice_id: Uuid,
    pub purchase_order_id: Uuid,
    pub policy: MatchPolicy,
    pub submitter_id: Option<Uuid>,
    pub approver_id: Option<Uuid>,
}

/// Pure domain Maker-Checker Segregation of Duties check.
pub fn check_maker_checker_sod(submitter_id: Uuid, approver_id: Uuid) -> Option<MatchDiscrepancy> {
    if submitter_id == approver_id {
        Some(MatchDiscrepancy {
            item_id: None,
            code: "SOD_VIOLATION".to_string(),
            message: format!(
                "Segregation of Duties violation: creator/submitter ({submitter_id}) cannot approve own document"
            ),
        })
    } else {
        None
    }
}

/// Pure domain line tolerance evaluator for 2-Way / 3-Way Match.
pub fn evaluate_line_match(
    line: &LineMatchBenchmark,
    policy: &MatchPolicy,
) -> Vec<MatchDiscrepancy> {
    let mut issues = Vec::new();
    let hundred = dec!(100);

    let max_allowed_qty_base = if policy.require_goods_receipt {
        line.received_qty_in_po_uom
    } else {
        line.po_qty
    };
    let max_qty_with_tol =
        max_allowed_qty_base * (Decimal::ONE + (policy.qty_tolerance_pct / hundred));
    let cumulative_billed = line.already_billed_qty + line.current_bill_qty;

    if cumulative_billed > max_qty_with_tol {
        issues.push(MatchDiscrepancy {
            item_id: Some(line.item_id),
            code: if policy.require_goods_receipt {
                "QTY_EXCEEDS_RECEIPT".to_string()
            } else {
                "QTY_EXCEEDS_PO".to_string()
            },
            message: format!(
                "Cumulative billed qty ({cumulative_billed}) exceeds allowed benchmark ({max_allowed_qty_base}) + {}% tolerance",
                policy.qty_tolerance_pct
            ),
        });
    }

    let max_price_with_tol =
        line.po_unit_price * (Decimal::ONE + (policy.price_tolerance_pct / hundred));
    if line.bill_unit_price > max_price_with_tol {
        issues.push(MatchDiscrepancy {
            item_id: Some(line.item_id),
            code: "PRICE_EXCEEDS_PO".to_string(),
            message: format!(
                "Billed unit price ({}) exceeds PO unit price ({}) + {}% tolerance",
                line.bill_unit_price, line.po_unit_price, policy.price_tolerance_pct
            ),
        });
    }

    issues
}

/// Executes full database-backed 2-Way / 3-Way Match between `invoicing.invoices` and `procurement.purchase_orders`.
pub async fn validate_purchase_match_in_tx(
    rls_tx: &mut RlsTransaction<'_>,
    cmd: &PurchaseMatchCommand,
) -> Result<MatchReport, MatcherError> {
    let mut discrepancies = Vec::new();

    if let (Some(sub), Some(app)) = (cmd.submitter_id, cmd.approver_id) {
        if let Some(d) = check_maker_checker_sod(sub, app) {
            discrepancies.push(d);
        }
    }

    let po_exists: Option<(Uuid,)> = sqlx::query_as(
        "SELECT id FROM procurement.purchase_orders WHERE company_id = $1 AND id = $2",
    )
    .bind(rls_tx.ctx.company_id)
    .bind(cmd.purchase_order_id)
    .fetch_optional(&mut *rls_tx.tx)
    .await?;

    if po_exists.is_none() {
        return Err(MatcherError::PurchaseOrderNotFound(cmd.purchase_order_id));
    }

    #[derive(sqlx::FromRow)]
    struct MatchJoinRow {
        item_id: Uuid,
        bill_qty: Decimal,
        bill_unit_price: Decimal,
        po_qty: Option<Decimal>,
        po_conversion_factor: Option<Decimal>,
        po_received_base: Option<Decimal>,
        po_already_billed: Option<Decimal>,
        po_unit_price: Option<Decimal>,
    }

    let rows: Vec<MatchJoinRow> = sqlx::query_as(
        r#"
        SELECT
            il.item_id,
            il.qty AS bill_qty,
            il.unit_price AS bill_unit_price,
            pol.qty AS po_qty,
            pol.conversion_factor AS po_conversion_factor,
            pol.qty_received_base AS po_received_base,
            pol.qty_billed AS po_already_billed,
            pol.unit_price AS po_unit_price
        FROM invoicing.invoice_lines il
        LEFT JOIN procurement.purchase_order_lines pol
            ON (pol.id = il.source_line_id OR (il.source_line_id IS NULL AND pol.purchase_order_id = $2 AND pol.item_id = il.item_id))
        WHERE il.invoice_id = $1 AND il.item_id IS NOT NULL
        "#,
    )
    .bind(cmd.invoice_id)
    .bind(cmd.purchase_order_id)
    .fetch_all(&mut *rls_tx.tx)
    .await?;

    if rows.is_empty() {
        return Err(MatcherError::InvoiceNotFound(cmd.invoice_id));
    }

    for row in rows {
        match (
            row.po_qty,
            row.po_conversion_factor,
            row.po_received_base,
            row.po_already_billed,
            row.po_unit_price,
        ) {
            (Some(po_qty), Some(conv), Some(rec_base), Some(billed), Some(po_price)) => {
                let received_in_po_uom = if conv > Decimal::ZERO {
                    rec_base / conv
                } else {
                    rec_base
                };
                let line_issues = evaluate_line_match(
                    &LineMatchBenchmark {
                        item_id: row.item_id,
                        po_qty,
                        received_qty_in_po_uom: received_in_po_uom,
                        already_billed_qty: billed,
                        current_bill_qty: row.bill_qty,
                        po_unit_price: po_price,
                        bill_unit_price: row.bill_unit_price,
                    },
                    &cmd.policy,
                );
                discrepancies.extend(line_issues);
            }
            _ => {
                discrepancies.push(MatchDiscrepancy {
                    item_id: Some(row.item_id),
                    code: "UNMATCHED_PO_LINE".to_string(),
                    message: format!(
                        "Billed item {} does not exist on Purchase Order {}",
                        row.item_id, cmd.purchase_order_id
                    ),
                });
            }
        }
    }

    let matched = discrepancies.is_empty();

    sqlx::query("UPDATE invoicing.invoices SET three_way_match_ok = $1 WHERE id = $2")
        .bind(matched)
        .bind(cmd.invoice_id)
        .execute(&mut *rls_tx.tx)
        .await?;

    Ok(MatchReport {
        matched,
        discrepancies,
    })
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn test_sod_rejects_same_maker_and_approver() {
        let user = Uuid::now_v7();
        assert!(check_maker_checker_sod(user, user).is_some());
        assert!(check_maker_checker_sod(user, Uuid::now_v7()).is_none());
    }

    #[test]
    fn test_three_way_match_enforces_received_qty_and_price_tolerance() {
        let item = Uuid::now_v7();
        let policy = MatchPolicy {
            require_goods_receipt: true,
            qty_tolerance_pct: dec!(0),
            price_tolerance_pct: dec!(0),
        };

        let ok = evaluate_line_match(
            &LineMatchBenchmark {
                item_id: item,
                po_qty: dec!(100),
                received_qty_in_po_uom: dec!(80),
                already_billed_qty: dec!(0),
                current_bill_qty: dec!(80),
                po_unit_price: dec!(50000),
                bill_unit_price: dec!(50000),
            },
            &policy,
        );
        assert!(ok.is_empty());

        let fail_qty = evaluate_line_match(
            &LineMatchBenchmark {
                item_id: item,
                po_qty: dec!(100),
                received_qty_in_po_uom: dec!(80),
                already_billed_qty: dec!(0),
                current_bill_qty: dec!(85),
                po_unit_price: dec!(50000),
                bill_unit_price: dec!(50000),
            },
            &policy,
        );
        assert_eq!(fail_qty.len(), 1);
        assert_eq!(fail_qty[0].code, "QTY_EXCEEDS_RECEIPT");
    }
}
