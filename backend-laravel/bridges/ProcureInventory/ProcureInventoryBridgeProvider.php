<?php

declare(strict_types=1);

namespace ErpQu\Bridges\ProcureInventory;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use ErpQu\Platform\Kernel\BridgeHookBus;
use ErpQu\Platform\Kernel\DocumentStateConflictException;
use ErpQu\Platform\Kernel\TenantContext;
use ErpQu\Platform\Kernel\TenantDb;
use ErpQu\Platform\Workflow\WorkflowEngineService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

/**
 * Auto-Bridge: `procurement` <-> `inventory` (`bridge.procure_inventory`).
 * Converts Approved POs to Goods Receipts (net of PO line discounts & remaining unreceived qty)
 * and tracks PO `qty_received_base` for 3-Way Match.
 *
 * Note: Landed Cost allocation is executed 100% append-only inside Rust (`RustEngineClient::postLandedCost`)
 * with zero direct PHP writes to `inventory.stock_ledger_entries`.
 */
final class ProcureInventoryBridgeProvider extends ServiceProvider
{
    public function boot(BridgeHookBus $hookBus): void
    {
        // 1. Update PO received quantities when a linked Goods Receipt is posted
        $hookBus->registerForBridge('bridge.procure_inventory', 'inventory.document.posted', function (TenantContext $ctx, array $payload): void {
            if (($payload['doc_type'] ?? '') !== 'GOODS_RECEIPT' || ($payload['source_doctype'] ?? '') !== 'procurement.po' || empty($payload['source_id'])) {
                return;
            }

            $poId = (string) $payload['source_id'];
            $docId = (string) $payload['document_id'];

            TenantDb::transaction($ctx, static function () use ($ctx, $poId, $docId): void {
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
                DB::update('UPDATE procurement.purchase_orders SET receipt_status = ? WHERE company_id = ?::uuid AND id = ?::uuid', [$status, $ctx->companyId, $poId]);
            });
        });

        // 2. Bridge Route: 1-Click Convert Approved PO -> Goods Receipt (Remaining Qty & Net Discounted Cost)
        Route::prefix('api/v1/bridges/procure-inventory')
            ->middleware(['api', 'erpqu.auth', 'erpqu.module:bridge.procure_inventory', 'erpqu.perm:inventory.documents.write'])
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

                return TenantDb::transaction($ctx, static function () use ($poId, $data, $ctx, $workflow): JsonResponse {
                    $po = DB::selectOne(
                        'SELECT * FROM procurement.purchase_orders WHERE company_id = ?::uuid AND id = ?::uuid FOR UPDATE',
                        [$ctx->companyId, $poId]
                    );
                    if ($po === null || (string) $po->status !== 'APPROVED') {
                        throw new DocumentStateConflictException(
                            'Purchase Order must exist and be APPROVED before receiving goods.',
                            'po_not_approved'
                        );
                    }

                    $lines = DB::select(
                        'SELECT * FROM procurement.purchase_order_lines WHERE purchase_order_id = ?::uuid ORDER BY line_no ASC',
                        [$poId]
                    );

                    $hundred = BigDecimal::of('100');
                    $pendingLines = [];
                    foreach ($lines as $l) {
                        $remBase = BigDecimal::of((string) $l->base_qty)
                            ->minus(BigDecimal::of((string) $l->qty_received_base));
                        if ($remBase->isLessThanOrEqualTo(BigDecimal::zero())) {
                            continue;
                        }

                        $factor = BigDecimal::of((string) $l->conversion_factor);
                        $remQty = $remBase->dividedBy($factor, 4, RoundingMode::HALF_UP);
                        $discPct = BigDecimal::of((string) ($l->disc_pct ?? '0'));
                        $netUnitCost = BigDecimal::of((string) $l->unit_price)
                            ->multipliedBy($hundred->minus($discPct))
                            ->dividedBy($hundred, 6, RoundingMode::HALF_UP);

                        $pendingLines[] = [
                            'item_id' => $l->item_id,
                            'uom_id' => $l->uom_id,
                            'conversion_factor' => (string) $factor,
                            'qty' => (string) $remQty,
                            'base_qty' => (string) $remBase->toScale(6, RoundingMode::HALF_UP),
                            'unit_cost' => (string) $netUnitCost,
                            'source_line_id' => $l->id,
                        ];
                    }

                    if ($pendingLines === []) {
                        throw new DocumentStateConflictException(
                            "Purchase Order {$po->po_no} has already been fully received.",
                            'po_already_received'
                        );
                    }

                    $branchRow = DB::selectOne('SELECT code FROM kernel.branches WHERE company_id = ?::uuid AND id = ?::uuid', [$ctx->companyId, $po->branch_id]);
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

                    foreach ($pendingLines as $idx => $pl) {
                        DB::insert(
                            <<<'SQL'
                            INSERT INTO inventory.stock_document_lines (
                                tenant_id, document_id, line_no, item_id, uom_id, conversion_factor,
                                qty, base_qty, unit_cost, source_line_id
                            )
                            VALUES (?::uuid, ?::uuid, ?, ?::uuid, ?::uuid, ?, ?, ?, ?, ?::uuid)
                            SQL,
                            [
                                $ctx->tenantId,
                                $docId,
                                $idx + 1,
                                $pl['item_id'],
                                $pl['uom_id'],
                                $pl['conversion_factor'],
                                $pl['qty'],
                                $pl['base_qty'],
                                $pl['unit_cost'],
                                $pl['source_line_id'],
                            ]
                        );
                    }

                    return response()->json([
                        'data' => ['goods_receipt_id' => $docId, 'doc_no' => $docNo, 'status' => 'SUBMITTED'],
                    ], 201);
                });
            });
    }
}
