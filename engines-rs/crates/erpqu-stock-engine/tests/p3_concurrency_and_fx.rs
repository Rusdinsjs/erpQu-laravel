//! Live PostgreSQL 17 P3 Concurrency, Cross-Tenant Fail-Closed RLS,
//! FIFO Backdated Valuation Repost, & Multi-Currency Realized FX Gain/Loss Suite.

use chrono::NaiveDate;
use erpqu_db_rls::{RlsTransaction, VerifiedTenantContext};
use erpqu_gl_engine::{post_invoice_in_tx, post_payment_in_tx};
use erpqu_stock_engine::{post_stock_document_in_tx, run_valuation_repost_in_tx};
use rust_decimal::Decimal;
use rust_decimal_macros::dec;
use sqlx::{postgres::PgPoolOptions, PgPool};
use tokio::sync::Barrier;
use std::sync::Arc;
use uuid::Uuid;

struct P3Fixture {
    ctx: VerifiedTenantContext,
    wh_id: Uuid,
    uom_pcs: Uuid,
    item_id: Uuid,
    customer_id: Uuid,
    vendor_id: Uuid,
}

async fn setup_pools() -> (PgPool, PgPool) {
    let admin_url = std::env::var("DATABASE_MIGRATE_URL").unwrap_or_else(|_| {
        "postgres://erpqu_migrator:change_me_migrator_dev_only@127.0.0.1:5437/erpqu_db".to_string()
    });
    let app_url = std::env::var("DATABASE_URL").unwrap_or_else(|_| {
        "postgres://erpqu_app:change_me_app_dev_only@127.0.0.1:5437/erpqu_db".to_string()
    });

    let admin_pool = PgPoolOptions::new()
        .max_connections(5)
        .connect(&admin_url)
        .await
        .expect("connect admin pool");
    let app_pool = PgPoolOptions::new()
        .max_connections(10)
        .connect(&app_url)
        .await
        .expect("connect app pool");

    (admin_pool, app_pool)
}

