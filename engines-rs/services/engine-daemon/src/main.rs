//! ErpQu Core Ledger, Valuation & 3-Way Match gRPC Daemon.
//! Single-Transaction ACID Executor called by Laravel Octane over local gRPC.

#![allow(clippy::result_large_err)]

use chrono::NaiveDate;
use erpqu_db_rls::{RlsTransaction, VerifiedTenantContext};
use erpqu_gl_engine::{
    backfill_invoicing_history_in_tx, post_accounting_voucher_in_tx, post_invoice_in_tx,
    post_payment_in_tx, reverse_accounting_voucher_in_tx, DeterminationQuery, PostVoucherCommand,
};
use erpqu_p2p_matcher::{validate_purchase_match_in_tx, MatchPolicy, PurchaseMatchCommand};
use erpqu_stock_engine::{
    fulfill_atp_reservation_in_tx, post_landed_cost_in_tx, post_stock_document_in_tx,
    release_atp_reservation_in_tx, reserve_atp_stock_in_tx, reverse_stock_document_in_tx,
    run_valuation_repost_in_tx, AtpLineInput,
};
use rust_decimal::Decimal;
use sqlx::postgres::PgPoolOptions;
use sqlx::PgPool;
use std::net::SocketAddr;
use std::str::FromStr;
use std::sync::Arc;
use tonic::{transport::Server, Request, Response, Status};
use uuid::Uuid;

pub mod http_rpc;
pub mod outbox_relay;

pub mod pb {
    tonic::include_proto!("erpqu.contracts.v1");
}

use pb::gl_engine_service_server::{GlEngineService, GlEngineServiceServer};
use pb::matching_engine_service_server::{MatchingEngineService, MatchingEngineServiceServer};
use pb::stock_engine_service_server::{StockEngineService, StockEngineServiceServer};
use pb::*;

#[derive(Clone)]
struct EngineState {
    pool: PgPool,
    shared_secret: Arc<Vec<u8>>,
}

impl EngineState {
    fn parse_uuid(field: &str, val: &str) -> Result<Uuid, Status> {
        Uuid::parse_str(val.trim())
            .map_err(|_| Status::invalid_argument(format!("Invalid UUID in '{field}': '{val}'")))
    }

    fn parse_opt_uuid(field: &str, val: &str) -> Result<Option<Uuid>, Status> {
        let trimmed = val.trim();
        if trimmed.is_empty() {
            Ok(None)
        } else {
            Ok(Some(Self::parse_uuid(field, trimmed)?))
        }
    }

    fn parse_decimal(field: &str, val: &str) -> Result<Decimal, Status> {
        let trimmed = val.trim();
        if trimmed.is_empty() {
            return Ok(Decimal::ZERO);
        }
        Decimal::from_str(trimmed)
            .map_err(|_| Status::invalid_argument(format!("Invalid decimal in '{field}': '{val}'")))
    }

    fn parse_date(field: &str, val: &str) -> Result<NaiveDate, Status> {
        NaiveDate::parse_from_str(val.trim(), "%Y-%m-%d").map_err(|_| {
            Status::invalid_argument(format!("Invalid YYYY-MM-DD date in '{field}': '{val}'"))
        })
    }

    fn verify_context(
        &self,
        raw_opt: Option<&RlsContext>,
    ) -> Result<VerifiedTenantContext, Status> {
        let raw = raw_opt.ok_or_else(|| Status::unauthenticated("Missing RlsContext"))?;
        let tenant_id = Self::parse_uuid("context.tenant_id", &raw.tenant_id)?;
        let company_id = Self::parse_uuid("context.company_id", &raw.company_id)?;
        let branch_id = Self::parse_opt_uuid("context.branch_id", &raw.branch_id)?;
        let actor_id = Self::parse_uuid("context.actor_user_id", &raw.actor_user_id)?;

        VerifiedTenantContext::verify_from_rpc(
            tenant_id,
            company_id,
            branch_id,
            actor_id,
            raw.request_id.clone(),
            &raw.hmac_signature,
            &self.shared_secret,
        )
        .map_err(|e| Status::permission_denied(e.to_string()))
    }
}

