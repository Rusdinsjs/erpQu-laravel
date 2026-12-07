//! Fail-Closed RLS Outbox Relay Worker -> NATS JetStream (`erpqu.events.*`).
//!
//! Operates strictly as the least-privilege `erpqu_app` role via `RlsTransaction::begin()`,
//! claiming tenant-scoped `kernel.outbox_events` (`status = 'PENDING' FOR UPDATE SKIP LOCKED`),
//! publishing JSON event envelopes over the NATS wire protocol with `PING`/`PONG` flush
//! confirmation, and transitioning delivered rows to `PUBLISHED` (or `DLQ` after 5 failures).

use chrono::{DateTime, Utc};
use erpqu_db_rls::{RlsTransaction, VerifiedTenantContext};
use serde::Serialize;
use serde_json::{json, Value};
use sqlx::PgPool;
use std::time::Duration;
use tokio::io::{AsyncBufReadExt, AsyncWriteExt, BufReader};
use tokio::net::TcpStream;
use tokio::sync::mpsc;
use uuid::Uuid;

const MAX_RETRIES: i32 = 5;

#[derive(Debug, Clone, Serialize)]
pub struct OutboxRelaySummary {
    pub claimed: u32,
    pub published: u32,
    pub failed: u32,
    pub dlq: u32,
    pub nats_target: String,
}

#[derive(sqlx::FromRow)]
struct OutboxRow {
    id: Uuid,
    tenant_id: Uuid,
    company_id: Option<Uuid>,
    event_type: String,
    aggregate_type: String,
    aggregate_id: Uuid,
    idempotency_key: String,
    payload: Value,
    retry_count: i32,
    created_at: DateTime<Utc>,
}

fn normalize_nats_addr(nats_url: &str) -> String {
    let trimmed = nats_url.trim();
    let without_scheme = trimmed
        .strip_prefix("nats://")
        .or_else(|| trimmed.strip_prefix("tls://"))
        .unwrap_or(trimmed);
    without_scheme
        .split('/')
        .next()
        .unwrap_or("127.0.0.1:4223")
        .to_string()
}

fn sanitize_subject_token(event_type: &str) -> String {
    let cleaned: String = event_type
        .chars()
        .map(|c| {
            if c.is_ascii_alphanumeric() || c == '.' || c == '_' || c == '-' {
                c
            } else {
                '_'
            }
        })
        .collect();
    if cleaned.is_empty() {
        "unknown".to_string()
    } else {
        cleaned
    }
}

async fn publish_batch_to_nats(
    nats_addr: &str,
    messages: &[(String, Vec<u8>)],
) -> Result<(), String> {
    if messages.is_empty() {
        return Ok(());
    }

    let stream = tokio::time::timeout(Duration::from_secs(3), TcpStream::connect(nats_addr))
        .await
        .map_err(|_| format!("NATS connect timeout ({nats_addr})"))?
        .map_err(|e| format!("NATS connect failed ({nats_addr}): {e}"))?;

    let (read_half, mut write_half) = stream.into_split();
    let mut reader = BufReader::new(read_half);

    // Read initial NATS server `INFO {...}\r\n` greeting
    let mut greeting = String::new();
    tokio::time::timeout(Duration::from_secs(3), reader.read_line(&mut greeting))
        .await
        .map_err(|_| "NATS INFO greeting timeout".to_string())?
        .map_err(|e| format!("NATS INFO read error: {e}"))?;

    if !greeting.starts_with("INFO ") {
        return Err(format!("Unexpected NATS greeting: {}", greeting.trim()));
    }

    let connect_cmd = "CONNECT {\"verbose\":false,\"pedantic\":false,\"name\":\"erpqu-outbox-relay\",\"lang\":\"rust\",\"version\":\"2.0.0\"}\r\n";
    write_half
        .write_all(connect_cmd.as_bytes())
        .await
        .map_err(|e| format!("NATS CONNECT write failed: {e}"))?;

    for (subject, payload_bytes) in messages {
        let header = format!("PUB {subject} {}\r\n", payload_bytes.len());
        write_half
            .write_all(header.as_bytes())
            .await
            .map_err(|e| format!("NATS PUB header write failed: {e}"))?;
        write_half
            .write_all(payload_bytes)
            .await
            .map_err(|e| format!("NATS PUB payload write failed: {e}"))?;
        write_half
            .write_all(b"\r\n")
            .await
            .map_err(|e| format!("NATS PUB trailer write failed: {e}"))?;
    }

    // Flush & await server PONG to confirm NATS ingested all PUB frames
    write_half
        .write_all(b"PING\r\n")
        .await
        .map_err(|e| format!("NATS PING write failed: {e}"))?;
    write_half
        .flush()
        .await
        .map_err(|e| format!("NATS flush failed: {e}"))?;

    let mut line = String::new();
    for _ in 0..8 {
        line.clear();
        tokio::time::timeout(Duration::from_secs(3), reader.read_line(&mut line))
            .await
            .map_err(|_| "NATS PONG timeout".to_string())?
            .map_err(|e| format!("NATS PONG read error: {e}"))?;

        if line.starts_with("PONG") {
            return Ok(());
        }
        if line.starts_with("-ERR") {
            return Err(format!("NATS server rejected batch: {}", line.trim()));
        }
    }

    Err("NATS server did not respond with PONG".to_string())
}

