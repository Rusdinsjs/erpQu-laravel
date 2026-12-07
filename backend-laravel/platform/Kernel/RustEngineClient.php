<?php

declare(strict_types=1);

namespace ErpQu\Platform\Kernel;

use Illuminate\Support\Facades\Http;

/**
 * Single-Transaction ACID Bridge Client from Laravel 12 to `engine-daemon` (Rust).
 *
 * Automatically checks whether Auto-Bridges (such as `bridge.inventory_accounting`
 * or `bridge.invoicing_accounting`) are active on the TenantContext!
 */
final class RustEngineClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $sharedSecret,
        private readonly int $timeoutSeconds = 15,
    ) {
    }

    /**
     * Atomically transitions a Stock Document to POSTED, calculates Multi-UoM FIFO/MovingAvg,
     * and posts Perpetual GL Entries if `bridge.inventory_accounting` is active!
     *
     * @return array<string, mixed>
     */
    public function postStockDocument(
        TenantContext $ctx,
        string $stockDocumentId,
        string $idempotencyKey,
    ): array {
        return $this->send('/rpc/v1/stock/post', [
            'context' => $ctx->toRustRpcContext($this->sharedSecret),
            'stock_document_id' => $stockDocumentId,
            'idempotency_key' => $idempotencyKey,
            'post_accounting_gl' => $ctx->hasModuleOrBridge('bridge.inventory_accounting'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function reverseStockDocument(
        TenantContext $ctx,
        string $stockDocumentId,
        string $reversalDate,
        string $idempotencyKey,
    ): array {
        return $this->send('/rpc/v1/stock/reverse', [
            'context' => $ctx->toRustRpcContext($this->sharedSecret),
            'stock_document_id' => $stockDocumentId,
            'reversal_date' => $reversalDate,
            'idempotency_key' => $idempotencyKey,
            'reverse_accounting_gl' => $ctx->hasModuleOrBridge('bridge.inventory_accounting'),
        ]);
    }

    /**
     * @param list<array{warehouse_id: string, item_id: string, batch_no: string, base_qty_requested: string}> $lines
     * @return array<string, mixed>
     */
    public function reserveAtpStock(
        TenantContext $ctx,
        string $sourceDoctype,
        string $sourceId,
        array $lines,
    ): array {
        return $this->send('/rpc/v1/stock/reserve-atp', [
            'context' => $ctx->toRustRpcContext($this->sharedSecret),
            'source_doctype' => $sourceDoctype,
            'source_id' => $sourceId,
            'lines' => $lines,
        ]);
    }

    /**
     * Partially or fully fulfills active ATP reservations upon Delivery Order posting.
     *
     * @param list<array{warehouse_id: string, item_id: string, batch_no: string, base_qty_requested: string}> $deliveredLines
     * @return array<string, mixed>
     */
    public function fulfillAtpReservation(
        TenantContext $ctx,
        string $sourceDoctype,
        string $sourceId,
        array $deliveredLines,
    ): array {
        return $this->send('/rpc/v1/stock/fulfill-atp', [
            'context' => $ctx->toRustRpcContext($this->sharedSecret),
            'source_doctype' => $sourceDoctype,
            'source_id' => $sourceId,
            'delivered_lines' => $deliveredLines,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function releaseAtpReservation(
        TenantContext $ctx,
        string $sourceDoctype,
        string $sourceId,
    ): array {
        return $this->send('/rpc/v1/stock/release-atp', [
            'context' => $ctx->toRustRpcContext($this->sharedSecret),
            'source_doctype' => $sourceDoctype,
            'source_id' => $sourceId,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function runValuationRepost(TenantContext $ctx, int $maxQueueItems = 25): array
    {
        return $this->send('/rpc/v1/stock/repost-valuation', [
            'context' => $ctx->toRustRpcContext($this->sharedSecret),
            'max_queue_items' => $maxQueueItems,
            'post_cogs_adjustment_gl' => $ctx->hasModuleOrBridge('bridge.inventory_accounting'),
        ]);
    }

    /**
     * Atomically allocates Landed Cost Voucher (`BY_VALUE` or `BY_QTY`) as 100% append-only
     * SLE adjustments, posts Inventory/Freight Clearing GL, and runs backdated COGS repost in 1 tx.
     *
     * @return array<string, mixed>
     */
    public function postLandedCost(
        TenantContext $ctx,
        string $voucherId,
        string $idempotencyKey,
    ): array {
        return $this->send('/rpc/v1/stock/post-landed-cost', [
            'context' => $ctx->toRustRpcContext($this->sharedSecret),
            'voucher_id' => $voucherId,
            'idempotency_key' => $idempotencyKey,
            'post_accounting_gl' => $ctx->hasModuleOrBridge('bridge.inventory_accounting'),
        ]);
    }

    /**
     * @param array<string, mixed> $voucherCommand
     * @return array<string, mixed>
     */
    public function postAccountingVoucher(TenantContext $ctx, array $voucherCommand): array
    {
        return $this->send('/rpc/v1/gl/post', [
            'context' => $ctx->toRustRpcContext($this->sharedSecret),
            'command' => $voucherCommand,
        ]);
    }

    /**
     * Single-Transaction Atomic Invoice Posting Executor (Iron Rule #3 — Zero Split-Brain).
     * Flips `DRAFT -> POSTED` and posts balanced GL entries atomically when `bridge.invoicing_accounting` is active.
     *
     * @return array<string, mixed>
     */
    public function postInvoice(
        TenantContext $ctx,
        string $invoiceId,
        string $idempotencyKey,
    ): array {
        return $this->send('/rpc/v1/gl/post-invoice', [
            'context' => $ctx->toRustRpcContext($this->sharedSecret),
            'invoice_id' => $invoiceId,
            'idempotency_key' => $idempotencyKey,
            'post_accounting_gl' => $ctx->hasModuleOrBridge('bridge.invoicing_accounting'),
            'inventory_module_enabled' => $ctx->hasModuleOrBridge('inventory'),
        ]);
    }

    /**
     * Single-Transaction Atomic Payment Posting Executor (Iron Rule #3 — Zero Split-Brain).
     * Locks invoices in deterministic order, applies allocations, posts GL, and flips `DRAFT -> POSTED` in 1 tx.
     *
     * @return array<string, mixed>
     */
    public function postPayment(
        TenantContext $ctx,
        string $paymentId,
        string $idempotencyKey,
    ): array {
        return $this->send('/rpc/v1/gl/post-payment', [
            'context' => $ctx->toRustRpcContext($this->sharedSecret),
            'payment_id' => $paymentId,
            'idempotency_key' => $idempotencyKey,
            'post_accounting_gl' => $ctx->hasModuleOrBridge('bridge.invoicing_accounting'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function backfillInvoicingHistory(
        TenantContext $ctx,
        string $fromDate,
        string $toDate,
        bool $dryRun = false,
    ): array {
        return $this->send('/rpc/v1/gl/backfill-invoicing', [
            'context' => $ctx->toRustRpcContext($this->sharedSecret),
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'dry_run' => $dryRun,
            'inventory_module_enabled' => $ctx->hasModuleOrBridge('inventory'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function validatePurchaseMatch(
        TenantContext $ctx,
        string $invoiceId,
        string $purchaseOrderId,
        string $qtyTolerancePct = '0.00',
        string $priceTolerancePct = '0.00',
        ?string $submitterId = null,
        ?string $approverId = null,
    ): array {
        return $this->send('/rpc/v1/matching/validate', [
            'context' => $ctx->toRustRpcContext($this->sharedSecret),
            'invoice_id' => $invoiceId,
            'purchase_order_id' => $purchaseOrderId,
            'require_goods_receipt' => $ctx->hasModuleOrBridge('inventory'),
            'qty_tolerance_pct' => $qtyTolerancePct,
            'price_tolerance_pct' => $priceTolerancePct,
            'submitter_id' => $submitterId,
            'approver_id' => $approverId,
        ]);
    }

    /**
     * Flushes pending tenant-scoped `kernel.outbox_events` to NATS JetStream via Rust Outbox Relay.
     *
     * @return array<string, mixed>
     */
    public function relayOutbox(TenantContext $ctx, int $batchSize = 50): array
    {
        return $this->send('/rpc/v1/outbox/relay', [
            'context' => $ctx->toRustRpcContext($this->sharedSecret),
            'batch_size' => $batchSize,
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function send(string $endpoint, array $payload): array
    {
        $url = rtrim($this->baseUrl, '/') . $endpoint;
        $reqId = isset($payload['context']['request_id']) ? (string) $payload['context']['request_id'] : '';
        $client = Http::timeout($this->timeoutSeconds)->acceptJson();
        if ($reqId !== '') {
            $client = $client->withHeaders(['X-Request-Id' => $reqId]);
        }
        $response = $client->post($url, $payload);

        if ($response->failed()) {
            $body = $response->json();
            $errCode = is_array($body) && isset($body['error']) ? (string) $body['error'] : 'rust_engine_rejected';
            $msg = is_array($body) ? (string) ($body['message'] ?? $response->body()) : $response->body();

            throw new RustEngineRejectionException($endpoint, $errCode, $msg, $response->status());
        }

        /** @var array<string, mixed> $decoded */
        $decoded = $response->json();

        return $decoded;
    }
}
