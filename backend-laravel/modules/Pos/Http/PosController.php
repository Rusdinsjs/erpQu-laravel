<?php

declare(strict_types=1);

namespace ErpQu\Modules\Pos\Http;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use ErpQu\Platform\Kernel\AuditLogger;
use ErpQu\Platform\Kernel\BridgeHookBus;
use ErpQu\Platform\Kernel\DocumentStateConflictException;
use ErpQu\Platform\Kernel\Pagination;
use ErpQu\Platform\Kernel\TenantContext;
use ErpQu\Platform\Kernel\TenantDb;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Standalone Retail Point of Sale Backoffice & Shift Settlement Module (Ring 1).
 * Works alongside Rust `pos-sync-gateway` (`:8185`) for high-throughput offline cashier ingestion.
 */
final class PosController
{
    public function listTerminals(TenantContext $ctx): JsonResponse
    {
        $rows = TenantDb::transaction($ctx, static fn (): array => DB::select(
            'SELECT id, branch_id, code, name, default_warehouse_id, default_price_list_id, is_active FROM pos.terminals WHERE company_id = ?::uuid ORDER BY code',
            [$ctx->companyId]
        ));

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

        $row = TenantDb::transaction($ctx, static function () use ($data, $ctx): ?object {
            $branchId = (string) ($data['branch_id'] ?? $ctx->branchId);

            return DB::selectOne(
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
        });

        return response()->json(['data' => $row], 201);
    }

    public function listShifts(Request $request, TenantContext $ctx): JsonResponse
    {
        $pg = Pagination::fromRequest($request, 50, 200);
        $status = trim((string) $request->query('status', ''));
        $terminalId = trim((string) $request->query('terminal_id', ''));

        [$rows, $total] = TenantDb::transaction($ctx, static function () use ($ctx, $pg, $status, $terminalId): array {
            $where = 'WHERE s.company_id = ?::uuid';
            $params = [$ctx->companyId];
            if ($status !== '') {
                $where .= ' AND s.status = ?';
                $params[] = $status;
            }
            if ($terminalId !== '') {
                $where .= ' AND s.terminal_id = ?::uuid';
                $params[] = $terminalId;
            }

            $countRow = DB::selectOne("SELECT COUNT(*) AS cnt FROM pos.shifts s {$where}", $params);
            $total = (int) ($countRow->cnt ?? 0);

            $rows = DB::select(
                <<<SQL
                SELECT
                    s.id, s.terminal_id, t.code AS terminal_code, t.name AS terminal_name,
                    s.cashier_user_id, s.opened_at, s.closed_at,
                    s.opening_cash, s.expected_closing_cash, s.actual_closing_cash, s.cash_variance, s.status
                FROM pos.shifts s
                JOIN pos.terminals t ON t.id = s.terminal_id
                {$where}
                ORDER BY s.opened_at DESC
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

    public function openShift(Request $request, TenantContext $ctx): JsonResponse
    {
        $data = $request->validate([
            'terminal_id' => ['required', 'uuid'],
            'opening_cash' => ['required', 'numeric', 'min:0'],
        ]);

        $shiftId = TenantDb::transaction($ctx, static function () use ($data, $ctx): ?string {
            $term = DB::selectOne('SELECT branch_id FROM pos.terminals WHERE company_id = ?::uuid AND id = ?::uuid', [$ctx->companyId, $data['terminal_id']]);
            if ($term === null) {
                return null;
            }

            $id = (string) Str::uuid7();
            DB::insert(
                <<<'SQL'
                INSERT INTO pos.shifts (id, tenant_id, company_id, branch_id, terminal_id, cashier_user_id, opened_at, opening_cash, expected_closing_cash, status)
                VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, NOW(), ?, ?, 'OPEN')
                SQL,
                [$id, $ctx->tenantId, $ctx->companyId, $term->branch_id, $data['terminal_id'], $ctx->actorUserId, $data['opening_cash'], $data['opening_cash']]
            );

            AuditLogger::recordInTx($ctx, 'OPENED', 'pos.shift', $id, [
                'terminal_id' => $data['terminal_id'],
                'opening_cash' => (string) $data['opening_cash'],
            ]);

            return $id;
        });

        if ($shiftId === null) {
            return response()->json(['error' => 'terminal_not_found'], 404);
        }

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
        $result = TenantDb::transaction($ctx, static function () use ($id, $ctx): ?array {
            $shift = DB::selectOne('SELECT * FROM pos.shifts WHERE company_id = ?::uuid AND id = ?::uuid', [$ctx->companyId, $id]);
            if ($shift === null) {
                return null;
            }

            $stats = DB::selectOne(
                <<<'SQL'
                SELECT
                    COUNT(*) AS receipt_count,
                    COALESCE(SUM(CASE WHEN is_refund THEN -(subtotal - discount_total) ELSE (subtotal - discount_total) END), 0) AS net_sales,
                    COALESCE(SUM(CASE WHEN is_refund THEN -tax_total ELSE tax_total END), 0) AS total_tax,
                    COALESCE(SUM(CASE WHEN is_refund THEN -grand_total ELSE grand_total END), 0) AS gross_revenue,
                    COUNT(*) FILTER (WHERE is_refund = TRUE) AS refund_count,
                    COUNT(*) FILTER (WHERE stock_sync_status = 'SHORTAGE_RECON_REQUIRED') AS shortage_recon_count
                FROM pos.transactions
                WHERE company_id = ?::uuid AND shift_id = ?::uuid
                SQL,
                [$ctx->companyId, $id]
            );

            return ['shift' => $shift, 'stats' => $stats];
        });

        if ($result === null) {
            return response()->json(['error' => 'not_found'], 404);
        }

        return response()->json(['data' => $result]);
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

        $settled = TenantDb::transaction($ctx, static function () use ($id, $data, $ctx): ?array {
            $shift = DB::selectOne('SELECT * FROM pos.shifts WHERE company_id = ?::uuid AND id = ?::uuid FOR UPDATE', [$ctx->companyId, $id]);
            if ($shift === null) {
                return null;
            }
            if ((string) $shift->status !== 'OPEN') {
                throw new DocumentStateConflictException(
                    "POS Shift {$id} cannot be settled from status {$shift->status}.",
                    'shift_not_open'
                );
            }

            $txRows = DB::select(
                <<<'SQL'
                SELECT subtotal, discount_total, tax_total, grand_total, payments_json, is_refund
                FROM pos.transactions
                WHERE company_id = ?::uuid AND shift_id = ?::uuid
                SQL,
                [$ctx->companyId, $id]
            );

            $subtotalAcc = BigDecimal::zero();
            $discountAcc = BigDecimal::zero();
            $taxAcc = BigDecimal::zero();
            $grandAcc = BigDecimal::zero();
            /** @var array<string, BigDecimal> $tenderAcc */
            $tenderAcc = [];

            foreach ($txRows as $tx) {
                $sign = ((bool) $tx->is_refund) ? BigDecimal::of('-1') : BigDecimal::one();
                $subtotalAcc = $subtotalAcc->plus(BigDecimal::of((string) $tx->subtotal)->multipliedBy($sign));
                $discountAcc = $discountAcc->plus(BigDecimal::of((string) $tx->discount_total)->multipliedBy($sign));
                $taxAcc = $taxAcc->plus(BigDecimal::of((string) $tx->tax_total)->multipliedBy($sign));
                $txGrand = BigDecimal::of((string) $tx->grand_total)->multipliedBy($sign);
                $grandAcc = $grandAcc->plus($txGrand);

                $decoded = is_string($tx->payments_json)
                    ? json_decode($tx->payments_json, true)
                    : (is_array($tx->payments_json) ? $tx->payments_json : []);

                $extracted = self::extractTenderBreakdown(is_array($decoded) ? $decoded : []);
                if ($extracted === []) {
                    $tenderAcc['POS_CASH'] = ($tenderAcc['POS_CASH'] ?? BigDecimal::zero())->plus($txGrand);
                } else {
                    foreach ($extracted as $method => $amt) {
                        $signedAmt = $amt->multipliedBy($sign);
                        $tenderAcc[$method] = ($tenderAcc[$method] ?? BigDecimal::zero())->plus($signedAmt);
                    }
                }
            }

            $netCashDrawer = BigDecimal::zero();
            $tenderTotalsStr = [];
            foreach ($tenderAcc as $method => $amt) {
                $scaled = $amt->toScale(4, RoundingMode::HALF_UP);
                if (!$scaled->isZero()) {
                    $tenderTotalsStr[$method] = (string) $scaled;
                }
                if (in_array($method, ['CASH', 'POS_CASH'], true)) {
                    $netCashDrawer = $netCashDrawer->plus($scaled);
                }
            }

            // Physical cash drawer expects ONLY opening float + net CASH / POS_CASH tenders (never QRIS/EDC!)
            $expected = BigDecimal::of((string) $shift->opening_cash)->plus($netCashDrawer)->toScale(4, RoundingMode::HALF_UP);
            $actual = BigDecimal::of((string) $data['actual_closing_cash'])->toScale(4, RoundingMode::HALF_UP);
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
                WHERE company_id = ?::uuid AND id = ?::uuid AND status = 'OPEN'
                SQL,
                [(string) $expected, (string) $actual, (string) $variance, $data['notes'] ?? null, $ctx->companyId, $id]
            );

            AuditLogger::recordInTx($ctx, 'SETTLED', 'pos.shift', $id, [
                'expected_closing_cash' => (string) $expected,
                'actual_closing_cash' => (string) $actual,
                'cash_variance' => (string) $variance,
                'tender_totals' => $tenderTotalsStr,
            ]);

            return [
                'branch_id' => (string) $shift->branch_id,
                'subtotal' => (string) $subtotalAcc->toScale(4, RoundingMode::HALF_UP),
                'discount_total' => (string) $discountAcc->toScale(4, RoundingMode::HALF_UP),
                'tax_total' => (string) $taxAcc->toScale(4, RoundingMode::HALF_UP),
                'grand_total' => (string) $grandAcc->toScale(4, RoundingMode::HALF_UP),
                'tender_totals' => $tenderTotalsStr,
                'expected_closing_cash' => (string) $expected,
                'actual_closing_cash' => (string) $actual,
                'cash_variance' => (string) $variance,
            ];
        });

        if ($settled === null) {
            return response()->json(['error' => 'not_found'], 404);
        }

        // Fire Bridge Hook (e.g. `bridge.pos_invoicing` creates consolidated Shift Invoice & per-tender Payments!)
        $bridgeResults = $hookBus->dispatch('pos.shift.settled', $ctx, [
            'shift_id' => $id,
            'branch_id' => $settled['branch_id'],
            'subtotal' => $settled['subtotal'],
            'discount_total' => $settled['discount_total'],
            'tax_total' => $settled['tax_total'],
            'grand_total' => $settled['grand_total'],
            'tender_totals' => $settled['tender_totals'],
        ]);

        return response()->json([
            'data' => [
                'shift_id' => $id,
                'status' => 'SETTLED',
                'expected_closing_cash' => $settled['expected_closing_cash'],
                'actual_closing_cash' => $settled['actual_closing_cash'],
                'cash_variance' => $settled['cash_variance'],
                'tender_totals' => $settled['tender_totals'],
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

        $gatewayUrl = rtrim((string) config('erpqu.pos_gateway.url', 'http://host.docker.internal:8185'), '/');
        $timeout = max(1, (int) config('erpqu.pos_gateway.timeout_seconds', 15));
        $secret = (string) config('erpqu.rust_engine.shared_secret', '');
        if ($secret === '' && (bool) config('erpqu.security.allow_dev_secrets', false)) {
            $secret = 'change_me_min_32_chars_internal_rpc_hmac_secret';
        }
        if (strlen($secret) < 32) {
            throw new RuntimeException('INTERNAL_RPC_SHARED_SECRET is not properly configured.');
        }

        $rpcCtx = $ctx->toRustRpcContext($secret);
        $res = Http::timeout($timeout)
            ->acceptJson()
            ->withHeaders(['X-Request-Id' => (string) ($rpcCtx['request_id'] ?? '')])
            ->post("{$gatewayUrl}/api/v1/pos/sync-batch", [
                'context' => $rpcCtx,
                'warehouse_id' => $data['warehouse_id'] ?? null,
                'inventory_module_enabled' => $ctx->hasModuleOrBridge('bridge.pos_inventory'),
                'post_accounting_gl' => $ctx->hasModuleOrBridge('bridge.inventory_accounting'),
                'receipts' => $data['receipts'],
            ]);

        return response()->json($res->json(), $res->status());
    }

    /**
     * Extracts normalized payment method => BigDecimal map from `payments_json`
     * (supports both `[{"method":"CASH","amount":50000}]` and `{"CASH":50000}`).
     *
     * @param array<mixed> $raw
     * @return array<string, BigDecimal>
     */
    private static function extractTenderBreakdown(array $raw): array
    {
        $out = [];
        if ($raw === []) {
            return $out;
        }

        if (array_is_list($raw)) {
            foreach ($raw as $entry) {
                if (!is_array($entry) || !isset($entry['method'], $entry['amount'])) {
                    continue;
                }
                $method = strtoupper(trim((string) $entry['method']));
                if ($method === '') {
                    continue;
                }
                $amt = BigDecimal::of((string) $entry['amount']);
                if (isset($entry['change'])) {
                    $amt = BigDecimal::max($amt->minus(BigDecimal::of((string) $entry['change'])), BigDecimal::zero());
                }
                $out[$method] = ($out[$method] ?? BigDecimal::zero())->plus($amt);
            }
        } else {
            foreach ($raw as $methodKey => $val) {
                if (!is_numeric($val)) {
                    continue;
                }
                $method = strtoupper(trim((string) $methodKey));
                if ($method === '') {
                    continue;
                }
                $out[$method] = ($out[$method] ?? BigDecimal::zero())->plus(BigDecimal::of((string) $val));
            }
        }

        return $out;
    }
}
