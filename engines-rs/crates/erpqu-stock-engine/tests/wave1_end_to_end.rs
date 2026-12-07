//! Live PostgreSQL 17 End-to-End Integration Test for ErpQu Milestone 2.
//! Executes strictly as `erpqu_app` (`NOSUPERUSER NOBYPASSRLS`) to verify:
//! 1. 100% Tenant RLS Isolation (Tenant B sees zero data of Tenant A)
//! 2. Multi-UoM Goods Receipt (10 CTN x 40 PCS = 400 PCS) + SAP Account Determination Perpetual GL
//! 3. Deadlock-free ATP Stock Reservation & Shortage Protection
//! 4. Multi-UoM Delivery Order (3 CTN = 120 PCS) + Automatic COGS GL Posting
//! 5. Invoicing Lite (Standalone AR Invoice) -> Historical Upgrade Backfill to General Ledger
//! 6. Backdated Goods Receipt -> Automatic Queue Detection & Moving-Average Valuation Reposting

use chrono::NaiveDate;
use erpqu_db_rls::{RlsTransaction, VerifiedTenantContext};
use erpqu_gl_engine::backfill_invoicing_history_in_tx;
use erpqu_stock_engine::{
    post_stock_document_in_tx, reserve_atp_stock_in_tx, run_valuation_repost_in_tx, AtpLineInput,
};
use rust_decimal::Decimal;
use rust_decimal_macros::dec;
use sqlx::postgres::PgPoolOptions;
use uuid::Uuid;

