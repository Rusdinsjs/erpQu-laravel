<?php

declare(strict_types=1);

namespace ErpQu\Modules\Procurement\Http;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use ErpQu\Platform\Kernel\AuditLogger;
use ErpQu\Platform\Kernel\BridgeHookBus;
use ErpQu\Platform\Kernel\DocumentStateConflictException;
use ErpQu\Platform\Kernel\Pagination;
use ErpQu\Platform\Kernel\RustEngineClient;
use ErpQu\Platform\Kernel\TenantContext;
use ErpQu\Platform\Kernel\TenantDb;
use ErpQu\Platform\Master\PricingAndUomService;
use ErpQu\Platform\Studio\CustomFieldValidator;
use ErpQu\Platform\Workflow\WorkflowEngineService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Standalone Procurement & Landed Cost Module (Ring 2).
 * Zero imports to Inventory, Invoicing, or Accounting!
 */
final class ProcurementController
{
    public function listPurchaseOrders(Request $request, TenantContext $ctx): JsonResponse
    {
        $pg = Pagination::fromRequest($request, 50, 200);
        $status = trim((string) $request->query('status', ''));

        [$rows, $total] = TenantDb::transaction($ctx, static function () use ($ctx, $pg, $status): array {
            $where = 'WHERE po.company_id = ?::uuid';
            $params = [$ctx->companyId];
            if ($status !== '') {
                $where .= ' AND po.status = ?';
                $params[] = $status;
            }
            if ($pg['search'] !== '') {
                $where .= ' AND (po.po_no ILIKE ? OR p.name ILIKE ?)';
                $like = '%' . $pg['search'] . '%';
                $params[] = $like;
                $params[] = $like;
            }

            $countRow = DB::selectOne(
                "SELECT COUNT(*) AS cnt FROM procurement.purchase_orders po JOIN master.partners p ON p.id = po.vendor_id {$where}",
                $params
            );
            $total = (int) ($countRow->cnt ?? 0);

            $rows = DB::select(
                <<<SQL
                SELECT
                    po.id, po.po_no, po.order_date, po.status, po.receipt_status, po.billing_status,
                    po.vendor_id, p.name AS vendor_name, po.grand_total, po.currency, po.custom_data
                FROM procurement.purchase_orders po
                JOIN master.partners p ON p.id = po.vendor_id
                {$where}
                ORDER BY po.created_at DESC
                LIMIT ? OFFSET ?
                SQL,
                array_merge($params, [$pg['per_page'], $pg['offset']])
            );

            return [$rows, $total];
        });

        return response()->json([
            'data' => $rows,
            'meta' => Pagination::meta($pg['page'], $pg['per_page'], $total),
        ]);
    }

    public function getPurchaseOrder(string $id, TenantContext $ctx): JsonResponse
    {
        $result = TenantDb::transaction($ctx, static function () use ($id, $ctx): ?array {
            $po = DB::selectOne('SELECT * FROM procurement.purchase_orders WHERE company_id = ?::uuid AND id = ?::uuid', [$ctx->companyId, $id]);
            if ($po === null) {
                return null;
            }
            $lines = DB::select(
                <<<'SQL'
                SELECT l.*, i.sku, i.name AS item_name, u.code AS uom_code
                FROM procurement.purchase_order_lines l
                JOIN master.items i ON i.id = l.item_id
                JOIN master.uoms u ON u.id = l.uom_id
                WHERE l.purchase_order_id = ?::uuid
                ORDER BY l.line_no ASC
                SQL,
                [$id]
            );

            return ['purchase_order' => $po, 'lines' => $lines];
        });

        if ($result === null) {
            return response()->json(['error' => 'not_found'], 404);
        }

        return response()->json(['data' => $result]);
    }

