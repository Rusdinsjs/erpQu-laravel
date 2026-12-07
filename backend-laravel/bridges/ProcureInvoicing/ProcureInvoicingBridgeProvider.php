<?php

declare(strict_types=1);

namespace ErpQu\Bridges\ProcureInvoicing;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use ErpQu\Platform\Kernel\BridgeHookBus;
use ErpQu\Platform\Kernel\BusinessRuleViolationException;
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
 * Auto-Bridge: `procurement` <-> `invoicing` (`bridge.procure_invoicing`).
 * Enforces Rust 2-Way / 3-Way Match prior to posting Vendor Bills, updates PO `qty_billed`
 * strictly post-commit, and generates Bills from remaining unbilled PO lines with exact discounts.
 */
final class ProcureInvoicingBridgeProvider extends ServiceProvider
{
    public function boot(BridgeHookBus $hookBus, RustEngineClient $rustEngine): void
    {
        // 1. Pre-post Gate on AP Vendor Bills linked to Purchase Orders -> Rust 2-Way / 3-Way Match ONLY (no mutation!)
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
                throw new BusinessRuleViolationException(
                    "3-Way Match Blocked Vendor Bill Posting: {$firstMsg}",
                    'three_way_match_failed',
                    ['discrepancies' => $report['discrepancies'] ?? []]
                );
            }
        });

        // 2. Post-commit Update: Increment PO `qty_billed` & `billing_status` ONLY after Rust atomic posting succeeds!
        $hookBus->registerForBridge('bridge.procure_invoicing', 'invoicing.invoice.posted', function (TenantContext $ctx, array $payload): void {
            /** @var array<string, mixed> $inv */
            $inv = $payload['invoice'];
            if (($inv['invoice_direction'] ?? '') !== 'AP_PURCHASE' || ($inv['source_doctype'] ?? '') !== 'procurement.po' || empty($inv['source_id'])) {
                return;
            }

            $poId = (string) $inv['source_id'];
            $invId = (string) $inv['id'];

            TenantDb::transaction($ctx, static function () use ($ctx, $poId, $invId): void {
                $billLines = DB::select('SELECT qty, source_line_id FROM invoicing.invoice_lines WHERE invoice_id = ?::uuid', [$invId]);
                foreach ($billLines as $bl) {
                    if (!empty($bl->source_line_id)) {
                        DB::update(
                            'UPDATE procurement.purchase_order_lines SET qty_billed = qty_billed + ? WHERE id = ?::uuid',
                            [$bl->qty, $bl->source_line_id]
                        );
                    }
                }

                $rem = DB::selectOne(
                    'SELECT COUNT(*) AS unbilled FROM procurement.purchase_order_lines WHERE purchase_order_id = ?::uuid AND qty_billed < qty',
                    [$poId]
                );
                $status = ((int) ($rem->unbilled ?? 0)) === 0 ? 'BILLED' : 'PARTIAL_BILLED';
                DB::update(
                    'UPDATE procurement.purchase_orders SET billing_status = ? WHERE company_id = ?::uuid AND id = ?::uuid',
                    [$status, $ctx->companyId, $poId]
                );
            });
        });

        // 3. Bridge Route: 1-Click Convert Approved PO -> AP Vendor Bill (Remaining Unbilled Qty + Accurate Discounts)
        Route::prefix('api/v1/bridges/procure-invoicing')
            ->middleware(['api', 'erpqu.auth', 'erpqu.module:bridge.procure_invoicing', 'erpqu.perm:invoicing.invoices.write'])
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

                return TenantDb::transaction($ctx, static function () use ($poId, $data, $ctx, $workflow): JsonResponse {
                    $po = DB::selectOne(
                        'SELECT * FROM procurement.purchase_orders WHERE company_id = ?::uuid AND id = ?::uuid FOR UPDATE',
                        [$ctx->companyId, $poId]
                    );
                    if ($po === null || (string) $po->status !== 'APPROVED') {
                        throw new DocumentStateConflictException(
                            'Purchase Order must exist and be APPROVED before creating a Vendor Bill.',
                            'po_not_approved'
                        );
                    }

                    $lines = DB::select(
                        'SELECT l.*, i.name AS item_name FROM procurement.purchase_order_lines l JOIN master.items i ON i.id = l.item_id WHERE l.purchase_order_id = ?::uuid ORDER BY l.line_no ASC',
                        [$poId]
                    );

                    $hundred = BigDecimal::of('100');
                    $subtotalAcc = BigDecimal::zero();
                    $discAcc = BigDecimal::zero();
                    $taxAcc = BigDecimal::zero();
                    $grandAcc = BigDecimal::zero();
                    $preparedLines = [];

                    foreach ($lines as $l) {
                        $origQty = BigDecimal::of((string) $l->qty);
                        $remQty = $origQty->minus(BigDecimal::of((string) $l->qty_billed));
                        if ($remQty->isLessThanOrEqualTo(BigDecimal::zero())) {
                            continue;
                        }

                        $unitPrice = BigDecimal::of((string) $l->unit_price);
                        $discPct = BigDecimal::of((string) ($l->disc_pct ?? '0'));
                        $gross = $remQty->multipliedBy($unitPrice);
                        $discAmt = $gross->multipliedBy($discPct)->dividedBy($hundred, 4, RoundingMode::HALF_UP);
                        $net = BigDecimal::max($gross->minus($discAmt), BigDecimal::zero());
                        $taxAmt = $origQty->isGreaterThan(BigDecimal::zero())
                            ? BigDecimal::of((string) $l->tax_amount)->multipliedBy($remQty)->dividedBy($origQty, 4, RoundingMode::HALF_UP)
                            : BigDecimal::zero();
                        $lineTotal = $net->plus($taxAmt)->toScale(4, RoundingMode::HALF_UP);

                        $subtotalAcc = $subtotalAcc->plus($gross);
                        $discAcc = $discAcc->plus($discAmt);
                        $taxAcc = $taxAcc->plus($taxAmt);
                        $grandAcc = $grandAcc->plus($lineTotal);

                        $preparedLines[] = [
                            'item_id' => $l->item_id,
                            'description' => $l->item_name,
                            'uom_id' => $l->uom_id,
                            'qty' => (string) $remQty->toScale(4, RoundingMode::HALF_UP),
                            'unit_price' => (string) $unitPrice->toScale(4, RoundingMode::HALF_UP),
                            'discount_amount' => (string) $discAmt,
                            'tax_amount' => (string) $taxAmt,
                            'line_total' => (string) $lineTotal,
                            'source_line_id' => $l->id,
                        ];
                    }

                    if ($preparedLines === []) {
                        throw new DocumentStateConflictException(
                            "Purchase Order {$po->po_no} has already been fully billed.",
                            'po_already_billed'
                        );
                    }

                    $billNo = $workflow->nextDocumentNumber($ctx, 'invoicing.invoice', 'BILL/{YYYY}{MM}/');
                    $billId = (string) Str::uuid7();
                    $grandStr = (string) $grandAcc->toScale(4, RoundingMode::HALF_UP);

                    DB::insert(
                        <<<'SQL'
                        INSERT INTO invoicing.invoices (
                            id, tenant_id, company_id, branch_id, invoice_no, invoice_direction, invoice_kind,
                            partner_id, invoice_date, due_date, status, source_doctype, source_id,
                            currency, exchange_rate, subtotal, discount_total, tax_total, grand_total, outstanding_amount, created_by
                        )
                        VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, 'AP_PURCHASE', 'INVOICE', ?::uuid, ?, ?, 'DRAFT', 'procurement.po', ?::uuid, ?, ?, ?, ?, ?, ?, ?, ?::uuid)
                        SQL,
                        [
                            $billId,
                            $ctx->tenantId,
                            $ctx->companyId,
                            $po->branch_id,
                            $billNo,
                            $po->vendor_id,
                            $data['invoice_date'],
                            $data['due_date'],
                            $poId,
                            $po->currency ?? 'IDR',
                            $po->exchange_rate ?? '1',
                            (string) $subtotalAcc->toScale(4, RoundingMode::HALF_UP),
                            (string) $discAcc->toScale(4, RoundingMode::HALF_UP),
                            (string) $taxAcc->toScale(4, RoundingMode::HALF_UP),
                            $grandStr,
                            $grandStr,
                            $ctx->actorUserId,
                        ]
                    );

                    foreach ($preparedLines as $idx => $pl) {
                        DB::insert(
                            <<<'SQL'
                            INSERT INTO invoicing.invoice_lines (
                                tenant_id, invoice_id, line_no, item_id, description, uom_id,
                                qty, unit_price, discount_amount, tax_amount, line_total, source_line_id
                            )
                            VALUES (?::uuid, ?::uuid, ?, ?::uuid, ?, ?::uuid, ?, ?, ?, ?, ?, ?::uuid)
                            SQL,
                            [
                                $ctx->tenantId,
                                $billId,
                                $idx + 1,
                                $pl['item_id'],
                                $pl['description'],
                                $pl['uom_id'],
                                $pl['qty'],
                                $pl['unit_price'],
                                $pl['discount_amount'],
                                $pl['tax_amount'],
                                $pl['line_total'],
                                $pl['source_line_id'],
                            ]
                        );
                    }

                    return response()->json([
                        'data' => ['invoice_id' => $billId, 'invoice_no' => $billNo, 'status' => 'DRAFT', 'grand_total' => $grandStr],
                    ], 201);
                });
            });
    }
}