/// Claims up to `batch_size` pending outbox rows for a verified tenant context,
/// publishes them to NATS (`erpqu.events.<event_type>`), and updates their delivery state atomically.
pub async fn relay_tenant_outbox_batch(
    pool: &PgPool,
    ctx: VerifiedTenantContext,
    nats_url: &str,
    batch_size: i64,
) -> Result<OutboxRelaySummary, String> {
    let nats_addr = normalize_nats_addr(nats_url);
    let limit = batch_size.clamp(1, 200);

    let mut rls_tx = RlsTransaction::begin(pool, ctx)
        .await
        .map_err(|e| format!("Failed to begin RLS tx for outbox relay: {e}"))?;

    let rows: Vec<OutboxRow> = sqlx::query_as(
        r#"
        SELECT
            id, tenant_id, company_id, event_type, aggregate_type, aggregate_id,
            idempotency_key, payload, retry_count, created_at
        FROM kernel.outbox_events
        WHERE status = 'PENDING'
        ORDER BY created_at ASC, id ASC
        LIMIT $1
        FOR UPDATE SKIP LOCKED
        "#,
    )
    .bind(limit)
    .fetch_all(&mut *rls_tx.tx)
    .await
    .map_err(|e| format!("Outbox claim query failed: {e}"))?;

    if rows.is_empty() {
        rls_tx
            .commit()
            .await
            .map_err(|e| format!("Outbox empty commit failed: {e}"))?;
        return Ok(OutboxRelaySummary {
            claimed: 0,
            published: 0,
            failed: 0,
            dlq: 0,
            nats_target: nats_addr,
        });
    }

    let claimed = rows.len() as u32;
    let mut frames: Vec<(String, Vec<u8>)> = Vec::with_capacity(rows.len());

    for row in &rows {
        let subject = format!("erpqu.events.{}", sanitize_subject_token(&row.event_type));
        let envelope = json!({
            "id": row.id,
            "tenant_id": row.tenant_id,
            "company_id": row.company_id,
            "event_type": row.event_type,
            "aggregate_type": row.aggregate_type,
            "aggregate_id": row.aggregate_id,
            "idempotency_key": row.idempotency_key,
            "payload": row.payload,
            "created_at": row.created_at,
        });
        let bytes = serde_json::to_vec(&envelope)
            .map_err(|e| format!("Failed to serialize outbox envelope {}: {e}", row.id))?;
        frames.push((subject, bytes));
    }

    let mut published = 0u32;
    let mut failed = 0u32;
    let mut dlq = 0u32;

    match publish_batch_to_nats(&nats_addr, &frames).await {
        Ok(()) => {
            let ids: Vec<Uuid> = rows.iter().map(|r| r.id).collect();
            sqlx::query(
                r#"
                UPDATE kernel.outbox_events
                SET status = 'PUBLISHED', published_at = NOW(), last_error = NULL
                WHERE id = ANY($1)
                "#,
            )
            .bind(&ids)
            .execute(&mut *rls_tx.tx)
            .await
            .map_err(|e| format!("Failed to mark outbox rows PUBLISHED: {e}"))?;
            published = claimed;
        }
        Err(err_msg) => {
            for row in &rows {
                let next_retries = row.retry_count + 1;
                let next_status = if next_retries >= MAX_RETRIES {
                    dlq += 1;
                    "DLQ"
                } else {
                    failed += 1;
                    "PENDING"
                };

                sqlx::query(
                    r#"
                    UPDATE kernel.outbox_events
                    SET status = $2, retry_count = $3, last_error = $4
                    WHERE id = $1
                    "#,
                )
                .bind(row.id)
                .bind(next_status)
                .bind(next_retries)
                .bind(&err_msg)
                .execute(&mut *rls_tx.tx)
                .await
                .map_err(|e| format!("Failed to record outbox retry error: {e}"))?;
            }
        }
    }

    rls_tx
        .commit()
        .await
        .map_err(|e| format!("Outbox commit failed: {e}"))?;

    Ok(OutboxRelaySummary {
        claimed,
        published,
        failed,
        dlq,
        nats_target: nats_addr,
    })
}

/// Spawns a non-blocking background Tokio task that drains tenant outbox events
/// into NATS whenever any posting RPC notifies it after commit.
pub fn spawn_background_relay(
    pool: PgPool,
    nats_url: String,
) -> mpsc::UnboundedSender<VerifiedTenantContext> {
    let (tx, mut rx) = mpsc::unbounded_channel::<VerifiedTenantContext>();

    tokio::spawn(async move {
        while let Some(ctx) = rx.recv().await {
            match relay_tenant_outbox_batch(&pool, ctx, &nats_url, 50).await {
                Ok(summary) if summary.published > 0 => {
                    tracing::info!(
                        published = summary.published,
                        nats = %summary.nats_target,
                        "Outbox Relay published events to NATS"
                    );
                }
                Ok(summary) if summary.failed > 0 || summary.dlq > 0 => {
                    tracing::warn!(
                        failed = summary.failed,
                        dlq = summary.dlq,
                        nats = %summary.nats_target,
                        "Outbox Relay deferred/DLQ events due to NATS delivery error"
                    );
                }
                Ok(_) => {}
                Err(err) => {
                    tracing::warn!(error = %err, "Outbox Relay batch encountered error");
                }
            }
        }
    });

    tx
}