#[tonic::async_trait]
impl StockEngineService for EngineState {
    async fn post_stock_document(
        &self,
        request: Request<PostStockDocumentRequest>,
    ) -> Result<Response<PostingSummary>, Status> {
        let req = request.into_inner();
        let ctx = self.verify_context(req.context.as_ref())?;
        let doc_id = Self::parse_uuid("stock_document_id", &req.stock_document_id)?;

        let mut rls_tx = RlsTransaction::begin(&self.pool, ctx)
            .await
            .map_err(|e| Status::internal(e.to_string()))?;

        let out = post_stock_document_in_tx(
            &mut rls_tx,
            doc_id,
            &req.idempotency_key,
            req.post_accounting_gl,
        )
        .await
        .map_err(|e| Status::failed_precondition(e.to_string()))?;

        rls_tx
            .commit()
            .await
            .map_err(|e| Status::internal(e.to_string()))?;

        Ok(Response::new(PostingSummary {
            success: true,
            document_id: out.document_id.to_string(),
            document_no: out.doc_no,
            new_status: out.new_status,
            gl_posted: out.gl_posted,
            stock_ledger_entry_ids: out
                .stock_ledger_entry_ids
                .into_iter()
                .map(|u| u.to_string())
                .collect(),
            gl_entry_ids: out
                .gl_entry_ids
                .into_iter()
                .map(|u| u.to_string())
                .collect(),
        }))
    }

    async fn reverse_stock_document(
        &self,
        request: Request<ReverseStockDocumentRequest>,
    ) -> Result<Response<PostingSummary>, Status> {
        let req = request.into_inner();
        let ctx = self.verify_context(req.context.as_ref())?;
        let doc_id = Self::parse_uuid("stock_document_id", &req.stock_document_id)?;
        let rev_date = Self::parse_date("reversal_date", &req.reversal_date)?;

        let mut rls_tx = RlsTransaction::begin(&self.pool, ctx)
            .await
            .map_err(|e| Status::internal(e.to_string()))?;

        let out = reverse_stock_document_in_tx(
            &mut rls_tx,
            doc_id,
            rev_date,
            &req.idempotency_key,
            req.reverse_accounting_gl,
        )
        .await
        .map_err(|e| Status::failed_precondition(e.to_string()))?;

        rls_tx
            .commit()
            .await
            .map_err(|e| Status::internal(e.to_string()))?;

        Ok(Response::new(PostingSummary {
            success: true,
            document_id: out.document_id.to_string(),
            document_no: out.doc_no,
            new_status: out.new_status,
            gl_posted: out.gl_posted,
            stock_ledger_entry_ids: out
                .stock_ledger_entry_ids
                .into_iter()
                .map(|u| u.to_string())
                .collect(),
            gl_entry_ids: out
                .gl_entry_ids
                .into_iter()
                .map(|u| u.to_string())
                .collect(),
        }))
    }

