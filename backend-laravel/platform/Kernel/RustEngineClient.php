<?php

declare(strict_types=1);

namespace ErpQu\Platform\Kernel;

use Illuminate\Support\Facades\Http;
use RuntimeException;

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
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function send(string $endpoint, array $payload): array
    {
        $url = rtrim($this->baseUrl, '/') . $endpoint;
        $response = Http::timeout(10)->acceptJson()->post($url, $payload);

        if ($response->failed()) {
            $body = $response->json();
            $msg = is_array($body) ? ($body['message'] ?? $response->body()) : $response->body();
            throw new RuntimeException("Rust Core Engine rejected [{$endpoint}]: {$msg}");
        }

        /** @var array<string, mixed> $decoded */
        $decoded = $response->json();

        return $decoded;
    }
}
