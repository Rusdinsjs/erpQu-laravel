<?php

declare(strict_types=1);

namespace ErpQu\Bridges\SalesInventory;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use ErpQu\Platform\Kernel\BridgeHookBus;
use ErpQu\Platform\Kernel\DocumentStateConflictException;
use ErpQu\Platform\Kernel\RustEngineClient;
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
 * Auto-Bridge: `sales` <-> `inventory` (`bridge.sales_inventory`).
 * Injects real-time ATP Stock Reservation & Partial Fulfillment via Rust Engine,
 * plus duplicate-safe 1-Click SO -> Delivery Order conversion.
 */
final class SalesInventoryBridgeProvider extends ServiceProvider
{
    public function boot(BridgeHookBus $hookBus, RustEngineClient $rustEngine): void
    {
        // 1. Reserve ATP Stock automatically when a Sales Order is approved (if warehouse_id is provided or default DC exists)
        $hookBus->registerForBridge('bridge.sales_inventory', 'sales.order.approved', function (TenantContext $ctx, array $payload) use ($rustEngine): array {
            $orderId = (string) $payload['order_id'];
            $warehouseId = $payload['warehouse_id'] ?? null;

            [$resolvedWarehouseId, $lines] = TenantDb::transaction($ctx, static function () use ($ctx, $orderId, $warehouseId, $payload): array {
                $whId = $warehouseId;
                if ($whId === null || $whId === '') {
                    $wh = DB::selectOne(
                        'SELECT id FROM inventory.warehouses WHERE company_id = ?::uuid AND branch_id = ?::uuid AND is_active = TRUE ORDER BY code ASC, id ASC LIMIT 1',
                        [$ctx->companyId, $payload['branch_id']]
                    );
                    $whId = $wh !== null ? (string) $wh->id : null;
                }

                if ($whId === null) {
                    return [null, []];
                }

                $orderLines = DB::select('SELECT item_id, base_qty FROM sales.order_lines WHERE order_id = ?::uuid', [$orderId]);

                return [$whId, $orderLines];
            });

            if ($resolvedWarehouseId === null) {
                return ['reserved' => false, 'reason' => 'no_warehouse_configured'];
            }

            $atpLines = array_map(static fn (object $l): array => [
                'warehouse_id' => $resolvedWarehouseId,
                'item_id' => (string) $l->item_id,
                'batch_no' => '',
                'base_qty_requested' => (string) $l->base_qty,
            ], $lines);

            $outcome = $rustEngine->reserveAtpStock($ctx, 'sales.order', $orderId, $atpLines);
            if (!empty($outcome['reserved'])) {
                TenantDb::transaction($ctx, static function () use ($ctx, $orderId): void {
                    DB::update("UPDATE sales.orders SET fulfillment_status = 'RESERVED' WHERE company_id = ?::uuid AND id = ?::uuid", [$ctx->companyId, $orderId]);
                });
            }

            return $outcome;
        });

        // 2. When a Delivery Order linked to a Sales Order is posted in Inventory,
        //    partially/fully fulfill ATP reservation (preserving remaining unshipped ATP!) & update SO delivered qty!
        $hookBus->registerForBridge('bridge.sales_inventory', 'inventory.document.posted', function (TenantContext $ctx, array $payload) use ($rustEngine): void {
            if (($payload['doc_type'] ?? '') !== 'DELIVERY_ORDER' || ($payload['source_doctype'] ?? '') !== 'sales.order' || empty($payload['source_id'])) {
                return;
            }

            $orderId = (string) $payload['source_id'];
            $docId = (string) $payload['document_id'];

            [$whId, $docLines] = TenantDb::transaction($ctx, static function () use ($ctx, $docId, $payload): array {
                $warehouseId = $payload['source_warehouse_id'] ?? null;
                if ($warehouseId === null || $warehouseId === '') {
                    $docRow = DB::selectOne(
                        'SELECT source_warehouse_id FROM inventory.stock_documents WHERE company_id = ?::uuid AND id = ?::uuid',
                        [$ctx->companyId, $docId]
                    );
                    $warehouseId = $docRow !== null ? (string) ($docRow->source_warehouse_id ?? '') : '';
                }

                $lines = DB::select(
                    'SELECT item_id, batch_no, base_qty, source_line_id FROM inventory.stock_document_lines WHERE document_id = ?::uuid',
                    [$docId]
                );

                return [(string) $warehouseId, $lines];
            });

            if ($whId !== '' && $docLines !== []) {
                $deliveredAtpLines = array_map(static fn (object $dl): array => [
                    'warehouse_id' => $whId,
                    'item_id' => (string) $dl->item_id,
                    'batch_no' => (string) ($dl->batch_no ?? ''),
                    'base_qty_requested' => (string) $dl->base_qty,
                ], $docLines);

                $rustEngine->fulfillAtpReservation($ctx, 'sales.order', $orderId, $deliveredAtpLines);
            }

            TenantDb::transaction($ctx, static function () use ($ctx, $orderId, $docLines): void {
                foreach ($docLines as $dl) {
                    if (!empty($dl->source_line_id)) {
                        DB::update(
                            'UPDATE sales.order_lines SET qty_delivered_base = qty_delivered_base + ? WHERE id = ?::uuid',
                            [$dl->base_qty, $dl->source_line_id]
                        );
                    }
                }

                $rem = DB::selectOne(
                    'SELECT COUNT(*) AS unshipped FROM sales.order_lines WHERE order_id = ?::uuid AND qty_delivered_base < base_qty',
                    [$orderId]
                );
                $newStatus = ((int) ($rem->unshipped ?? 0)) === 0 ? 'SHIPPED' : 'PARTIAL_SHIPPED';
                DB::update('UPDATE sales.orders SET fulfillment_status = ? WHERE company_id = ?::uuid AND id = ?::uuid', [$newStatus, $ctx->companyId, $orderId]);
            });
        });

        // 3. Bridge Route: 1-Click Convert Approved Sales Order -> Delivery Order (Remaining Unshipped Qty Only)
        Route::prefix('api/v1/bridges/sales-inventory')
            ->middleware(['api', 'erpqu.auth', 'erpqu.module:bridge.sales_inventory', 'erpqu.perm:inventory.documents.write'])
            ->post('/orders/{orderId}/create-delivery', function (
                string $orderId,
                Request $request,
                TenantContext $ctx,
                WorkflowEngineService $workflow,
            ): JsonResponse {
                $data = $request->validate([
                    'warehouse_id' => ['required', 'uuid'],
                    'posting_date' => ['required', 'date_format:Y-m-d'],
                ]);

                return TenantDb::transaction($ctx, static function () use ($orderId, $data, $ctx, $workflow): JsonResponse {
                    $so = DB::selectOne(
                        'SELECT * FROM sales.orders WHERE company_id = ?::uuid AND id = ?::uuid FOR UPDATE',
                        [$ctx->companyId, $orderId]
                    );
                    if ($so === null || (string) $so->status !== 'APPROVED') {
                        throw new DocumentStateConflictException(
                            'Sales Order must exist and be APPROVED before creating a Delivery Order.',
                            'so_not_approved'
                        );
                    }

                    $lines = DB::select('SELECT * FROM sales.order_lines WHERE order_id = ?::uuid ORDER BY line_no ASC', [$orderId]);
                    $pendingLines = [];
                    foreach ($lines as $l) {
                        $remBase = BigDecimal::of((string) $l->base_qty)
                            ->minus(BigDecimal::of((string) $l->qty_delivered_base));
                        if ($remBase->isLessThanOrEqualTo(BigDecimal::zero())) {
                            continue;
                        }

                        $factor = BigDecimal::of((string) $l->conversion_factor);
                        $remQty = $remBase->dividedBy($factor, 4, RoundingMode::HALF_UP);

                        $pendingLines[] = [
                            'item_id' => $l->item_id,
                            'uom_id' => $l->uom_id,
                            'conversion_factor' => (string) $factor,
                            'qty' => (string) $remQty,
                            'base_qty' => (string) $remBase->toScale(6, RoundingMode::HALF_UP),
                            'source_line_id' => $l->id,
                        ];
                    }

                    if ($pendingLines === []) {
                        throw new DocumentStateConflictException(
                            "Sales Order {$so->order_no} has already been fully delivered.",
                            'so_already_delivered'
                        );
                    }

                    $branchRow = DB::selectOne('SELECT code FROM kernel.branches WHERE company_id = ?::uuid AND id = ?::uuid', [$ctx->companyId, $so->branch_id]);
                    $docNo = $workflow->nextDocumentNumber($ctx, 'inventory.stock_document', 'DO/{BRANCH}/{YYYY}{MM}/', (string) ($branchRow->code ?? 'HQ'));
                    $docId = (string) Str::uuid7();

                    DB::insert(
                        <<<'SQL'
                        INSERT INTO inventory.stock_documents (
                            id, tenant_id, company_id, branch_id, doc_no, doc_type, status, posting_date,
                            source_warehouse_id, partner_id, source_doctype, source_id, created_by
                        )
                        VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, 'DELIVERY_ORDER', 'SUBMITTED', ?, ?::uuid, ?::uuid, 'sales.order', ?::uuid, ?::uuid)
                        SQL,
                        [$docId, $ctx->tenantId, $ctx->companyId, $so->branch_id, $docNo, $data['posting_date'], $data['warehouse_id'], $so->customer_id, $orderId, $ctx->actorUserId]
                    );

                    foreach ($pendingLines as $idx => $pl) {
                        DB::insert(
                            <<<'SQL'
                            INSERT INTO inventory.stock_document_lines (
                                tenant_id, document_id, line_no, item_id, uom_id, conversion_factor,
                                qty, base_qty, unit_cost, source_line_id
                            )
                            VALUES (?::uuid, ?::uuid, ?, ?::uuid, ?::uuid, ?, ?, ?, 0, ?::uuid)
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
                                $pl['source_line_id'],
                            ]
                        );
                    }

                    return response()->json([
                        'data' => ['delivery_order_id' => $docId, 'doc_no' => $docNo, 'status' => 'SUBMITTED'],
                    ], 201);
                });
            });
    }
}
