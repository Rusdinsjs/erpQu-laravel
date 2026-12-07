<?php

declare(strict_types=1);

namespace ErpQu\Bridges\ProcureInvoicing;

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
 * Auto-Bridge: `procurement` <-> `invoicing` (`bridge.procure_invoicing`).
 * Enforces Rust 2-Way / 3-Way Match prior to posting Vendor Bills & generates Bills from POs.
 */
final class ProcureInvoicingBridgeProvider extends ServiceProvider
{
    public function boot(BridgeHookBus $hookBus, RustEngineClient $rustEngine): void
    {
        // 1. Pre-post Gate on AP Vendor Bills linked to Purchase Orders -> Rust 2-Way / 3-Way Match!
        $hookBus->registerForBridge('bridge.procure_invoicing', 'invoicing.invoice.before_post', function (TenantContext $ctx, array $payload) use ($rustEngine): void {
            /** @var array<string, mixed> $inv */
            $inv = $payload['invoice'];
            if (($inv['invoice_direction'] ?? '') !== 'AP_PURCHASE' || ($inv['source_doctype'] ?? '') !== 'procurement.po' || empty($inv['source_id'])) {
                return;
            }

            $poId = (string) $inv['source_id'];
            $invId = (string) $inv['id'];

            $report = $rustEngine->validatePurchaseMatch($ctx, $invId, $poId);
            if (empty($report['matched'])) {
                $firstMsg = $report['discrepancies'][0]['message'] ?? '3-Way Match discrepancy detected.';
                throw new RuntimeException("3-Way Match Blocked Vendor Bill Posting: {$firstMsg}");
            }

            DB::transaction(static function () use ($poId, $invId): void {
                $billLines = DB::select('SELECT qty, source_line_id FROM invoicing.invoice_lines WHERE invoice_id = ?::uuid', [$invId]);
                foreach ($billLines as $bl) {
                    if (!empty($bl->source_line_id)) {
                        DB::update(
                            'UPDATE procurement.purchase_order_lines SET qty_billed = qty_billed + ? WHERE id = ?::uuid',
                            [$bl->qty, $bl->source_line_id]
                        );
                    }
                }
                DB::update("UPDATE procurement.purchase_orders SET billing_status = 'BILLED' WHERE id = ?::uuid", [$poId]);
            });
        });

        // 2. Bridge Route: 1-Click Convert Approved PO -> AP Vendor Bill
        Route::prefix('api/v1/bridges/procure-invoicing')
            ->middleware(['api', 'erpqu.auth', 'erpqu.module:bridge.procure_invoicing'])
            ->post('/purchase-orders/{poId}/create-bill', function (
                string $poId,
                Request $request,
                TenantContext $ctx,
                WorkflowEngineService $workflow,
            ): JsonResponse {
                $data = $request->validate([
                    'invoice_date' => ['required', 'date_format:Y-m-d'],
                    'due_date' => ['required', 'date_format:Y-m-d'],
                ]);

                return DB::transaction(function () use ($poId, $data, $ctx, $workflow): JsonResponse {
                    $po = DB::selectOne('SELECT * FROM procurement.purchase_orders WHERE company_id = ?::uuid AND id = ?::uuid', [$ctx->companyId, $poId]);
                    if ($po === null || (string) $po->status !== 'APPROVED') {
                        throw new RuntimeException('Purchase Order must exist and be APPROVED before creating a Vendor Bill.');
                    }

                    $billNo = $workflow->nextDocumentNumber($ctx, 'invoicing.invoice', 'BILL/{YYYY}{MM}/');
                    $billId = (string) Str::uuid7();

                    DB::insert(
                        <<<'SQL'
                        INSERT INTO invoicing.invoices (
                            id, tenant_id, company_id, branch_id, invoice_no, invoice_direction, invoice_kind,
                            partner_id, invoice_date, due_date, status, source_doctype, source_id,
                            subtotal, discount_total, tax_total, grand_total, outstanding_amount, created_by
                        )
                        VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, 'AP_PURCHASE', 'INVOICE', ?::uuid, ?, ?, 'DRAFT', 'procurement.po', ?::uuid, ?, ?, ?, ?, ?, ?::uuid)
                        SQL,
                        [
                            $billId, $ctx->tenantId, $ctx->companyId, $po->branch_id, $billNo,
                            $po->vendor_id, $data['invoice_date'], $data['due_date'], $poId,
                            $po->subtotal, $po->discount_total, $po->tax_total, $po->grand_total, $po->grand_total,
                            $ctx->actorUserId,
                        ]
                    );

                    $lines = DB::select(
                        'SELECT l.*, i.name AS item_name FROM procurement.purchase_order_lines l JOIN master.items i ON i.id = l.item_id WHERE l.purchase_order_id = ?::uuid ORDER BY l.line_no ASC',
                        [$poId]
                    );
                    foreach ($lines as $idx => $l) {
                        DB::insert(
                            <<<'SQL'
                            INSERT INTO invoicing.invoice_lines (
                                tenant_id, invoice_id, line_no, item_id, description, uom_id,
                                qty, unit_price, discount_amount, tax_amount, line_total, source_line_id
                            )
                            VALUES (?::uuid, ?::uuid, ?, ?::uuid, ?, ?::uuid, ?, ?, 0, ?, ?, ?::uuid)
                            SQL,
                            [$ctx->tenantId, $billId, $idx + 1, $l->item_id, $l->item_name, $l->uom_id, $l->qty, $l->unit_price, $l->tax_amount, $l->line_total, $l->id]
                        );
                    }

                    return response()->json([
                        'data' => ['invoice_id' => $billId, 'invoice_no' => $billNo, 'status' => 'DRAFT', 'grand_total' => $po->grand_total],
                    ], 201);
                });
            });
    }
}