async fn seed_company(admin_pool: &PgPool, app_pool: &PgPool, costing_method: &str) -> P3Fixture {
    let tenant_id = Uuid::now_v7();
    let company_id = Uuid::now_v7();
    let branch_id = Uuid::now_v7();
    let actor_id = Uuid::now_v7();
    let slug = format!("p3-test-{}", tenant_id.simple());

    sqlx::query("INSERT INTO kernel.tenants (id, slug, name) VALUES ($1, $2, 'PT P3 Concurrency Test')")
        .bind(tenant_id)
        .bind(slug)
        .execute(admin_pool)
        .await
        .expect("insert tenant");

    sqlx::query("INSERT INTO kernel.companies (id, tenant_id, code, legal_name, costing_method) VALUES ($1, $2, 'P3C', 'PT P3 Test', $3)")
        .bind(company_id)
        .bind(tenant_id)
        .bind(costing_method)
        .execute(admin_pool)
        .await
        .expect("insert company");

    sqlx::query("INSERT INTO kernel.branches (id, tenant_id, company_id, code, name) VALUES ($1, $2, $3, 'HQ', 'Head Office')")
        .bind(branch_id)
        .bind(tenant_id)
        .bind(company_id)
        .execute(admin_pool)
        .await
        .expect("insert branch");

    sqlx::query("SELECT kernel.seed_indonesia_trading_preset($1, $2)")
        .bind(tenant_id)
        .bind(company_id)
        .execute(admin_pool)
        .await
        .expect("seed preset");

    let ctx = VerifiedTenantContext {
        tenant_id,
        company_id,
        branch_id: Some(branch_id),
        actor_user_id: actor_id,
        request_id: format!("p3-req-{}", Uuid::now_v7()),
    };

    let mut rls = RlsTransaction::begin(app_pool, ctx.clone())
        .await
        .expect("begin tx");

    let wh_id = Uuid::now_v7();
    sqlx::query("INSERT INTO inventory.warehouses (id, tenant_id, company_id, branch_id, code, name, allow_negative) VALUES ($1, $2, $3, $4, 'WH-P3', 'Gudang P3', FALSE)")
        .bind(wh_id)
        .bind(tenant_id)
        .bind(company_id)
        .bind(branch_id)
        .execute(&mut *rls.tx)
        .await
        .expect("insert warehouse");

    let cat_id = Uuid::now_v7();
    sqlx::query("INSERT INTO master.item_categories (id, tenant_id, code, name) VALUES ($1, $2, 'GEN', 'General')")
        .bind(cat_id)
        .bind(tenant_id)
        .execute(&mut *rls.tx)
        .await
        .expect("insert category");

    let uom_pcs: Uuid = sqlx::query_scalar("SELECT id FROM master.uoms WHERE code = 'PCS'")
        .fetch_one(&mut *rls.tx)
        .await
        .expect("fetch PCS");

    let item_id = Uuid::now_v7();
    sqlx::query("INSERT INTO master.items (id, tenant_id, sku, name, category_id, base_uom_id, item_type) VALUES ($1, $2, 'SKU-P3-RACE', 'Barang Uji Konkurensi', $3, $4, 'STOCK')")
        .bind(item_id)
        .bind(tenant_id)
        .bind(cat_id)
        .bind(uom_pcs)
        .execute(&mut *rls.tx)
        .await
        .expect("insert item");

    let customer_id = Uuid::now_v7();
    sqlx::query("INSERT INTO master.partners (id, tenant_id, code, name, is_customer, partner_group) VALUES ($1, $2, 'CUST-P3', 'PT Global Buyer', TRUE, 'EXPORT')")
        .bind(customer_id)
        .bind(tenant_id)
        .execute(&mut *rls.tx)
        .await
        .expect("insert customer");

    let vendor_id = Uuid::now_v7();
    sqlx::query("INSERT INTO master.partners (id, tenant_id, code, name, is_vendor, partner_group) VALUES ($1, $2, 'VEND-P3', 'Global Supplier Ltd', TRUE, 'IMPORT')")
        .bind(vendor_id)
        .bind(tenant_id)
        .execute(&mut *rls.tx)
        .await
        .expect("insert vendor");

    rls.commit().await.expect("commit fixture");

    P3Fixture {
        ctx,
        wh_id,
        uom_pcs,
        item_id,
        customer_id,
        vendor_id,
    }
}

struct StockDocSpec<'a> {
    doc_type: &'a str,
    doc_no: &'a str,
    posting_date: NaiveDate,
    src_wh: Option<Uuid>,
    tgt_wh: Option<Uuid>,
    qty: Decimal,
    unit_cost: Decimal,
}

async fn insert_stock_doc(app_pool: &PgPool, f: &P3Fixture, spec: StockDocSpec<'_>) -> Uuid {
    let doc_id = Uuid::now_v7();
    let mut rls = RlsTransaction::begin(app_pool, f.ctx.clone())
        .await
        .expect("begin insert doc");

    sqlx::query(
        r#"
        INSERT INTO inventory.stock_documents (
            id, tenant_id, company_id, branch_id, doc_no, doc_type, status, posting_date,
            source_warehouse_id, target_warehouse_id, created_by
        )
        VALUES ($1, $2, $3, $4, $5, $6, 'SUBMITTED', $7, $8, $9, $10)
        "#,
    )
    .bind(doc_id)
    .bind(f.ctx.tenant_id)
    .bind(f.ctx.company_id)
    .bind(f.ctx.branch_id.unwrap())
    .bind(spec.doc_no)
    .bind(spec.doc_type)
    .bind(spec.posting_date)
    .bind(spec.src_wh)
    .bind(spec.tgt_wh)
    .bind(f.ctx.actor_user_id)
    .execute(&mut *rls.tx)
    .await
    .expect("insert stock doc");

    sqlx::query(
        r#"
        INSERT INTO inventory.stock_document_lines (
            tenant_id, document_id, line_no, item_id, uom_id, conversion_factor,
            qty, base_qty, unit_cost, batch_no
        )
        VALUES ($1, $2, 1, $3, $4, 1, $5, $5, $6, '')
        "#,
    )
    .bind(f.ctx.tenant_id)
    .bind(doc_id)
    .bind(f.item_id)
    .bind(f.uom_pcs)
    .bind(spec.qty)
    .bind(spec.unit_cost)
    .execute(&mut *rls.tx)
    .await
    .expect("insert stock line");

    rls.commit().await.expect("commit doc");
    doc_id
}

