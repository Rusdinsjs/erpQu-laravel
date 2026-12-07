//! Live PostgreSQL 17 P1 Ledger Integrity Integration Suite.
//! Runs strictly as `erpqu_app` (`NOSUPERUSER NOBYPASSRLS`) and verifies:
//! 1. DB-level 100% Append-Only Immutability (UPDATE/DELETE on `stock_ledger_entries` & `gl_entries` denied).
//! 2. FIFO Costing + Exact FIFO Layer Restoration on Delivery Reversal + Consumed Receipt Reversal Guard.
//! 3. Landed Cost Voucher (`BY_VALUE`) on Partially Sold Goods Receipt -> Append-Only SLE + COGS Reallocation + Zero GL/SLE Variance.
//! 4. Reversal Resurrection Guard during Backdated Repost + `STOCK_OPNAME_ADJ` (`IN`/`OUT`) + Exact Depletion Zero Rounding Dust.
//! 5. ATP Reservation Duplicate-SKU Aggregation + Idempotency + Partial Fulfillment (`fulfill_atp_reservation_in_tx`).
//! 6. Atomic `post_invoice_in_tx` (Closed Period Fail-Closed, AR Credit Note, Non-Inventory `PURCHASE_EXPENSE`),
//!    Atomic `post_payment_in_tx` (Multi-Currency), Backfill `dry_run` + Payments, and 3-Way Match UoM / Non-Item Line Enforcement.

use chrono::NaiveDate;
use erpqu_db_rls::{RlsTransaction, VerifiedTenantContext};
use erpqu_gl_engine::{
    backfill_invoicing_history_in_tx, post_invoice_in_tx, post_payment_in_tx, GlEngineError,
};
use erpqu_p2p_matcher::{validate_purchase_match_in_tx, MatchPolicy, PurchaseMatchCommand};
use erpqu_stock_engine::{
    fulfill_atp_reservation_in_tx, post_landed_cost_in_tx, post_stock_document_in_tx,
    reserve_atp_stock_in_tx, reverse_stock_document_in_tx, run_valuation_repost_in_tx,
    AtpLineInput, StockEngineError,
};
use rust_decimal::Decimal;
use rust_decimal_macros::dec;
use sqlx::{postgres::PgPoolOptions, PgPool};
use uuid::Uuid;

struct SeedFixture {
    ctx: VerifiedTenantContext,
    wh_id: Uuid,
    uom_pcs: Uuid,
    uom_ctn: Uuid,
    item_stock: Uuid,
    item_service: Uuid,
    vendor_id: Uuid,
    customer_id: Uuid,
}

async fn bootstrap_company(
    admin_pool: &PgPool,
    app_pool: &PgPool,
    costing_method: &str,
) -> SeedFixture {
    let tenant_id = Uuid::now_v7();
    let company_id = Uuid::now_v7();
    let branch_id = Uuid::now_v7();
    let actor_id = Uuid::now_v7();
    let slug = format!("p1-test-{}", tenant_id.simple());

    sqlx::query("INSERT INTO kernel.tenants (id, slug, name) VALUES ($1, $2, 'PT P1 Integrity Test')")
        .bind(tenant_id)
        .bind(slug)
        .execute(admin_pool)
        .await
        .expect("seed tenant");

    sqlx::query(
        "INSERT INTO kernel.companies (id, tenant_id, code, legal_name, costing_method) VALUES ($1, $2, 'P1C', 'PT P1 Integrity Test', $3)",
    )
    .bind(company_id)
    .bind(tenant_id)
    .bind(costing_method)
    .execute(admin_pool)
    .await
    .expect("seed company");

    sqlx::query("INSERT INTO kernel.branches (id, tenant_id, company_id, code, name) VALUES ($1, $2, $3, 'HO', 'Head Office')")
        .bind(branch_id)
        .bind(tenant_id)
        .bind(company_id)
        .execute(admin_pool)
        .await
        .expect("seed branch");

    sqlx::query("SELECT kernel.seed_indonesia_trading_preset($1, $2)")
        .bind(tenant_id)
        .bind(company_id)
        .execute(admin_pool)
        .await
        .expect("seed indonesia preset");

    let ctx = VerifiedTenantContext {
        tenant_id,
        company_id,
        branch_id: Some(branch_id),
        actor_user_id: actor_id,
        request_id: format!("p1-req-{}", Uuid::now_v7()),
    };

    let mut rls = RlsTransaction::begin(app_pool, ctx.clone())
        .await
        .expect("begin fixture rls tx");

    let wh_id = Uuid::now_v7();
    sqlx::query("INSERT INTO inventory.warehouses (id, tenant_id, company_id, branch_id, code, name) VALUES ($1, $2, $3, $4, 'WH-P1', 'Gudang P1')")
        .bind(wh_id)
        .bind(tenant_id)
        .bind(company_id)
        .bind(branch_id)
        .execute(&mut *rls.tx)
        .await
        .expect("seed warehouse");

    let (uom_pcs,): (Uuid,) = sqlx::query_as("SELECT id FROM master.uoms WHERE code = 'PCS'")
        .fetch_one(&mut *rls.tx)
        .await
        .expect("fetch PCS");
    let (uom_ctn,): (Uuid,) = sqlx::query_as("SELECT id FROM master.uoms WHERE code = 'CTN'")
        .fetch_one(&mut *rls.tx)
        .await
        .expect("fetch CTN");

    let cat_id = Uuid::now_v7();
    sqlx::query("INSERT INTO master.item_categories (id, tenant_id, code, name) VALUES ($1, $2, 'FMCG', 'FMCG')")
        .bind(cat_id)
        .bind(tenant_id)
        .execute(&mut *rls.tx)
        .await
        .expect("seed category");

    let item_stock = Uuid::now_v7();
    sqlx::query("INSERT INTO master.items (id, tenant_id, category_id, sku, name, item_type, base_uom_id) VALUES ($1, $2, $3, 'SKU-P1-01', 'Barang Stok P1', 'STOCK', $4)")
        .bind(item_stock)
        .bind(tenant_id)
        .bind(cat_id)
        .bind(uom_pcs)
        .execute(&mut *rls.tx)
        .await
        .expect("seed stock item");

    sqlx::query("INSERT INTO master.item_uom_conversions (tenant_id, item_id, uom_id, conversion_factor) VALUES ($1, $2, $3, 10)")
        .bind(tenant_id)
        .bind(item_stock)
        .bind(uom_ctn)
        .execute(&mut *rls.tx)
        .await
        .expect("seed CTN=10 PCS");

    let item_service = Uuid::now_v7();
    sqlx::query("INSERT INTO master.items (id, tenant_id, category_id, sku, name, item_type, base_uom_id) VALUES ($1, $2, $3, 'SRV-P1-01', 'Jasa Konsultasi', 'SERVICE', $4)")
        .bind(item_service)
        .bind(tenant_id)
        .bind(cat_id)
        .bind(uom_pcs)
        .execute(&mut *rls.tx)
        .await
        .expect("seed service item");

    let vendor_id = Uuid::now_v7();
    sqlx::query("INSERT INTO master.partners (id, tenant_id, code, name, is_vendor, partner_group) VALUES ($1, $2, 'VND-01', 'PT Pemasok P1', TRUE, 'GENERAL')")
        .bind(vendor_id)
        .bind(tenant_id)
        .execute(&mut *rls.tx)
        .await
        .expect("seed vendor");

    let customer_id = Uuid::now_v7();
    sqlx::query("INSERT INTO master.partners (id, tenant_id, code, name, is_customer, partner_group) VALUES ($1, $2, 'CST-01', 'Toko Pelanggan P1', TRUE, 'GENERAL')")
        .bind(customer_id)
        .bind(tenant_id)
        .execute(&mut *rls.tx)
        .await
        .expect("seed customer");

    rls.commit().await.expect("commit fixture");

    SeedFixture {
        ctx,
        wh_id,
        uom_pcs,
        uom_ctn,
        item_stock,
        item_service,
        vendor_id,
        customer_id,
    }
}

