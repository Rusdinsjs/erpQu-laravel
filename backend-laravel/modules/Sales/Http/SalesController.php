<?php

declare(strict_types=1);

namespace ErpQu\Modules\Sales\Http;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use ErpQu\Platform\Kernel\BridgeHookBus;
use ErpQu\Platform\Kernel\TenantContext;
use ErpQu\Platform\Master\PricingAndUomService;
use ErpQu\Platform\Studio\CustomFieldValidator;
use ErpQu\Platform\Workflow\WorkflowEngineService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Standalone Sales & Wholesale Distribution Module (Ring 1).
 * Zero imports to Inventory, Invoicing, or Accounting!
 */
final class SalesController
{
    public function listOrders(TenantContext $ctx): JsonResponse
    {
        $rows = DB::select(
            <<<'SQL'
            SELECT
                o.id, o.order_no, o.order_date, o.status, o.fulfillment_status, o.billing_status,
                o.customer_id, p.name AS customer_name, o.grand_total, o.currency
            FROM sales.orders o
            JOIN master.partners p ON p.id = o.customer_id
            WHERE o.company_id = ?::uuid
            ORDER BY o.created_at DESC
            LIMIT 100
            SQL,
            [$ctx->companyId]
        );

        return response()->json(['data' => $rows]);
    }

    public function getOrder(string $id, TenantContext $ctx): JsonResponse
    {
        $order = DB::selectOne('SELECT * FROM sales.orders WHERE company_id = ?::uuid AND id = ?::uuid', [$ctx->companyId, $id]);
        if ($order === null) {
            return response()->json(['error' => 'not_found'], 404);
        }
        $lines = DB::select(
            <<<'SQL'
            SELECT l.*, i.sku, i.name AS item_name, u.code AS uom_code
            FROM sales.order_lines l
            JOIN master.items i ON i.id = l.item_id
            JOIN master.uoms u ON u.id = l.uom_id
            WHERE l.order_id = ?::uuid
            ORDER BY l.line_no ASC
            SQL,
            [$id]
        );

        return response()->json(['data' => ['order' => $order, 'lines' => $lines]]);
    }

