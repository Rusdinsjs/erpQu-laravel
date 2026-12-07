<?php

declare(strict_types=1);

namespace ErpQu\Modules\Accounting\Http;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use ErpQu\Platform\Kernel\AuditLogger;
use ErpQu\Platform\Kernel\Pagination;
use ErpQu\Platform\Kernel\RustEngineClient;
use ErpQu\Platform\Kernel\TenantContext;
use ErpQu\Platform\Kernel\TenantDb;
use ErpQu\Platform\Workflow\WorkflowEngineService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Enterprise Financial Accounting & Controlling (FI/CO) Module (Ring 3).
 * Zero imports to Sales, Inventory, Procurement, or Invoicing!
 * All GL writes execute exclusively through `RustEngineClient` (`erpqu-gl-engine`).
 */
final class AccountingController
{
    public function listChartOfAccounts(Request $request, TenantContext $ctx): JsonResponse
    {
        $pg = Pagination::fromRequest($request, 100, 500);
        $rootType = trim((string) $request->query('root_type', ''));

        [$rows, $total] = TenantDb::transaction($ctx, static function () use ($ctx, $pg, $rootType): array {
            $where = 'WHERE company_id = ?::uuid';
            $params = [$ctx->companyId];
            if ($rootType !== '') {
                $where .= ' AND root_type = ?';
                $params[] = $rootType;
            }
            if ($pg['search'] !== '') {
                $where .= ' AND (code ILIKE ? OR name ILIKE ?)';
                $like = '%' . $pg['search'] . '%';
                $params[] = $like;
                $params[] = $like;
            }

            $countRow = DB::selectOne("SELECT COUNT(*) AS cnt FROM accounting.chart_of_accounts {$where}", $params);
            $total = (int) ($countRow->cnt ?? 0);

            $rows = DB::select(
                "SELECT id, parent_id, code, name, root_type, account_role, is_group, is_frozen, is_active FROM accounting.chart_of_accounts {$where} ORDER BY code LIMIT ? OFFSET ?",
                array_merge($params, [$pg['per_page'], $pg['offset']])
            );

            return [$rows, $total];
        });

        return response()->json([
            'data' => $rows,
            'meta' => Pagination::meta($pg['page'], $pg['per_page'], $total),
        ]);
    }