    async fn reserve_atp_stock(
        &self,
        request: Request<ReserveAtpStockRequest>,
    ) -> Result<Response<ReserveAtpStockResponse>, Status> {
        let req = request.into_inner();
        let ctx = self.verify_context(req.context.as_ref())?;
        let source_id = Self::parse_uuid("source_id", &req.source_id)?;

        let mut lines = Vec::with_capacity(req.lines.len());
        for l in req.lines {
            lines.push(AtpLineInput {
                warehouse_id: Self::parse_uuid("warehouse_id", &l.warehouse_id)?,
                item_id: Self::parse_uuid("item_id", &l.item_id)?,
                batch_no: l.batch_no,
                base_qty_requested: Self::parse_decimal(
                    "base_qty_requested",
                    &l.base_qty_requested,
                )?,
            });
        }

        let mut rls_tx = RlsTransaction::begin(&self.pool, ctx)
            .await
            .map_err(|e| Status::internal(e.to_string()))?;

        let outcome = reserve_atp_stock_in_tx(&mut rls_tx, &req.source_doctype, source_id, lines)
            .await
            .map_err(|e| Status::failed_precondition(e.to_string()))?;

        if outcome.reserved {
            rls_tx
                .commit()
                .await
                .map_err(|e| Status::internal(e.to_string()))?;
        }

        Ok(Response::new(ReserveAtpStockResponse {
            reserved: outcome.reserved,
            reservation_batch_id: outcome
                .reservation_ids
                .first()
                .map(|id| id.to_string())
                .unwrap_or_default(),
            shortages: outcome
                .shortages
                .into_iter()
                .map(|s| AtpShortageItem {
                    item_id: s.item_id.to_string(),
                    warehouse_id: s.warehouse_id.to_string(),
                    requested_base_qty: s.requested_base_qty.to_string(),
                    available_base_qty: s.available_base_qty.to_string(),
                })
                .collect(),
        }))
    }

    async fn fulfill_atp_reservation(
        &self,
        request: Request<FulfillAtpReservationRequest>,
    ) -> Result<Response<ReleaseAtpReservationResponse>, Status> {
        let req = request.into_inner();
        let ctx = self.verify_context(req.context.as_ref())?;
        let source_id = Self::parse_uuid("source_id", &req.source_id)?;

        let mut lines = Vec::with_capacity(req.delivered_lines.len());
        for l in req.delivered_lines {
            lines.push(AtpLineInput {
                warehouse_id: Self::parse_uuid("warehouse_id", &l.warehouse_id)?,
                item_id: Self::parse_uuid("item_id", &l.item_id)?,
                batch_no: l.batch_no,
                base_qty_requested: Self::parse_decimal(
                    "base_qty_requested",
                    &l.base_qty_requested,
                )?,
            });
        }

        let mut rls_tx = RlsTransaction::begin(&self.pool, ctx)
            .await
            .map_err(|e| Status::internal(e.to_string()))?;

        let count =
            fulfill_atp_reservation_in_tx(&mut rls_tx, &req.source_doctype, source_id, lines)
                .await
                .map_err(|e| Status::failed_precondition(e.to_string()))?;

        rls_tx
            .commit()
            .await
            .map_err(|e| Status::internal(e.to_string()))?;

        Ok(Response::new(ReleaseAtpReservationResponse {
            released: count > 0,
            released_line_count: count,
        }))
    }

    async fn release_atp_reservation(
        &self,
        request: Request<ReleaseAtpReservationRequest>,
    ) -> Result<Response<ReleaseAtpReservationResponse>, Status> {
        let req = request.into_inner();
        let ctx = self.verify_context(req.context.as_ref())?;
        let source_id = Self::parse_uuid("source_id", &req.source_id)?;

        let mut rls_tx = RlsTransaction::begin(&self.pool, ctx)
            .await
            .map_err(|e| Status::internal(e.to_string()))?;

        let count = release_atp_reservation_in_tx(&mut rls_tx, &req.source_doctype, source_id)
            .await
            .map_err(|e| Status::failed_precondition(e.to_string()))?;

        rls_tx
            .commit()
            .await
            .map_err(|e| Status::internal(e.to_string()))?;

        Ok(Response::new(ReleaseAtpReservationResponse {
            released: count > 0,
            released_line_count: count,
        }))
    }