    public function createOrder(
        Request $request,
        TenantContext $ctx,
        PricingAndUomService $pricing,
        WorkflowEngineService $workflow,
        CustomFieldValidator $cfValidator,
    ): JsonResponse {
        $data = $request->validate([
            'customer_id' => ['required', 'uuid'],
            'order_date' => ['required', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'uuid'],
            'price_list_id' => ['nullable', 'uuid'],
            'custom_data' => ['nullable', 'array'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.item_id' => ['required', 'uuid'],
            'lines.*.uom_id' => ['required', 'uuid'],
            'lines.*.qty' => ['required', 'numeric', 'gt:0'],
            'lines.*.is_free_good' => ['boolean'],
            'lines.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'lines.*.disc_1_pct' => ['nullable', 'numeric', 'between:0,100'],
            'lines.*.disc_2_pct' => ['nullable', 'numeric', 'between:0,100'],
            'lines.*.disc_amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        $branchId = (string) ($data['branch_id'] ?? $ctx->branchId);
        $branchRow = DB::selectOne('SELECT code FROM kernel.branches WHERE id = ?::uuid', [$branchId]);
        $branchCode = $branchRow !== null ? (string) $branchRow->code : 'HQ';

        $partner = DB::selectOne('SELECT partner_group, default_price_list FROM master.partners WHERE id = ?::uuid', [$data['customer_id']]);
        $partnerGroup = $partner !== null ? (string) $partner->partner_group : 'GENERAL';
        $priceListId = $data['price_list_id'] ?? ($partner->default_price_list ?? null);

        $orderNo = $workflow->nextDocumentNumber($ctx, 'sales.order', 'SO/{BRANCH}/{YYYY}{MM}/', $branchCode);
        $orderId = (string) Str::uuid7();

        $subtotalAcc = BigDecimal::zero();
        $discTotalAcc = BigDecimal::zero();
        $taxTotalAcc = BigDecimal::zero();
        $grandTotalAcc = BigDecimal::zero();
        $preparedLines = [];

        foreach ($data['lines'] as $idx => $line) {
            $isFree = (bool) ($line['is_free_good'] ?? false);
            $calc = $pricing->calculateCommercialLine(
                itemId: (string) $line['item_id'],
                uomId: (string) $line['uom_id'],
                qtyStr: (string) $line['qty'],
                priceListId: $priceListId !== null ? (string) $priceListId : null,
                branchId: $branchId,
                partnerGroup: $partnerGroup,
                overrideUnitPrice: $isFree ? '0' : (isset($line['unit_price']) ? (string) $line['unit_price'] : null),
                overrideDisc1Pct: isset($line['disc_1_pct']) ? (string) $line['disc_1_pct'] : null,
                overrideDisc2Pct: isset($line['disc_2_pct']) ? (string) $line['disc_2_pct'] : null,
                overrideDiscAmount: isset($line['disc_amount']) ? (string) $line['disc_amount'] : '0',
            );

            $grossLine = BigDecimal::of((string) $line['qty'])->multipliedBy(BigDecimal::of($calc['unit_price']));
            $netBeforeTax = BigDecimal::of($calc['net_before_tax']);
            $lineDisc = BigDecimal::max($grossLine->minus($netBeforeTax), BigDecimal::zero());

            $subtotalAcc = $subtotalAcc->plus($grossLine);
            $discTotalAcc = $discTotalAcc->plus($lineDisc);
            $taxTotalAcc = $taxTotalAcc->plus(BigDecimal::of($calc['tax_amount']));
            $grandTotalAcc = $grandTotalAcc->plus(BigDecimal::of($calc['line_total']));

            $preparedLines[] = [
                'line_no' => $idx + 1,
                'item_id' => $line['item_id'],
                'uom_id' => $line['uom_id'],
                'qty' => $line['qty'],
                'is_free_good' => $isFree,
                'calc' => $calc,
            ];
        }

        $customJson = json_encode(
            $cfValidator->validateAndNormalize('sales.order', $data['custom_data'] ?? []),
            JSON_THROW_ON_ERROR
        );

        DB::insert(
            <<<'SQL'
            INSERT INTO sales.orders (
                id, tenant_id, company_id, branch_id, order_no, customer_id, order_date,
                status, subtotal, discount_total, tax_total, grand_total, custom_data, created_by
            )
            VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?::uuid, ?, 'PENDING_APPROVAL', ?, ?, ?, ?, ?::jsonb, ?::uuid)
            SQL,
            [
                $orderId,
                $ctx->tenantId,
                $ctx->companyId,
                $branchId,
                $orderNo,
                $data['customer_id'],
                $data['order_date'],
                (string) $subtotalAcc->toScale(4, RoundingMode::HALF_UP),
                (string) $discTotalAcc->toScale(4, RoundingMode::HALF_UP),
                (string) $taxTotalAcc->toScale(4, RoundingMode::HALF_UP),
                (string) $grandTotalAcc->toScale(4, RoundingMode::HALF_UP),
                $customJson,
                $ctx->actorUserId,
            ]
        );

        foreach ($preparedLines as $pl) {
            $c = $pl['calc'];
            DB::insert(
                <<<'SQL'
                INSERT INTO sales.order_lines (
                    tenant_id, order_id, line_no, item_id, uom_id, conversion_factor,
                    qty, base_qty, is_free_good, unit_price, disc_1_pct, disc_2_pct, disc_amount, tax_amount, line_total
                )
                VALUES (?::uuid, ?::uuid, ?, ?::uuid, ?::uuid, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                SQL,
                [
                    $ctx->tenantId,
                    $orderId,
                    $pl['line_no'],
                    $pl['item_id'],
                    $pl['uom_id'],
                    $c['conversion_factor'],
                    $pl['qty'],
                    $c['base_qty'],
                    $pl['is_free_good'],
                    $c['unit_price'],
                    $c['disc_1_pct'],
                    $c['disc_2_pct'],
                    $c['disc_amount'],
                    $c['tax_amount'],
                    $c['line_total'],
                ]
            );
        }

        return response()->json([
            'data' => [
                'id' => $orderId,
                'order_no' => $orderNo,
                'status' => 'PENDING_APPROVAL',
                'grand_total' => (string) $grandTotalAcc->toScale(4, RoundingMode::HALF_UP),
            ],
        ], 201);
    }

    public function approveOrder(
        string $id,
        Request $request,
        TenantContext $ctx,
        WorkflowEngineService $workflow,
        BridgeHookBus $hookBus,
    ): JsonResponse {
        $order = DB::selectOne(
            'SELECT id, order_no, branch_id, customer_id, status, grand_total, created_by FROM sales.orders WHERE company_id = ?::uuid AND id = ?::uuid FOR UPDATE',
            [$ctx->companyId, $id]
        );

        if ($order === null) {
            return response()->json(['error' => 'not_found'], 404);
        }
        if (!in_array((string) $order->status, ['DRAFT', 'PENDING_APPROVAL'], true)) {
            throw new RuntimeException("Sales Order {$order->order_no} cannot be approved from status {$order->status}.");
        }

        $workflow->recordApprovalDecision(
            $ctx,
            'sales.order',
            $id,
            (string) $order->created_by,
            (string) $order->grand_total,
            1,
            'APPROVED'
        );

        // Pre-approval Bridge Hook (e.g. `bridge.sales_invoicing` checks Customer Credit Limit!)
        $hookBus->dispatch('sales.order.before_approve', $ctx, [
            'order_id' => $id,
            'customer_id' => (string) $order->customer_id,
            'grand_total' => (string) $order->grand_total,
        ]);

        DB::update(
            "UPDATE sales.orders SET status = 'APPROVED', approved_by = ?::uuid, updated_at = NOW() WHERE id = ?::uuid",
            [$ctx->actorUserId, $id]
        );

        // Post-approval Bridge Hook (e.g. `bridge.sales_inventory` reserves ATP stock via Rust!)
        $bridgeResults = $hookBus->dispatch('sales.order.approved', $ctx, [
            'order_id' => $id,
            'branch_id' => (string) $order->branch_id,
            'warehouse_id' => $request->input('warehouse_id'),
        ]);

        return response()->json([
            'data' => [
                'id' => $id,
                'order_no' => $order->order_no,
                'status' => 'APPROVED',
                'bridge_outcomes' => $bridgeResults,
            ],
        ]);
    }
}
