<?php

declare(strict_types=1);

namespace ErpQu\Bridges\ProcureInventory;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use ErpQu\Platform\Kernel\BridgeHookBus;
use ErpQu\Platform\Kernel\RustEngineClient;
use ErpQu\Platform\Kernel\TenantContext;
use ErpQu\Platform\Workflow\WorkflowEngineService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Auto-Bridge: `procurement` <-> `inventory` (`bridge.procure_inventory`).
 * Converts Approved POs to Goods Receipts, tracks PO `qty_received_base` for 3-Way Match,
 * and distributes Landed Cost freight into `inventory.valuation_repost_queue` + Rust Repost!
 */
final class ProcureInventoryBridgeProvider extends ServiceProvider
{
    public function boot(BridgeHookBus $hookBus, RustEngineClient $rustEngine): void
    {
        // 1. Update PO received quantities when a linked Goods Receipt is posted
        $hookBus->registerForBridge('bridge.procure_inventory', 'inventory.document.posted', function (TenantContext $ctx, array $payload): void {
            if (($payload['doc_type'] ?? '') !== 'GOODS_RECEIPT' || ($payload['source_doctype'] ?? '') !== 'procurement.po' || empty($payload['source_id'])) {
                return;
            }

            $poId = (string) $payload['source_id'];
            $docId = (string) $payload['document_id'];

            DB::transaction(static function () use ($poId, $docId): void {
                $lines = DB::select('SELECT base_qty, source_line_id FROM inventory.stock_document_lines WHERE document_id = ?::uuid', [$docId]);
                foreach ($lines as $l) {
                    if (!empty($l->source_line_id)) {
                        DB::update(
                            'UPDATE procurement.purchase_order_lines SET qty_received_base = qty_received_base + ? WHERE id = ?::uuid',
                            [$l->base_qty, $l->source_line_id]
                        );
                    }
                }

                $rem = DB::selectOne(
                    'SELECT COUNT(*) AS unreceived FROM procurement.purchase_order_lines WHERE purchase_order_id = ?::uuid AND qty_received_base < base_qty',
                    [$poId]
                );
                $status = ((int) ($rem->unreceived ?? 0)) === 0 ? 'RECEIVED' : 'PARTIAL_RECEIVED';
                DB::update('UPDATE procurement.purchase_orders SET receipt_status = ? WHERE id = ?::uuid', [$status, $poId]);
            });
        });

        // 2. Allocate Landed Cost across Goods Receipt Stock Ledger Entries & trigger Rust Backdated Repost!
        $hookBus->registerForBridge('bridge.procure_inventory', 'procurement.landed_cost.posted', function (TenantContext $ctx, array $payload) use ($rustEngine): array {
            /** @var list<string> $receiptIds */
            $receiptIds = $payload['target_receipt_ids'];
            $addedTotal = BigDecimal::of((string) $payload['total_additional_cost']);
            $lcvId = (string) $payload['voucher_id'];

            DB::transaction(static function () use ($ctx, $receiptIds, $addedTotal, $lcvId): void {
                $placeholders = implode(',', array_fill(0, count($receiptIds), '?::uuid'));
                $sleRows = DB::select(
                    <<<SQL
                    SELECT id, warehouse_id, item_id, posting_date, posting_datetime, base_qty_change, incoming_rate_base, stock_value_diff
                    FROM inventory.stock_ledger_entries
                    WHERE voucher_doctype = 'inventory.stock_document'
                      AND voucher_id IN ({$placeholders})
                      AND is_reversal = FALSE
                      AND base_qty_change > 0
                    SQL,
                    $receiptIds
                );

                $totalBaseValue = BigDecimal::zero();
                foreach ($sleRows as $r) {
                    $totalBaseValue = $totalBaseValue->plus(BigDecimal::of((string) $r->stock_value_diff));
                }

                if ($totalBaseValue->isLessThanOrEqualTo(BigDecimal::zero())) {
                    return;
                }

                foreach ($sleRows as $r) {
                    $origVal = BigDecimal::of((string) $r->stock_value_diff);
                    $qty = BigDecimal::of((string) $r->base_qty_change);
                    $share = $addedTotal->multipliedBy($origVal)->dividedBy($totalBaseValue, 4, RoundingMode::HALF_UP);
                    $newVal = $origVal->plus($share);
                    $newRate = $newVal->dividedBy($qty, 6, RoundingMode::HALF_UP);

                    DB::update(
                        'UPDATE inventory.stock_ledger_entries SET incoming_rate_base = ?, stock_value_diff = ? WHERE id = ?::uuid AND posting_date = ?::date',
                        [(string) $newRate, (string) $newVal, $r->id, $r->posting_date]
                    );

                    DB::insert(
                        <<<'SQL'
                        INSERT INTO inventory.valuation_repost_queue (
                            tenant_id, company_id, warehouse_id, item_id, repost_from_dt, trigger_doctype, trigger_voucher_id
                        )
                        VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::timestamptz, 'procurement.landed_cost', ?::uuid)
                        SQL,
                        [$ctx->tenantId, $ctx->companyId, $r->warehouse_id, $r->item_id, $r->posting_datetime, $lcvId]
                    );
                }
            });

            return $rustEngine->runValuationRepost($ctx, 50);
        });

