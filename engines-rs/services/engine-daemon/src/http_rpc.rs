//! Internal High-Speed HTTP JSON-RPC Transport for Laravel 12 / FrankenPHP.
//! Canonical Laravel <-> Rust transport synchronized 1:1 with `contracts/proto/*.proto`.

use axum::{
    extract::{DefaultBodyLimit, Request, State},
    http::{header, HeaderValue, StatusCode},
    middleware::{self, Next},
    response::Response,
    routing::{get, post},
    Json, Router,
};
use chrono::NaiveDate;
use erpqu_db_rls::{RlsTransaction, VerifiedTenantContext};
use erpqu_gl_engine::{
    backfill_invoicing_history_in_tx, post_accounting_voucher_in_tx, post_invoice_in_tx,
    post_payment_in_tx, reverse_accounting_voucher_in_tx, DeterminationQuery,
    DocumentGlPostingSummary, GlPostingOutput, PostVoucherCommand,
};
use erpqu_p2p_matcher::{
    validate_purchase_match_in_tx, MatchPolicy, MatchReport, PurchaseMatchCommand,
};
use erpqu_stock_engine::{
    fulfill_atp_reservation_in_tx, post_landed_cost_in_tx, post_stock_document_in_tx,
    release_atp_reservation_in_tx, reserve_atp_stock_in_tx, reverse_stock_document_in_tx,
    run_valuation_repost_in_tx, AtpLineInput, AtpReservationOutcome, LandedCostPostingSummary,
    StockPostingSummary,
};
use crate::outbox_relay::{relay_tenant_outbox_batch, OutboxRelaySummary};
use rust_decimal::Decimal;
use serde::{Deserialize, Serialize};
use serde_json::{json, Value};
use sqlx::PgPool;
use std::sync::{
    atomic::{AtomicU64, Ordering},
    Arc,
};
use std::time::Instant;
use tokio::sync::mpsc;
use uuid::Uuid;

#[derive(Default)]
pub struct RpcMetrics {
    pub requests_total: AtomicU64,
    pub requests_error_total: AtomicU64,
    pub duration_ms_sum: AtomicU64,
    pub outbox_published_total: AtomicU64,
    pub outbox_failed_total: AtomicU64,
}

#[derive(Clone)]
pub struct HttpRpcState {
    pub pool: PgPool,
    pub shared_secret: Arc<Vec<u8>>,
    pub nats_url: Arc<String>,
    pub outbox_notifier: mpsc::UnboundedSender<VerifiedTenantContext>,
    pub metrics: Arc<RpcMetrics>,
}

type ApiError = (StatusCode, Json<Value>);