#[tokio::test]
async fn test_p3_concurrent_delivery_contention_and_cross_tenant_rls_isolation() {
    let (admin_pool, app_pool) = setup_pools().await;
    let tenant_a = seed_company(&admin_pool, &app_pool, "MOVING_AVG").await;
    let tenant_b = seed_company(&admin_pool, &app_pool, "MOVING_AVG").await;

    let d1 = NaiveDate::from_ymd_opt(2026, 7, 1).unwrap();
    let d2 = NaiveDate::from_ymd_opt(2026, 7, 2).unwrap();

    // 1. Seed exactly 10 units @ Rp 50,000 into Tenant A warehouse
    let gr_id = insert_stock_doc(
        &app_pool,
        &tenant_a,
        StockDocSpec {
            doc_type: "GOODS_RECEIPT",
            doc_no: "GR/P3/001",
            posting_date: d1,
            src_wh: None,
            tgt_wh: Some(tenant_a.wh_id),
            qty: dec!(10),
            unit_cost: dec!(50000),
        },
    )
    .await;
    let mut tx_gr = RlsTransaction::begin(&app_pool, tenant_a.ctx.clone())
        .await
        .unwrap();
    post_stock_document_in_tx(&mut tx_gr, gr_id, "p3-gr-1", true)
        .await
        .expect("post opening GR");
    tx_gr.commit().await.unwrap();

    // 2. Create TWO Delivery Orders each demanding 8 units (total 16 > 10 available!)
    let do_1 = insert_stock_doc(
        &app_pool,
        &tenant_a,
        StockDocSpec {
            doc_type: "DELIVERY_ORDER",
            doc_no: "DO/P3/RACE-1",
            posting_date: d2,
            src_wh: Some(tenant_a.wh_id),
            tgt_wh: None,
            qty: dec!(8),
            unit_cost: Decimal::ZERO,
        },
    )
    .await;
    let do_2 = insert_stock_doc(
        &app_pool,
        &tenant_a,
        StockDocSpec {
            doc_type: "DELIVERY_ORDER",
            doc_no: "DO/P3/RACE-2",
            posting_date: d2,
            src_wh: Some(tenant_a.wh_id),
            tgt_wh: None,
            qty: dec!(8),
            unit_cost: Decimal::ZERO,
        },
    )
    .await;

    // 3. Race BOTH deliveries concurrently against the exact same (warehouse, item) lock!
    let barrier = Arc::new(Barrier::new(2));

    let pool1 = app_pool.clone();
    let ctx1 = tenant_a.ctx.clone();
    let b1 = barrier.clone();
    let h1 = tokio::spawn(async move {
        b1.wait().await;
        let mut rls = RlsTransaction::begin(&pool1, ctx1).await.unwrap();
        let res = post_stock_document_in_tx(&mut rls, do_1, "p3-race-do-1", true).await;
        if res.is_ok() {
            rls.commit().await.unwrap();
        }
        res
    });

    let pool2 = app_pool.clone();
    let ctx2 = tenant_a.ctx.clone();
    let b2 = barrier.clone();
    let h2 = tokio::spawn(async move {
        b2.wait().await;
        let mut rls = RlsTransaction::begin(&pool2, ctx2).await.unwrap();
        let res = post_stock_document_in_tx(&mut rls, do_2, "p3-race-do-2", true).await;
        if res.is_ok() {
            rls.commit().await.unwrap();
        }
        res
    });

    let (r1, r2) = tokio::join!(h1, h2);
    let o1 = r1.unwrap();
    let o2 = r2.unwrap();

    // Deterministic FOR UPDATE lock ordering guarantees EXACTLY 1 winner & 1 loser!
    assert_ne!(
        o1.is_ok(),
        o2.is_ok(),
        "Expected exactly 1 concurrent DO to succeed and 1 to fail with InsufficientStock; got o1={o1:?}, o2={o2:?}"
    );

    // 4. Verify stock never went negative (exact qty_on_hand = 2, value = 100,000 == GL Inventory Asset)
    let mut tx_chk = RlsTransaction::begin(&app_pool, tenant_a.ctx.clone())
        .await
        .unwrap();
    let (qty_on_hand, stock_value): (Decimal, Decimal) = sqlx::query_as(
        "SELECT qty_on_hand, stock_value FROM inventory.stock_balances WHERE company_id = $1 AND warehouse_id = $2 AND item_id = $3",
    )
    .bind(tenant_a.ctx.company_id)
    .bind(tenant_a.wh_id)
    .bind(tenant_a.item_id)
    .fetch_one(&mut *tx_chk.tx)
    .await
    .unwrap();
    assert_eq!(qty_on_hand, dec!(2));
    assert_eq!(stock_value, dec!(100000));

    let gl_inv_bal: Decimal = sqlx::query_scalar(
        r#"
        SELECT COALESCE(SUM(gl.debit - gl.credit), 0)
        FROM accounting.gl_entries gl
        JOIN accounting.chart_of_accounts c ON c.id = gl.account_id
        WHERE gl.company_id = $1 AND c.account_role = 'INVENTORY_ASSET'
        "#,
    )
    .bind(tenant_a.ctx.company_id)
    .fetch_one(&mut *tx_chk.tx)
    .await
    .unwrap();
    assert_eq!(
        gl_inv_bal, stock_value,
        "Concurrent race must preserve 0.00 variance between Stock Sub-Ledger and GL"
    );
    tx_chk.commit().await.unwrap();

    // 5. Cross-Tenant Fail-Closed RLS Negative Probe: Tenant B cannot see or post Tenant A's document!
    let mut tx_b = RlsTransaction::begin(&app_pool, tenant_b.ctx.clone())
        .await
        .unwrap();
    let leaked_count: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM inventory.stock_documents WHERE id = $1",
    )
    .bind(gr_id)
    .fetch_one(&mut *tx_b.tx)
    .await
    .unwrap();
    assert_eq!(leaked_count, 0, "Fail-closed RLS must hide Tenant A docs from Tenant B");

    let cross_post = post_stock_document_in_tx(&mut tx_b, do_1, "p3-cross-probe", true).await;
    assert!(
        cross_post.is_err(),
        "Tenant B must NEVER be able to post Tenant A's document"
    );
}