    public function createAccount(Request $request, TenantContext $ctx): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:30'],
            'name' => ['required', 'string', 'max:160'],
            'root_type' => ['required', 'in:ASSET,LIABILITY,EQUITY,REVENUE,EXPENSE'],
            'account_role' => ['nullable', 'string', 'max:35'],
            'parent_id' => ['nullable', 'uuid'],
            'is_group' => ['boolean'],
        ]);

        $row = TenantDb::transaction($ctx, static function () use ($data, $ctx): ?object {
            $created = DB::selectOne(
                <<<'SQL'
                INSERT INTO accounting.chart_of_accounts (tenant_id, company_id, parent_id, code, name, root_type, account_role, is_group)
                VALUES (?::uuid, ?::uuid, NULLIF(?, '')::uuid, ?, ?, ?, ?, ?)
                RETURNING id, code, name, root_type, account_role, is_group
                SQL,
                [
                    $ctx->tenantId,
                    $ctx->companyId,
                    $data['parent_id'] ?? '',
                    $data['code'],
                    $data['name'],
                    $data['root_type'],
                    $data['account_role'] ?? 'GENERAL',
                    $data['is_group'] ?? false,
                ]
            );

            if ($created !== null) {
                AuditLogger::recordInTx($ctx, 'CREATED', 'accounting.coa', (string) $created->id, [
                    'code' => $created->code,
                    'name' => $created->name,
                    'root_type' => $created->root_type,
                ]);
            }

            return $created;
        });

        return response()->json(['data' => $row], 201);
    }

    public function listDeterminationRules(TenantContext $ctx): JsonResponse
    {
        $rows = TenantDb::transaction($ctx, static fn (): array => DB::select(
            <<<'SQL'
            SELECT
                r.id, r.event_key, r.branch_id, r.warehouse_id, r.item_category_id,
                r.partner_group, r.payment_method, r.target_account_id,
                c.code AS account_code, c.name AS account_name
            FROM accounting.account_determination_rules r
            JOIN accounting.chart_of_accounts c ON c.id = r.target_account_id
            WHERE r.company_id = ?::uuid AND r.is_active = TRUE
            ORDER BY r.event_key, c.code
            SQL,
            [$ctx->companyId]
        ));

        return response()->json(['data' => $rows]);
    }

    public function createDeterminationRule(Request $request, TenantContext $ctx): JsonResponse
    {
        $data = $request->validate([
            'event_key' => ['required', 'string', 'max:50'],
            'target_account_id' => ['required', 'uuid'],
            'branch_id' => ['nullable', 'uuid'],
            'warehouse_id' => ['nullable', 'uuid'],
            'item_category_id' => ['nullable', 'uuid'],
            'partner_group' => ['nullable', 'string', 'max:50'],
            'payment_method' => ['nullable', 'string', 'max:40'],
        ]);

        $row = TenantDb::transaction($ctx, static function () use ($data, $ctx): ?object {
            $created = DB::selectOne(
                <<<'SQL'
                INSERT INTO accounting.account_determination_rules (
                    tenant_id, company_id, event_key, branch_id, warehouse_id,
                    item_category_id, partner_group, payment_method, target_account_id
                )
                VALUES (?::uuid, ?::uuid, ?, NULLIF(?, '')::uuid, NULLIF(?, '')::uuid, NULLIF(?, '')::uuid, ?, ?, ?::uuid)
                RETURNING id, event_key, target_account_id
                SQL,
                [
                    $ctx->tenantId,
                    $ctx->companyId,
                    $data['event_key'],
                    $data['branch_id'] ?? '',
                    $data['warehouse_id'] ?? '',
                    $data['item_category_id'] ?? '',
                    $data['partner_group'] ?? null,
                    $data['payment_method'] ?? null,
                    $data['target_account_id'],
                ]
            );

            if ($created !== null) {
                AuditLogger::recordInTx($ctx, 'CREATED', 'accounting.determination_rule', (string) $created->id, [
                    'event_key' => $created->event_key,
                    'target_account_id' => $created->target_account_id,
                ]);
            }

            return $created;
        });

        return response()->json(['data' => $row], 201);
    }

    public function createAndPostJournal(
        Request $request,
        TenantContext $ctx,
        WorkflowEngineService $workflow,
        RustEngineClient $rustEngine,
    ): JsonResponse {
        $data = $request->validate([
            'posting_date' => ['required', 'date_format:Y-m-d'],
            'remarks' => ['nullable', 'string'],
            'lines' => ['required', 'array', 'min:2'],
            'lines.*.account_id' => ['required', 'uuid'],
            'lines.*.debit' => ['required', 'numeric', 'min:0'],
            'lines.*.credit' => ['required', 'numeric', 'min:0'],
            'lines.*.description' => ['nullable', 'string', 'max:250'],
        ]);

        $journalId = (string) Str::uuid7();

        [$voucherNo, $rustLines] = TenantDb::transaction($ctx, static function () use ($data, $ctx, $workflow, $journalId): array {
            $voucherNo = $workflow->nextDocumentNumber($ctx, 'accounting.journal', 'JV/{YYYY}{MM}/');
            $dSum = BigDecimal::zero();
            $cSum = BigDecimal::zero();
            $rustLines = [];

            foreach ($data['lines'] as $line) {
                $dSum = $dSum->plus(BigDecimal::of((string) $line['debit']));
                $cSum = $cSum->plus(BigDecimal::of((string) $line['credit']));
            }

            DB::insert(
                <<<'SQL'
                INSERT INTO accounting.journal_vouchers (
                    id, tenant_id, company_id, branch_id, voucher_no, posting_date,
                    status, remarks, total_debit, total_credit, created_by
                )
                VALUES (?::uuid, ?::uuid, ?::uuid, NULLIF(?, '')::uuid, ?, ?, 'SUBMITTED', ?, ?, ?, ?::uuid)
                SQL,
                [
                    $journalId,
                    $ctx->tenantId,
                    $ctx->companyId,
                    $ctx->branchId ?? '',
                    $voucherNo,
                    $data['posting_date'],
                    $data['remarks'] ?? null,
                    (string) $dSum->toScale(4, RoundingMode::HALF_UP),
                    (string) $cSum->toScale(4, RoundingMode::HALF_UP),
                    $ctx->actorUserId,
                ]
            );

            foreach ($data['lines'] as $idx => $line) {
                DB::insert(
                    <<<'SQL'
                    INSERT INTO accounting.journal_voucher_lines (
                        tenant_id, journal_id, line_no, account_id, debit, credit, description
                    )
                    VALUES (?::uuid, ?::uuid, ?, ?::uuid, ?, ?, ?)
                    SQL,
                    [$ctx->tenantId, $journalId, $idx + 1, $line['account_id'], $line['debit'], $line['credit'], $line['description'] ?? null]
                );

                $rustLines[] = [
                    'event_key' => 'MANUAL_JOURNAL',
                    'explicit_account_id' => $line['account_id'],
                    'branch_id' => $ctx->branchId,
                    'warehouse_id' => null,
                    'item_category_id' => null,
                    'partner_group' => null,
                    'payment_method' => null,
                    'cost_center_id' => null,
                    'party_type' => null,
                    'party_id' => null,
                    'currency' => 'IDR',
                    'exchange_rate' => '1',
                    'debit_tx' => (string) $line['debit'],
                    'credit_tx' => (string) $line['credit'],
                ];
            }

            return [$voucherNo, $rustLines];
        });

        // Delegate atomic double-entry GL insertion + status flip to Rust GL Engine!
        $glOut = $rustEngine->postAccountingVoucher($ctx, [
            'voucher_doctype' => 'accounting.journal',
            'voucher_id' => $journalId,
            'voucher_no' => $voucherNo,
            'posting_date' => $data['posting_date'],
            'idempotency_key' => "journal-post:{$journalId}",
            'lines' => $rustLines,
        ]);

        AuditLogger::record($ctx, 'POSTED', 'accounting.journal', $journalId, [
            'voucher_no' => $voucherNo,
            'posting_date' => $data['posting_date'],
        ]);

        return response()->json(['data' => $glOut], 201);
    }

    public function trialBalance(Request $request, TenantContext $ctx): JsonResponse
    {
        $fromDate = (string) $request->query('from_date', '2000-01-01');
        $toDate = (string) $request->query('to_date', '2099-12-31');

        $rows = TenantDb::transaction($ctx, static fn (): array => DB::select(
            <<<'SQL'
            SELECT
                c.id AS account_id,
                c.code AS account_code,
                c.name AS account_name,
                c.root_type,
                c.account_role,
                COALESCE(SUM(gl.debit), 0) AS total_debit,
                COALESCE(SUM(gl.credit), 0) AS total_credit,
                COALESCE(SUM(gl.debit - gl.credit), 0) AS net_balance
            FROM accounting.chart_of_accounts c
            LEFT JOIN accounting.gl_entries gl
                ON gl.account_id = c.id
               AND gl.company_id = c.company_id
               AND gl.posting_date BETWEEN ?::date AND ?::date
            WHERE c.company_id = ?::uuid AND c.is_group = FALSE
            GROUP BY c.id, c.code, c.name, c.root_type, c.account_role
            HAVING COALESCE(SUM(gl.debit), 0) > 0 OR COALESCE(SUM(gl.credit), 0) > 0
            ORDER BY c.code ASC
            SQL,
            [$fromDate, $toDate, $ctx->companyId]
        ));

        $grandDebit = BigDecimal::zero();
        $grandCredit = BigDecimal::zero();
        foreach ($rows as $r) {
            $grandDebit = $grandDebit->plus(BigDecimal::of((string) $r->total_debit));
            $grandCredit = $grandCredit->plus(BigDecimal::of((string) $r->total_credit));
        }

        return response()->json([
            'period' => ['from_date' => $fromDate, 'to_date' => $toDate],
            'is_balanced' => $grandDebit->isEqualTo($grandCredit),
            'total_debit' => (string) $grandDebit->toScale(4, RoundingMode::HALF_UP),
            'total_credit' => (string) $grandCredit->toScale(4, RoundingMode::HALF_UP),
            'accounts' => $rows,
        ]);
    }
}
