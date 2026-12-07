//! High-Throughput Offline-First Retail POS Synchronization Gateway (Axum).
//! Ingests offline store cashier receipts idempotently (`client_offline_uuid`) and
//! deducts store stock without blocking retail operations when shelf variance occurs.

use axum::{
    extract::State,
    http::StatusCode,
    routing::{get, post},
    Json, Router,
};
use chrono::{DateTime, Utc};
use erpqu_db_rls::{RlsTransaction, VerifiedTenantContext};
use erpqu_decimal::to_base_qty;
use rust_decimal::{Decimal, RoundingStrategy};
use serde::{Deserialize, Serialize};
use serde_json::{json, Value};
use sqlx::postgres::PgPoolOptions;
use sqlx::PgPool;
use std::net::SocketAddr;
use std::sync::Arc;
use uuid::Uuid;

#[derive(Clone)]
struct GatewayState {
    pool: PgPool,
    shared_secret: Arc<Vec<u8>>,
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
    lines: Vec<PosLinePayload>,
}

#[derive(Debug, Deserialize)]
struct PosSyncBatchRequest {
    context: SyncRlsHeader,
    warehouse_id: Option<Uuid>,
    inventory_module_enabled: bool,
    receipts: Vec<PosReceiptPayload>,
}

#[derive(Debug, Serialize)]
struct ReceiptSyncResult {
    client_offline_uuid: Uuid,
    transaction_id: Uuid,
    duplicate_skipped: bool,
    stock_sync_status: String,
}

#[derive(Debug, Serialize)]
struct PosSyncBatchResponse {
    accepted_count: usize,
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

    let mut results = Vec::with_capacity(req.receipts.len());

