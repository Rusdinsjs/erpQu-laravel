//! Type-safe PostgreSQL RLS Transaction Guard (`RlsTransaction`), Idempotency Store & Transactional Outbox.
//! Ensures every SQL operation runs inside an atomic transaction bound to `kernel.set_rls_context`.

use hmac::{Hmac, Mac};
use serde::de::DeserializeOwned;
use serde::Serialize;
use sha2::Sha256;
use sqlx::{PgPool, Postgres, Transaction};
use thiserror::Error;
use uuid::Uuid;

type HmacSha256 = Hmac<Sha256>;

#[derive(Debug, Error)]
pub enum RlsGuardError {
    #[error("Invalid or untrusted internal RPC HMAC signature")]
    InvalidHmacSignature,
    #[error("Missing mandatory UUID field '{0}'")]
    InvalidUuid(String),
    #[error("Serialization error: {0}")]
    Serialization(#[from] serde_json::Error),
    #[error("Database transaction error: {0}")]
    Database(#[from] sqlx::Error),
}

#[derive(Debug, Clone)]
pub struct VerifiedTenantContext {
    pub tenant_id: Uuid,
    pub company_id: Uuid,
    pub branch_id: Option<Uuid>,
    pub actor_user_id: Uuid,
    pub request_id: String,
}

impl VerifiedTenantContext {
    /// Computes canonical HMAC-SHA256 hex signature (used by tests & internal callers).
    pub fn compute_hmac_hex(
        tenant_id: Uuid,
        company_id: Uuid,
        branch_id: Option<Uuid>,
        actor_user_id: Uuid,
        request_id: &str,
        shared_secret: &[u8],
    ) -> String {
        let payload = format!(
            "{}:{}:{}:{}:{}",
            tenant_id,
            company_id,
            branch_id.map(|b| b.to_string()).unwrap_or_default(),
            actor_user_id,
            request_id
        );
        let mut mac = HmacSha256::new_from_slice(shared_secret).expect("HMAC accepts any key size");
        mac.update(payload.as_bytes());
        hex::encode(mac.finalize().into_bytes())
    }

    pub fn verify_from_rpc(
        tenant_id: Uuid,
        company_id: Uuid,
        branch_id: Option<Uuid>,
        actor_user_id: Uuid,
        request_id: String,
        provided_hmac_hex: &str,
        shared_secret: &[u8],
    ) -> Result<Self, RlsGuardError> {
        let payload = format!(
            "{}:{}:{}:{}:{}",
            tenant_id,
            company_id,
            branch_id.map(|b| b.to_string()).unwrap_or_default(),
            actor_user_id,
            request_id
        );

        let mut mac = HmacSha256::new_from_slice(shared_secret)
            .map_err(|_| RlsGuardError::InvalidHmacSignature)?;
        mac.update(payload.as_bytes());

        let provided_bytes =
            hex::decode(provided_hmac_hex).map_err(|_| RlsGuardError::InvalidHmacSignature)?;
        mac.verify_slice(&provided_bytes)
            .map_err(|_| RlsGuardError::InvalidHmacSignature)?;

        Ok(Self {
            tenant_id,
            company_id,
            branch_id,
            actor_user_id,
            request_id,
        })
    }

    /// Trusted constructor for internal integration tests & verified local workers.
    pub fn new_trusted(
        tenant_id: Uuid,
        company_id: Uuid,
        branch_id: Option<Uuid>,
        actor_user_id: Uuid,
    ) -> Self {
        Self {
            tenant_id,
            company_id,
            branch_id,
            actor_user_id,
            request_id: Uuid::now_v7().to_string(),
        }
    }
}

pub struct RlsTransaction<'a> {
    pub ctx: VerifiedTenantContext,
    pub tx: Transaction<'a, Postgres>,
}

impl<'a> RlsTransaction<'a> {
    /// Opens an atomic PostgreSQL transaction and immediately locks the session RLS context.
    pub async fn begin(
        pool: &'a PgPool,
        ctx: VerifiedTenantContext,
    ) -> Result<Self, RlsGuardError> {
        let mut tx = pool.begin().await?;

        sqlx::query("SELECT kernel.set_rls_context($1, $2, $3, $4)")
            .bind(ctx.tenant_id)
            .bind(ctx.company_id)
            .bind(ctx.branch_id)
            .bind(ctx.actor_user_id)
            .execute(&mut *tx)
            .await?;

        Ok(Self { ctx, tx })
    }

    /// Checks if an idempotency key was already executed for this tenant.
    pub async fn get_idempotent_response<T: DeserializeOwned>(
        &mut self,
        idempotency_key: &str,
    ) -> Result<Option<T>, RlsGuardError> {
        if idempotency_key.trim().is_empty() {
            return Ok(None);
        }
        let existing: Option<(serde_json::Value,)> = sqlx::query_as(
            "SELECT response_json FROM kernel.idempotency_keys WHERE tenant_id = $1 AND idempotency_key = $2",
        )
        .bind(self.ctx.tenant_id)
        .bind(idempotency_key)
        .fetch_optional(&mut *self.tx)
        .await?;

        match existing {
            Some((val,)) => Ok(Some(serde_json::from_value(val)?)),
            None => Ok(None),
        }
    }

    /// Records an idempotent command result inside the same atomic transaction.
    pub async fn record_idempotent_response<T: Serialize>(
        &mut self,
        idempotency_key: &str,
        command_name: &str,
        response: &T,
    ) -> Result<(), RlsGuardError> {
        if idempotency_key.trim().is_empty() {
            return Ok(());
        }
        let json_val = serde_json::to_value(response)?;
        sqlx::query(
            r#"
            INSERT INTO kernel.idempotency_keys (tenant_id, idempotency_key, command_name, response_json)
            VALUES ($1, $2, $3, $4)
            ON CONFLICT (tenant_id, idempotency_key) DO NOTHING
            "#,
        )
        .bind(self.ctx.tenant_id)
        .bind(idempotency_key)
        .bind(command_name)
        .bind(json_val)
        .execute(&mut *self.tx)
        .await?;

        Ok(())
    }

    /// Appends a domain event to `kernel.outbox_events` atomically within the current transaction.
    pub async fn emit_outbox_event<T: Serialize>(
        &mut self,
        event_type: &str,
        aggregate_type: &str,
        aggregate_id: Uuid,
        idempotency_key: &str,
        payload: &T,
    ) -> Result<Uuid, RlsGuardError> {
        let payload_json = serde_json::to_value(payload)?;
        let (event_id,): (Uuid,) = sqlx::query_as(
            r#"
            INSERT INTO kernel.outbox_events (
                tenant_id, company_id, event_type, aggregate_type, aggregate_id, idempotency_key, payload
            )
            VALUES ($1, $2, $3, $4, $5, $6, $7)
            ON CONFLICT (tenant_id, idempotency_key) DO UPDATE
                SET payload = EXCLUDED.payload
            RETURNING id
            "#,
        )
        .bind(self.ctx.tenant_id)
        .bind(self.ctx.company_id)
        .bind(event_type)
        .bind(aggregate_type)
        .bind(aggregate_id)
        .bind(idempotency_key)
        .bind(payload_json)
        .fetch_one(&mut *self.tx)
        .await?;

        Ok(event_id)
    }

    pub async fn commit(self) -> Result<(), RlsGuardError> {
        self.tx.commit().await?;
        Ok(())
    }
}