async fn get_pools() -> (PgPool, PgPool) {
    let admin_url = std::env::var("MIGRATION_DATABASE_URL").unwrap_or_else(|_| {
        "postgres://erpqu_migrator:change_me_migrator_dev_only@127.0.0.1:5437/erpqu_db".to_string()
    });
    let app_url = std::env::var("DATABASE_URL").unwrap_or_else(|_| {
        "postgres://erpqu_app:change_me_app_dev_only@127.0.0.1:5437/erpqu_db".to_string()
    });

    let admin_pool = PgPoolOptions::new()
        .max_connections(2)
        .connect(&admin_url)
        .await
        .expect("connect migration DB");
    let app_pool = PgPoolOptions::new()
        .max_connections(4)
        .connect(&app_url)
        .await
        .expect("connect app DB");
    (admin_pool, app_pool)
}

#[allow(clippy::too_many_arguments)]
async fn insert_stock_doc(
    rls: &mut RlsTransaction<'_>,
    f: &SeedFixture,
    doc_id: Uuid,
    doc_no: &str,
    doc_type: &str,
    posting_date: NaiveDate,
    qty: Decimal,
    unit_cost: Decimal,
    qty_direction: Option<&str>,
) {
    let (src_wh, tgt_wh) = match doc_type {
        "GOODS_RECEIPT" | "SALES_RETURN" | "TRANSFER_IN" => (None, Some(f.wh_id)),
        "DELIVERY_ORDER" | "PURCHASE_RETURN" | "TRANSFER_OUT" | "POS_SALE" => (Some(f.wh_id), None),
        "STOCK_OPNAME_ADJ" => {
            if qty_direction == Some("OUT") {
                (Some(f.wh_id), Some(f.wh_id))
            } else {
                (None, Some(f.wh_id))
            }
        }
        _ => (Some(f.wh_id), Some(f.wh_id)),
    };

    sqlx::query(
        r#"
        INSERT INTO inventory.stock_documents (
            id, tenant_id, company_id, branch_id, doc_no, doc_type, status,
            posting_date, posting_time, source_warehouse_id, target_warehouse_id
        )
        VALUES ($1, $2, $3, $4, $5, $6, 'SUBMITTED', $7, '09:00:00', $8, $9)
        "#,
    )
    .bind(doc_id)
    .bind(f.ctx.tenant_id)
    .bind(f.ctx.company_id)
    .bind(f.ctx.branch_id.unwrap())
    .bind(doc_no)
    .bind(doc_type)
    .bind(posting_date)
    .bind(src_wh)
    .bind(tgt_wh)
    .execute(&mut *rls.tx)
    .await
    .expect("insert stock_document");

    sqlx::query(
        r#"
        INSERT INTO inventory.stock_document_lines (
            tenant_id, document_id, line_no, item_id, uom_id,
            conversion_factor, qty, base_qty, unit_cost, qty_direction
        )
        VALUES ($1, $2, 1, $3, $4, 1, $5, $5, $6, $7)
        "#,
    )
    .bind(f.ctx.tenant_id)
    .bind(doc_id)
    .bind(f.item_stock)
    .bind(f.uom_pcs)
    .bind(qty)
    .bind(unit_cost)
    .bind(qty_direction)
    .execute(&mut *rls.tx)
    .await
    .expect("insert stock_document_line");
}