#[tokio::test]
async fn test_p3_fifo_backdated_receipt_repost_zero_gl_variance_and_multi_currency_fx() {
    let (admin_pool, app_pool) = setup_pools().await;
    let f = seed_company(&admin_pool, &app_pool, "FIFO").await;

    // ------------------------------------------------------------------------
    // PART A: FIFO Backdated Receipt Repost -> Append-Only SLE + COGS Adj GL + Zero Variance
    // ------------------------------------------------------------------------
    let d_day2 = NaiveDate::from_ymd_opt(2026, 6, 5).unwrap();
    let d_day3 = NaiveDate::from_ymd_opt(2026, 6, 8).unwrap();
    let d_day1_backdated = NaiveDate::from_ymd_opt(2026, 6, 2).unwrap();

    // Day 2: Receive 10 @ Rp 100,000
    let gr_day2 = insert_stock_doc(
        &app_pool,
        &f,
        StockDocSpec {
            doc_type: "GOODS_RECEIPT",
            doc_no: "GR/FIFO/D2",
            posting_date: d_day2,
            src_wh: None,
            tgt_wh: Some(f.wh_id),
            qty: dec!(10),
            unit_cost: dec!(100000),
        },
    )
    .await;
    let mut tx = RlsTransaction::begin(&app_pool, f.ctx.clone()).await.unwrap();
    post_stock_document_in_tx(&mut tx, gr_day2, "p3-fifo-gr-d2", true)
        .await
        .unwrap();
    tx.commit().await.unwrap();

    // Day 3: Deliver 5 -> consumes from Day 2 layer @ Rp 100,000 (initial COGS = Rp 500,000)
    let do_day3 = insert_stock_doc(
        &app_pool,
        &f,
        StockDocSpec {
            doc_type: "DELIVERY_ORDER",
            doc_no: "DO/FIFO/D3",
            posting_date: d_day3,
            src_wh: Some(f.wh_id),
            tgt_wh: None,
            qty: dec!(5),
            unit_cost: Decimal::ZERO,
        },
    )
    .await;
    let mut tx = RlsTransaction::begin(&app_pool, f.ctx.clone()).await.unwrap();
    post_stock_document_in_tx(&mut tx, do_day3, "p3-fifo-do-d3", true)
        .await
        .unwrap();
    tx.commit().await.unwrap();

    // Day 1 (BACKDATED!): Receive 10 @ Rp 60,000 -> queues valuation_repost_queue!
    let gr_day1 = insert_stock_doc(
        &app_pool,
        &f,
        StockDocSpec {
            doc_type: "GOODS_RECEIPT",
            doc_no: "GR/FIFO/D1-BACKDATED",
            posting_date: d_day1_backdated,
            src_wh: None,
            tgt_wh: Some(f.wh_id),
            qty: dec!(10),
            unit_cost: dec!(60000),
        },
    )
    .await;
    let mut tx = RlsTransaction::begin(&app_pool, f.ctx.clone()).await.unwrap();
    post_stock_document_in_tx(&mut tx, gr_day1, "p3-fifo-gr-d1", true)
        .await
        .unwrap();
    tx.commit().await.unwrap();

    // Run Rust Backdated FIFO Repost with COGS Adjustment GL enabled!
    let mut tx = RlsTransaction::begin(&app_pool, f.ctx.clone()).await.unwrap();
    let (processed, adj_rows) = run_valuation_repost_in_tx(&mut tx, 25, true)
        .await
        .expect("run FIFO backdated valuation repost");
    assert!(processed >= 1, "expected repost queue item to be processed");
    assert!(adj_rows >= 1, "expected append-only SLE adjustment row(s)");

    // Under true FIFO: Day 1 (10@60k = 600k) + Day 2 (10@100k = 1,000k) - Day 3 (5@60k = 300k) = 1,300,000!
    let stock_val: Decimal = sqlx::query_scalar(
        "SELECT stock_value FROM inventory.stock_balances WHERE company_id = $1 AND warehouse_id = $2 AND item_id = $3",
    )
    .bind(f.ctx.company_id)
    .bind(f.wh_id)
    .bind(f.item_id)
    .fetch_one(&mut *tx.tx)
    .await
    .unwrap();
    assert_eq!(stock_val, dec!(1300000), "FIFO backdated stock_value must equal 5@60k + 10@100k = 1,300,000");

    let gl_inv_val: Decimal = sqlx::query_scalar(
        r#"
        SELECT COALESCE(SUM(gl.debit - gl.credit), 0)
        FROM accounting.gl_entries gl
        JOIN accounting.chart_of_accounts c ON c.id = gl.account_id
        WHERE gl.company_id = $1 AND c.account_role = 'INVENTORY_ASSET'
        "#,
    )
    .bind(f.ctx.company_id)
    .fetch_one(&mut *tx.tx)
    .await
    .unwrap();
    assert_eq!(
        gl_inv_val, stock_val,
        "FIFO Backdated Repost must yield ZERO variance between Stock Sub-Ledger and GL Inventory Asset"
    );
    tx.commit().await.unwrap();

    // ------------------------------------------------------------------------
    // PART B: Multi-Currency AR USD 100 (@15,500) + Payment (@16,000) -> Realized FX Gain 50,000
    // ------------------------------------------------------------------------
    let mut tx = RlsTransaction::begin(&app_pool, f.ctx.clone()).await.unwrap();
    let inv_ar = Uuid::now_v7();
    sqlx::query(
        r#"
        INSERT INTO invoicing.invoices (
            id, tenant_id, company_id, branch_id, invoice_no, invoice_direction, invoice_kind,
            partner_id, invoice_date, due_date, status, currency, exchange_rate,
            subtotal, discount_total, tax_total, grand_total, outstanding_amount, created_by
        )
        VALUES ($1, $2, $3, $4, 'INV/USD/001', 'AR_SALES', 'INVOICE', $5, '2026-06-10', '2026-07-10',
                'DRAFT', 'USD', 15500, 100, 0, 0, 100, 100, $6)
        "#,
    )
    .bind(inv_ar)
    .bind(f.ctx.tenant_id)
    .bind(f.ctx.company_id)
    .bind(f.ctx.branch_id.unwrap())
    .bind(f.customer_id)
    .bind(f.ctx.actor_user_id)
    .execute(&mut *tx.tx)
    .await
    .unwrap();

    post_invoice_in_tx(&mut tx, inv_ar, "p3-fx-ar-inv", true, true)
        .await
        .expect("post USD AR invoice");

    let pay_ar = Uuid::now_v7();
    sqlx::query(
        r#"
        INSERT INTO invoicing.payment_entries (
            id, tenant_id, company_id, branch_id, payment_no, payment_type, partner_id,
            payment_method, payment_date, currency, exchange_rate, amount, unallocated_amount, status
        )
        VALUES ($1, $2, $3, $4, 'PAY/USD/AR1', 'RECEIVE_AR', $5, 'BANK_TRANSFER', '2026-06-20',
                'USD', 16000, 100, 0, 'DRAFT')
        "#,
    )
    .bind(pay_ar)
    .bind(f.ctx.tenant_id)
    .bind(f.ctx.company_id)
    .bind(f.ctx.branch_id.unwrap())
    .bind(f.customer_id)
    .execute(&mut *tx.tx)
    .await
    .unwrap();

    sqlx::query("INSERT INTO invoicing.payment_allocations (tenant_id, payment_id, invoice_id, allocated_amount) VALUES ($1, $2, $3, 100)")
        .bind(f.ctx.tenant_id)
        .bind(pay_ar)
        .bind(inv_ar)
        .execute(&mut *tx.tx)
        .await
        .unwrap();

    post_payment_in_tx(&mut tx, pay_ar, "p3-fx-ar-pay", true)
        .await
        .expect("post USD AR payment with FX gain");

    // ------------------------------------------------------------------------
    // PART C: Multi-Currency AP USD 100 (@16,000) + Payment (@15,500) -> Realized FX Gain 50,000
    // ------------------------------------------------------------------------
    let inv_ap = Uuid::now_v7();
    sqlx::query(
        r#"
        INSERT INTO invoicing.invoices (
            id, tenant_id, company_id, branch_id, invoice_no, invoice_direction, invoice_kind,
            partner_id, invoice_date, due_date, status, currency, exchange_rate,
            subtotal, discount_total, tax_total, grand_total, outstanding_amount, created_by
        )
        VALUES ($1, $2, $3, $4, 'BILL/USD/001', 'AP_PURCHASE', 'INVOICE', $5, '2026-06-10', '2026-07-10',
                'DRAFT', 'USD', 16000, 100, 0, 0, 100, 100, $6)
        "#,
    )
    .bind(inv_ap)
    .bind(f.ctx.tenant_id)
    .bind(f.ctx.company_id)
    .bind(f.ctx.branch_id.unwrap())
    .bind(f.vendor_id)
    .bind(f.ctx.actor_user_id)
    .execute(&mut *tx.tx)
    .await
    .unwrap();

    post_invoice_in_tx(&mut tx, inv_ap, "p3-fx-ap-bill", true, false)
        .await
        .expect("post USD AP bill");

    let pay_ap = Uuid::now_v7();
    sqlx::query(
        r#"
        INSERT INTO invoicing.payment_entries (
            id, tenant_id, company_id, branch_id, payment_no, payment_type, partner_id,
            payment_method, payment_date, currency, exchange_rate, amount, unallocated_amount, status
        )
        VALUES ($1, $2, $3, $4, 'PAY/USD/AP1', 'PAY_AP', $5, 'BANK_TRANSFER', '2026-06-20',
                'USD', 15500, 100, 0, 'DRAFT')
        "#,
    )
    .bind(pay_ap)
    .bind(f.ctx.tenant_id)
    .bind(f.ctx.company_id)
    .bind(f.ctx.branch_id.unwrap())
    .bind(f.vendor_id)
    .execute(&mut *tx.tx)
    .await
    .unwrap();

    sqlx::query("INSERT INTO invoicing.payment_allocations (tenant_id, payment_id, invoice_id, allocated_amount) VALUES ($1, $2, $3, 100)")
        .bind(f.ctx.tenant_id)
        .bind(pay_ap)
        .bind(inv_ap)
        .execute(&mut *tx.tx)
        .await
        .unwrap();

    post_payment_in_tx(&mut tx, pay_ap, "p3-fx-ap-pay", true)
        .await
        .expect("post USD AP payment with FX gain");

    // Verify AR GL Control == 0, AP GL Control == 0, Realized FX Gain == 100,000 (Credit), and TB Balanced!
    let ar_gl: Decimal = sqlx::query_scalar(
        "SELECT COALESCE(SUM(gl.debit - gl.credit), 0) FROM accounting.gl_entries gl JOIN accounting.chart_of_accounts c ON c.id = gl.account_id WHERE gl.company_id = $1 AND c.account_role = 'RECEIVABLE'",
    )
    .bind(f.ctx.company_id)
    .fetch_one(&mut *tx.tx)
    .await
    .unwrap();
    assert_eq!(ar_gl, Decimal::ZERO, "AR GL Control must be exactly 0 after FX-adjusted payment");

    let ap_gl: Decimal = sqlx::query_scalar(
        "SELECT COALESCE(SUM(gl.credit - gl.debit), 0) FROM accounting.gl_entries gl JOIN accounting.chart_of_accounts c ON c.id = gl.account_id WHERE gl.company_id = $1 AND c.account_role = 'PAYABLE'",
    )
    .bind(f.ctx.company_id)
    .fetch_one(&mut *tx.tx)
    .await
    .unwrap();
    assert_eq!(ap_gl, Decimal::ZERO, "AP GL Control must be exactly 0 after FX-adjusted payment");

    let fx_net_credit: Decimal = sqlx::query_scalar(
        "SELECT COALESCE(SUM(gl.credit - gl.debit), 0) FROM accounting.gl_entries gl JOIN accounting.chart_of_accounts c ON c.id = gl.account_id WHERE gl.company_id = $1 AND c.code = '710100'",
    )
    .bind(f.ctx.company_id)
    .fetch_one(&mut *tx.tx)
    .await
    .unwrap();
    assert_eq!(fx_net_credit, dec!(100000), "Expected combined Realized FX Gain of Rp 100,000 (50k AR + 50k AP)");

    let (tot_debit, tot_credit): (Decimal, Decimal) = sqlx::query_as(
        "SELECT COALESCE(SUM(debit), 0), COALESCE(SUM(credit), 0) FROM accounting.gl_entries WHERE company_id = $1",
    )
    .bind(f.ctx.company_id)
    .fetch_one(&mut *tx.tx)
    .await
    .unwrap();
    assert_eq!(tot_debit, tot_credit, "Overall Trial Balance must remain 100% balanced");

    tx.commit().await.unwrap();
}