        // 3. Bridge Route: 1-Click Convert Approved PO -> Goods Receipt
        Route::prefix('api/v1/bridges/procure-inventory')
            ->middleware(['api', 'erpqu.auth', 'erpqu.module:bridge.procure_inventory'])
            ->post('/purchase-orders/{poId}/create-receipt', function (
                string $poId,
                Request $request,
                TenantContext $ctx,
                WorkflowEngineService $workflow,
            ): JsonResponse {
                $data = $request->validate([
                    'warehouse_id' => ['required', 'uuid'],
                    'posting_date' => ['required', 'date_format:Y-m-d'],
                ]);

                return DB::transaction(function () use ($poId, $data, $ctx, $workflow): JsonResponse {
                    $po = DB::selectOne('SELECT * FROM procurement.purchase_orders WHERE company_id = ?::uuid AND id = ?::uuid', [$ctx->companyId, $poId]);
                    if ($po === null || (string) $po->status !== 'APPROVED') {
                        throw new RuntimeException('Purchase Order must exist and be APPROVED before receiving goods.');
                    }

                    $branchRow = DB::selectOne('SELECT code FROM kernel.branches WHERE id = ?::uuid', [$po->branch_id]);
                    $docNo = $workflow->nextDocumentNumber($ctx, 'inventory.stock_document', 'GR/{BRANCH}/{YYYY}{MM}/', (string) ($branchRow->code ?? 'HQ'));
                    $docId = (string) Str::uuid7();

                    DB::insert(
                        <<<'SQL'
                        INSERT INTO inventory.stock_documents (
                            id, tenant_id, company_id, branch_id, doc_no, doc_type, status, posting_date,
                            target_warehouse_id, partner_id, source_doctype, source_id, created_by
                        )
                        VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, 'GOODS_RECEIPT', 'SUBMITTED', ?, ?::uuid, ?::uuid, 'procurement.po', ?::uuid, ?::uuid)
                        SQL,
                        [$docId, $ctx->tenantId, $ctx->companyId, $po->branch_id, $docNo, $data['posting_date'], $data['warehouse_id'], $po->vendor_id, $poId, $ctx->actorUserId]
                    );

                    $lines = DB::select('SELECT * FROM procurement.purchase_order_lines WHERE purchase_order_id = ?::uuid ORDER BY line_no ASC', [$poId]);
                    foreach ($lines as $idx => $l) {
                        DB::insert(
                            <<<'SQL'
                            INSERT INTO inventory.stock_document_lines (
                                tenant_id, document_id, line_no, item_id, uom_id, conversion_factor,
                                qty, base_qty, unit_cost, source_line_id
                            )
                            VALUES (?::uuid, ?::uuid, ?, ?::uuid, ?::uuid, ?, ?, ?, ?, ?::uuid)
                            SQL,
                            [$ctx->tenantId, $docId, $idx + 1, $l->item_id, $l->uom_id, $l->conversion_factor, $l->qty, $l->base_qty, $l->unit_price, $l->id]
                        );
                    }

                    return response()->json([
                        'data' => ['goods_receipt_id' => $docId, 'doc_no' => $docNo, 'status' => 'SUBMITTED'],
                    ], 201);
                });
            });
    }
}