async fn get_gl_net_balance(rls: &mut RlsTransaction<'_>, account_code: &str) -> Decimal {
    let (bal,): (Decimal,) = sqlx::query_as(
        r#"
        SELECT COALESCE(SUM(g.debit - g.credit), 0)
        FROM accounting.gl_entries g
        JOIN accounting.chart_of_accounts c ON c.id = g.account_id
        WHERE g.company_id = $1 AND c.code = $2
        "#,
    )
    .bind(rls.ctx.company_id)
    .bind(account_code)
    .fetch_one(&mut *rls.tx)
    .await
    .expect("query GL net balance");
    bal
}

#[tokio::test]
async fn test_p1_fifo_restoration_immutability_and_landed_cost_zero_variance() {
    let (admin_pool, app_pool) = get_pools().await;

    // =========================================================================
    // PART A: FIFO Costing, Layer Restoration on Reversal & DB Immutability
    // =========================================================================
    let f_fifo = bootstrap_company(&admin_pool, &app_pool, "FIFO").await;
    let d1 = NaiveDate::from_ymd_opt(2026, 4, 1).unwrap();
    let d2 = NaiveDate::from_ymd_opt(2026, 4, 2).unwrap();
    let d3 = NaiveDate::from_ymd_opt(2026, 4, 3).unwrap();
    let d4 = NaiveDate::from_ymd_opt(2026, 4, 4).unwrap();

    let gr1 = Uuid::now_v7();
    let gr2 = Uuid::now_v7();
    let do1 = Uuid::now_v7();
    let do2 = Uuid::now_v7();

    let mut rls = RlsTransaction::begin(&app_pool, f_fifo.ctx.clone()).await.unwrap();
    insert_stock_doc(&mut rls, &f_fifo, gr1, "GR-FIFO-01", "GOODS_RECEIPT", d1, dec!(10), dec!(10000), None).await;
    insert_stock_doc(&mut rls, &f_fifo, gr2, "GR-FIFO-02", "GOODS_RECEIPT", d2, dec!(10), dec!(20000), None).await;
    insert_stock_doc(&mut rls, &f_fifo, do1, "DO-FIFO-01", "DELIVERY_ORDER", d3, dec!(15), dec!(0), None).await;
    insert_stock_doc(&mut rls, &f_fifo, do2, "DO-FIFO-02", "DELIVERY_ORDER", d4, dec!(12), dec!(0), None).await;

    post_stock_document_in_tx(&mut rls, gr1, "fifo-gr1", true).await.unwrap();
    post_stock_document_in_tx(&mut rls, gr2, "fifo-gr2", true).await.unwrap();
    post_stock_document_in_tx(&mut rls, do1, "fifo-do1", true).await.unwrap();
    // 10 * 10,000 + 5 * 20,000 = 200,000 COGS; 5 * 20,000 = 100,000 Inventory Asset
    assert_eq!(get_gl_net_balance(&mut rls, "510100").await, dec!(200000));
    assert_eq!(get_gl_net_balance(&mut rls, "110300").await, dec!(100000));

    // Attempt to reverse GR #1 whose FIFO layer was ALREADY consumed -> MUST FAIL!
    let err = reverse_stock_document_in_tx(&mut rls, gr1, d3, "fifo-rev-gr1-fail", true)
        .await
        .expect_err("Consumed FIFO receipt must NOT be reversible");
    assert!(
        matches!(err, StockEngineError::FifoLayerAlreadyConsumed { .. }),
        "Expected FifoLayerAlreadyConsumed, got {err:?}"
    );

    // Reverse DO #1 -> MUST restore Layer 1 (10 PCS) + Layer 2 (10 PCS) cleanly!
    reverse_stock_document_in_tx(&mut rls, do1, d3, "fifo-rev-do1", true)
        .await
        .expect("reverse DO #1");

    let (bal_qty, bal_val): (Decimal, Decimal) = sqlx::query_as(
        "SELECT qty_on_hand, stock_value FROM inventory.stock_balances WHERE warehouse_id = $1 AND item_id = $2",
    )
    .bind(f_fifo.wh_id)
    .bind(f_fifo.item_stock)
    .fetch_one(&mut *rls.tx)
    .await
    .unwrap();
    assert_eq!(bal_qty, dec!(20));
    assert_eq!(bal_val, dec!(300000));
    assert_eq!(get_gl_net_balance(&mut rls, "110300").await, dec!(300000));
    assert_eq!(get_gl_net_balance(&mut rls, "510100").await, dec!(0));

    // Re-issue 12 PCS (DO #2) -> MUST consume restored Layer 1 (10 * 10k) + Layer 2 (2 * 20k) = 140,000!
    post_stock_document_in_tx(&mut rls, do2, "fifo-do2", true).await.unwrap();
    assert_eq!(get_gl_net_balance(&mut rls, "110300").await, dec!(160000));
    assert_eq!(get_gl_net_balance(&mut rls, "510100").await, dec!(140000));
    rls.commit().await.unwrap();

    // Verify DB-level 100% Append-Only Immutability under `erpqu_app`!
    let mut rls_imm = RlsTransaction::begin(&app_pool, f_fifo.ctx.clone()).await.unwrap();
    let upd_sle = sqlx::query("UPDATE inventory.stock_ledger_entries SET stock_value_diff = 0 WHERE company_id = $1")
        .bind(f_fifo.ctx.company_id)
        .execute(&mut *rls_imm.tx)
        .await;
    assert!(upd_sle.is_err(), "erpqu_app MUST be denied UPDATE on stock_ledger_entries");
    rls_imm.tx.rollback().await.unwrap();

    let mut rls_imm2 = RlsTransaction::begin(&app_pool, f_fifo.ctx.clone()).await.unwrap();
    let del_gl = sqlx::query("DELETE FROM accounting.gl_entries WHERE company_id = $1")
        .bind(f_fifo.ctx.company_id)
        .execute(&mut *rls_imm2.tx)
        .await;
    assert!(del_gl.is_err(), "erpqu_app MUST be denied DELETE on gl_entries");
    rls_imm2.tx.rollback().await.unwrap();

    // =========================================================================
    // PART B: Landed Cost Voucher (`BY_VALUE`) on Partially Sold Goods Receipt
    // =========================================================================
    let f_lc = bootstrap_company(&admin_pool, &app_pool, "MOVING_AVG").await;
    let lc_gr1 = Uuid::now_v7();
    let lc_do1 = Uuid::now_v7();
    let lcv_id = Uuid::now_v7();

    let mut rls = RlsTransaction::begin(&app_pool, f_lc.ctx.clone()).await.unwrap();
    // GR #1: 10 PCS @ Rp 10,000 = Rp 100,000 on 2026-04-01
    insert_stock_doc(&mut rls, &f_lc, lc_gr1, "GR-LC-01", "GOODS_RECEIPT", d1, dec!(10), dec!(10000), None).await;
    // DO #1: 4 PCS sold on 2026-04-03 (COGS initially Rp 40,000; 6 PCS left = Rp 60,000)
    insert_stock_doc(&mut rls, &f_lc, lc_do1, "DO-LC-01", "DELIVERY_ORDER", d3, dec!(4), dec!(0), None).await;

    post_stock_document_in_tx(&mut rls, lc_gr1, "lc-gr1", true).await.unwrap();
    post_stock_document_in_tx(&mut rls, lc_do1, "lc-do1", true).await.unwrap();

    // Create Landed Cost Voucher of Rp 20,000 (freight) targeting GR #1 -> +Rp 2,000/PCS
    sqlx::query(
        "INSERT INTO procurement.landed_cost_vouchers (id, tenant_id, company_id, voucher_no, posting_date, allocation_method, total_additional_cost, target_receipt_ids, status) VALUES ($1,$2,$3,'LCV-P1-01',$4,'BY_VALUE',20000,$5,'DRAFT')",
    )
    .bind(lcv_id)
    .bind(f_lc.ctx.tenant_id)
    .bind(f_lc.ctx.company_id)
    .bind(d4)
    .bind(serde_json::json!([lc_gr1]))
    .execute(&mut *rls.tx)
    .await
    .unwrap();

    let lcv_out = post_landed_cost_in_tx(&mut rls, lcv_id, "lcv-p1-01", true)
        .await
        .expect("post landed cost atomically");
    assert_eq!(lcv_out.new_status, "POSTED");
    assert!(lcv_out.gl_posted);
    assert_eq!(lcv_out.reposted_items, 1);

    // Verify 3-Way Sub-Ledger == Stock Balance == General Ledger invariant!
    // 6 PCS remaining @ Rp 12,000 = Rp 72,000; 4 PCS sold @ Rp 12,000 = Rp 48,000; Freight Clearing = -Rp 20,000
    let (sb_qty, sb_val, sb_avg): (Decimal, Decimal, Decimal) = sqlx::query_as(
        "SELECT qty_on_hand, stock_value, moving_avg_cost FROM inventory.stock_balances WHERE warehouse_id = $1 AND item_id = $2",
    )
    .bind(f_lc.wh_id)
    .bind(f_lc.item_stock)
    .fetch_one(&mut *rls.tx)
    .await
    .unwrap();
    let (sle_sum,): (Decimal,) = sqlx::query_as(
        "SELECT SUM(stock_value_diff) FROM inventory.stock_ledger_entries WHERE warehouse_id = $1 AND item_id = $2",
    )
    .bind(f_lc.wh_id)
    .bind(f_lc.item_stock)
    .fetch_one(&mut *rls.tx)
    .await
    .unwrap();

    assert_eq!(sb_qty, dec!(6));
    assert_eq!(sb_avg, dec!(12000));
    assert_eq!(sb_val, dec!(72000));
    assert_eq!(sle_sum, dec!(72000), "SUM(SLE) must equal stock_balances.stock_value");
    assert_eq!(get_gl_net_balance(&mut rls, "110300").await, dec!(72000), "GL Inventory Asset must equal Rp 72,000");
    assert_eq!(get_gl_net_balance(&mut rls, "510100").await, dec!(48000), "GL COGS must equal Rp 48,000 after LCV reallocation");
    assert_eq!(get_gl_net_balance(&mut rls, "210160").await, dec!(-20000), "GL Freight Clearing must equal -Rp 20,000");

    // =========================================================================
    // PART C: Reversal Resurrection Guard + STOCK_OPNAME_ADJ (IN/OUT) + Zero-Dust Depletion
    // =========================================================================
    let gr_cancel = Uuid::now_v7();
    insert_stock_doc(&mut rls, &f_lc, gr_cancel, "GR-CANCEL-01", "GOODS_RECEIPT", d2, dec!(5), dec!(50000), None).await;
    post_stock_document_in_tx(&mut rls, gr_cancel, "gr-cancel-post", true).await.unwrap();
    reverse_stock_document_in_tx(&mut rls, gr_cancel, d2, "gr-cancel-rev", true).await.unwrap();

    // Run queued valuation repost -> cancelled GR #2 MUST NOT resurrect!
    run_valuation_repost_in_tx(&mut rls, 20, true).await.unwrap();

    let (post_res_qty, post_res_val): (Decimal, Decimal) = sqlx::query_as(
        "SELECT qty_on_hand, stock_value FROM inventory.stock_balances WHERE warehouse_id = $1 AND item_id = $2",
    )
    .bind(f_lc.wh_id)
    .bind(f_lc.item_stock)
    .fetch_one(&mut *rls.tx)
    .await
    .unwrap();
    assert_eq!(post_res_qty, dec!(6));
    assert_eq!(post_res_val, dec!(72000), "Cancelled GR must NEVER resurrect during backdated repost");
    assert_eq!(get_gl_net_balance(&mut rls, "110300").await, dec!(72000));

    // STOCK_OPNAME_ADJ: +3 PCS IN (total 9 PCS @ 12,000 = 108,000), then -2 PCS OUT (7 PCS @ 12,000 = 84,000)
    // Plus fractional cost receipt +1 PCS @ Rp 10,001 -> 8 PCS = Rp 94,001 (avg 11,750.125), then deplete all 8 PCS -> ZERO dust!
    let adj_in = Uuid::now_v7();
    let adj_out = Uuid::now_v7();
    let gr_frac = Uuid::now_v7();
    let do_all = Uuid::now_v7();

    insert_stock_doc(&mut rls, &f_lc, adj_in, "ADJ-IN-01", "STOCK_OPNAME_ADJ", d4, dec!(3), dec!(0), Some("IN")).await;
    insert_stock_doc(&mut rls, &f_lc, adj_out, "ADJ-OUT-01", "STOCK_OPNAME_ADJ", d4, dec!(2), dec!(0), Some("OUT")).await;
    insert_stock_doc(&mut rls, &f_lc, gr_frac, "GR-FRAC-01", "GOODS_RECEIPT", d4, dec!(1), dec!(10001), None).await;
    insert_stock_doc(&mut rls, &f_lc, do_all, "DO-ALL-01", "DELIVERY_ORDER", d4, dec!(8), dec!(0), None).await;

    post_stock_document_in_tx(&mut rls, adj_in, "p1-adj-in", true).await.unwrap();
    post_stock_document_in_tx(&mut rls, adj_out, "p1-adj-out", true).await.unwrap();
    post_stock_document_in_tx(&mut rls, gr_frac, "p1-gr-frac", true).await.unwrap();
    post_stock_document_in_tx(&mut rls, do_all, "p1-do-all", true).await.unwrap();

    let (final_qty, final_val): (Decimal, Decimal) = sqlx::query_as(
        "SELECT qty_on_hand, stock_value FROM inventory.stock_balances WHERE warehouse_id = $1 AND item_id = $2",
    )
    .bind(f_lc.wh_id)
    .bind(f_lc.item_stock)
    .fetch_one(&mut *rls.tx)
    .await
    .unwrap();
    assert_eq!(final_qty, Decimal::ZERO);
    assert_eq!(final_val, Decimal::ZERO, "Exact MovingAvg depletion must leave ZERO rounding dust");
    assert_eq!(get_gl_net_balance(&mut rls, "110300").await, Decimal::ZERO);

    rls.commit().await.unwrap();
}

