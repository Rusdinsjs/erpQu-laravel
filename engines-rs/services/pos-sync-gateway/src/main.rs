//! High-Throughput Offline-First Retail POS Synchronization Gateway (Axum).
//! Ingests offline store cashier receipts idempotently (`client_offline_uuid`), validates OPEN shifts,
//! isolates each receipt via PostgreSQL SAVEPOINTs, delegates FIFO/MovingAvg & ATP-respecting stock
//! deduction to `erpqu-stock-engine`, and posts Perpetual COGS GL atomically via `erpqu-gl-engine`!

use axum::{
    extract::{DefaultBodyLimit, Request, State},
    http::{header, HeaderValue, StatusCode},
    middleware::{self, Next},
    response::Response,
    routing::{get, post},
    Json, Router,
};
use chrono::{DateTime, Utc};
use erpqu_db_rls::{RlsTransaction, VerifiedTenantContext};
use erpqu_decimal::to_base_qty;
use erpqu_gl_engine::{post_accounting_voucher_in_tx, DeterminationQuery, PostVoucherCommand};
use erpqu_stock_engine::deduct_pos_stock_line_in_tx;
use rust_decimal::Decimal;
use serde::{Deserialize, Serialize};
use serde_json::{json, Value};
use sqlx::postgres::PgPoolOptions;
use sqlx::PgPool;
use std::net::SocketAddr;
use std::sync::{
    atomic::{AtomicU64, Ordering},
    Arc,
};
use std::time::Instant;
use uuid::Uuid;

#[derive(Default)]
struct PosGatewayMetrics {
    batches_total: AtomicU64,
    receipts_accepted_total: AtomicU64,
    receipts_rejected_total: AtomicU64,
    receipts_duplicate_total: AtomicU64,
    duration_ms_sum: AtomicU64,
}

#[derive(Clone)]
struct GatewayState {
    pool: PgPool,
    shared_secret: Arc<Vec<u8>>,
    metrics: Arc<PosGatewayMetrics>,
}

#[derive(Debug, Deserialize)]
struct SyncRlsHeader {
    tenant_id: Uuid,
    company_id: Uuid,
    branch_id: Uuid,
    actor_user_id: Uuid,
    request_id: String,
    hmac_signature: String,
}

#[derive(Debug, Deserialize)]
struct PosLinePayload {
    line_no: i16,
    item_id: Uuid,
    uom_id: Uuid,
    conversion_factor: Decimal,
    qty: Decimal,
    unit_price: Decimal,
    discount_amount: Decimal,
    tax_amount: Decimal,
    line_total: Decimal,
    #[serde(default)]
    batch_no: String,
}

#[derive(Debug, Deserialize)]
struct PosReceiptPayload {
    shift_id: Uuid,
    client_offline_uuid: Uuid,
    receipt_no: String,
    customer_id: Option<Uuid>,
    sold_at: DateTime<Utc>,
    subtotal: Decimal,
    discount_total: Decimal,
    tax_total: Decimal,
    grand_total: Decimal,
    payments_json: Value,
    #[serde(default)]
    is_refund: bool,
    lines: Vec<PosLinePayload>,
}

#[derive(Debug, Deserialize)]
struct PosSyncBatchRequest {
    context: SyncRlsHeader,
    warehouse_id: Option<Uuid>,
    inventory_module_enabled: bool,
    #[serde(default)]
    post_accounting_gl: bool,
    receipts: Vec<PosReceiptPayload>,
}

#[derive(Debug, Serialize)]
struct ReceiptSyncResult {
    client_offline_uuid: Uuid,
    transaction_id: Option<Uuid>,
    accepted: bool,
    duplicate_skipped: bool,
    stock_sync_status: String,
    gl_posted: bool,
    #[serde(skip_serializing_if = "Option::is_none")]
    error: Option<String>,
}

#[derive(Debug, Serialize)]
struct PosSyncBatchResponse {
    accepted_count: usize,
    rejected_count: usize,
    results: Vec<ReceiptSyncResult>,
}

async fn health() -> Json<Value> {
    Json(json!({ "service": "erpqu-pos-sync-gateway", "status": "ok" }))
}