fn err_response(code: StatusCode, error_key: &str, msg: impl ToString) -> ApiError {
    (
        code,
        Json(json!({
            "success": false,
            "error": error_key,
            "message": msg.to_string(),
        })),
    )
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct RpcRlsContext {
    pub tenant_id: Uuid,
    pub company_id: Uuid,
    pub branch_id: Option<Uuid>,
    pub actor_user_id: Uuid,
    pub request_id: String,
    pub hmac_signature: String,
}

impl RpcRlsContext {
    fn verify(&self, secret: &[u8]) -> Result<VerifiedTenantContext, ApiError> {
        VerifiedTenantContext::verify_from_rpc(
            self.tenant_id,
            self.company_id,
            self.branch_id,
            self.actor_user_id,
            self.request_id.clone(),
            &self.hmac_signature,
            secret,
        )
        .map_err(|e| err_response(StatusCode::FORBIDDEN, "rls_hmac_invalid", e))
    }
}

#[derive(Debug, Deserialize)]
pub struct HttpPostStockRequest {
    pub context: RpcRlsContext,
    pub stock_document_id: Uuid,
    pub idempotency_key: String,
    pub post_accounting_gl: bool,
}

#[derive(Debug, Deserialize)]
pub struct HttpReverseStockRequest {
    pub context: RpcRlsContext,
    pub stock_document_id: Uuid,
    pub reversal_date: NaiveDate,
    pub idempotency_key: String,
    pub reverse_accounting_gl: bool,
}

#[derive(Debug, Deserialize)]
pub struct HttpReserveAtpRequest {
    pub context: RpcRlsContext,
    pub source_doctype: String,
    pub source_id: Uuid,
    pub lines: Vec<AtpLineInput>,
}

#[derive(Debug, Deserialize)]
pub struct HttpFulfillAtpRequest {
    pub context: RpcRlsContext,
    pub source_doctype: String,
    pub source_id: Uuid,
    pub delivered_lines: Vec<AtpLineInput>,
}

#[derive(Debug, Deserialize)]
pub struct HttpReleaseAtpRequest {
    pub context: RpcRlsContext,
    pub source_doctype: String,
    pub source_id: Uuid,
}

#[derive(Debug, Deserialize)]
pub struct HttpRepostRequest {
    pub context: RpcRlsContext,
    pub max_queue_items: u32,
    #[serde(default)]
    pub post_cogs_adjustment_gl: bool,
}

#[derive(Debug, Deserialize)]
pub struct HttpPostLandedCostRequest {
    pub context: RpcRlsContext,
    pub voucher_id: Uuid,
    pub idempotency_key: String,
    pub post_accounting_gl: bool,
}

#[derive(Debug, Deserialize)]
pub struct HttpPostGlRequest {
    pub context: RpcRlsContext,
    pub command: PostVoucherCommand,
}

#[derive(Debug, Deserialize)]
pub struct HttpPostInvoiceRequest {
    pub context: RpcRlsContext,
    pub invoice_id: Uuid,
    pub idempotency_key: String,
    pub post_accounting_gl: bool,
    #[serde(default)]
    pub inventory_module_enabled: bool,
}

#[derive(Debug, Deserialize)]
pub struct HttpPostPaymentRequest {
    pub context: RpcRlsContext,
    pub payment_id: Uuid,
    pub idempotency_key: String,
    pub post_accounting_gl: bool,
}

#[derive(Debug, Deserialize)]
pub struct HttpReverseGlRequest {
    pub context: RpcRlsContext,
    pub voucher_doctype: String,
    pub voucher_id: Uuid,
    pub reversal_date: NaiveDate,
    pub idempotency_key: String,
}

#[derive(Debug, Deserialize)]
pub struct HttpBackfillRequest {
    pub context: RpcRlsContext,
    pub from_date: NaiveDate,
    pub to_date: NaiveDate,
    pub dry_run: bool,
    #[serde(default)]
    pub inventory_module_enabled: bool,
}

#[derive(Debug, Deserialize)]
pub struct HttpMatchRequest {
    pub context: RpcRlsContext,
    pub invoice_id: Uuid,
    pub purchase_order_id: Uuid,
    pub require_goods_receipt: bool,
    pub qty_tolerance_pct: Decimal,
    pub price_tolerance_pct: Decimal,
    pub submitter_id: Option<Uuid>,
    pub approver_id: Option<Uuid>,
}

async fn health() -> Json<Value> {
    Json(json!({ "service": "erpqu-engine-daemon-rpc", "status": "ok" }))
}

async fn rpc_post_stock(
    State(state): State<HttpRpcState>,
    Json(req): Json<HttpPostStockRequest>,
) -> Result<Json<StockPostingSummary>, ApiError> {
    let ctx = req.context.verify(&state.shared_secret)?;
    let mut rls_tx = RlsTransaction::begin(&state.pool, ctx.clone())
        .await
        .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_begin_failed", e))?;

    let summary = post_stock_document_in_tx(
        &mut rls_tx,
        req.stock_document_id,
        &req.idempotency_key,
        req.post_accounting_gl,
    )
    .await
    .map_err(|e| err_response(StatusCode::UNPROCESSABLE_ENTITY, "stock_posting_failed", e))?;

    rls_tx
        .commit()
        .await
        .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_commit_failed", e))?;

    let _ = state.outbox_notifier.send(ctx);
    Ok(Json(summary))
}

async fn rpc_reverse_stock(
    State(state): State<HttpRpcState>,
    Json(req): Json<HttpReverseStockRequest>,
) -> Result<Json<StockPostingSummary>, ApiError> {
    let ctx = req.context.verify(&state.shared_secret)?;
    let mut rls_tx = RlsTransaction::begin(&state.pool, ctx.clone())
        .await
        .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_begin_failed", e))?;

    let summary = reverse_stock_document_in_tx(
        &mut rls_tx,
        req.stock_document_id,
        req.reversal_date,
        &req.idempotency_key,
        req.reverse_accounting_gl,
    )
    .await
    .map_err(|e| err_response(StatusCode::UNPROCESSABLE_ENTITY, "stock_reversal_failed", e))?;

    rls_tx
        .commit()
        .await
        .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_commit_failed", e))?;

    let _ = state.outbox_notifier.send(ctx);
    Ok(Json(summary))
}

async fn rpc_reserve_atp(
    State(state): State<HttpRpcState>,
    Json(req): Json<HttpReserveAtpRequest>,
) -> Result<Json<AtpReservationOutcome>, ApiError> {
    let ctx = req.context.verify(&state.shared_secret)?;
    let mut rls_tx = RlsTransaction::begin(&state.pool, ctx)
        .await
        .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_begin_failed", e))?;

    let outcome =
        reserve_atp_stock_in_tx(&mut rls_tx, &req.source_doctype, req.source_id, req.lines)
            .await
            .map_err(|e| err_response(StatusCode::UNPROCESSABLE_ENTITY, "atp_reserve_failed", e))?;

    if outcome.reserved {
        rls_tx
            .commit()
            .await
            .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_commit_failed", e))?;
    }

    Ok(Json(outcome))
}

async fn rpc_fulfill_atp(
    State(state): State<HttpRpcState>,
    Json(req): Json<HttpFulfillAtpRequest>,
) -> Result<Json<Value>, ApiError> {
    let ctx = req.context.verify(&state.shared_secret)?;
    let mut rls_tx = RlsTransaction::begin(&state.pool, ctx)
        .await
        .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_begin_failed", e))?;

    let count = fulfill_atp_reservation_in_tx(
        &mut rls_tx,
        &req.source_doctype,
        req.source_id,
        req.delivered_lines,
    )
    .await
    .map_err(|e| err_response(StatusCode::UNPROCESSABLE_ENTITY, "atp_fulfill_failed", e))?;

    rls_tx
        .commit()
        .await
        .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_commit_failed", e))?;

    Ok(Json(json!({
        "fulfilled": count > 0,
        "updated_line_count": count,
    })))
}

async fn rpc_release_atp(
    State(state): State<HttpRpcState>,
    Json(req): Json<HttpReleaseAtpRequest>,
) -> Result<Json<Value>, ApiError> {
    let ctx = req.context.verify(&state.shared_secret)?;
    let mut rls_tx = RlsTransaction::begin(&state.pool, ctx)
        .await
        .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_begin_failed", e))?;

    let count = release_atp_reservation_in_tx(&mut rls_tx, &req.source_doctype, req.source_id)
        .await
        .map_err(|e| err_response(StatusCode::UNPROCESSABLE_ENTITY, "atp_release_failed", e))?;

    rls_tx
        .commit()
        .await
        .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_commit_failed", e))?;

    Ok(Json(
        json!({ "released": count > 0, "released_line_count": count }),
    ))
}

async fn rpc_run_repost(
    State(state): State<HttpRpcState>,
    Json(req): Json<HttpRepostRequest>,
) -> Result<Json<Value>, ApiError> {
    let ctx = req.context.verify(&state.shared_secret)?;
    let mut rls_tx = RlsTransaction::begin(&state.pool, ctx)
        .await
        .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_begin_failed", e))?;

    let (items, rows) = run_valuation_repost_in_tx(
        &mut rls_tx,
        req.max_queue_items.max(1),
        req.post_cogs_adjustment_gl,
    )
    .await
    .map_err(|e| err_response(StatusCode::UNPROCESSABLE_ENTITY, "repost_failed", e))?;

    rls_tx
        .commit()
        .await
        .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_commit_failed", e))?;

    Ok(Json(json!({
        "processed_items": items,
        "recalculated_ledger_rows": rows,
    })))
}

async fn rpc_post_landed_cost(
    State(state): State<HttpRpcState>,
    Json(req): Json<HttpPostLandedCostRequest>,
) -> Result<Json<LandedCostPostingSummary>, ApiError> {
    let ctx = req.context.verify(&state.shared_secret)?;
    let mut rls_tx = RlsTransaction::begin(&state.pool, ctx.clone())
        .await
        .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_begin_failed", e))?;

    let summary = post_landed_cost_in_tx(
        &mut rls_tx,
        req.voucher_id,
        &req.idempotency_key,
        req.post_accounting_gl,
    )
    .await
    .map_err(|e| err_response(StatusCode::UNPROCESSABLE_ENTITY, "landed_cost_failed", e))?;

    rls_tx
        .commit()
        .await
        .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_commit_failed", e))?;

    let _ = state.outbox_notifier.send(ctx);
    Ok(Json(summary))
}

async fn rpc_post_gl(
    State(state): State<HttpRpcState>,
    Json(req): Json<HttpPostGlRequest>,
) -> Result<Json<GlPostingOutput>, ApiError> {
    let ctx = req.context.verify(&state.shared_secret)?;
    let mut rls_tx = RlsTransaction::begin(&state.pool, ctx.clone())
        .await
        .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_begin_failed", e))?;

    let _: Option<DeterminationQuery> = None;

    let out = post_accounting_voucher_in_tx(&mut rls_tx, &req.command)
        .await
        .map_err(|e| err_response(StatusCode::UNPROCESSABLE_ENTITY, "gl_posting_failed", e))?;

    rls_tx
        .commit()
        .await
        .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_commit_failed", e))?;

    let _ = state.outbox_notifier.send(ctx);
    Ok(Json(out))
}

async fn rpc_post_invoice(
    State(state): State<HttpRpcState>,
    Json(req): Json<HttpPostInvoiceRequest>,
) -> Result<Json<DocumentGlPostingSummary>, ApiError> {
    let ctx = req.context.verify(&state.shared_secret)?;
    let mut rls_tx = RlsTransaction::begin(&state.pool, ctx.clone())
        .await
        .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_begin_failed", e))?;

    let out = post_invoice_in_tx(
        &mut rls_tx,
        req.invoice_id,
        &req.idempotency_key,
        req.post_accounting_gl,
        req.inventory_module_enabled,
    )
    .await
    .map_err(|e| err_response(StatusCode::UNPROCESSABLE_ENTITY, "invoice_posting_failed", e))?;

    rls_tx
        .commit()
        .await
        .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_commit_failed", e))?;

    let _ = state.outbox_notifier.send(ctx);
    Ok(Json(out))
}

async fn rpc_post_payment(
    State(state): State<HttpRpcState>,
    Json(req): Json<HttpPostPaymentRequest>,
) -> Result<Json<DocumentGlPostingSummary>, ApiError> {
    let ctx = req.context.verify(&state.shared_secret)?;
    let mut rls_tx = RlsTransaction::begin(&state.pool, ctx.clone())
        .await
        .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_begin_failed", e))?;

    let out = post_payment_in_tx(
        &mut rls_tx,
        req.payment_id,
        &req.idempotency_key,
        req.post_accounting_gl,
    )
    .await
    .map_err(|e| err_response(StatusCode::UNPROCESSABLE_ENTITY, "payment_posting_failed", e))?;

    rls_tx
        .commit()
        .await
        .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_commit_failed", e))?;

    let _ = state.outbox_notifier.send(ctx);
    Ok(Json(out))
}

async fn rpc_reverse_gl(
    State(state): State<HttpRpcState>,
    Json(req): Json<HttpReverseGlRequest>,
) -> Result<Json<GlPostingOutput>, ApiError> {
    let ctx = req.context.verify(&state.shared_secret)?;
    let mut rls_tx = RlsTransaction::begin(&state.pool, ctx)
        .await
        .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_begin_failed", e))?;

    let out = reverse_accounting_voucher_in_tx(
        &mut rls_tx,
        &req.voucher_doctype,
        req.voucher_id,
        req.reversal_date,
        &req.idempotency_key,
    )
    .await
    .map_err(|e| err_response(StatusCode::UNPROCESSABLE_ENTITY, "gl_reversal_failed", e))?;

    rls_tx
        .commit()
        .await
        .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_commit_failed", e))?;

    Ok(Json(out))
}

async fn rpc_backfill_invoicing(
    State(state): State<HttpRpcState>,
    Json(req): Json<HttpBackfillRequest>,
) -> Result<Json<Value>, ApiError> {
    let ctx = req.context.verify(&state.shared_secret)?;
    let mut rls_tx = RlsTransaction::begin(&state.pool, ctx.clone())
        .await
        .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_begin_failed", e))?;

    let (vouchers, gls) = backfill_invoicing_history_in_tx(
        &mut rls_tx,
        req.from_date,
        req.to_date,
        req.inventory_module_enabled,
        req.dry_run,
    )
    .await
    .map_err(|e| err_response(StatusCode::UNPROCESSABLE_ENTITY, "backfill_failed", e))?;

    if !req.dry_run {
        rls_tx
            .commit()
            .await
            .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_commit_failed", e))?;
        let _ = state.outbox_notifier.send(ctx);
    }

    Ok(Json(json!({
        "success": true,
        "vouchers_processed": vouchers,
        "gl_entries_created": gls,
    })))
}

async fn rpc_validate_match(
    State(state): State<HttpRpcState>,
    Json(req): Json<HttpMatchRequest>,
) -> Result<Json<MatchReport>, ApiError> {
    let ctx = req.context.verify(&state.shared_secret)?;
    let mut rls_tx = RlsTransaction::begin(&state.pool, ctx)
        .await
        .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_begin_failed", e))?;

    let report = validate_purchase_match_in_tx(
        &mut rls_tx,
        &PurchaseMatchCommand {
            invoice_id: req.invoice_id,
            purchase_order_id: req.purchase_order_id,
            policy: MatchPolicy {
                require_goods_receipt: req.require_goods_receipt,
                qty_tolerance_pct: req.qty_tolerance_pct,
                price_tolerance_pct: req.price_tolerance_pct,
            },
            submitter_id: req.submitter_id,
            approver_id: req.approver_id,
        },
    )
    .await
    .map_err(|e| err_response(StatusCode::UNPROCESSABLE_ENTITY, "match_failed", e))?;

    rls_tx
        .commit()
        .await
        .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_commit_failed", e))?;

    Ok(Json(report))
}

#[derive(Debug, Deserialize)]
pub struct HttpRelayOutboxRequest {
    pub context: RpcRlsContext,
    #[serde(default = "default_outbox_batch_size")]
    pub batch_size: i64,
}

fn default_outbox_batch_size() -> i64 {
    50
}

async fn rpc_relay_outbox(
    State(state): State<HttpRpcState>,
    Json(req): Json<HttpRelayOutboxRequest>,
) -> Result<Json<OutboxRelaySummary>, ApiError> {
    let ctx = req.context.verify(&state.shared_secret)?;
    let summary =
        relay_tenant_outbox_batch(&state.pool, ctx, &state.nats_url, req.batch_size)
            .await
            .map_err(|e| err_response(StatusCode::BAD_GATEWAY, "outbox_relay_failed", e))?;

    state
        .metrics
        .outbox_published_total
        .fetch_add(summary.published as u64, Ordering::Relaxed);
    state
        .metrics
        .outbox_failed_total
        .fetch_add(summary.failed as u64, Ordering::Relaxed);

    Ok(Json(summary))
}

async fn metrics(State(state): State<HttpRpcState>) -> (StatusCode, [(header::HeaderName, &'static str); 1], String) {
    let reqs = state.metrics.requests_total.load(Ordering::Relaxed);
    let errs = state.metrics.requests_error_total.load(Ordering::Relaxed);
    let dur_ms = state.metrics.duration_ms_sum.load(Ordering::Relaxed);
    let pub_cnt = state.metrics.outbox_published_total.load(Ordering::Relaxed);
    let fail_cnt = state.metrics.outbox_failed_total.load(Ordering::Relaxed);
    let pool_size = state.pool.size();
    let pool_idle = state.pool.num_idle();

    let body = format!(
        "# HELP erpqu_engine_rpc_requests_total Total HTTP-RPC requests served by engine-daemon.\n\
         # TYPE erpqu_engine_rpc_requests_total counter\n\
         erpqu_engine_rpc_requests_total {reqs}\n\
         # HELP erpqu_engine_rpc_errors_total Total HTTP-RPC requests returning 4xx/5xx.\n\
         # TYPE erpqu_engine_rpc_errors_total counter\n\
         erpqu_engine_rpc_errors_total {errs}\n\
         # HELP erpqu_engine_rpc_duration_ms_sum Cumulative HTTP-RPC latency in milliseconds.\n\
         # TYPE erpqu_engine_rpc_duration_ms_sum counter\n\
         erpqu_engine_rpc_duration_ms_sum {dur_ms}\n\
         # HELP erpqu_engine_outbox_published_total Total outbox events published to NATS.\n\
         # TYPE erpqu_engine_outbox_published_total counter\n\
         erpqu_engine_outbox_published_total {pub_cnt}\n\
         # HELP erpqu_engine_outbox_failed_total Total outbox relay attempts failed.\n\
         # TYPE erpqu_engine_outbox_failed_total counter\n\
         erpqu_engine_outbox_failed_total {fail_cnt}\n\
         # HELP erpqu_engine_db_pool_connections Active connections in engine-daemon PgPool.\n\
         # TYPE erpqu_engine_db_pool_connections gauge\n\
         erpqu_engine_db_pool_connections {pool_size}\n\
         # HELP erpqu_engine_db_pool_idle Idle connections in engine-daemon PgPool.\n\
         # TYPE erpqu_engine_db_pool_idle gauge\n\
         erpqu_engine_db_pool_idle {pool_idle}\n"
    );

    (
        StatusCode::OK,
        [(header::CONTENT_TYPE, "text/plain; version=0.0.4; charset=utf-8")],
        body,
    )
}

async fn telemetry_middleware(
    State(state): State<HttpRpcState>,
    req: Request,
    next: Next,
) -> Response {
    let path = req.uri().path().to_string();
    let method = req.method().to_string();
    let req_id = req
        .headers()
        .get("x-request-id")
        .and_then(|v| v.to_str().ok())
        .map(str::to_string);

    let started = Instant::now();
    let mut res = next.run(req).await;
    let elapsed_ms = started.elapsed().as_millis() as u64;

    if path.starts_with("/rpc/") {
        state.metrics.requests_total.fetch_add(1, Ordering::Relaxed);
        state
            .metrics
            .duration_ms_sum
            .fetch_add(elapsed_ms, Ordering::Relaxed);
        if res.status().is_client_error() || res.status().is_server_error() {
            state
                .metrics
                .requests_error_total
                .fetch_add(1, Ordering::Relaxed);
        }
        tracing::info!(
            request_id = req_id.as_deref().unwrap_or(""),
            method = %method,
            path = %path,
            status = res.status().as_u16(),
            duration_ms = elapsed_ms,
            "erpqu.engine_rpc"
        );
    }

    if let Some(id) = req_id {
        if let Ok(val) = HeaderValue::from_str(&id) {
            res.headers_mut().insert("x-request-id", val);
        }
    }

    res
}

pub fn build_http_rpc_router(state: HttpRpcState) -> Router {
    Router::new()
        .route("/health", get(health))
        .route("/metrics", get(metrics))
        .route("/rpc/v1/stock/post", post(rpc_post_stock))
        .route("/rpc/v1/stock/reverse", post(rpc_reverse_stock))
        .route("/rpc/v1/stock/reserve-atp", post(rpc_reserve_atp))
        .route("/rpc/v1/stock/fulfill-atp", post(rpc_fulfill_atp))
        .route("/rpc/v1/stock/release-atp", post(rpc_release_atp))
        .route("/rpc/v1/stock/repost-valuation", post(rpc_run_repost))
        .route("/rpc/v1/stock/post-landed-cost", post(rpc_post_landed_cost))
        .route("/rpc/v1/gl/post", post(rpc_post_gl))
        .route("/rpc/v1/gl/post-invoice", post(rpc_post_invoice))
        .route("/rpc/v1/gl/post-payment", post(rpc_post_payment))
        .route("/rpc/v1/gl/reverse", post(rpc_reverse_gl))
        .route(
            "/rpc/v1/gl/backfill-invoicing",
            post(rpc_backfill_invoicing),
        )
        .route("/rpc/v1/matching/validate", post(rpc_validate_match))
        .route("/rpc/v1/outbox/relay", post(rpc_relay_outbox))
        .layer(middleware::from_fn_with_state(
            state.clone(),
            telemetry_middleware,
        ))
        .layer(DefaultBodyLimit::max(4 * 1024 * 1024))
        .with_state(state)
}