#[tokio::test]
async fn test_wave1_end_to_end_rls_multiuom_perpetual_gl_and_backfill() {
    let admin_url = std::env::var("MIGRATION_DATABASE_URL").unwrap_or_else(|_| {
        "postgres://erpqu_migrator:change_me_migrator_dev_only@127.0.0.1:5437/erpqu_db".to_string()
    });
    let app_url = std::env::var("DATABASE_URL").unwrap_or_else(|_| {
        "postgres://erpqu_app:change_me_app_dev_only@127.0.0.1:5437/erpqu_db".to_string()
    });

    // Admin pool ONLY used to bootstrap two brand-new Tenants + run 1-click Indonesian Trading Preset
    let admin_pool = PgPoolOptions::new()
        .max_connections(2)
        .connect(&admin_url)
        .await
        .expect("connect migration DB");

    let tenant_a = Uuid::now_v7();
    let company_a = Uuid::now_v7();
    let branch_a = Uuid::now_v7();
    let actor_a = Uuid::now_v7();

    let tenant_b = Uuid::now_v7();
    let company_b = Uuid::now_v7();
    let actor_b = Uuid::now_v7();

    let slug_a = format!("dist-nusantara-{}", &tenant_a.to_string()[..8]);
    let slug_b = format!("rival-retail-{}", &tenant_b.to_string()[..8]);

    sqlx::query("INSERT INTO kernel.tenants (id, slug, name) VALUES ($1, $2, 'PT Distribusi Nusantara'), ($3, $4, 'PT Rival Retail')")
        .bind(tenant_a)
        .bind(slug_a)
        .bind(tenant_b)
        .bind(slug_b)
        .execute(&admin_pool)
        .await
        .expect("seed tenants");

    sqlx::query("INSERT INTO kernel.companies (id, tenant_id, code, legal_name, costing_method) VALUES ($1, $2, 'ID01', 'PT Distribusi Nusantara', 'MOVING_AVG'), ($3, $4, 'ID99', 'PT Rival Retail', 'FIFO')")
        .bind(company_a)
        .bind(tenant_a)
        .bind(company_b)
        .bind(tenant_b)
        .execute(&admin_pool)
        .await
        .expect("seed companies");

    sqlx::query("INSERT INTO kernel.branches (id, tenant_id, company_id, code, name, branch_type) VALUES ($1, $2, $3, 'DEPO-JKT', 'Depo Jakarta', 'DISTRIBUTION_DEPO')")
        .bind(branch_a)
        .bind(tenant_a)
        .bind(company_a)
        .execute(&admin_pool)
        .await
        .expect("seed branch");

    sqlx::query("SELECT kernel.seed_indonesia_trading_preset($1, $2)")
        .bind(tenant_a)
        .bind(company_a)
        .execute(&admin_pool)
        .await
        .expect("seed trading preset COA & SAP determination rules");

    admin_pool.close().await;

    // ========================================================================
    // From here on, ALL operations run strictly under `erpqu_app` (NOBYPASSRLS)!
    // ========================================================================
    let app_pool = PgPoolOptions::new()
        .max_connections(5)
        .connect(&app_url)
        .await
        .expect("connect erpqu_app runtime role");

    let ctx_a = VerifiedTenantContext::new_trusted(tenant_a, company_a, Some(branch_a), actor_a);
    let ctx_b = VerifiedTenantContext::new_trusted(tenant_b, company_b, None, actor_b);

    // 1. Setup Warehouse, Partner, Category & Multi-UoM Item (1 CTN = 40 PCS) inside Tenant A
    let mut tx_a = RlsTransaction::begin(&app_pool, ctx_a.clone())
        .await
        .unwrap();

    let (uom_pcs,): (Uuid,) = sqlx::query_as("SELECT id FROM master.uoms WHERE code = 'PCS'")
        .fetch_one(&mut *tx_a.tx)
        .await
        .unwrap();
    let (uom_ctn,): (Uuid,) = sqlx::query_as("SELECT id FROM master.uoms WHERE code = 'CTN'")
        .fetch_one(&mut *tx_a.tx)
        .await
        .unwrap();

    let wh_id = Uuid::now_v7();
    sqlx::query("INSERT INTO inventory.warehouses (id, tenant_id, company_id, branch_id, code, name, warehouse_type) VALUES ($1, $2, $3, $4, 'WH-MAIN', 'Gudang Utama Depo', 'MAIN_DC')")
        .bind(wh_id)
        .bind(tenant_a)
        .bind(company_a)
        .bind(branch_a)
        .execute(&mut *tx_a.tx)
        .await
        .unwrap();

    let cat_id = Uuid::now_v7();
    sqlx::query("INSERT INTO master.item_categories (id, tenant_id, code, name) VALUES ($1, $2, 'FMCG-NOODLE', 'Mie Instan')")
        .bind(cat_id)
        .bind(tenant_a)
        .execute(&mut *tx_a.tx)
        .await
        .unwrap();

    let item_id = Uuid::now_v7();
    sqlx::query("INSERT INTO master.items (id, tenant_id, sku, name, category_id, base_uom_id) VALUES ($1, $2, 'INDOMIE-GRG', 'Indomie Goreng', $3, $4)")
        .bind(item_id)
        .bind(tenant_a)
        .bind(cat_id)
        .bind(uom_pcs)
        .execute(&mut *tx_a.tx)
        .await
        .unwrap();

    sqlx::query("INSERT INTO master.item_uom_conversions (tenant_id, item_id, uom_id, conversion_factor, barcode) VALUES ($1, $2, $3, 40, '8998866200010')")
        .bind(tenant_a)
        .bind(item_id)
        .bind(uom_ctn)
        .execute(&mut *tx_a.tx)
        .await
        .unwrap();

    let customer_id = Uuid::now_v7();
    sqlx::query("INSERT INTO master.partners (id, tenant_id, code, name, is_customer, partner_group) VALUES ($1, $2, 'CUST-001', 'Toko Grosir Makmur', TRUE, 'GT_WARUNG')")
        .bind(customer_id)
        .bind(tenant_a)
        .execute(&mut *tx_a.tx)
        .await
        .unwrap();

    // 2. Post Goods Receipt on 2026-12-05: 10 CTN (= 400 PCS) @ Rp 120,000 / CTN (= Rp 3,000 / PCS)
    let gr_id = Uuid::now_v7();
    let date_dec5 = NaiveDate::from_ymd_opt(2026, 12, 5).unwrap();
    sqlx::query(
        r#"
        INSERT INTO inventory.stock_documents (
            id, tenant_id, company_id, branch_id, doc_no, doc_type, status, posting_date, posting_time, target_warehouse_id
        )
        VALUES ($1, $2, $3, $4, 'GR/2026/0001', 'GOODS_RECEIPT', 'SUBMITTED', $5, '09:00:00', $6)
        "#,
    )
    .bind(gr_id)
    .bind(tenant_a)
    .bind(company_a)
    .bind(branch_a)
    .bind(date_dec5)
    .bind(wh_id)
    .execute(&mut *tx_a.tx)
    .await
    .unwrap();

    sqlx::query(
        r#"
        INSERT INTO inventory.stock_document_lines (
            tenant_id, document_id, line_no, item_id, uom_id, conversion_factor, qty, base_qty, unit_cost
        )
        VALUES ($1, $2, 1, $3, $4, 40, 10, 400, 120000)
        "#,
    )
    .bind(tenant_a)
    .bind(gr_id)
    .bind(item_id)
    .bind(uom_ctn)
    .execute(&mut *tx_a.tx)
    .await
    .unwrap();

    let gr_post = post_stock_document_in_tx(&mut tx_a, gr_id, "idem-gr-1", true)
        .await
        .expect("post GR with Perpetual GL");
    assert!(gr_post.gl_posted);
    assert_eq!(gr_post.stock_ledger_entry_ids.len(), 1);
    assert_eq!(gr_post.gl_entry_ids.len(), 2);

    // 3. ATP Stock Reservation: 500 PCS must fail with shortage; 120 PCS must succeed
    let over_res = reserve_atp_stock_in_tx(
        &mut tx_a,
        "sales.order",
        Uuid::now_v7(),
        vec![AtpLineInput {
            warehouse_id: wh_id,
            item_id,
            batch_no: String::new(),
            base_qty_requested: dec!(500),
        }],
    )
    .await
    .unwrap();
    assert!(!over_res.reserved);
    assert_eq!(over_res.shortages[0].available_base_qty, dec!(400));

    let ok_res = reserve_atp_stock_in_tx(
        &mut tx_a,
        "sales.order",
        Uuid::now_v7(),
        vec![AtpLineInput {
            warehouse_id: wh_id,
            item_id,
            batch_no: String::new(),
            base_qty_requested: dec!(120),
        }],
    )
    .await
    .unwrap();
    assert!(ok_res.reserved);

    // 4. Post Delivery Order on 2026-12-06: 3 CTN (= 120 PCS) -> COGS = 120 * 3,000 = Rp 360,000
    let do_id = Uuid::now_v7();
    let date_dec6 = NaiveDate::from_ymd_opt(2026, 12, 6).unwrap();
    sqlx::query(
        r#"
        INSERT INTO inventory.stock_documents (
            id, tenant_id, company_id, branch_id, doc_no, doc_type, status, posting_date, posting_time, source_warehouse_id
        )
        VALUES ($1, $2, $3, $4, 'DO/2026/0001', 'DELIVERY_ORDER', 'SUBMITTED', $5, '14:00:00', $6)
        "#,
    )
    .bind(do_id)
    .bind(tenant_a)
    .bind(company_a)
    .bind(branch_a)
    .bind(date_dec6)
    .bind(wh_id)
    .execute(&mut *tx_a.tx)
    .await
    .unwrap();

    sqlx::query(
        r#"
        INSERT INTO inventory.stock_document_lines (
            tenant_id, document_id, line_no, item_id, uom_id, conversion_factor, qty, base_qty, unit_cost
        )
        VALUES ($1, $2, 1, $3, $4, 40, 3, 120, 0)
        "#,
    )
    .bind(tenant_a)
    .bind(do_id)
    .bind(item_id)
    .bind(uom_ctn)
    .execute(&mut *tx_a.tx)
    .await
    .unwrap();

    let do_post = post_stock_document_in_tx(&mut tx_a, do_id, "idem-do-1", true)
        .await
        .expect("post DO with COGS GL");
    assert!(do_post.gl_posted);

    let (qty_rem, avg_cost, val_rem): (Decimal, Decimal, Decimal) = sqlx::query_as(
        "SELECT qty_on_hand, moving_avg_cost, stock_value FROM inventory.stock_balances WHERE item_id = $1",
    )
    .bind(item_id)
    .fetch_one(&mut *tx_a.tx)
    .await
    .unwrap();
    assert_eq!(qty_rem, dec!(280));
    assert_eq!(avg_cost, dec!(3000));
    assert_eq!(val_rem, dec!(840000));

    // 5. Invoicing Lite -> Historical Accounting Upgrade Backfill
    let inv_id = Uuid::now_v7();
    sqlx::query(
        r#"
        INSERT INTO invoicing.invoices (
            id, tenant_id, company_id, branch_id, invoice_no, invoice_direction,
            partner_id, invoice_date, due_date, status, subtotal, tax_total, grand_total, outstanding_amount, gl_posted
        )
        VALUES ($1, $2, $3, $4, 'INV/2026/0001', 'AR_SALES', $5, $6, $6, 'POSTED', 500000, 55000, 555000, 555000, FALSE)
        "#,
    )
    .bind(inv_id)
    .bind(tenant_a)
    .bind(company_a)
    .bind(branch_a)
    .bind(customer_id)
    .bind(date_dec6)
    .execute(&mut *tx_a.tx)
    .await
    .unwrap();

    let (backfilled_vouchers, backfilled_gl) =
        backfill_invoicing_history_in_tx(&mut tx_a, date_dec5, date_dec6, true, false)
            .await
            .expect("backfill lite invoicing to GL");
    assert_eq!(backfilled_vouchers, 1);
    assert_eq!(backfilled_gl, 3); // AR Control + Sales Revenue + Output VAT

    // 6. Backdated Receipt on 2026-12-04 (BEFORE Dec 5 & Dec 6!): 10 CTN (= 400 PCS) @ Rp 160,000 / CTN (= Rp 4,000 / PCS)
    let backdated_gr = Uuid::now_v7();
    let date_dec4 = NaiveDate::from_ymd_opt(2026, 12, 4).unwrap();
    sqlx::query(
        r#"
        INSERT INTO inventory.stock_documents (
            id, tenant_id, company_id, branch_id, doc_no, doc_type, status, posting_date, posting_time, target_warehouse_id
        )
        VALUES ($1, $2, $3, $4, 'GR/2026/0000-BACK', 'GOODS_RECEIPT', 'SUBMITTED', $5, '08:00:00', $6)
        "#,
    )
    .bind(backdated_gr)
    .bind(tenant_a)
    .bind(company_a)
    .bind(branch_a)
    .bind(date_dec4)
    .bind(wh_id)
    .execute(&mut *tx_a.tx)
    .await
    .unwrap();

    sqlx::query(
        r#"
        INSERT INTO inventory.stock_document_lines (
            tenant_id, document_id, line_no, item_id, uom_id, conversion_factor, qty, base_qty, unit_cost
        )
        VALUES ($1, $2, 1, $3, $4, 40, 10, 400, 160000)
        "#,
    )
    .bind(tenant_a)
    .bind(backdated_gr)
    .bind(item_id)
    .bind(uom_ctn)
    .execute(&mut *tx_a.tx)
    .await
    .unwrap();

    post_stock_document_in_tx(&mut tx_a, backdated_gr, "idem-gr-back", true)
        .await
        .expect("post backdated GR");

    // Verify backdated queue caught it & run 100% Append-Only Reposting WITH automatic COGS GL adjustment!
    // Chronological replay: Dec 4 (+400 @ 4000) + Dec 5 (+400 @ 3000) => 800 @ 3,500 avg -> Dec 6 (-120 @ 3,500) => 680 @ 3,500 = Rp 2,380,000!
    let (reposted_items, reposted_rows) = run_valuation_repost_in_tx(&mut tx_a, 10, true)
        .await
        .expect("execute append-only valuation reposting with GL adjustment");
    assert_eq!(reposted_items, 1);
    assert_eq!(reposted_rows, 3);

    let (final_qty, final_avg, final_val): (Decimal, Decimal, Decimal) = sqlx::query_as(
        "SELECT qty_on_hand, moving_avg_cost, stock_value FROM inventory.stock_balances WHERE item_id = $1",
    )
    .bind(item_id)
    .fetch_one(&mut *tx_a.tx)
    .await
    .unwrap();
    assert_eq!(final_qty, dec!(680));
    assert_eq!(final_avg, dec!(3500));
    assert_eq!(final_val, dec!(2380000));

    // Verify 100% Append-Only Reconciliation: SUM(SLE.stock_value_diff) == stock_balances.stock_value == GL INVENTORY_ASSET!
    let (sle_val_sum,): (Decimal,) = sqlx::query_as(
        "SELECT COALESCE(SUM(stock_value_diff), 0) FROM inventory.stock_ledger_entries WHERE item_id = $1",
    )
    .bind(item_id)
    .fetch_one(&mut *tx_a.tx)
    .await
    .unwrap();
    assert_eq!(sle_val_sum, dec!(2380000));

    let (gl_inv_balance,): (Decimal,) = sqlx::query_as(
        r#"
        SELECT COALESCE(SUM(gl.debit - gl.credit), 0)
        FROM accounting.gl_entries gl
        JOIN accounting.chart_of_accounts c ON c.id = gl.account_id
        WHERE gl.company_id = $1 AND c.account_role = 'INVENTORY_ASSET'
        "#,
    )
    .bind(company_a)
    .fetch_one(&mut *tx_a.tx)
    .await
    .unwrap();
    assert_eq!(
        gl_inv_balance,
        dec!(2380000),
        "Sub-Ledger vs GL Inventory Asset MUST be 100% reconciled (0.0000 variance) after backdated repost!"
    );

    // Verify total Double-Entry GL Balance across entire Tenant A company: Sum(Debit) == Sum(Credit)
    let (sum_debit, sum_credit): (Decimal, Decimal) = sqlx::query_as(
        "SELECT COALESCE(SUM(debit), 0), COALESCE(SUM(credit), 0) FROM accounting.gl_entries",
    )
    .fetch_one(&mut *tx_a.tx)
    .await
    .unwrap();
    assert_eq!(sum_debit, sum_credit);
    assert!(sum_debit > Decimal::ZERO);

    tx_a.commit().await.unwrap();

    // 7. STRICT MULTI-TENANT RLS ISOLATION PROOF: Tenant B MUST see ZERO rows from Tenant A!
    let mut tx_b = RlsTransaction::begin(&app_pool, ctx_b).await.unwrap();
    let (visible_items,): (i64,) = sqlx::query_as("SELECT COUNT(*) FROM master.items")
        .fetch_one(&mut *tx_b.tx)
        .await
        .unwrap();
    let (visible_balances,): (i64,) =
        sqlx::query_as("SELECT COUNT(*) FROM inventory.stock_balances")
            .fetch_one(&mut *tx_b.tx)
            .await
            .unwrap();
    let (visible_gls,): (i64,) = sqlx::query_as("SELECT COUNT(*) FROM accounting.gl_entries")
        .fetch_one(&mut *tx_b.tx)
        .await
        .unwrap();

    assert_eq!(visible_items, 0, "RLS breach: Tenant B saw Tenant A items!");
    assert_eq!(
        visible_balances, 0,
        "RLS breach: Tenant B saw Tenant A stock!"
    );
    assert_eq!(
        visible_gls, 0,
        "RLS breach: Tenant B saw Tenant A GL entries!"
    );

    tx_b.commit().await.unwrap();
    app_pool.close().await;
}