async fn sync_batch(
    State(state): State<GatewayState>,
    Json(req): Json<PosSyncBatchRequest>,
) -> Result<Json<PosSyncBatchResponse>, (StatusCode, Json<Value>)> {
    let ctx = VerifiedTenantContext::verify_from_rpc(
        req.context.tenant_id,
        req.context.company_id,
        Some(req.context.branch_id),
        req.context.actor_user_id,
        req.context.request_id,
        &req.context.hmac_signature,
        &state.shared_secret,
    )
    .map_err(|e| {
        (
            StatusCode::FORBIDDEN,
            Json(json!({ "error": "rls_auth_failed", "message": e.to_string() })),
        )
    })?;

    let mut rls_tx = RlsTransaction::begin(&state.pool, ctx).await.map_err(|e| {
        (
            StatusCode::INTERNAL_SERVER_ERROR,
            Json(json!({ "error": "db_tx_failed", "message": e.to_string() })),
        )
    })?;

    let (costing_method, base_currency): (String, String) =
        sqlx::query_as("SELECT costing_method, base_currency FROM kernel.companies WHERE id = $1")
            .bind(rls_tx.ctx.company_id)
            .fetch_one(&mut *rls_tx.tx)
            .await
            .map_err(|e| {
                (
                    StatusCode::INTERNAL_SERVER_ERROR,
                    Json(json!({ "error": "company_lookup_failed", "message": e.to_string() })),
                )
            })?;

    let mut results = Vec::with_capacity(req.receipts.len());
    let mut accepted_count = 0usize;
    let mut rejected_count = 0usize;

    for (idx, receipt) in req.receipts.into_iter().enumerate() {
        let sp_name = format!("sp_pos_receipt_{idx}");
        sqlx::query(&format!("SAVEPOINT {sp_name}"))
            .execute(&mut *rls_tx.tx)
            .await
            .map_err(|e| {
                (
                    StatusCode::INTERNAL_SERVER_ERROR,
                    Json(json!({ "error": "savepoint_failed", "message": e.to_string() })),
                )
            })?;

        match process_single_receipt(
            &mut rls_tx,
            req.context.branch_id,
            req.warehouse_id,
            req.inventory_module_enabled,
            req.post_accounting_gl,
            &costing_method,
            &base_currency,
            receipt,
        )
        .await
        {
            Ok(res) => {
                sqlx::query(&format!("RELEASE SAVEPOINT {sp_name}"))
                    .execute(&mut *rls_tx.tx)
                    .await
                    .map_err(|e| {
                        (
                            StatusCode::INTERNAL_SERVER_ERROR,
                            Json(json!({ "error": "savepoint_release_failed", "message": e.to_string() })),
                        )
                    })?;
                accepted_count += 1;
                results.push(res);
            }
            Err((offline_uuid, err_msg)) => {
                sqlx::query(&format!("ROLLBACK TO SAVEPOINT {sp_name}"))
                    .execute(&mut *rls_tx.tx)
                    .await
                    .map_err(|e| {
                        (
                            StatusCode::INTERNAL_SERVER_ERROR,
                            Json(json!({ "error": "savepoint_rollback_failed", "message": e.to_string() })),
                        )
                    })?;
                rejected_count += 1;
                results.push(ReceiptSyncResult {
                    client_offline_uuid: offline_uuid,
                    transaction_id: None,
                    accepted: false,
                    duplicate_skipped: false,
                    stock_sync_status: "REJECTED".to_string(),
                    gl_posted: false,
                    error: Some(err_msg),
                });
            }
        }
    }

    rls_tx.commit().await.map_err(|e| {
        (
            StatusCode::INTERNAL_SERVER_ERROR,
            Json(json!({ "error": "commit_failed", "message": e.to_string() })),
        )
    })?;

    let dup_count = results.iter().filter(|r| r.duplicate_skipped).count();
    state.metrics.batches_total.fetch_add(1, Ordering::Relaxed);
    state
        .metrics
        .receipts_accepted_total
        .fetch_add(accepted_count as u64, Ordering::Relaxed);
    state
        .metrics
        .receipts_rejected_total
        .fetch_add(rejected_count as u64, Ordering::Relaxed);
    state
        .metrics
        .receipts_duplicate_total
        .fetch_add(dup_count as u64, Ordering::Relaxed);

    Ok(Json(PosSyncBatchResponse {
        accepted_count,
        rejected_count,
        results,
    }))
}

