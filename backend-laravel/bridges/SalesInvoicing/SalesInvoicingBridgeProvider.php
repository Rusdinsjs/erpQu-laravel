<?php

declare(strict_types=1);

namespace ErpQu\Bridges\SalesInvoicing;

use Brick\Math\BigDecimal;
use ErpQu\Platform\Kernel\BridgeHookBus;
use ErpQu\Platform\Kernel\BusinessRuleViolationException;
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
 * Auto-Bridge: `sales` <-> `invoicing` (`bridge.sales_invoicing`).
 * Enforces Customer Credit Limit Check (including open unbilled SOs!) on Sales Order approval
 * and provides duplicate-safe 1-Click SO -> AR Invoice conversion.
 */
final class SalesInvoicingBridgeProvider extends ServiceProvider
{
    public function boot(BridgeHookBus $hookBus): void
    {
        // 1. Credit Limit Guard prior to Sales Order approval (unpaid AR + other APPROVED unbilled SOs!)
        $hookBus->registerForBridge('bridge.sales_invoicing', 'sales.order.before_approve', function (TenantContext $ctx, array $payload): void {
            $orderId = (string) ($payload['order_id'] ?? '');
            $customerId = (string) $payload['customer_id'];
            $orderTotal = BigDecimal::of((string) $payload['grand_total']);

            TenantDb::transaction($ctx, static function () use ($ctx, $orderId, $customerId, $orderTotal): void {
                $partner = DB::selectOne('SELECT name, credit_limit FROM master.partners WHERE id = ?::uuid', [$customerId]);
                if ($partner === null) {
                    return;
                }

                $limit = BigDecimal::of((string) $partner->credit_limit);
                if ($limit->isLessThanOrEqualTo(BigDecimal::zero())) {
                    return; // 0 = no credit limit cap configured
                }

                $arRow = DB::selectOne(
                    <<<'SQL'
                    SELECT COALESCE(SUM(
                        CASE WHEN invoice_kind = 'CREDIT_NOTE' THEN -outstanding_amount ELSE outstanding_amount END
                    ), 0) AS unpaid_ar
                    FROM invoicing.invoices
                    WHERE company_id = ?::uuid
                      AND partner_id = ?::uuid
                      AND invoice_direction = 'AR_SALES'
                      AND status IN ('POSTED', 'PARTIALLY_PAID')
                    SQL,
                    [$ctx->companyId, $customerId]
                );

                $openSoRow = DB::selectOne(
                    <<<'SQL'
                    SELECT COALESCE(SUM(grand_total), 0) AS unbilled_so_exposure
                    FROM sales.orders
                    WHERE company_id = ?::uuid
                      AND customer_id = ?::uuid
                      AND status = 'APPROVED'
                      AND billing_status IN ('UNBILLED', 'PARTIAL_BILLED')
                      AND id <> NULLIF(?, '')::uuid
                    SQL,
                    [$ctx->companyId, $customerId, $orderId]
                );

                $projected = BigDecimal::of((string) ($arRow->unpaid_ar ?? '0'))
                    ->plus(BigDecimal::of((string) ($openSoRow->unbilled_so_exposure ?? '0')))
                    ->plus($orderTotal);

                if ($projected->isGreaterThan($limit)) {
                    throw new BusinessRuleViolationException(
                        "Credit limit exceeded for customer '{$partner->name}': projected exposure ({$projected}) exceeds limit ({$limit}).",
                        'credit_limit_exceeded',
                        ['projected_exposure' => (string) $projected, 'credit_limit' => (string) $limit]
                    );
                }
            });
        });

        // 2. Bridge Route: 1-Click Convert Approved Sales Order -> AR Customer Invoice (Duplicate-Safe)
        Route::prefix('api/v1/bridges/sales-invoicing')
            ->middleware(['api', 'erpqu.auth', 'erpqu.module:bridge.sales_invoicing', 'erpqu.perm:invoicing.invoices.write'])
            ->post('/orders/{orderId}/create-invoice', function (
                string $orderId,
                Request $request,
                TenantContext $ctx,
                WorkflowEngineService $workflow,
            ): JsonResponse {
                $data = $request->validate([
                    'invoice_date' => ['required', 'date_format:Y-m-d'],
                    'due_date' => ['required', 'date_format:Y-m-d'],
                ]);

                return TenantDb::transaction($ctx, static function () use ($orderId, $data, $ctx, $workflow): JsonResponse {
                    $so = DB::selectOne(
                        'SELECT * FROM sales.orders WHERE company_id = ?::uuid AND id = ?::uuid FOR UPDATE',
                        [$ctx->companyId, $orderId]
                    );
                    if ($so === null || (string) $so->status !== 'APPROVED') {
                        throw new DocumentStateConflictException(
                            'Sales Order must exist and be APPROVED before generating an Invoice.',
                            'so_not_approved'
                        );
                    }
                    if ((string) $so->billing_status === 'BILLED') {
                        throw new DocumentStateConflictException(
                            "Sales Order {$so->order_no} has already been billed.",
                            'so_already_billed'
                        );
                    }

                    $invNo = $workflow->nextDocumentNumber($ctx, 'invoicing.invoice', 'INV/{YYYY}{MM}/');
                    $invId = (string) Str::uuid7();

                    DB::insert(
                        <<<'SQL'
                        INSERT INTO invoicing.invoices (
                            id, tenant_id, company_id, branch_id, invoice_no, invoice_direction, invoice_kind,
                            partner_id, invoice_date, due_date, status, source_doctype, source_id,
                            currency, exchange_rate, subtotal, discount_total, tax_total, grand_total, outstanding_amount, created_by
                        )
                        VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, 'AR_SALES', 'INVOICE', ?::uuid, ?, ?, 'DRAFT', 'sales.order', ?::uuid, ?, ?, ?, ?, ?, ?, ?, ?::uuid)
                        SQL,
                        [
                            $invId,
                            $ctx->tenantId,
                            $ctx->companyId,
                            $so->branch_id,
                            $invNo,
                            $so->customer_id,
                            $data['invoice_date'],
                            $data['due_date'],
                            $orderId,
                            $so->currency ?? 'IDR',
                            $so->exchange_rate ?? '1',
                            $so->subtotal,
                            $so->discount_total,
                            $so->tax_total,
                            $so->grand_total,
                            $so->grand_total,
                            $ctx->actorUserId,
                        ]
                    );

                    $lines = DB::select(
                        'SELECT l.*, i.name AS item_name FROM sales.order_lines l JOIN master.items i ON i.id = l.item_id WHERE l.order_id = ?::uuid ORDER BY l.line_no ASC',
                        [$orderId]
                    );
                    foreach ($lines as $idx => $l) {
                        $gross = BigDecimal::of((string) $l->qty)->multipliedBy(BigDecimal::of((string) $l->unit_price));
                        $net = BigDecimal::of((string) $l->line_total)->minus(BigDecimal::of((string) $l->tax_amount));
                        $disc = BigDecimal::max($gross->minus($net), BigDecimal::zero());

                        DB::insert(
                            <<<'SQL'
                            INSERT INTO invoicing.invoice_lines (
                                tenant_id, invoice_id, line_no, item_id, description, uom_id,
                                qty, unit_price, discount_amount, tax_amount, line_total, source_line_id
                            )
                            VALUES (?::uuid, ?::uuid, ?, ?::uuid, ?, ?::uuid, ?, ?, ?, ?, ?, ?::uuid)
                            SQL,
                            [$ctx->tenantId, $invId, $idx + 1, $l->item_id, $l->item_name, $l->uom_id, $l->qty, $l->unit_price, (string) $disc, $l->tax_amount, $l->line_total, $l->id]
                        );
                    }

                    DB::update("UPDATE sales.orders SET billing_status = 'BILLED' WHERE company_id = ?::uuid AND id = ?::uuid", [$ctx->companyId, $orderId]);

                    return response()->json([
                        'data' => ['invoice_id' => $invId, 'invoice_no' => $invNo, 'status' => 'DRAFT', 'grand_total' => $so->grand_total],
                    ], 201);
                });
            });
    }
}
