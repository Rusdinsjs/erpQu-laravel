<?php

declare(strict_types=1);

namespace ErpQu\Modules\Pos\Http;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use ErpQu\Platform\Kernel\BridgeHookBus;
use ErpQu\Platform\Kernel\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Standalone Retail Point of Sale Backoffice & Shift Settlement Module (Ring 1).
 * Works alongside Rust `pos-sync-gateway` (`:8185`) for high-throughput offline cashier ingestion.
 */
final class PosController
{
    public function listTerminals(TenantContext $ctx): JsonResponse
    {
        $rows = DB::select(
            'SELECT id, branch_id, code, name, default_warehouse_id, default_price_list_id, is_active FROM pos.terminals WHERE company_id = ?::uuid ORDER BY code',
            [$ctx->companyId]
        );

        return response()->json(['data' => $rows]);
    }

    public function createTerminal(Request $request, TenantContext $ctx): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => ['nullable', 'uuid'],
            'code' => ['required', 'string', 'max:30'],
            'name' => ['required', 'string', 'max:100'],
            'default_warehouse_id' => ['nullable', 'uuid'],
            'default_price_list_id' => ['nullable', 'uuid'],
        ]);

        $branchId = (string) ($data['branch_id'] ?? $ctx->branchId);
        $row = DB::selectOne(
            <<<'SQL'
            INSERT INTO pos.terminals (tenant_id, company_id, branch_id, code, name, default_warehouse_id, default_price_list_id)
            VALUES (?::uuid, ?::uuid, ?::uuid, ?, ?, NULLIF(?, '')::uuid, NULLIF(?, '')::uuid)
            RETURNING id, branch_id, code, name, default_warehouse_id
            SQL,
            [
                $ctx->tenantId,
                $ctx->companyId,
                $branchId,
                $data['code'],
                $data['name'],
                $data['default_warehouse_id'] ?? '',
                $data['default_price_list_id'] ?? '',
            ]
        );

        return response()->json(['data' => $row], 201);
    }

    public function openShift(Request $request, TenantContext $ctx): JsonResponse
    {
        $data = $request->validate([
            'terminal_id' => ['required', 'uuid'],
            'opening_cash' => ['required', 'numeric', 'min:0'],
        ]);

        $term = DB::selectOne('SELECT branch_id FROM pos.terminals WHERE company_id = ?::uuid AND id = ?::uuid', [$ctx->companyId, $data['terminal_id']]);
        if ($term === null) {
            return response()->json(['error' => 'terminal_not_found'], 404);
        }

        $shiftId = (string) Str::uuid7();
        DB::insert(
            <<<'SQL'
            INSERT INTO pos.shifts (id, tenant_id, company_id, branch_id, terminal_id, cashier_user_id, opened_at, opening_cash, expected_closing_cash, status)
            VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, NOW(), ?, ?, 'OPEN')
            SQL,
            [$shiftId, $ctx->tenantId, $ctx->companyId, $term->branch_id, $data['terminal_id'], $ctx->actorUserId, $data['opening_cash'], $data['opening_cash']]
        );

        return response()->json([
            'data' => [
                'id' => $shiftId,
                'status' => 'OPEN',
                'opening_cash' => $data['opening_cash'],
            ],
        ], 201);
    }

    public function shiftSummary(string $id, TenantContext $ctx): JsonResponse
    {
        $shift = DB::selectOne('SELECT * FROM pos.shifts WHERE company_id = ?::uuid AND id = ?::uuid', [$ctx->companyId, $id]);
        if ($shift === null) {
            return response()->json(['error' => 'not_found'], 404);
        }

        $stats = DB::selectOne(
            <<<'SQL'
            SELECT
                COUNT(*) AS receipt_count,
                COALESCE(SUM(subtotal - discount_total), 0) AS net_sales,
                COALESCE(SUM(tax_total), 0) AS total_tax,
                COALESCE(SUM(grand_total), 0) AS gross_revenue,
                COUNT(*) FILTER (WHERE stock_sync_status = 'SHORTAGE_RECON_REQUIRED') AS shortage_recon_count
            FROM pos.transactions
            WHERE shift_id = ?::uuid AND is_refund = FALSE
            SQL,
            [$id]
        );

        return response()->json(['data' => ['shift' => $shift, 'stats' => $stats]]);
    }

    public function settleShift(
        string $id,
        Request $request,
        TenantContext $ctx,
        BridgeHookBus $hookBus,
    ): JsonResponse {
        $data = $request->validate([
            'actual_closing_cash' => ['required', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string'],
        ]);

        $shift = DB::selectOne('SELECT * FROM pos.shifts WHERE company_id = ?::uuid AND id = ?::uuid FOR UPDATE', [$ctx->companyId, $id]);
        if ($shift === null) {
            return response()->json(['error' => 'not_found'], 404);
        }

        $totals = DB::selectOne(
            <<<'SQL'
            SELECT
                COALESCE(SUM(subtotal), 0) AS subtotal,
                COALESCE(SUM(discount_total), 0) AS discount_total,
                COALESCE(SUM(tax_total), 0) AS tax_total,
                COALESCE(SUM(grand_total), 0) AS grand_total
            FROM pos.transactions
            WHERE shift_id = ?::uuid AND is_refund = FALSE
            SQL,
            [$id]
        );

        $expected = BigDecimal::of((string) $shift->opening_cash)->plus(BigDecimal::of((string) $totals->grand_total));
        $actual = BigDecimal::of((string) $data['actual_closing_cash']);
        $variance = $actual->minus($expected)->toScale(4, RoundingMode::HALF_UP);

        DB::update(
            <<<'SQL'
            UPDATE pos.shifts
            SET closed_at = NOW(),
                expected_closing_cash = ?,
                actual_closing_cash = ?,
                cash_variance = ?,
                status = 'SETTLED',
                notes = ?
            WHERE id = ?::uuid
            SQL,
            [(string) $expected->toScale(4, RoundingMode::HALF_UP), (string) $actual, (string) $variance, $data['notes'] ?? null, $id]
        );

        // Fire Bridge Hook (e.g. `bridge.pos_invoicing` creates consolidated Shift Invoice & Cash Receipt!)
        $bridgeResults = $hookBus->dispatch('pos.shift.settled', $ctx, [
            'shift_id' => $id,
            'branch_id' => (string) $shift->branch_id,
            'subtotal' => (string) $totals->subtotal,
            'discount_total' => (string) $totals->discount_total,
            'tax_total' => (string) $totals->tax_total,
            'grand_total' => (string) $totals->grand_total,
        ]);

        return response()->json([
            'data' => [
                'shift_id' => $id,
                'status' => 'SETTLED',
                'expected_closing_cash' => (string) $expected->toScale(4, RoundingMode::HALF_UP),
                'actual_closing_cash' => (string) $actual->toScale(4, RoundingMode::HALF_UP),
                'cash_variance' => (string) $variance,
                'bridge_outcomes' => $bridgeResults,
            ],
        ]);
    }

    /**
     * Signs verified Tenant RLS Context with internal HMAC and forwards offline cashier batches
     * directly to the high-throughput Rust `pos-sync-gateway` (`:8185`).
     */
    public function syncOfflineBatch(Request $request, TenantContext $ctx): JsonResponse
    {
        $data = $request->validate([
            'warehouse_id' => ['nullable', 'uuid'],
            'receipts' => ['required', 'array', 'min:1'],
        ]);

        $gatewayUrl = rtrim((string) env('POS_GATEWAY_URL', 'http://host.docker.internal:8185'), '/');
        $secret = (string) env('INTERNAL_RPC_SHARED_SECRET', 'change_me_min_32_chars_internal_rpc_hmac_secret');

        $res = Http::timeout(10)->acceptJson()->post("{$gatewayUrl}/api/v1/pos/sync-batch", [
            'context' => $ctx->toRustRpcContext($secret),
            'warehouse_id' => $data['warehouse_id'] ?? null,
            'inventory_module_enabled' => $ctx->hasModuleOrBridge('bridge.pos_inventory'),
            'receipts' => $data['receipts'],
        ]);

        return response()->json($res->json(), $res->status());
    }
}
