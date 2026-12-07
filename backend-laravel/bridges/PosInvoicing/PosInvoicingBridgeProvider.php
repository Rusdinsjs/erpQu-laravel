<?php

declare(strict_types=1);

namespace ErpQu\Bridges\PosInvoicing;

use Brick\Math\BigDecimal;
use ErpQu\Platform\Kernel\BridgeHookBus;
use ErpQu\Platform\Kernel\TenantContext;
use ErpQu\Platform\Workflow\WorkflowEngineService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

/**
 * Auto-Bridge: `pos` <-> `invoicing` (`bridge.pos_invoicing`).
 * Automatically records consolidated Shift AR Invoice & Cash Settlement Payment when a POS Shift settles,
 * and chains `invoicing.*.posted` hooks so `bridge.invoicing_accounting` posts GL automatically if licensed!
 */
final class PosInvoicingBridgeProvider extends ServiceProvider
{
    public function boot(BridgeHookBus $hookBus, WorkflowEngineService $workflow): void
    {
        $hookBus->registerForBridge('bridge.pos_invoicing', 'pos.shift.settled', function (TenantContext $ctx, array $payload) use ($hookBus, $workflow): array {
            $grandTotal = BigDecimal::of((string) ($payload['grand_total'] ?? '0'));
            if ($grandTotal->isLessThanOrEqualTo(BigDecimal::zero())) {
                return ['skipped' => true, 'reason' => 'zero_shift_sales'];
            }

            $shiftId = (string) $payload['shift_id'];
            $branchId = (string) $payload['branch_id'];
            $today = date('Y-m-d');

            [$invRow, $paySnapshot] = DB::transaction(function () use ($ctx, $workflow, $payload, $shiftId, $branchId, $today): array {
                // Ensure generic Walk-In Retail Customer exists
                $walkIn = DB::selectOne("SELECT id FROM master.partners WHERE code = 'WALK-IN-POS'");
                if ($walkIn === null) {
                    $walkInId = (string) Str::uuid7();
                    DB::insert(
                        "INSERT INTO master.partners (id, tenant_id, code, name, is_customer, partner_group) VALUES (?::uuid, ?::uuid, 'WALK-IN-POS', 'Pelanggan Retail Tunai (Walk-In)', TRUE, 'RETAIL_B2C')",
                        [$walkInId, $ctx->tenantId]
                    );
                } else {
                    $walkInId = (string) $walkIn->id;
                }

                $invId = (string) Str::uuid7();
                $invNo = $workflow->nextDocumentNumber($ctx, 'invoicing.invoice', 'POSINV/{YYYY}{MM}/');

                DB::insert(
                    <<<'SQL'
                    INSERT INTO invoicing.invoices (
                        id, tenant_id, company_id, branch_id, invoice_no, invoice_direction, invoice_kind,
                        partner_id, invoice_date, due_date, status, source_doctype, source_id,
                        subtotal, discount_total, tax_total, grand_total, outstanding_amount, posted_at, created_by
                    )
                    VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, 'AR_SALES', 'INVOICE', ?::uuid, ?, ?, 'PAID', 'pos.shift', ?::uuid, ?, ?, ?, ?, 0, NOW(), ?::uuid)
                    SQL,
                    [
                        $invId, $ctx->tenantId, $ctx->companyId, $branchId, $invNo,
                        $walkInId, $today, $today, $shiftId,
                        $payload['subtotal'], $payload['discount_total'], $payload['tax_total'], $payload['grand_total'],
                        $ctx->actorUserId,
                    ]
                );

                $payId = (string) Str::uuid7();
                $payNo = $workflow->nextDocumentNumber($ctx, 'invoicing.payment', 'POSPAY/{YYYY}{MM}/');
                DB::insert(
                    <<<'SQL'
                    INSERT INTO invoicing.payment_entries (
                        id, tenant_id, company_id, branch_id, payment_no, payment_type,
                        partner_id, payment_method, payment_date, amount, unallocated_amount, status
                    )
                    VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, 'RECEIVE_AR', ?::uuid, 'POS_CASH', ?, ?, 0, 'POSTED')
                    SQL,
                    [$payId, $ctx->tenantId, $ctx->companyId, $branchId, $payNo, $walkInId, $today, $payload['grand_total']]
                );

                DB::insert(
                    'INSERT INTO invoicing.payment_allocations (tenant_id, payment_id, invoice_id, allocated_amount) VALUES (?::uuid, ?::uuid, ?::uuid, ?)',
                    [$ctx->tenantId, $payId, $invId, $payload['grand_total']]
                );

                $invObj = (array) DB::selectOne('SELECT * FROM invoicing.invoices WHERE id = ?::uuid', [$invId]);

                return [
                    $invObj,
                    [
                        'id' => $payId,
                        'payment_no' => $payNo,
                        'payment_type' => 'RECEIVE_AR',
                        'partner_id' => $walkInId,
                        'payment_method' => 'POS_CASH',
                        'payment_date' => $today,
                        'amount' => $payload['grand_total'],
                        'branch_id' => $branchId,
                    ],
                ];
            });

            // Chain into `invoicing.*.posted` so `bridge.invoicing_accounting` posts GL if `accounting` is active!
            $hookBus->dispatch('invoicing.invoice.posted', $ctx, ['invoice' => $invRow]);
            $hookBus->dispatch('invoicing.payment.posted', $ctx, ['payment' => $paySnapshot]);

            return [
                'consolidated_invoice_id' => $invRow['id'],
                'consolidated_payment_id' => $paySnapshot['id'],
            ];
        });
    }
}