    async fn run_valuation_repost(
        &self,
        request: Request<RunValuationRepostRequest>,
    ) -> Result<Response<RunValuationRepostResponse>, Status> {
        let req = request.into_inner();
        let ctx = self.verify_context(req.context.as_ref())?;

        let mut rls_tx = RlsTransaction::begin(&self.pool, ctx)
            .await
            .map_err(|e| Status::internal(e.to_string()))?;

        let (processed, rows) = run_valuation_repost_in_tx(
            &mut rls_tx,
            req.max_queue_items.max(1),
            req.post_cogs_adjustment_gl,
        )
        .await
        .map_err(|e| Status::failed_precondition(e.to_string()))?;

        rls_tx
            .commit()
            .await
            .map_err(|e| Status::internal(e.to_string()))?;

        Ok(Response::new(RunValuationRepostResponse {
            processed_items: processed,
            recalculated_ledger_rows: rows,
        }))
    }

    async fn post_landed_cost(
        &self,
        request: Request<PostLandedCostRequest>,
    ) -> Result<Response<PostingSummary>, Status> {
        let req = request.into_inner();
        let ctx = self.verify_context(req.context.as_ref())?;
        let voucher_id = Self::parse_uuid("voucher_id", &req.voucher_id)?;

        let mut rls_tx = RlsTransaction::begin(&self.pool, ctx)
            .await
            .map_err(|e| Status::internal(e.to_string()))?;

        let out = post_landed_cost_in_tx(
            &mut rls_tx,
            voucher_id,
            &req.idempotency_key,
            req.post_accounting_gl,
        )
        .await
        .map_err(|e| Status::failed_precondition(e.to_string()))?;

        rls_tx
            .commit()
            .await
            .map_err(|e| Status::internal(e.to_string()))?;

        Ok(Response::new(PostingSummary {
            success: true,
            document_id: out.voucher_id.to_string(),
            document_no: out.voucher_no,
            new_status: out.new_status,
            gl_posted: out.gl_posted,
            stock_ledger_entry_ids: out
                .adjustment_sle_ids
                .into_iter()
                .map(|u| u.to_string())
                .collect(),
            gl_entry_ids: out
                .gl_entry_ids
                .into_iter()
                .map(|u| u.to_string())
                .collect(),
        }))
    }
}

#[tonic::async_trait]
impl GlEngineService for EngineState {
    async fn post_accounting_voucher(
        &self,
        request: Request<PostAccountingVoucherRequest>,
    ) -> Result<Response<PostingSummary>, Status> {
        let req = request.into_inner();
        let ctx = self.verify_context(req.context.as_ref())?;
        let voucher_id = Self::parse_uuid("voucher_id", &req.voucher_id)?;
        let posting_date = Self::parse_date("posting_date", &req.posting_date)?;
        let branch_id = ctx.branch_id;

        let mut lines = Vec::with_capacity(req.lines.len());
        for l in req.lines {
            let (debit_amt, curr_d, rate_d) = match l.debit {
                Some(m) => (
                    Self::parse_decimal("debit.amount", &m.amount)?,
                    m.currency,
                    Self::parse_decimal("debit.exchange_rate", &m.exchange_rate)?,
                ),
                None => (Decimal::ZERO, String::new(), Decimal::ONE),
            };
            let (credit_amt, curr_c, rate_c) = match l.credit {
                Some(m) => (
                    Self::parse_decimal("credit.amount", &m.amount)?,
                    m.currency,
                    Self::parse_decimal("credit.exchange_rate", &m.exchange_rate)?,
                ),
                None => (Decimal::ZERO, String::new(), Decimal::ONE),
            };
            let currency = if !curr_d.is_empty() {
                curr_d
            } else if !curr_c.is_empty() {
                curr_c
            } else {
                "IDR".to_string()
            };
            let rate = if debit_amt > Decimal::ZERO && rate_d > Decimal::ZERO {
                rate_d
            } else if rate_c > Decimal::ZERO {
                rate_c
            } else {
                Decimal::ONE
            };

            lines.push(DeterminationQuery {
                event_key: l.event_key,
                explicit_account_id: Self::parse_opt_uuid(
                    "explicit_account_id",
                    &l.explicit_account_id,
                )?,
                branch_id,
                warehouse_id: Self::parse_opt_uuid("warehouse_id", &l.warehouse_id)?,
                item_category_id: Self::parse_opt_uuid("item_category_id", &l.item_category_id)?,
                partner_group: (!l.partner_group.is_empty()).then_some(l.partner_group),
                payment_method: (!l.payment_method.is_empty()).then_some(l.payment_method),
                cost_center_id: Self::parse_opt_uuid("cost_center_id", &l.cost_center_id)?,
                party_type: (!l.party_type.is_empty()).then_some(l.party_type),
                party_id: Self::parse_opt_uuid("party_id", &l.party_id)?,
                currency,
                exchange_rate: rate,
                debit_tx: debit_amt,
                credit_tx: credit_amt,
            });
        }

        let cmd = PostVoucherCommand {
            voucher_doctype: req.voucher_doctype,
            voucher_id,
            voucher_no: req.voucher_no,
            posting_date,
            idempotency_key: req.idempotency_key,
            lines,
        };

        let mut rls_tx = RlsTransaction::begin(&self.pool, ctx)
            .await
            .map_err(|e| Status::internal(e.to_string()))?;

        let out = post_accounting_voucher_in_tx(&mut rls_tx, &cmd)
            .await
            .map_err(|e| Status::failed_precondition(e.to_string()))?;

        rls_tx
            .commit()
            .await
            .map_err(|e| Status::internal(e.to_string()))?;

        Ok(Response::new(PostingSummary {
            success: true,
            document_id: out.voucher_id.to_string(),
            document_no: out.voucher_no,
            new_status: "POSTED".to_string(),
            gl_posted: true,
            stock_ledger_entry_ids: Vec::new(),
            gl_entry_ids: out
                .gl_entry_ids
                .into_iter()
                .map(|u| u.to_string())
                .collect(),
        }))
    }