    public function createPurchaseOrder(
        Request $request,
        TenantContext $ctx,
        PricingAndUomService $pricing,
        WorkflowEngineService $workflow,
        CustomFieldValidator $cfValidator,
    ): JsonResponse {
        $data = $request->validate([
            'vendor_id' => ['required', 'uuid'],
            'order_date' => ['required', 'date_format:Y-m-d'],
            'expected_date' => ['nullable', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'uuid'],
            'custom_data' => ['nullable', 'array'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.item_id' => ['required', 'uuid'],
            'lines.*.uom_id' => ['required', 'uuid'],
            'lines.*.qty' => ['required', 'numeric', 'gt:0'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0'],
            'lines.*.disc_pct' => ['nullable', 'numeric', 'between:0,100'],
        ]);

        return TenantDb::transaction($ctx, static function () use ($data, $ctx, $pricing, $workflow, $cfValidator): JsonResponse {
            $branchId = (string) ($data['branch_id'] ?? $ctx->branchId);
            $branchRow = DB::selectOne('SELECT code FROM kernel.branches WHERE company_id = ?::uuid AND id = ?::uuid', [$ctx->companyId, $branchId]);
            $branchCode = $branchRow !== null ? (string) $branchRow->code : 'HQ';

            $poNo = $workflow->nextDocumentNumber($ctx, 'procurement.po', 'PO/{BRANCH}/{YYYY}{MM}/', $branchCode);
            $poId = (string) Str::uuid7();

            $subtotalAcc = BigDecimal::zero();
            $discTotalAcc = BigDecimal::zero();
            $taxTotalAcc = BigDecimal::zero();
            $grandTotalAcc = BigDecimal::zero();
            $prepared = [];

            foreach ($data['lines'] as $idx => $line) {
                $calc = $pricing->calculateCommercialLine(
                    itemId: (string) $line['item_id'],
                    uomId: (string) $line['uom_id'],
                    qtyStr: (string) $line['qty'],
                    overrideUnitPrice: (string) $line['unit_price'],
                    overrideDisc1Pct: isset($line['disc_pct']) ? (string) $line['disc_pct'] : '0',
                );

                $gross = BigDecimal::of((string) $line['qty'])->multipliedBy(BigDecimal::of($calc['unit_price']));
                $disc = BigDecimal::max($gross->minus(BigDecimal::of($calc['net_before_tax'])), BigDecimal::zero());

                $subtotalAcc = $subtotalAcc->plus($gross);
                $discTotalAcc = $discTotalAcc->plus($disc);
                $taxTotalAcc = $taxTotalAcc->plus(BigDecimal::of($calc['tax_amount']));
                $grandTotalAcc = $grandTotalAcc->plus(BigDecimal::of($calc['line_total']));

                $prepared[] = [
                    'line_no' => $idx + 1,
                    'item_id' => $line['item_id'],
                    'uom_id' => $line['uom_id'],
                    'qty' => $line['qty'],
                    'disc_pct' => $line['disc_pct'] ?? 0,
                    'calc' => $calc,
                ];
            }

            $customJson = json_encode(
                $cfValidator->validateAndNormalize('procurement.po', $data['custom_data'] ?? []),
                JSON_THROW_ON_ERROR
            );

            DB::insert(
                <<<'SQL'
                INSERT INTO procurement.purchase_orders (
                    id, tenant_id, company_id, branch_id, po_no, vendor_id, order_date, expected_date,
                    status, subtotal, discount_total, tax_total, grand_total, custom_data, created_by
                )
                VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?::uuid, ?, ?, 'PENDING_APPROVAL', ?, ?, ?, ?, ?::jsonb, ?::uuid)
                SQL,
                [
                    $poId,
                    $ctx->tenantId,
                    $ctx->companyId,
                    $branchId,
                    $poNo,
                    $data['vendor_id'],
                    $data['order_date'],
                    $data['expected_date'] ?? null,
                    (string) $subtotalAcc->toScale(4, RoundingMode::HALF_UP),
                    (string) $discTotalAcc->toScale(4, RoundingMode::HALF_UP),
                    (string) $taxTotalAcc->toScale(4, RoundingMode::HALF_UP),
                    (string) $grandTotalAcc->toScale(4, RoundingMode::HALF_UP),
                    $customJson,
                    $ctx->actorUserId,
                ]
            );

            foreach ($prepared as $pl) {
                $c = $pl['calc'];
                DB::insert(
                    <<<'SQL'
                    INSERT INTO procurement.purchase_order_lines (
                        tenant_id, purchase_order_id, line_no, item_id, uom_id, conversion_factor,
                        qty, base_qty, unit_price, disc_pct, tax_amount, line_total
                    )
                    VALUES (?::uuid, ?::uuid, ?, ?::uuid, ?::uuid, ?, ?, ?, ?, ?, ?, ?)
                    SQL,
                    [
                        $ctx->tenantId,
                        $poId,
                        $pl['line_no'],
                        $pl['item_id'],
                        $pl['uom_id'],
                        $c['conversion_factor'],
                        $pl['qty'],
                        $c['base_qty'],
                        $c['unit_price'],
                        $pl['disc_pct'],
                        $c['tax_amount'],
                        $c['line_total'],
                    ]
                );
            }

            AuditLogger::recordInTx($ctx, 'CREATED', 'procurement.po', $poId, [
                'po_no' => $poNo,
                'grand_total' => (string) $grandTotalAcc->toScale(4, RoundingMode::HALF_UP),
            ]);

            return response()->json([
                'data' => [
                    'id' => $poId,
                    'po_no' => $poNo,
                    'status' => 'PENDING_APPROVAL',
                    'grand_total' => (string) $grandTotalAcc->toScale(4, RoundingMode::HALF_UP),
                ],
            ], 201);
        });
    }

    public function approvePurchaseOrder(
        string $id,
        TenantContext $ctx,
        WorkflowEngineService $workflow,
    ): JsonResponse {
        return TenantDb::transaction($ctx, static function () use ($id, $ctx, $workflow): JsonResponse {
            $po = DB::selectOne(
                'SELECT id, po_no, status, grand_total, created_by FROM procurement.purchase_orders WHERE company_id = ?::uuid AND id = ?::uuid FOR UPDATE',
                [$ctx->companyId, $id]
            );
            if ($po === null) {
                return response()->json(['error' => 'not_found'], 404);
            }
            if (!in_array((string) $po->status, ['DRAFT', 'PENDING_APPROVAL'], true)) {
                throw new DocumentStateConflictException(
                    "PO {$po->po_no} cannot be approved from status {$po->status}.",
                    'invalid_po_status'
                );
            }

            // Enforces Maker-Checker SoD & Approval Matrix approver_role
            $workflow->recordApprovalDecision(
                $ctx,
                'procurement.po',
                $id,
                (string) $po->created_by,
                (string) $po->grand_total,
                1,
                'APPROVED'
            );

            DB::update(
                "UPDATE procurement.purchase_orders SET status = 'APPROVED', approved_by = ?::uuid WHERE company_id = ?::uuid AND id = ?::uuid",
                [$ctx->actorUserId, $ctx->companyId, $id]
            );

            AuditLogger::recordInTx($ctx, 'APPROVED', 'procurement.po', $id, [
                'po_no' => $po->po_no,
                'grand_total' => (string) $po->grand_total,
            ]);

            return response()->json([
                'data' => [
                    'id' => $id,
                    'po_no' => $po->po_no,
                    'status' => 'APPROVED',
                ],
            ]);
        });
    }

    public function createAndPostLandedCost(
        Request $request,
        TenantContext $ctx,
        WorkflowEngineService $workflow,
        RustEngineClient $rustEngine,
        BridgeHookBus $hookBus,
    ): JsonResponse {
        $data = $request->validate([
            'posting_date' => ['required', 'date_format:Y-m-d'],
            'allocation_method' => ['nullable', 'in:BY_VALUE,BY_QTY'],
            'total_additional_cost' => ['required', 'numeric', 'gt:0'],
            'target_receipt_ids' => ['required', 'array', 'min:1'],
            'target_receipt_ids.*' => ['required', 'uuid'],
        ]);

        $lcvId = (string) Str::uuid7();
        $voucherNo = TenantDb::transaction($ctx, static function () use ($data, $ctx, $workflow, $lcvId): string {
            $no = $workflow->nextDocumentNumber($ctx, 'procurement.landed_cost', 'LCV/{YYYY}{MM}/');
            DB::insert(
                <<<'SQL'
                INSERT INTO procurement.landed_cost_vouchers (
                    id, tenant_id, company_id, voucher_no, posting_date,
                    allocation_method, total_additional_cost, target_receipt_ids, status
                )
                VALUES (?::uuid, ?::uuid, ?::uuid, ?, ?, ?, ?, ?::jsonb, 'DRAFT')
                SQL,
                [
                    $lcvId,
                    $ctx->tenantId,
                    $ctx->companyId,
                    $no,
                    $data['posting_date'],
                    $data['allocation_method'] ?? 'BY_VALUE',
                    $data['total_additional_cost'],
                    json_encode($data['target_receipt_ids'], JSON_THROW_ON_ERROR),
                ]
            );

            return $no;
        });

        // Single-Transaction Atomic Rust Executor: 100% append-only SLE adjustment + GL + COGS Repost + POSTED flip!
        $idemKey = (string) ($request->header('Idempotency-Key') ?: "lcv-post:{$lcvId}");
        $engineSummary = $rustEngine->postLandedCost($ctx, $lcvId, $idemKey);

        AuditLogger::record($ctx, 'POSTED', 'procurement.landed_cost', $lcvId, [
            'voucher_no' => $voucherNo,
            'allocation_method' => $data['allocation_method'] ?? 'BY_VALUE',
            'total_additional_cost' => (string) $data['total_additional_cost'],
        ]);

        // Post-commit notification hook for any non-ledger downstream listeners
        $bridgeOutcomes = $hookBus->dispatch('procurement.landed_cost.posted', $ctx, [
            'voucher_id' => $lcvId,
            'voucher_no' => $voucherNo,
            'allocation_method' => $data['allocation_method'] ?? 'BY_VALUE',
            'total_additional_cost' => (string) $data['total_additional_cost'],
            'target_receipt_ids' => $data['target_receipt_ids'],
            'engine_summary' => $engineSummary,
        ]);

        return response()->json([
            'data' => [
                'id' => $lcvId,
                'voucher_no' => $voucherNo,
                'status' => $engineSummary['new_status'] ?? 'POSTED',
                'gl_posted' => (bool) ($engineSummary['gl_posted'] ?? false),
                'engine_summary' => $engineSummary,
                'bridge_outcomes' => $bridgeOutcomes,
            ],
        ], 201);
    }
}