#[tokio::test]
async fn test_p1_atp_duplicate_sku_partial_fulfill_atomic_invoicing_and_3way_match() {
    let (admin_pool, app_pool) = get_pools().await;
    let f = bootstrap_company(&admin_pool, &app_pool, "MOVING_AVG").await;
    let d1 = NaiveDate::from_ymd_opt(2026, 4, 10).unwrap();

    // =========================================================================
    // PART A: ATP Duplicate-SKU Aggregation, Idempotency & Partial Fulfillment
    // =========================================================================
    let mut rls = RlsTransaction::begin(&app_pool, f.ctx.clone()).await.unwrap();
    let gr_atp = Uuid::now_v7();
    insert_stock_doc(&mut rls, &f, gr_atp, "GR-ATP-01", "GOODS_RECEIPT", d1, dec!(10), dec!(5000), None).await;
    post_stock_document_in_tx(&mut rls, gr_atp, "gr-atp", true).await.unwrap();

    // Two lines for the SAME item totaling 12 > 10 available -> MUST report shortage!
    let so_over = Uuid::now_v7();
    let over_outcome = reserve_atp_stock_in_tx(
        &mut rls,
        "sales.order",
        so_over,
        vec![
            AtpLineInput {
                warehouse_id: f.wh_id,
                item_id: f.item_stock,
                batch_no: String::new(),
                base_qty_requested: dec!(6),
            },
            AtpLineInput {
                warehouse_id: f.wh_id,
                item_id: f.item_stock,
                batch_no: String::new(),
                base_qty_requested: dec!(6),
            },
        ],
    )
    .await
    .unwrap();
    assert!(!over_outcome.reserved, "Duplicate-SKU lines exceeding ATP must fail reservation");
    assert_eq!(over_outcome.shortages.len(), 1);
    assert_eq!(over_outcome.shortages[0].requested_base_qty, dec!(12));

    // Reserve 4 + 4 = 8 PCS (idempotent!)
    let so_ok = Uuid::now_v7();
    let lines_ok = vec![
        AtpLineInput {
            warehouse_id: f.wh_id,
            item_id: f.item_stock,
            batch_no: String::new(),
            base_qty_requested: dec!(4),
        },
        AtpLineInput {
            warehouse_id: f.wh_id,
            item_id: f.item_stock,
            batch_no: String::new(),
            base_qty_requested: dec!(4),
        },
    ];
    let ok1 = reserve_atp_stock_in_tx(&mut rls, "sales.order", so_ok, lines_ok.clone())
        .await
        .unwrap();
    assert!(ok1.reserved);
    // Re-calling reserve on same SO is idempotent (still 8, NOT 16!)
    let ok2 = reserve_atp_stock_in_tx(&mut rls, "sales.order", so_ok, lines_ok)
        .await
        .unwrap();
    assert!(ok2.reserved);

    let (res_qty,): (Decimal,) = sqlx::query_as(
        "SELECT qty_reserved FROM inventory.stock_balances WHERE warehouse_id = $1 AND item_id = $2",
    )
    .bind(f.wh_id)
    .bind(f.item_stock)
    .fetch_one(&mut *rls.tx)
    .await
    .unwrap();
    assert_eq!(res_qty, dec!(8));

    // Partial fulfillment of 3 PCS -> remaining ATP reservation MUST be 5 PCS!
    fulfill_atp_reservation_in_tx(
        &mut rls,
        "sales.order",
        so_ok,
        vec![AtpLineInput {
            warehouse_id: f.wh_id,
            item_id: f.item_stock,
            batch_no: String::new(),
            base_qty_requested: dec!(3),
        }],
    )
    .await
    .unwrap();

    let (res_after,): (Decimal,) = sqlx::query_as(
        "SELECT qty_reserved FROM inventory.stock_balances WHERE warehouse_id = $1 AND item_id = $2",
    )
    .bind(f.wh_id)
    .bind(f.item_stock)
    .fetch_one(&mut *rls.tx)
    .await
    .unwrap();
    assert_eq!(res_after, dec!(5));
    rls.commit().await.unwrap();

    // =========================================================================
    // PART B: Atomic `post_invoice_in_tx` (Fail-Closed Period, Credit Note, Non-Inventory)
    //         + Multi-Currency `post_payment_in_tx` + Backfill `dry_run` & Payments
    // =========================================================================
    // 1. Fail-closed missing accounting period (2024-01-15 has no period!)
    let inv_bad_period = Uuid::now_v7();
    let mut rls = RlsTransaction::begin(&app_pool, f.ctx.clone()).await.unwrap();
    sqlx::query(
        "INSERT INTO invoicing.invoices (id, tenant_id, company_id, branch_id, invoice_no, invoice_direction, invoice_kind, partner_id, invoice_date, due_date, status, subtotal, tax_total, grand_total, outstanding_amount) VALUES ($1,$2,$3,$4,'INV-NO-PERIOD','AR_SALES','INVOICE',$5,'2024-01-15','2024-02-14','DRAFT',100000,11000,111000,111000)",
    )
    .bind(inv_bad_period)
    .bind(f.ctx.tenant_id)
    .bind(f.ctx.company_id)
    .bind(f.ctx.branch_id.unwrap())
    .bind(f.customer_id)
    .execute(&mut *rls.tx)
    .await
    .unwrap();
    rls.commit().await.unwrap();

    let mut rls_fail = RlsTransaction::begin(&app_pool, f.ctx.clone()).await.unwrap();
    let period_err = post_invoice_in_tx(&mut rls_fail, inv_bad_period, "inv-no-period", true, true)
        .await
        .expect_err("Missing accounting period must fail closed");
    assert!(matches!(period_err, GlEngineError::PeriodNotFound(_)));
    rls_fail.tx.rollback().await.unwrap();

    // Verify invoice stayed DRAFT & gl_posted = FALSE (Zero Split-Brain!)
    let mut rls = RlsTransaction::begin(&app_pool, f.ctx.clone()).await.unwrap();
    let (bad_status, bad_gl): (String, bool) =
        sqlx::query_as("SELECT status, gl_posted FROM invoicing.invoices WHERE id = $1")
            .bind(inv_bad_period)
            .fetch_one(&mut *rls.tx)
            .await
            .unwrap();
    assert_eq!(bad_status, "DRAFT");
    assert!(!bad_gl);

    // 2. Non-Inventory Service AP Bill -> MUST debit `510200` (PURCHASE_EXPENSE), NOT `210150` (GRIR)
    let inv_srv = Uuid::now_v7();
    sqlx::query(
        "INSERT INTO invoicing.invoices (id, tenant_id, company_id, branch_id, invoice_no, invoice_direction, invoice_kind, partner_id, invoice_date, due_date, status, subtotal, tax_total, grand_total, outstanding_amount) VALUES ($1,$2,$3,$4,'BILL-SRV-01','AP_PURCHASE','INVOICE',$5,$6,$6,'DRAFT',500000,55000,555000,555000)",
    )
    .bind(inv_srv)
    .bind(f.ctx.tenant_id)
    .bind(f.ctx.company_id)
    .bind(f.ctx.branch_id.unwrap())
    .bind(f.vendor_id)
    .bind(d1)
    .execute(&mut *rls.tx)
    .await
    .unwrap();
    sqlx::query(
        "INSERT INTO invoicing.invoice_lines (tenant_id, invoice_id, line_no, item_id, description, uom_id, qty, unit_price, tax_amount, line_total) VALUES ($1,$2,1,$3,'Jasa Audit',$4,1,500000,55000,555000)",
    )
    .bind(f.ctx.tenant_id)
    .bind(inv_srv)
    .bind(f.item_service)
    .bind(f.uom_pcs)
    .execute(&mut *rls.tx)
    .await
    .unwrap();

    let grir_before = get_gl_net_balance(&mut rls, "210150").await;
    post_invoice_in_tx(&mut rls, inv_srv, "bill-srv-01", true, true)
        .await
        .expect("post non-inventory service bill");
    assert_eq!(get_gl_net_balance(&mut rls, "510200").await, dec!(500000));
    assert_eq!(
        get_gl_net_balance(&mut rls, "210150").await,
        grir_before,
        "Non-inventory service bill must NOT touch GRIR_CLEARING"
    );

    // 3. AR Invoice + AR Credit Note -> net AR & Revenue must be ZERO!
    let inv_ar = Uuid::now_v7();
    let inv_cn = Uuid::now_v7();
    for (id, no, kind) in [
        (inv_ar, "INV-AR-01", "INVOICE"),
        (inv_cn, "CN-AR-01", "CREDIT_NOTE"),
    ] {
        sqlx::query(
            "INSERT INTO invoicing.invoices (id, tenant_id, company_id, branch_id, invoice_no, invoice_direction, invoice_kind, partner_id, invoice_date, due_date, status, subtotal, tax_total, grand_total, outstanding_amount) VALUES ($1,$2,$3,$4,$5,'AR_SALES',$6,$7,$8,$8,'DRAFT',200000,22000,222000,222000)",
        )
        .bind(id)
        .bind(f.ctx.tenant_id)
        .bind(f.ctx.company_id)
        .bind(f.ctx.branch_id.unwrap())
        .bind(no)
        .bind(kind)
        .bind(f.customer_id)
        .bind(d1)
        .execute(&mut *rls.tx)
        .await
        .unwrap();
    }
    post_invoice_in_tx(&mut rls, inv_ar, "inv-ar-01", true, true).await.unwrap();
    post_invoice_in_tx(&mut rls, inv_cn, "cn-ar-01", true, true).await.unwrap();
    assert_eq!(get_gl_net_balance(&mut rls, "110200").await, dec!(0), "AR Control nets to 0 after Credit Note");
    assert_eq!(get_gl_net_balance(&mut rls, "410100").await, dec!(0), "Sales Revenue nets to 0 after Credit Note");

    // 4. Multi-Currency AR Invoice ($100 USD @ 16,000 = Rp 1,600,000) + Multi-Currency Payment
    let inv_usd = Uuid::now_v7();
    let pay_usd = Uuid::now_v7();
    sqlx::query(
        "INSERT INTO invoicing.invoices (id, tenant_id, company_id, branch_id, invoice_no, invoice_direction, invoice_kind, partner_id, invoice_date, due_date, status, currency, exchange_rate, subtotal, tax_total, grand_total, outstanding_amount) VALUES ($1,$2,$3,$4,'INV-USD-01','AR_SALES','INVOICE',$5,$6,$6,'DRAFT','USD',16000,100,0,100,100)",
    )
    .bind(inv_usd)
    .bind(f.ctx.tenant_id)
    .bind(f.ctx.company_id)
    .bind(f.ctx.branch_id.unwrap())
    .bind(f.customer_id)
    .bind(d1)
    .execute(&mut *rls.tx)
    .await
    .unwrap();
    post_invoice_in_tx(&mut rls, inv_usd, "inv-usd-01", true, true).await.unwrap();

    sqlx::query(
        "INSERT INTO invoicing.payment_entries (id, tenant_id, company_id, branch_id, payment_no, payment_type, partner_id, payment_method, payment_date, currency, exchange_rate, amount, unallocated_amount, status) VALUES ($1,$2,$3,$4,'PAY-USD-01','RECEIVE_AR',$5,'CASH',$6,'USD',16000,100,0,'DRAFT')",
    )
    .bind(pay_usd)
    .bind(f.ctx.tenant_id)
    .bind(f.ctx.company_id)
    .bind(f.ctx.branch_id.unwrap())
    .bind(f.customer_id)
    .bind(d1)
    .execute(&mut *rls.tx)
    .await
    .unwrap();
    sqlx::query(
        "INSERT INTO invoicing.payment_allocations (tenant_id, payment_id, invoice_id, allocated_amount) VALUES ($1,$2,$3,100)",
    )
    .bind(f.ctx.tenant_id)
    .bind(pay_usd)
    .bind(inv_usd)
    .execute(&mut *rls.tx)
    .await
    .unwrap();

    post_payment_in_tx(&mut rls, pay_usd, "pay-usd-01", true).await.unwrap();
    assert_eq!(get_gl_net_balance(&mut rls, "110100").await, dec!(1600000), "USD payment must convert to Rp 1,600,000 in GL");
    assert_eq!(get_gl_net_balance(&mut rls, "110200").await, dec!(0), "USD AR clears to 0");

    // 5. Historical Backfill `dry_run` + Real Backfill (Invoices AND Payments!)
    let inv_lite = Uuid::now_v7();
    let pay_lite = Uuid::now_v7();
    sqlx::query(
        "INSERT INTO invoicing.invoices (id, tenant_id, company_id, branch_id, invoice_no, invoice_direction, invoice_kind, partner_id, invoice_date, due_date, status, subtotal, tax_total, grand_total, outstanding_amount, gl_posted) VALUES ($1,$2,$3,$4,'INV-LITE-01','AR_SALES','INVOICE',$5,$6,$6,'PAID',100000,0,100000,0,FALSE)",
    )
    .bind(inv_lite)
    .bind(f.ctx.tenant_id)
    .bind(f.ctx.company_id)
    .bind(f.ctx.branch_id.unwrap())
    .bind(f.customer_id)
    .bind(d1)
    .execute(&mut *rls.tx)
    .await
    .unwrap();
    sqlx::query(
        "INSERT INTO invoicing.payment_entries (id, tenant_id, company_id, branch_id, payment_no, payment_type, partner_id, payment_method, payment_date, amount, unallocated_amount, status, gl_posted) VALUES ($1,$2,$3,$4,'PAY-LITE-01','RECEIVE_AR',$5,'CASH',$6,100000,0,'POSTED',FALSE)",
    )
    .bind(pay_lite)
    .bind(f.ctx.tenant_id)
    .bind(f.ctx.company_id)
    .bind(f.ctx.branch_id.unwrap())
    .bind(f.customer_id)
    .bind(d1)
    .execute(&mut *rls.tx)
    .await
    .unwrap();

    let (dry_v, dry_gl) = backfill_invoicing_history_in_tx(&mut rls, d1, d1, true, true)
        .await
        .unwrap();
    assert_eq!(dry_v, 2, "dry_run must detect both invoice and payment");
    assert_eq!(dry_gl, 4);
    let (still_unposted,): (bool,) =
        sqlx::query_as("SELECT gl_posted FROM invoicing.payment_entries WHERE id = $1")
            .bind(pay_lite)
            .fetch_one(&mut *rls.tx)
            .await
            .unwrap();
    assert!(!still_unposted, "dry_run must NOT mutate DB");

    let (real_v, _real_gl) = backfill_invoicing_history_in_tx(&mut rls, d1, d1, true, false)
        .await
        .unwrap();
    assert_eq!(real_v, 2);
    assert_eq!(get_gl_net_balance(&mut rls, "110100").await, dec!(1700000));

    // =========================================================================
    // PART C: 3-Way Match Base UoM Normalization & Non-Item Line Enforcement
    // =========================================================================
    let po_id = Uuid::now_v7();
    let po_line_id = Uuid::now_v7();
    // PO: 1 CTN (= 10 PCS) @ Rp 100,000/CTN with 10% discount -> net Rp 90,000/CTN = Rp 9,000/PCS!
    sqlx::query(
        "INSERT INTO procurement.purchase_orders (id, tenant_id, company_id, branch_id, po_no, vendor_id, order_date, status, subtotal, discount_total, grand_total) VALUES ($1,$2,$3,$4,'PO-P1-01',$5,$6,'APPROVED',100000,10000,90000)",
    )
    .bind(po_id)
    .bind(f.ctx.tenant_id)
    .bind(f.ctx.company_id)
    .bind(f.ctx.branch_id.unwrap())
    .bind(f.vendor_id)
    .bind(d1)
    .execute(&mut *rls.tx)
    .await
    .unwrap();
    sqlx::query(
        "INSERT INTO procurement.purchase_order_lines (id, tenant_id, purchase_order_id, line_no, item_id, uom_id, conversion_factor, qty, base_qty, qty_received_base, unit_price, disc_pct, line_total) VALUES ($1,$2,$3,1,$4,$5,10,1,10,10,100000,10,90000)",
    )
    .bind(po_line_id)
    .bind(f.ctx.tenant_id)
    .bind(po_id)
    .bind(f.item_stock)
    .bind(f.uom_ctn)
    .execute(&mut *rls.tx)
    .await
    .unwrap();

    // Fraudulent Bill: tries billing 12 PCS (> 10 PCS received) @ Rp 10,000/PCS (> net Rp 9,000/PCS) AND adds an `item_id = NULL` fee line!
    let bill_fraud = Uuid::now_v7();
    sqlx::query(
        "INSERT INTO invoicing.invoices (id, tenant_id, company_id, branch_id, invoice_no, invoice_direction, invoice_kind, partner_id, invoice_date, due_date, status, source_doctype, source_id, subtotal, grand_total, outstanding_amount) VALUES ($1,$2,$3,$4,'BILL-FRAUD-01','AP_PURCHASE','INVOICE',$5,$6,$6,'DRAFT','procurement.po',$7,250000,250000,250000)",
    )
    .bind(bill_fraud)
    .bind(f.ctx.tenant_id)
    .bind(f.ctx.company_id)
    .bind(f.ctx.branch_id.unwrap())
    .bind(f.vendor_id)
    .bind(d1)
    .bind(po_id)
    .execute(&mut *rls.tx)
    .await
    .unwrap();
    sqlx::query(
        "INSERT INTO invoicing.invoice_lines (tenant_id, invoice_id, line_no, item_id, description, uom_id, qty, unit_price, line_total, source_line_id) VALUES ($1,$2,1,$3,'Item Overcharge',$4,12,10000,120000,$5)",
    )
    .bind(f.ctx.tenant_id)
    .bind(bill_fraud)
    .bind(f.item_stock)
    .bind(f.uom_pcs)
    .bind(po_line_id)
    .execute(&mut *rls.tx)
    .await
    .unwrap();
    sqlx::query(
        "INSERT INTO invoicing.invoice_lines (tenant_id, invoice_id, line_no, item_id, description, qty, unit_price, line_total) VALUES ($1,$2,2,NULL,'Hidden Handling Fee',1,130000,130000)",
    )
    .bind(f.ctx.tenant_id)
    .bind(bill_fraud)
    .execute(&mut *rls.tx)
    .await
    .unwrap();

    let report = validate_purchase_match_in_tx(
        &mut rls,
        &PurchaseMatchCommand {
            invoice_id: bill_fraud,
            purchase_order_id: po_id,
            policy: MatchPolicy {
                require_goods_receipt: true,
                qty_tolerance_pct: dec!(0),
                price_tolerance_pct: dec!(2),
            },
            submitter_id: None,
            approver_id: None,
        },
    )
    .await
    .unwrap();

    assert!(!report.matched);
    let codes: Vec<&str> = report.discrepancies.iter().map(|d| d.code.as_str()).collect();
    assert!(codes.contains(&"QTY_EXCEEDS_RECEIPT"), "Expected QTY_EXCEEDS_RECEIPT in {codes:?}");
    assert!(codes.contains(&"PRICE_EXCEEDS_PO"), "Expected PRICE_EXCEEDS_PO in {codes:?}");
    assert!(codes.contains(&"UNMATCHED_NON_ITEM_LINE"), "Expected UNMATCHED_NON_ITEM_LINE in {codes:?}");

    rls.commit().await.unwrap();
}
