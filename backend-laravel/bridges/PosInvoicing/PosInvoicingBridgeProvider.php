<?php

declare(strict_types=1);

namespace ErpQu\Bridges\PosInvoicing;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use ErpQu\Platform\Kernel\BridgeHookBus;
use ErpQu\Platform\Kernel\RustEngineClient;
use ErpQu\Platform\Kernel\TenantContext;
use ErpQu\Platform\Kernel\TenantDb;
use ErpQu\Platform\Workflow\WorkflowEngineService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

/**
 * Auto-Bridge: `pos` <-> `invoicing` (`bridge.pos_invoicing`).
 * Atomically posts a consolidated Shift AR Invoice (with summary `invoice_lines`) and per-tender
 * Payment Entries (`CASH`, `QRIS`, `EDC_DEBIT`, etc.) via Rust `RustEngineClient::postInvoice`
 * & `RustEngineClient::postPayment` so Accounting GL executes in the same transaction when licensed!
 */
final class PosInvoicingBridgeProvider extends ServiceProvider
{
    public function boot(
        BridgeHookBus $hookBus,
        WorkflowEngineService $workflow,
        RustEngineClient $rustEngine,
    ): void {
        $hookBus->registerForBridge('bridge.pos_invoicing', 'pos.shift.settled', function (TenantContext $ctx, array $payload) use ($hookBus, $workflow, $rustEngine): array {
            $grandTotal = BigDecimal::of((string) ($payload['grand_total'] ?? '0'))->toScale(4, RoundingMode::HALF_UP);
            if ($grandTotal->isLessThanOrEqualTo(BigDecimal::zero())) {
                return ['skipped' => true, 'reason' => 'zero_shift_sales'];
            }

            $shiftId = (string) $payload['shift_id'];
            $branchId = (string) $payload['branch_id'];
            $today = date('Y-m-d');
            /** @var array<string, string> $rawTenders */
            $rawTenders = is_array($payload['tender_totals'] ?? null) ? $payload['tender_totals'] : [];

            // 1. Insert DRAFT consolidated Shift Invoice + summary invoice line
            [$invId, $walkInId, $invRow] = TenantDb::transaction($ctx, static function () use ($ctx, $workflow, $payload, $shiftId, $branchId, $today, $grandTotal): array {
                $walkInId = (string) Str::uuid7();
                DB::statement(
                    <<<'SQL'
                    INSERT INTO master.partners (id, tenant_id, code, name, is_customer, partner_group)
                    VALUES (?::uuid, ?::uuid, 'WALK-IN-POS', 'Pelanggan Retail Tunai (Walk-In)', TRUE, 'RETAIL_B2C')
                    ON CONFLICT (tenant_id, code) DO NOTHING
                    SQL,
                    [$walkInId, $ctx->tenantId]
                );
                $walkIn = DB::selectOne("SELECT id FROM master.partners WHERE tenant_id = ?::uuid AND code = 'WALK-IN-POS'", [$ctx->tenantId]);
                $walkInId = (string) $walkIn->id;

                $invId = (string) Str::uuid7();
                $invNo = $workflow->nextDocumentNumber($ctx, 'invoicing.invoice', 'POSINV/{YYYY}{MM}/');
                $subtotalStr = (string) BigDecimal::of((string) ($payload['subtotal'] ?? '0'))->toScale(4, RoundingMode::HALF_UP);
                $discStr = (string) BigDecimal::of((string) ($payload['discount_total'] ?? '0'))->toScale(4, RoundingMode::HALF_UP);
                $taxStr = (string) BigDecimal::of((string) ($payload['tax_total'] ?? '0'))->toScale(4, RoundingMode::HALF_UP);
                $grandStr = (string) $grandTotal;

                DB::insert(
                    <<<'SQL'
                    INSERT INTO invoicing.invoices (
                        id, tenant_id, company_id, branch_id, invoice_no, invoice_direction, invoice_kind,
                        partner_id, invoice_date, due_date, status, source_doctype, source_id,
                        subtotal, discount_total, tax_total, grand_total, outstanding_amount, created_by
                    )
                    VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, 'AR_SALES', 'INVOICE', ?::uuid, ?, ?, 'DRAFT', 'pos.shift', ?::uuid, ?, ?, ?, ?, ?, ?::uuid)
                    SQL,
                    [
                        $invId, $ctx->tenantId, $ctx->companyId, $branchId, $invNo,
                        $walkInId, $today, $today, $shiftId,
                        $subtotalStr, $discStr, $taxStr, $grandStr, $grandStr,
                        $ctx->actorUserId,
                    ]
                );

                // Always create a summary line so invoice_lines stays consistent for audit & print rendering
                DB::insert(
                    <<<'SQL'
                    INSERT INTO invoicing.invoice_lines (
                        tenant_id, invoice_id, line_no, item_id, description, uom_id,
                        qty, unit_price, discount_amount, tax_amount, line_total
                    )
                    VALUES (?::uuid, ?::uuid, 1, NULL, ?, NULL, 1, ?, ?, ?, ?)
                    SQL,
                    [
                        $ctx->tenantId,
                        $invId,
                        "Consolidated POS Shift Sales ({$shiftId})",
                        $subtotalStr,
                        $discStr,
                        $taxStr,
                        $grandStr,
                    ]
                );

                $invObj = (array) DB::selectOne('SELECT * FROM invoicing.invoices WHERE company_id = ?::uuid AND id = ?::uuid', [$ctx->companyId, $invId]);

                return [$invId, $walkInId, $invObj];
            });

            // 2. Atomically post Consolidated Shift Invoice + Revenue/Tax/AR GL via Rust!
            $invSummary = $rustEngine->postInvoice($ctx, $invId, "pos-shift-inv:{$shiftId}");
            $hookBus->dispatch('invoicing.invoice.posted', $ctx, [
                'invoice' => $invRow,
                'engine_summary' => $invSummary,
            ]);

            // 3. Create & atomically post separate Payment Entries per tender method (CASH, QRIS, EDC_DEBIT, etc.)
            $tendersToPost = [];
            foreach ($rawTenders as $method => $amtStr) {
                $amt = BigDecimal::of((string) $amtStr)->toScale(4, RoundingMode::HALF_UP);
                if ($amt->isGreaterThan(BigDecimal::zero())) {
                    $tendersToPost[strtoupper(trim((string) $method))] = $amt;
                }
            }
            if ($tendersToPost === []) {
                $tendersToPost['POS_CASH'] = $grandTotal;
            }

            $remainingToAllocate = $grandTotal;
            $paymentIds = [];

            foreach ($tendersToPost as $method => $tenderAmt) {
                if ($remainingToAllocate->isLessThanOrEqualTo(BigDecimal::zero())) {
                    break;
                }
                $allocAmt = $tenderAmt->isGreaterThan($remainingToAllocate) ? $remainingToAllocate : $tenderAmt;
                $remainingToAllocate = $remainingToAllocate->minus($allocAmt)->toScale(4, RoundingMode::HALF_UP);
                $allocStr = (string) $allocAmt->toScale(4, RoundingMode::HALF_UP);

                $paySnapshot = TenantDb::transaction($ctx, static function () use ($ctx, $workflow, $branchId, $walkInId, $today, $invId, $method, $allocStr): array {
                    $payId = (string) Str::uuid7();
                    $payNo = $workflow->nextDocumentNumber($ctx, 'invoicing.payment', 'POSPAY/{YYYY}{MM}/');
                    DB::insert(
                        <<<'SQL'
                        INSERT INTO invoicing.payment_entries (
                            id, tenant_id, company_id, branch_id, payment_no, payment_type,
                            partner_id, payment_method, payment_date, amount, unallocated_amount, status
                        )
                        VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, 'RECEIVE_AR', ?::uuid, ?, ?, ?, 0, 'DRAFT')
                        SQL,
                        [$payId, $ctx->tenantId, $ctx->companyId, $branchId, $payNo, $walkInId, $method, $today, $allocStr]
                    );

                    DB::insert(
                        'INSERT INTO invoicing.payment_allocations (tenant_id, payment_id, invoice_id, allocated_amount) VALUES (?::uuid, ?::uuid, ?::uuid, ?)',
                        [$ctx->tenantId, $payId, $invId, $allocStr]
                    );

                    return [
                        'id' => $payId,
                        'payment_no' => $payNo,
                        'payment_type' => 'RECEIVE_AR',
                        'partner_id' => $walkInId,
                        'payment_method' => $method,
                        'payment_date' => $today,
                        'amount' => $allocStr,
                        'branch_id' => $branchId,
                    ];
                });

                $paySummary = $rustEngine->postPayment($ctx, $paySnapshot['id'], "pos-shift-pay:{$shiftId}:{$method}");
                $hookBus->dispatch('invoicing.payment.posted', $ctx, [
                    'payment' => $paySnapshot,
                    'engine_summary' => $paySummary,
                ]);
                $paymentIds[] = $paySnapshot['id'];
            }

            return [
                'consolidated_invoice_id' => $invId,
                'consolidated_payment_id' => $paymentIds[0] ?? null,
                'consolidated_payment_ids' => $paymentIds,
            ];
        });
    }
}