    for receipt in req.receipts {
        // 1. Idempotent Check / Insert on `(tenant_id, client_offline_uuid)`
        let existing: Option<(Uuid, String)> = sqlx::query_as(
            "SELECT id, stock_sync_status FROM pos.transactions WHERE tenant_id = $1 AND client_offline_uuid = $2",
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(receipt.client_offline_uuid)
        .fetch_optional(&mut *rls_tx.tx)
        .await
        .map_err(|e| {
            (
                StatusCode::INTERNAL_SERVER_ERROR,
                Json(json!({ "error": "query_failed", "message": e.to_string() })),
            )
        })?;

        if let Some((tx_id, sync_status)) = existing {
            results.push(ReceiptSyncResult {
                client_offline_uuid: receipt.client_offline_uuid,
                transaction_id: tx_id,
                duplicate_skipped: true,
                stock_sync_status: sync_status,
            });
            continue;
        }

        let initial_sync_status = if req.inventory_module_enabled && req.warehouse_id.is_some() {
            "PENDING_SYNC"
        } else {
            "NOT_APPLICABLE"
        };

        let (tx_id,): (Uuid,) = sqlx::query_as(
            r#"
            INSERT INTO pos.transactions (
                tenant_id, company_id, branch_id, shift_id, client_offline_uuid,
                receipt_no, customer_id, sold_at, subtotal, discount_total,
                tax_total, grand_total, payments_json, stock_sync_status
            )
            VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11, $12, $13, $14)
            RETURNING id
            "#,
        )
        .bind(rls_tx.ctx.tenant_id)
        .bind(rls_tx.ctx.company_id)
        .bind(req.context.branch_id)
        .bind(receipt.shift_id)
        .bind(receipt.client_offline_uuid)
        .bind(&receipt.receipt_no)
        .bind(receipt.customer_id)
        .bind(receipt.sold_at)
        .bind(receipt.subtotal)
        .bind(receipt.discount_total)
        .bind(receipt.tax_total)
        .bind(receipt.grand_total)
        .bind(&receipt.payments_json)
        .bind(initial_sync_status)
        .fetch_one(&mut *rls_tx.tx)
        .await
        .map_err(|e| {
            (
                StatusCode::BAD_REQUEST,
                Json(json!({ "error": "insert_tx_failed", "message": e.to_string() })),
            )
        })?;

        let mut shortage_detected = false;

        for line in &receipt.lines {
            let base_qty = to_base_qty(line.qty, line.conversion_factor).map_err(|e| {
                (
                    StatusCode::BAD_REQUEST,
                    Json(json!({ "error": "invalid_uom_qty", "message": e.to_string() })),
                )
            })?;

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
            .map_err(|e| {
                (
                    StatusCode::BAD_REQUEST,
                    Json(json!({ "error": "insert_line_failed", "message": e.to_string() })),
                )
            })?;

            // Non-blocking Store Stock Deduction when `bridge.pos_inventory` is active
            if let (true, Some(wh_id)) = (req.inventory_module_enabled, req.warehouse_id) {
                let bal_opt: Option<(Decimal, Decimal, Decimal)> = sqlx::query_as(
                    r#"
                    SELECT qty_on_hand, moving_avg_cost, stock_value
                    FROM inventory.stock_balances
                    WHERE tenant_id = $1 AND warehouse_id = $2 AND item_id = $3 AND batch_no = ''
                    FOR UPDATE
                    "#,
                )
                .bind(rls_tx.ctx.tenant_id)
                .bind(wh_id)
                .bind(line.item_id)
                .fetch_optional(&mut *rls_tx.tx)
                .await
                .map_err(|e| {
                    (
                        StatusCode::INTERNAL_SERVER_ERROR,
                        Json(json!({ "error": "stock_lock_failed", "message": e.to_string() })),
                    )
                })?;

                match bal_opt {
                    Some((curr_qty, avg_cost, curr_val)) if curr_qty >= base_qty => {
                        let new_qty = curr_qty - base_qty;
                        let val_diff = -(base_qty * avg_cost)
                            .round_dp_with_strategy(4, RoundingStrategy::MidpointAwayFromZero);
                        let new_val = (curr_val + val_diff).max(Decimal::ZERO);

                        sqlx::query(
                            r#"
                            UPDATE inventory.stock_balances
                            SET qty_on_hand = $4, stock_value = $5, updated_at = NOW()
                            WHERE tenant_id = $1 AND warehouse_id = $2 AND item_id = $3 AND batch_no = ''
                            "#,
                        )
                        .bind(rls_tx.ctx.tenant_id)
                        .bind(wh_id)
                        .bind(line.item_id)
                        .bind(new_qty)
                        .bind(new_val)
                        .execute(&mut *rls_tx.tx)
                        .await
                        .map_err(|e| {
                            (
                                StatusCode::INTERNAL_SERVER_ERROR,
                                Json(json!({ "error": "stock_update_failed", "message": e.to_string() })),
                            )
                        })?;

                        sqlx::query(
                            r#"
                            INSERT INTO inventory.stock_ledger_entries (
                                tenant_id, company_id, warehouse_id, item_id, batch_no,
                                posting_date, posting_datetime, voucher_doctype, voucher_id, voucher_no,
                                tx_uom_id, tx_qty, base_qty_change, qty_after_tx,
                                incoming_rate_base, valuation_rate_base, stock_value_diff, is_reversal
                            )
                            VALUES ($1, $2, $3, $4, '', $5, $6, 'pos.transaction', $7, $8, $9, $10, $11, $12, 0, $13, $14, FALSE)
                            "#,
                        )
                        .bind(rls_tx.ctx.tenant_id)
                        .bind(rls_tx.ctx.company_id)
                        .bind(wh_id)
                        .bind(line.item_id)
                        .bind(receipt.sold_at.date_naive())
                        .bind(receipt.sold_at)
                        .bind(tx_id)
                        .bind(&receipt.receipt_no)
                        .bind(line.uom_id)
                        .bind(line.qty)
                        .bind(-base_qty)
                        .bind(new_qty)
                        .bind(avg_cost)
                        .bind(val_diff)
                        .execute(&mut *rls_tx.tx)
                        .await
                        .map_err(|e| {
                            (
                                StatusCode::INTERNAL_SERVER_ERROR,
                                Json(json!({ "error": "sle_insert_failed", "message": e.to_string() })),
                            )
                        })?;
                    }
                    _ => {
                        // Retail Golden Rule: Never block physical store revenue; queue reconciliation!
                        shortage_detected = true;
                    }
                }
            }
        }

        let final_status = if !req.inventory_module_enabled || req.warehouse_id.is_none() {
            "NOT_APPLICABLE"
        } else if shortage_detected {
            "SHORTAGE_RECON_REQUIRED"
        } else {
            "STOCK_DEDUCTED"
        };

        if final_status != initial_sync_status {
            sqlx::query("UPDATE pos.transactions SET stock_sync_status = $2 WHERE id = $1")
                .bind(tx_id)
                .bind(final_status)
                .execute(&mut *rls_tx.tx)
                .await
                .map_err(|e| {
                    (
                        StatusCode::INTERNAL_SERVER_ERROR,
                        Json(json!({ "error": "status_update_failed", "message": e.to_string() })),
                    )
                })?;
        }

        results.push(ReceiptSyncResult {
            client_offline_uuid: receipt.client_offline_uuid,
            transaction_id: tx_id,
            duplicate_skipped: false,
            stock_sync_status: final_status.to_string(),
        });
    }

    rls_tx.commit().await.map_err(|e| {
        (
            StatusCode::INTERNAL_SERVER_ERROR,
            Json(json!({ "error": "commit_failed", "message": e.to_string() })),
        )
    })?;

    Ok(Json(PosSyncBatchResponse {
        accepted_count: results.len(),
        results,
    }))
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
    };

    let app = Router::new()
        .route("/health", get(health))
        .route("/api/v1/pos/sync-batch", post(sync_batch))
        .with_state(state);

    let addr = SocketAddr::from(([0, 0, 0, 0], port));
    tracing::info!("ErpQu POS Sync Gateway listening on http://{}", addr);

    let listener = tokio::net::TcpListener::bind(addr)
        .await
        .expect("bind port");
    axum::serve(listener, app).await.expect("serve pos gateway");
}