    async fn post_invoice(
        &self,
        request: Request<PostInvoiceRequest>,
    ) -> Result<Response<PostingSummary>, Status> {
        let req = request.into_inner();
        let ctx = self.verify_context(req.context.as_ref())?;
        let inv_id = Self::parse_uuid("invoice_id", &req.invoice_id)?;

        let mut rls_tx = RlsTransaction::begin(&self.pool, ctx)
            .await
            .map_err(|e| Status::internal(e.to_string()))?;

        let out = post_invoice_in_tx(
            &mut rls_tx,
            inv_id,
            &req.idempotency_key,
            req.post_accounting_gl,
            req.inventory_module_enabled,
        )
        .await
        .map_err(|e| Status::failed_precondition(e.to_string()))?;

        rls_tx
            .commit()
            .await
            .map_err(|e| Status::internal(e.to_string()))?;

        Ok(Response::new(PostingSummary {
            success: true,
            document_id: out.document_id.to_string(),
            document_no: out.document_no,
            new_status: out.new_status,
            gl_posted: out.gl_posted,
            stock_ledger_entry_ids: Vec::new(),
            gl_entry_ids: out
                .gl_entry_ids
                .into_iter()
                .map(|u| u.to_string())
                .collect(),
        }))
    }

    async fn post_payment(
        &self,
        request: Request<PostPaymentRequest>,
    ) -> Result<Response<PostingSummary>, Status> {
        let req = request.into_inner();
        let ctx = self.verify_context(req.context.as_ref())?;
        let pay_id = Self::parse_uuid("payment_id", &req.payment_id)?;

        let mut rls_tx = RlsTransaction::begin(&self.pool, ctx)
            .await
            .map_err(|e| Status::internal(e.to_string()))?;

        let out = post_payment_in_tx(
            &mut rls_tx,
            pay_id,
            &req.idempotency_key,
            req.post_accounting_gl,
        )
        .await
        .map_err(|e| Status::failed_precondition(e.to_string()))?;

        rls_tx
            .commit()
            .await
            .map_err(|e| Status::internal(e.to_string()))?;

        Ok(Response::new(PostingSummary {
            success: true,
            document_id: out.document_id.to_string(),
            document_no: out.document_no,
            new_status: out.new_status,
            gl_posted: out.gl_posted,
            stock_ledger_entry_ids: Vec::new(),
            gl_entry_ids: out
                .gl_entry_ids
                .into_iter()
                .map(|u| u.to_string())
                .collect(),
        }))
    }