#[allow(clippy::too_many_arguments)]
async fn process_single_receipt(
    rls_tx: &mut RlsTransaction<'_>,
    branch_id: Uuid,
    warehouse_id: Option<Uuid>,
    inventory_module_enabled: bool,
    post_accounting_gl: bool,
    costing_method: &str,
    base_currency: &str,
    receipt: PosReceiptPayload,
) -> Result<ReceiptSyncResult, (Uuid, String)> {
    let offline_uuid = receipt.client_offline_uuid;

    // 1. Idempotent check on `(tenant_id, client_offline_uuid)`
    let existing: Option<(Uuid, String)> = sqlx::query_as(
        "SELECT id, stock_sync_status FROM pos.transactions WHERE tenant_id = $1 AND client_offline_uuid = $2",
    )
    .bind(rls_tx.ctx.tenant_id)
    .bind(offline_uuid)
    .fetch_optional(&mut *rls_tx.tx)
    .await
    .map_err(|e| (offline_uuid, format!("idempotency lookup failed: {e}")))?;

    if let Some((tx_id, sync_status)) = existing {
        return Ok(ReceiptSyncResult {
            client_offline_uuid: offline_uuid,
            transaction_id: Some(tx_id),
            accepted: true,
            duplicate_skipped: true,
            stock_sync_status: sync_status,
            gl_posted: false,
            error: None,
        });
    }

    // 2. Validate that target shift exists in `company_id` and is currently `OPEN`
    let shift_opt: Option<(String,)> = sqlx::query_as(
        "SELECT status FROM pos.shifts WHERE company_id = $1 AND id = $2",
    )
    .bind(rls_tx.ctx.company_id)
    .bind(receipt.shift_id)
    .fetch_optional(&mut *rls_tx.tx)
    .await
    .map_err(|e| (offline_uuid, format!("shift lookup failed: {e}")))?;

    match shift_opt {
        Some((st,)) if st == "OPEN" => {}
        Some((st,)) => {
            return Err((
                offline_uuid,
                format!("Shift {} is not OPEN (current status: {st})", receipt.shift_id),
            ));
        }
        None => {
            return Err((
                offline_uuid,
                format!("Shift {} not found in active company", receipt.shift_id),
            ));
        }
    }

    let initial_sync_status = if inventory_module_enabled && warehouse_id.is_some() && !receipt.is_refund {
        "PENDING_SYNC"
    } else {
        "NOT_APPLICABLE"
    };

    let (tx_id,): (Uuid,) = sqlx::query_as(
        r#"
        INSERT INTO pos.transactions (
            tenant_id, company_id, branch_id, shift_id, client_offline_uuid,
            receipt_no, customer_id, sold_at, subtotal, discount_total,
            tax_total, grand_total, payments_json, stock_sync_status, is_refund
        )
        VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11, $12, $13, $14, $15)
        RETURNING id
        "#,
    )
    .bind(rls_tx.ctx.tenant_id)
    .bind(rls_tx.ctx.company_id)
    .bind(branch_id)
    .bind(receipt.shift_id)
    .bind(offline_uuid)
    .bind(&receipt.receipt_no)
    .bind(receipt.customer_id)
    .bind(receipt.sold_at)
    .bind(receipt.subtotal)
    .bind(receipt.discount_total)
    .bind(receipt.tax_total)
    .bind(receipt.grand_total)
    .bind(&receipt.payments_json)
    .bind(initial_sync_status)
    .bind(receipt.is_refund)
    .fetch_one(&mut *rls_tx.tx)
    .await
    .map_err(|e| (offline_uuid, format!("insert pos.transaction failed: {e}")))?;

    let mut shortage_detected = false;
    let mut cogs_gl_lines: Vec<DeterminationQuery> = Vec::new();

    // Sort lines deterministically by `(item_id, batch_no)` before acquiring stock_balances locks (deadlock-free!)
    let mut ordered_lines = receipt.lines;
    ordered_lines.sort_by(|a, b| a.item_id.cmp(&b.item_id).then_with(|| a.batch_no.cmp(&b.batch_no)));

    for line in &ordered_lines {
        let base_qty = to_base_qty(line.qty, line.conversion_factor)
            .map_err(|e| (offline_uuid, format!("invalid UoM qty: {e}")))?;

        sqlx::query(
            r#"
            INSERT INTO pos.transaction_lines (
                tenant_id, transaction_id, line_no, item_id, uom_id,
                conversion_factor, qty, base_qty, unit_price, discount_amount, tax_amount, line_total
            )
            VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11, $12)
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(tx_id)
        .bind(line.line_no)
        .bind(line.item_id)
        .bind(line.uom_id)
        .bind(line.conversion_factor)
        .bind(line.qty)
        .bind(base_qty)
        .bind(line.unit_price)
        .bind(line.discount_amount)
        .bind(line.tax_amount)
        .bind(line.line_total)
        .execute(&mut *rls_tx.tx)
        .await
        .map_err(|e| (offline_uuid, format!("insert pos.transaction_line failed: {e}")))?;

        if !receipt.is_refund {
            if let (true, Some(wh_id)) = (inventory_module_enabled, warehouse_id) {
                let outcome = deduct_pos_stock_line_in_tx(
                    rls_tx,
                    wh_id,
                    line.item_id,
                    &line.batch_no,
                    line.uom_id,
                    line.qty,
                    base_qty,
                    costing_method,
                    receipt.sold_at,
                    tx_id,
                    &receipt.receipt_no,
                )
                .await
                .map_err(|e| (offline_uuid, format!("POS stock deduction failed: {e}")))?;

                if outcome.deducted {
                    if post_accounting_gl && outcome.cogs_amount > Decimal::ZERO {
                        cogs_gl_lines.push(DeterminationQuery {
                            event_key: "COGS".to_string(),
                            explicit_account_id: None,
                            branch_id: Some(branch_id),
                            warehouse_id: Some(wh_id),
                            item_category_id: Some(outcome.item_category_id),
                            partner_group: None,
                            payment_method: None,
                            cost_center_id: None,
                            party_type: None,
                            party_id: None,
                            currency: base_currency.to_string(),
                            exchange_rate: Decimal::ONE,
                            debit_tx: outcome.cogs_amount,
                            credit_tx: Decimal::ZERO,
                        });
                        cogs_gl_lines.push(DeterminationQuery {
                            event_key: "INVENTORY_ASSET".to_string(),
                            explicit_account_id: None,
                            branch_id: Some(branch_id),
                            warehouse_id: Some(wh_id),
                            item_category_id: Some(outcome.item_category_id),
                            partner_group: None,
                            payment_method: None,
                            cost_center_id: None,
                            party_type: None,
                            party_id: None,
                            currency: base_currency.to_string(),
                            exchange_rate: Decimal::ONE,
                            debit_tx: Decimal::ZERO,
                            credit_tx: outcome.cogs_amount,
                        });
                    }
                } else {
                    shortage_detected = true;
                }
            }
        }
    }

    // Post Perpetual COGS GL atomically inside the receipt savepoint so Sub-Ledger == GL!
    let mut did_post_gl = false;
    if post_accounting_gl && !cogs_gl_lines.is_empty() {
        let gl_cmd = PostVoucherCommand {
            voucher_doctype: "pos.transaction".to_string(),
            voucher_id: tx_id,
            voucher_no: receipt.receipt_no.clone(),
            posting_date: receipt.sold_at.date_naive(),
            idempotency_key: format!("pos-cogs-gl:{tx_id}"),
            lines: cogs_gl_lines,
        };
        post_accounting_voucher_in_tx(rls_tx, &gl_cmd)
            .await
            .map_err(|e| (offline_uuid, format!("POS perpetual COGS GL posting failed: {e}")))?;
        did_post_gl = true;
    }

    let final_status = if !inventory_module_enabled || warehouse_id.is_none() || receipt.is_refund {
        "NOT_APPLICABLE"
    } else if shortage_detected {
        "SHORTAGE_RECON_REQUIRED"
    } else {
        "STOCK_DEDUCTED"
    };

    if final_status != initial_sync_status {
        sqlx::query(
            "UPDATE pos.transactions SET stock_sync_status = $2 WHERE company_id = $3 AND id = $1",
        )
        .bind(tx_id)
        .bind(final_status)
        .bind(rls_tx.ctx.company_id)
        .execute(&mut *rls_tx.tx)
        .await
        .map_err(|e| (offline_uuid, format!("status update failed: {e}")))?;
    }

    Ok(ReceiptSyncResult {
        client_offline_uuid: offline_uuid,
        transaction_id: Some(tx_id),
        accepted: true,
        duplicate_skipped: false,
        stock_sync_status: final_status.to_string(),
        gl_posted: did_post_gl,
        error: None,
    })
}

