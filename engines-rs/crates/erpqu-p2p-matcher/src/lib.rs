//! 2-Way & 3-Way Matching (PO <-> Goods Receipt <-> Vendor Bill) & Maker-Checker SoD Validator.
//! Normalizes quantities and net discounted prices strictly into Base UoM to prevent UoM arbitrage
//! and rejects unmatched or non-item bill lines on PO-linked Vendor Bills.

use erpqu_db_rls::{RlsGuardError, RlsTransaction};
use rust_decimal::{Decimal, RoundingStrategy};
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

/// Pure domain line tolerance evaluator for 2-Way / 3-Way Match (operates in normalized unit basis).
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
                "Billed net unit price ({}) exceeds PO net unit price ({}) + {}% tolerance",
                line.bill_unit_price, line.po_unit_price, policy.price_tolerance_pct
            ),
        });
    }

    issues
}

/// Executes full database-backed 2-Way / 3-Way Match between `invoicing.invoices` and `procurement.purchase_orders`.
/// Normalizes both quantities and net discounted prices to Base UoM, preventing UoM mismatch arbitrage
/// and rejecting non-item lines (`item_id IS NULL`).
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

    let inv_exists: Option<(Uuid,)> = sqlx::query_as(
        "SELECT id FROM invoicing.invoices WHERE company_id = $1 AND id = $2",
    )
    .bind(rls_tx.ctx.company_id)
    .bind(cmd.invoice_id)
    .fetch_optional(&mut *rls_tx.tx)
    .await?;

    if inv_exists.is_none() {
        return Err(MatcherError::InvoiceNotFound(cmd.invoice_id));
    }

    #[derive(sqlx::FromRow)]
    struct MatchJoinRow {
        line_no: i16,
        description: String,
        item_id: Option<Uuid>,
        bill_qty: Decimal,
        bill_conv_factor: Option<Decimal>,
        bill_unit_price: Decimal,
        bill_discount_amount: Decimal,
        po_base_qty: Option<Decimal>,
        po_conv_factor: Option<Decimal>,
        po_received_base: Option<Decimal>,
        po_already_billed_tx: Option<Decimal>,
        po_unit_price: Option<Decimal>,
        po_disc_pct: Option<Decimal>,
    }

    // Use LATERAL LIMIT 1 to avoid Cartesian duplication when `source_line_id IS NULL`,
    // and intentionally include `item_id IS NULL` lines so non-item charges CANNOT bypass 3-Way Match!
    let rows: Vec<MatchJoinRow> = sqlx::query_as(
        r#"
        SELECT
            il.line_no,
            il.description,
            il.item_id,
            il.qty AS bill_qty,
            COALESCE(
                conv.conversion_factor,
                CASE WHEN it.base_uom_id = il.uom_id THEN 1 ELSE NULL END,
                CASE WHEN il.uom_id IS NULL THEN pol.conversion_factor ELSE NULL END
            ) AS bill_conv_factor,
            il.unit_price AS bill_unit_price,
            il.discount_amount AS bill_discount_amount,
            pol.base_qty AS po_base_qty,
            pol.conversion_factor AS po_conv_factor,
            pol.qty_received_base AS po_received_base,
            pol.qty_billed AS po_already_billed_tx,
            pol.unit_price AS po_unit_price,
            pol.disc_pct AS po_disc_pct
        FROM invoicing.invoice_lines il
        LEFT JOIN master.items it ON it.id = il.item_id
        LEFT JOIN master.item_uom_conversions conv
            ON conv.item_id = il.item_id AND conv.uom_id = il.uom_id
        LEFT JOIN LATERAL (
            SELECT
                p.base_qty, p.conversion_factor, p.qty_received_base,
                p.qty_billed, p.unit_price, p.disc_pct
            FROM procurement.purchase_order_lines p
            WHERE p.purchase_order_id = $2
              AND (
                  (il.source_line_id IS NOT NULL AND p.id = il.source_line_id)
                  OR (il.source_line_id IS NULL AND il.item_id IS NOT NULL AND p.item_id = il.item_id)
              )
            ORDER BY p.line_no ASC
            LIMIT 1
        ) pol ON TRUE
        WHERE il.invoice_id = $1
        ORDER BY il.line_no ASC
        "#,
    )
    .bind(cmd.invoice_id)
    .bind(cmd.purchase_order_id)
    .fetch_all(&mut *rls_tx.tx)
    .await?;

    if rows.is_empty() {
        return Err(MatcherError::InvoiceNotFound(cmd.invoice_id));
    }

    let hundred = dec!(100);

    for row in rows {
        let Some(item_id) = row.item_id else {
            discrepancies.push(MatchDiscrepancy {
                item_id: None,
                code: "UNMATCHED_NON_ITEM_LINE".to_string(),
                message: format!(
                    "Invoice line #{} ('{}') has no item_id and cannot bypass PO 3-Way Match",
                    row.line_no, row.description
                ),
            });
            continue;
        };

        let Some(bill_conv) = row.bill_conv_factor.filter(|c| *c > Decimal::ZERO) else {
            discrepancies.push(MatchDiscrepancy {
                item_id: Some(item_id),
                code: "INVALID_BILL_UOM".to_string(),
                message: format!(
                    "Invoice line #{} UoM conversion factor is not configured for item {}",
                    row.line_no, item_id
                ),
            });
            continue;
        };

        match (
            row.po_base_qty,
            row.po_conv_factor.filter(|c| *c > Decimal::ZERO),
            row.po_received_base,
            row.po_already_billed_tx,
            row.po_unit_price,
            row.po_disc_pct,
        ) {
            (
                Some(po_base_qty),
                Some(po_conv),
                Some(rec_base),
                Some(billed_tx),
                Some(po_price),
                Some(po_disc_pct),
            ) => {
                // Normalize ALL quantities & net discounted unit prices strictly into Base UoM!
                let bill_base_qty = (row.bill_qty * bill_conv)
                    .round_dp_with_strategy(6, RoundingStrategy::MidpointAwayFromZero);
                let already_billed_base = (billed_tx * po_conv)
                    .round_dp_with_strategy(6, RoundingStrategy::MidpointAwayFromZero);

                let po_net_tx_price = po_price * ((hundred - po_disc_pct) / hundred);
                let po_net_base_price = (po_net_tx_price / po_conv)
                    .round_dp_with_strategy(6, RoundingStrategy::MidpointAwayFromZero);

                let bill_gross_line = row.bill_qty * row.bill_unit_price;
                let bill_net_line = (bill_gross_line - row.bill_discount_amount).max(Decimal::ZERO);
                let bill_net_base_price = if bill_base_qty > Decimal::ZERO {
                    (bill_net_line / bill_base_qty)
                        .round_dp_with_strategy(6, RoundingStrategy::MidpointAwayFromZero)
                } else {
                    Decimal::ZERO
                };

                let line_issues = evaluate_line_match(
                    &LineMatchBenchmark {
                        item_id,
                        po_qty: po_base_qty,
                        received_qty_in_po_uom: rec_base,
                        already_billed_qty: already_billed_base,
                        current_bill_qty: bill_base_qty,
                        po_unit_price: po_net_base_price,
                        bill_unit_price: bill_net_base_price,
                    },
                    &cmd.policy,
                );
                discrepancies.extend(line_issues);
            }
            _ => {
                discrepancies.push(MatchDiscrepancy {
                    item_id: Some(item_id),
                    code: "UNMATCHED_PO_LINE".to_string(),
                    message: format!(
                        "Billed item {} does not exist on Purchase Order {}",
                        item_id, cmd.purchase_order_id
                    ),
                });
            }
        }
    }

    let matched = discrepancies.is_empty();

    sqlx::query(
        "UPDATE invoicing.invoices SET three_way_match_ok = $1 WHERE company_id = $2 AND id = $3",
    )
    .bind(matched)
    .bind(rls_tx.ctx.company_id)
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

    #[test]
    fn test_three_way_match_detects_price_overcharge_in_base_uom() {
        let item = Uuid::now_v7();
        let policy = MatchPolicy {
            require_goods_receipt: true,
            qty_tolerance_pct: dec!(0),
            price_tolerance_pct: dec!(1), // 1% max tolerance
        };

        // PO net base price = 5,400 (after 10% discount); vendor tries to bill undiscounted 6,000
        let issues = evaluate_line_match(
            &LineMatchBenchmark {
                item_id: item,
                po_qty: dec!(240),
                received_qty_in_po_uom: dec!(240),
                already_billed_qty: dec!(0),
                current_bill_qty: dec!(240),
                po_unit_price: dec!(5400),
                bill_unit_price: dec!(6000),
            },
            &policy,
        );
        assert_eq!(issues.len(), 1);
        assert_eq!(issues[0].code, "PRICE_EXCEEDS_PO");
    }
}