    async fn reverse_accounting_voucher(
        &self,
        request: Request<ReverseAccountingVoucherRequest>,
    ) -> Result<Response<PostingSummary>, Status> {
        let req = request.into_inner();
        let ctx = self.verify_context(req.context.as_ref())?;
        let voucher_id = Self::parse_uuid("voucher_id", &req.voucher_id)?;
        let rev_date = Self::parse_date("reversal_date", &req.reversal_date)?;

        let mut rls_tx = RlsTransaction::begin(&self.pool, ctx)
            .await
            .map_err(|e| Status::internal(e.to_string()))?;

        let out = reverse_accounting_voucher_in_tx(
            &mut rls_tx,
            &req.voucher_doctype,
            voucher_id,
            rev_date,
            &req.idempotency_key,
        )
        .await
        .map_err(|e| Status::failed_precondition(e.to_string()))?;

        rls_tx
            .commit()
            .await
            .map_err(|e| Status::internal(e.to_string()))?;

        Ok(Response::new(PostingSummary {
            success: true,
            document_id: out.voucher_id.to_string(),
            document_no: out.voucher_no,
            new_status: "REVERSED".to_string(),
            gl_posted: true,
            stock_ledger_entry_ids: Vec::new(),
            gl_entry_ids: out
                .gl_entry_ids
                .into_iter()
                .map(|u| u.to_string())
                .collect(),
        }))
    }

    async fn backfill_invoicing_history(
        &self,
        request: Request<BackfillInvoicingHistoryRequest>,
    ) -> Result<Response<BackfillInvoicingHistoryResponse>, Status> {
        let req = request.into_inner();
        let ctx = self.verify_context(req.context.as_ref())?;
        let from_date = Self::parse_date("from_date", &req.from_date)?;
        let to_date = Self::parse_date("to_date", &req.to_date)?;

        let mut rls_tx = RlsTransaction::begin(&self.pool, ctx)
            .await
            .map_err(|e| Status::internal(e.to_string()))?;

        let (vouchers, gls) = backfill_invoicing_history_in_tx(
            &mut rls_tx,
            from_date,
            to_date,
            req.inventory_module_enabled,
            req.dry_run,
        )
        .await
        .map_err(|e| Status::failed_precondition(e.to_string()))?;

        if !req.dry_run {
            rls_tx
                .commit()
                .await
                .map_err(|e| Status::internal(e.to_string()))?;
        }

        Ok(Response::new(BackfillInvoicingHistoryResponse {
            success: true,
            vouchers_processed: vouchers,
            gl_entries_created: gls,
            warnings: Vec::new(),
        }))
    }
}

