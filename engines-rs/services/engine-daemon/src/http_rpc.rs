//! Internal High-Speed HTTP JSON-RPC Transport for Laravel 12 / FrankenPHP.
//! Eliminates fragile PHP PECL `ext-grpc` C-extension compilation while sharing the exact
//! same HMAC-verified `RlsTransaction` and single-transaction ACID Rust Core Engines!

use axum::{
    extract::State,
    http::StatusCode,
    routing::{get, post},
    Json, Router,
};
use chrono::NaiveDate;
use erpqu_db_rls::{RlsTransaction, VerifiedTenantContext};
use erpqu_gl_engine::{
    backfill_invoicing_history_in_tx, post_accounting_voucher_in_tx,
    reverse_accounting_voucher_in_tx, DeterminationQuery, GlPostingOutput, PostVoucherCommand,
};
use erpqu_p2p_matcher::{
    validate_purchase_match_in_tx, MatchPolicy, MatchReport, PurchaseMatchCommand,
};
use erpqu_stock_engine::{
    post_stock_document_in_tx, release_atp_reservation_in_tx, reserve_atp_stock_in_tx,
    reverse_stock_document_in_tx, run_valuation_repost_in_tx, AtpLineInput, AtpReservationOutcome,
    StockPostingSummary,
};
use rust_decimal::Decimal;
use serde::{Deserialize, Serialize};
use serde_json::{json, Value};
use sqlx::PgPool;
use std::sync::Arc;
use uuid::Uuid;

#[derive(Clone)]
pub struct HttpRpcState {
    pub pool: PgPool,
    pub shared_secret: Arc<Vec<u8>>,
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
pub struct HttpReleaseAtpRequest {
    pub context: RpcRlsContext,
    pub source_doctype: String,
    pub source_id: Uuid,
}

#[derive(Debug, Deserialize)]
pub struct HttpRepostRequest {
    pub context: RpcRlsContext,
    pub max_queue_items: u32,
}

#[derive(Debug, Deserialize)]
pub struct HttpPostGlRequest {
    pub context: RpcRlsContext,
    pub command: PostVoucherCommand,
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
    let mut rls_tx = RlsTransaction::begin(&state.pool, ctx)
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

    Ok(Json(summary))
}

async fn rpc_reverse_stock(
    State(state): State<HttpRpcState>,
    Json(req): Json<HttpReverseStockRequest>,
) -> Result<Json<StockPostingSummary>, ApiError> {
    let ctx = req.context.verify(&state.shared_secret)?;
    let mut rls_tx = RlsTransaction::begin(&state.pool, ctx)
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

    let (items, rows) = run_valuation_repost_in_tx(&mut rls_tx, req.max_queue_items.max(1))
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

async fn rpc_post_gl(
    State(state): State<HttpRpcState>,
    Json(req): Json<HttpPostGlRequest>,
) -> Result<Json<GlPostingOutput>, ApiError> {
    let ctx = req.context.verify(&state.shared_secret)?;
    let mut rls_tx = RlsTransaction::begin(&state.pool, ctx)
        .await
        .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_begin_failed", e))?;

    // Unused warning silencer check: DeterminationQuery is used via PostVoucherCommand
    let _: Option<DeterminationQuery> = None;

    let out = post_accounting_voucher_in_tx(&mut rls_tx, &req.command)
        .await
        .map_err(|e| err_response(StatusCode::UNPROCESSABLE_ENTITY, "gl_posting_failed", e))?;

    rls_tx
        .commit()
        .await
        .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_commit_failed", e))?;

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
    let mut rls_tx = RlsTransaction::begin(&state.pool, ctx)
        .await
        .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_begin_failed", e))?;

    let (vouchers, gls) = backfill_invoicing_history_in_tx(&mut rls_tx, req.from_date, req.to_date)
        .await
        .map_err(|e| err_response(StatusCode::UNPROCESSABLE_ENTITY, "backfill_failed", e))?;

    if !req.dry_run {
        rls_tx
            .commit()
            .await
            .map_err(|e| err_response(StatusCode::INTERNAL_SERVER_ERROR, "tx_commit_failed", e))?;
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

pub fn build_http_rpc_router(state: HttpRpcState) -> Router {
    Router::new()
        .route("/health", get(health))
        .route("/rpc/v1/stock/post", post(rpc_post_stock))
        .route("/rpc/v1/stock/reverse", post(rpc_reverse_stock))
        .route("/rpc/v1/stock/reserve-atp", post(rpc_reserve_atp))
        .route("/rpc/v1/stock/release-atp", post(rpc_release_atp))
        .route("/rpc/v1/stock/repost-valuation", post(rpc_run_repost))
        .route("/rpc/v1/gl/post", post(rpc_post_gl))
        .route("/rpc/v1/gl/reverse", post(rpc_reverse_gl))
        .route(
            "/rpc/v1/gl/backfill-invoicing",
            post(rpc_backfill_invoicing),
        )
        .route("/rpc/v1/matching/validate", post(rpc_validate_match))
        .with_state(state)
}