async fn metrics(
    State(state): State<GatewayState>,
) -> (StatusCode, [(header::HeaderName, &'static str); 1], String) {
    let batches = state.metrics.batches_total.load(Ordering::Relaxed);
    let accepted = state.metrics.receipts_accepted_total.load(Ordering::Relaxed);
    let rejected = state.metrics.receipts_rejected_total.load(Ordering::Relaxed);
    let dup = state.metrics.receipts_duplicate_total.load(Ordering::Relaxed);
    let dur_ms = state.metrics.duration_ms_sum.load(Ordering::Relaxed);
    let pool_size = state.pool.size();
    let pool_idle = state.pool.num_idle();

    let body = format!(
        "# HELP erpqu_pos_sync_batches_total Total offline receipt batches ingested.\n\
         # TYPE erpqu_pos_sync_batches_total counter\n\
         erpqu_pos_sync_batches_total {batches}\n\
         # HELP erpqu_pos_receipts_accepted_total Total POS receipts accepted.\n\
         # TYPE erpqu_pos_receipts_accepted_total counter\n\
         erpqu_pos_receipts_accepted_total {accepted}\n\
         # HELP erpqu_pos_receipts_rejected_total Total POS receipts rejected.\n\
         # TYPE erpqu_pos_receipts_rejected_total counter\n\
         erpqu_pos_receipts_rejected_total {rejected}\n\
         # HELP erpqu_pos_receipts_duplicate_total Total idempotent duplicate POS receipts skipped.\n\
         # TYPE erpqu_pos_receipts_duplicate_total counter\n\
         erpqu_pos_receipts_duplicate_total {dup}\n\
         # HELP erpqu_pos_sync_duration_ms_sum Cumulative POS sync duration in milliseconds.\n\
         # TYPE erpqu_pos_sync_duration_ms_sum counter\n\
         erpqu_pos_sync_duration_ms_sum {dur_ms}\n\
         # HELP erpqu_pos_db_pool_connections Active connections in pos-sync-gateway PgPool.\n\
         # TYPE erpqu_pos_db_pool_connections gauge\n\
         erpqu_pos_db_pool_connections {pool_size}\n\
         # HELP erpqu_pos_db_pool_idle Idle connections in pos-sync-gateway PgPool.\n\
         # TYPE erpqu_pos_db_pool_idle gauge\n\
         erpqu_pos_db_pool_idle {pool_idle}\n"
    );

    (
        StatusCode::OK,
        [(header::CONTENT_TYPE, "text/plain; version=0.0.4; charset=utf-8")],
        body,
    )
}

async fn telemetry_middleware(
    State(state): State<GatewayState>,
    req: Request,
    next: Next,
) -> Response {
    let path = req.uri().path().to_string();
    let req_id = req
        .headers()
        .get("x-request-id")
        .and_then(|v| v.to_str().ok())
        .map(str::to_string);

    let started = Instant::now();
    let mut res = next.run(req).await;
    let elapsed_ms = started.elapsed().as_millis() as u64;

    if path.starts_with("/api/") {
        state
            .metrics
            .duration_ms_sum
            .fetch_add(elapsed_ms, Ordering::Relaxed);
        tracing::info!(
            request_id = req_id.as_deref().unwrap_or(""),
            path = %path,
            status = res.status().as_u16(),
            duration_ms = elapsed_ms,
            "erpqu.pos_sync"
        );
    }

    if let Some(id) = req_id {
        if let Ok(val) = HeaderValue::from_str(&id) {
            res.headers_mut().insert("x-request-id", val);
        }
    }

    res
}

#[tokio::main]
async fn main() {
    dotenvy::from_filename("../.env").ok();
    dotenvy::dotenv().ok();
    tracing_subscriber::fmt::init();

    let db_url = std::env::var("DATABASE_URL")
        .expect("CRITICAL: DATABASE_URL (erpqu_app least-privilege role) must be configured");
    let secret = std::env::var("INTERNAL_RPC_SHARED_SECRET")
        .expect("CRITICAL: INTERNAL_RPC_SHARED_SECRET must be configured");

    let port: u16 = std::env::var("POS_GATEWAY_PORT")
        .ok()
        .and_then(|v| v.parse().ok())
        .unwrap_or(8185);

    let pool = PgPoolOptions::new()
        .max_connections(32)
        .min_connections(2)
        .connect(&db_url)
        .await
        .expect("connect runtime PostgreSQL");

    let state = GatewayState {
        pool,
        shared_secret: Arc::new(secret.into_bytes()),
        metrics: Arc::new(PosGatewayMetrics::default()),
    };

    let app = Router::new()
        .route("/health", get(health))
        .route("/metrics", get(metrics))
        .route("/api/v1/pos/sync-batch", post(sync_batch))
        .layer(middleware::from_fn_with_state(
            state.clone(),
            telemetry_middleware,
        ))
        .layer(DefaultBodyLimit::max(4 * 1024 * 1024))
        .with_state(state);

    let addr = SocketAddr::from(([0, 0, 0, 0], port));
    tracing::info!("ErpQu POS Sync Gateway listening on http://{}", addr);

    let listener = tokio::net::TcpListener::bind(addr)
        .await
        .expect("bind port");
    axum::serve(listener, app).await.expect("serve pos gateway");
}