#[tonic::async_trait]
impl MatchingEngineService for EngineState {
    async fn validate_purchase_match(
        &self,
        request: Request<ValidatePurchaseMatchRequest>,
    ) -> Result<Response<ValidatePurchaseMatchResponse>, Status> {
        let req = request.into_inner();
        let ctx = self.verify_context(req.context.as_ref())?;
        let inv_id = Self::parse_uuid("invoice_id", &req.invoice_id)?;
        let po_id = Self::parse_uuid("purchase_order_id", &req.purchase_order_id)?;
        let qty_tol = Self::parse_decimal("qty_tolerance_pct", &req.qty_tolerance_pct)?;
        let price_tol = Self::parse_decimal("price_tolerance_pct", &req.price_tolerance_pct)?;
        let sub_id = Self::parse_opt_uuid("submitter_user_id", &req.submitter_user_id)?;
        let app_id = Self::parse_opt_uuid("approver_user_id", &req.approver_user_id)?;

        let mut rls_tx = RlsTransaction::begin(&self.pool, ctx)
            .await
            .map_err(|e| Status::internal(e.to_string()))?;

        let report = validate_purchase_match_in_tx(
            &mut rls_tx,
            &PurchaseMatchCommand {
                invoice_id: inv_id,
                purchase_order_id: po_id,
                policy: MatchPolicy {
                    require_goods_receipt: req.require_goods_receipt,
                    qty_tolerance_pct: qty_tol,
                    price_tolerance_pct: price_tol,
                },
                submitter_id: sub_id,
                approver_id: app_id,
            },
        )
        .await
        .map_err(|e| Status::failed_precondition(e.to_string()))?;

        rls_tx
            .commit()
            .await
            .map_err(|e| Status::internal(e.to_string()))?;

        Ok(Response::new(ValidatePurchaseMatchResponse {
            matched: report.matched,
            discrepancies: report
                .discrepancies
                .into_iter()
                .map(|d| MatchDiscrepancy {
                    item_id: d.item_id.map(|u| u.to_string()).unwrap_or_default(),
                    code: d.code,
                    message: d.message,
                })
                .collect(),
        }))
    }
}

#[tokio::main]
async fn main() -> Result<(), Box<dyn std::error::Error>> {
    dotenvy::from_filename("../.env").ok();
    dotenvy::dotenv().ok();
    tracing_subscriber::fmt::init();

    let db_url = std::env::var("DATABASE_URL")
        .expect("CRITICAL: DATABASE_URL (erpqu_app least-privilege role) must be configured");
    let secret = std::env::var("INTERNAL_RPC_SHARED_SECRET")
        .expect("CRITICAL: INTERNAL_RPC_SHARED_SECRET must be configured");
    if secret.len() < 32 {
        panic!("CRITICAL: INTERNAL_RPC_SHARED_SECRET must be at least 32 characters");
    }

    let addr_str = std::env::var("ENGINE_GRPC_ADDR").unwrap_or_else(|_| "127.0.0.1:50051".into());
    let addr: SocketAddr = addr_str.parse()?;

    let http_addr_str =
        std::env::var("ENGINE_HTTP_RPC_ADDR").unwrap_or_else(|_| "127.0.0.1:50052".into());
    let http_addr: SocketAddr = http_addr_str.parse()?;

    let pool = PgPoolOptions::new()
        .max_connections(32)
        .min_connections(2)
        .connect(&db_url)
        .await?;

    let shared_secret = Arc::new(secret.into_bytes());

    let nats_url =
        std::env::var("NATS_URL").unwrap_or_else(|_| "nats://127.0.0.1:4223".to_string());
    let outbox_notifier = outbox_relay::spawn_background_relay(pool.clone(), nats_url.clone());

    let state = EngineState {
        pool: pool.clone(),
        shared_secret: shared_secret.clone(),
    };

    let http_router = http_rpc::build_http_rpc_router(http_rpc::HttpRpcState {
        pool,
        shared_secret,
        nats_url: Arc::new(nats_url.clone()),
        outbox_notifier,
        metrics: Arc::new(http_rpc::RpcMetrics::default()),
    });
    let http_listener = tokio::net::TcpListener::bind(http_addr).await?;

    tracing::info!(
        "ErpQu Core Engine Daemon listening on gRPC {}, Internal HTTP-RPC {}, NATS Outbox Relay -> {}",
        addr,
        http_addr,
        nats_url
    );

    let grpc_fut = Server::builder()
        .add_service(StockEngineServiceServer::new(state.clone()))
        .add_service(GlEngineServiceServer::new(state.clone()))
        .add_service(MatchingEngineServiceServer::new(state))
        .serve(addr);

    tokio::select! {
        res = grpc_fut => res?,
        res = axum::serve(http_listener, http_router) => res?,
    }

    Ok(())
}
