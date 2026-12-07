<?php

declare(strict_types=1);

namespace ErpQu\Modules\Invoicing\Http;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use ErpQu\Platform\Kernel\AuditLogger;
use ErpQu\Platform\Kernel\BridgeHookBus;
use ErpQu\Platform\Kernel\BusinessRuleViolationException;
use ErpQu\Platform\Kernel\DocumentStateConflictException;
use ErpQu\Platform\Kernel\Pagination;
use ErpQu\Platform\Kernel\RustEngineClient;
use ErpQu\Platform\Kernel\TenantContext;
use ErpQu\Platform\Kernel\TenantDb;
use ErpQu\Platform\Studio\CustomFieldValidator;
use ErpQu\Platform\Workflow\WorkflowEngineService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Standalone Lite Invoicing & AR/AP Sub-Ledger Module (Ring 1).
 *
 * Works 100% independently for SMEs without requiring Chart of Accounts setup!
 * Posting delegates to Rust (`RustEngineClient::postInvoice` & `postPayment`) so
 * status transitions, invoice allocations, and General Ledger entries (when
 * `bridge.invoicing_accounting` is active) execute in ONE atomic PostgreSQL transaction.
 */
final class InvoicingController
{
    public function listInvoices(Request $request, TenantContext $ctx): JsonResponse
    {
        $dir = $request->query('direction'); // 'AR_SALES' | 'AP_PURCHASE' | null
        $status = trim((string) $request->query('status', ''));
        $pg = Pagination::fromRequest($request, 50, 200);

        [$rows, $total] = TenantDb::transaction($ctx, static function () use ($dir, $status, $pg, $ctx): array {
            $where = 'WHERE inv.company_id = ?::uuid';
            $params = [$ctx->companyId];
            if (in_array($dir, ['AR_SALES', 'AP_PURCHASE'], true)) {
                $where .= ' AND inv.invoice_direction = ?';
                $params[] = $dir;
            }
            if ($status !== '') {
                $where .= ' AND inv.status = ?';
                $params[] = $status;
            }
            if ($pg['search'] !== '') {
                $where .= ' AND (inv.invoice_no ILIKE ? OR p.name ILIKE ?)';
                $like = '%' . $pg['search'] . '%';
                $params[] = $like;
                $params[] = $like;
            }

            $countRow = DB::selectOne(
                "SELECT COUNT(*) AS cnt FROM invoicing.invoices inv JOIN master.partners p ON p.id = inv.partner_id {$where}",
                $params
            );
            $total = (int) ($countRow->cnt ?? 0);

            $rows = DB::select(
                <<<SQL
                SELECT
                    inv.id, inv.invoice_no, inv.invoice_direction, inv.invoice_kind,
                    inv.partner_id, p.name AS partner_name, inv.invoice_date, inv.due_date,
                    inv.currency, inv.exchange_rate, inv.status, inv.grand_total,
                    inv.outstanding_amount, inv.gl_posted, inv.three_way_match_ok
                FROM invoicing.invoices inv
                JOIN master.partners p ON p.id = inv.partner_id
                {$where}
                ORDER BY inv.created_at DESC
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

    public function createInvoice(
        Request $request,
        TenantContext $ctx,
        WorkflowEngineService $workflow,
        CustomFieldValidator $cfValidator,
    ): JsonResponse {
        $data = $request->validate([
            'invoice_direction' => ['required', 'in:AR_SALES,AP_PURCHASE'],
            'invoice_kind' => ['nullable', 'in:INVOICE,CREDIT_NOTE,DEBIT_NOTE,DOWN_PAYMENT'],
            'partner_id' => ['required', 'uuid'],
            'invoice_date' => ['required', 'date_format:Y-m-d'],
            'due_date' => ['required', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'uuid'],
            'currency' => ['nullable', 'string', 'size:3'],
            'exchange_rate' => ['nullable', 'numeric', 'gt:0'],
            'source_doctype' => ['nullable', 'string'],
            'source_id' => ['nullable', 'uuid'],
            'tax_invoice_no' => ['nullable', 'string', 'max:40'],
            'custom_data' => ['nullable', 'array'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.item_id' => ['nullable', 'uuid'],
            'lines.*.description' => ['required', 'string', 'max:250'],
            'lines.*.uom_id' => ['nullable', 'uuid'],
            'lines.*.qty' => ['required', 'numeric', 'gt:0'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0'],
            'lines.*.discount_amount' => ['nullable', 'numeric', 'min:0'],
            'lines.*.tax_rate_pct' => ['nullable', 'numeric', 'min:0'],
            'lines.*.source_line_id' => ['nullable', 'uuid'],
        ]);

        return TenantDb::transaction($ctx, static function () use ($data, $ctx, $workflow, $cfValidator): JsonResponse {
            $branchId = (string) ($data['branch_id'] ?? $ctx->branchId);
            $prefix = $data['invoice_direction'] === 'AR_SALES' ? 'INV/{YYYY}{MM}/' : 'BILL/{YYYY}{MM}/';
            $invNo = $workflow->nextDocumentNumber($ctx, 'invoicing.invoice', $prefix);
            $invId = (string) Str::uuid7();

            $subtotalAcc = BigDecimal::zero();
            $discAcc = BigDecimal::zero();
            $taxAcc = BigDecimal::zero();
            $grandAcc = BigDecimal::zero();
            $hundred = BigDecimal::of('100');
            $prepared = [];

            foreach ($data['lines'] as $idx => $line) {
                $qty = BigDecimal::of((string) $line['qty']);
                $price = BigDecimal::of((string) $line['unit_price']);
                $disc = BigDecimal::of((string) ($line['discount_amount'] ?? '0'));
                $taxPct = BigDecimal::of((string) ($line['tax_rate_pct'] ?? '11'));

                $gross = $qty->multipliedBy($price);
                $net = BigDecimal::max($gross->minus($disc), BigDecimal::zero());
                $tax = $net->multipliedBy($taxPct)->dividedBy($hundred, 4, RoundingMode::HALF_UP);
                $lineTotal = $net->plus($tax)->toScale(4, RoundingMode::HALF_UP);

                $subtotalAcc = $subtotalAcc->plus($gross);
                $discAcc = $discAcc->plus($disc);
                $taxAcc = $taxAcc->plus($tax);
                $grandAcc = $grandAcc->plus($lineTotal);

                $prepared[] = [
                    'line_no' => $idx + 1,
                    'item_id' => $line['item_id'] ?? '',
                    'description' => $line['description'],
                    'uom_id' => $line['uom_id'] ?? '',
                    'qty' => (string) $qty,
                    'unit_price' => (string) $price->toScale(4, RoundingMode::HALF_UP),
                    'discount_amount' => (string) $disc->toScale(4, RoundingMode::HALF_UP),
                    'tax_amount' => (string) $tax,
                    'line_total' => (string) $lineTotal,
                    'source_line_id' => $line['source_line_id'] ?? '',
                ];
            }

            $grandStr = (string) $grandAcc->toScale(4, RoundingMode::HALF_UP);
            $currency = strtoupper((string) ($data['currency'] ?? 'IDR'));
            $exchangeRate = (string) BigDecimal::of((string) ($data['exchange_rate'] ?? '1'))->toScale(6, RoundingMode::HALF_UP);
            $customJson = json_encode(
                $cfValidator->validateAndNormalize('invoicing.invoice', $data['custom_data'] ?? []),
                JSON_THROW_ON_ERROR
            );

            DB::insert(
                <<<'SQL'
                INSERT INTO invoicing.invoices (
                    id, tenant_id, company_id, branch_id, invoice_no, invoice_direction, invoice_kind,
                    partner_id, invoice_date, due_date, status, source_doctype, source_id, tax_invoice_no,
                    currency, exchange_rate, subtotal, discount_total, tax_total, grand_total, outstanding_amount,
                    custom_data, created_by
                )
                VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?, ?, ?::uuid, ?, ?, 'DRAFT', ?, NULLIF(?, '')::uuid, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?::uuid)
                SQL,
                [
                    $invId,
                    $ctx->tenantId,
                    $ctx->companyId,
                    $branchId,
                    $invNo,
                    $data['invoice_direction'],
                    $data['invoice_kind'] ?? 'INVOICE',
                    $data['partner_id'],
                    $data['invoice_date'],
                    $data['due_date'],
                    $data['source_doctype'] ?? null,
                    $data['source_id'] ?? '',
                    $data['tax_invoice_no'] ?? null,
                    $currency,
                    $exchangeRate,
                    (string) $subtotalAcc->toScale(4, RoundingMode::HALF_UP),
                    (string) $discAcc->toScale(4, RoundingMode::HALF_UP),
                    (string) $taxAcc->toScale(4, RoundingMode::HALF_UP),
                    $grandStr,
                    $grandStr,
                    $customJson,
                    $ctx->actorUserId,
                ]
            );

            foreach ($prepared as $pl) {
                DB::insert(
                    <<<'SQL'
                    INSERT INTO invoicing.invoice_lines (
                        tenant_id, invoice_id, line_no, item_id, description, uom_id,
                        qty, unit_price, discount_amount, tax_amount, line_total, source_line_id
                    )
                    VALUES (?::uuid, ?::uuid, ?, NULLIF(?, '')::uuid, ?, NULLIF(?, '')::uuid, ?, ?, ?, ?, ?, NULLIF(?, '')::uuid)
                    SQL,
                    [
                        $ctx->tenantId,
                        $invId,
                        $pl['line_no'],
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

            AuditLogger::recordInTx($ctx, 'CREATED', 'invoicing.invoice', $invId, [
                'invoice_no' => $invNo,
                'direction' => $data['invoice_direction'],
                'kind' => $data['invoice_kind'] ?? 'INVOICE',
                'grand_total' => $grandStr,
            ]);

            return response()->json([
                'data' => [
                    'id' => $invId,
                    'invoice_no' => $invNo,
                    'status' => 'DRAFT',
                    'currency' => $currency,
                    'grand_total' => $grandStr,
                ],
            ], 201);
        });
    }

    public function postInvoice(
        string $id,
        Request $request,
        TenantContext $ctx,
        RustEngineClient $rustEngine,
        BridgeHookBus $hookBus,
    ): JsonResponse {
        $inv = TenantDb::transaction($ctx, static fn (): ?object => DB::selectOne(
            'SELECT * FROM invoicing.invoices WHERE company_id = ?::uuid AND id = ?::uuid',
            [$ctx->companyId, $id]
        ));
        if ($inv === null) {
            return response()->json(['error' => 'not_found'], 404);
        }
        if ((string) $inv->status !== 'DRAFT') {
            throw new DocumentStateConflictException(
                "Invoice {$inv->invoice_no} is already {$inv->status}.",
                'invalid_invoice_status'
            );
        }

        // 1. Pre-post Bridge Gate (e.g. `bridge.procure_invoicing` runs Rust 2-Way / 3-Way Match!)
        $hookBus->dispatch('invoicing.invoice.before_post', $ctx, [
            'invoice' => (array) $inv,
        ]);

        // 2. Single-Transaction Atomic Rust Executor: flips DRAFT -> POSTED + writes GL in 1 tx!
        $idemKey = (string) ($request->header('Idempotency-Key') ?: "invoice-post:{$id}");
        $engineSummary = $rustEngine->postInvoice($ctx, $id, $idemKey);

        AuditLogger::record($ctx, 'POSTED', 'invoicing.invoice', $id, [
            'invoice_no' => $inv->invoice_no,
            'gl_posted' => (bool) ($engineSummary['gl_posted'] ?? false),
        ]);

        // 3. Post-commit Bridge Hook (non-GL operational updates, e.g. PO `qty_billed` tracking)
        $bridgeOutcomes = $hookBus->dispatch('invoicing.invoice.posted', $ctx, [
            'invoice' => (array) $inv,
            'engine_summary' => $engineSummary,
        ]);

        $refreshed = TenantDb::transaction($ctx, static fn (): ?object => DB::selectOne(
            'SELECT id, invoice_no, status, grand_total, outstanding_amount, gl_posted, three_way_match_ok FROM invoicing.invoices WHERE company_id = ?::uuid AND id = ?::uuid',
            [$ctx->companyId, $id]
        ));

        return response()->json([
            'data' => $refreshed,
            'engine_summary' => $engineSummary,
            'bridge_outcomes' => $bridgeOutcomes,
        ]);
    }

    public function createAndPostPayment(
        Request $request,
        TenantContext $ctx,
        WorkflowEngineService $workflow,
        RustEngineClient $rustEngine,
        BridgeHookBus $hookBus,
    ): JsonResponse {
        $data = $request->validate([
            'payment_type' => ['required', 'in:RECEIVE_AR,PAY_AP'],
            'partner_id' => ['required', 'uuid'],
            'payment_method' => ['required', 'string', 'max:40'],
            'payment_date' => ['required', 'date_format:Y-m-d'],
            'currency' => ['nullable', 'string', 'size:3'],
            'exchange_rate' => ['nullable', 'numeric', 'gt:0'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'reference_no' => ['nullable', 'string', 'max:80'],
            'allocations' => ['nullable', 'array'],
            'allocations.*.invoice_id' => ['required', 'uuid'],
            'allocations.*.allocated_amount' => ['required', 'numeric', 'gt:0'],
        ]);

        $paymentId = (string) Str::uuid7();

        // 1. Insert payment & allocations strictly as DRAFT (NO premature invoice balance mutation!)
        $paymentSnapshot = TenantDb::transaction($ctx, static function () use ($data, $ctx, $workflow, $paymentId): array {
            $branchId = (string) $ctx->branchId;
            $payNo = $workflow->nextDocumentNumber($ctx, 'invoicing.payment', 'PAY/{YYYY}{MM}/');
            $totalAmt = BigDecimal::of((string) $data['amount']);
            $allocatedSum = BigDecimal::zero();

            foreach (($data['allocations'] ?? []) as $alloc) {
                $allocatedSum = $allocatedSum->plus(BigDecimal::of((string) $alloc['allocated_amount']));
            }
            if ($allocatedSum->isGreaterThan($totalAmt)) {
                throw new BusinessRuleViolationException(
                    'Total allocated amount cannot exceed payment amount.',
                    'allocation_exceeds_payment'
                );
            }

            $unallocated = $totalAmt->minus($allocatedSum)->toScale(4, RoundingMode::HALF_UP);
            $currency = strtoupper((string) ($data['currency'] ?? 'IDR'));
            $exchangeRate = (string) BigDecimal::of((string) ($data['exchange_rate'] ?? '1'))->toScale(6, RoundingMode::HALF_UP);

            DB::insert(
                <<<'SQL'
                INSERT INTO invoicing.payment_entries (
                    id, tenant_id, company_id, branch_id, payment_no, payment_type,
                    partner_id, payment_method, reference_no, payment_date,
                    currency, exchange_rate, amount, unallocated_amount, status
                )
                VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?, ?::uuid, ?, ?, ?, ?, ?, ?, ?, 'DRAFT')
                SQL,
                [
                    $paymentId,
                    $ctx->tenantId,
                    $ctx->companyId,
                    $branchId,
                    $payNo,
                    $data['payment_type'],
                    $data['partner_id'],
                    $data['payment_method'],
                    $data['reference_no'] ?? null,
                    $data['payment_date'],
                    $currency,
                    $exchangeRate,
                    (string) $totalAmt->toScale(4, RoundingMode::HALF_UP),
                    (string) $unallocated,
                ]
            );

            foreach (($data['allocations'] ?? []) as $alloc) {
                $allocDec = BigDecimal::of((string) $alloc['allocated_amount']);
                DB::insert(
                    'INSERT INTO invoicing.payment_allocations (tenant_id, payment_id, invoice_id, allocated_amount) VALUES (?::uuid, ?::uuid, ?::uuid, ?)',
                    [$ctx->tenantId, $paymentId, $alloc['invoice_id'], (string) $allocDec->toScale(4, RoundingMode::HALF_UP)]
                );
            }

            return [
                'id' => $paymentId,
                'payment_no' => $payNo,
                'payment_type' => $data['payment_type'],
                'partner_id' => $data['partner_id'],
                'payment_method' => $data['payment_method'],
                'payment_date' => $data['payment_date'],
                'currency' => $currency,
                'exchange_rate' => $exchangeRate,
                'amount' => (string) $totalAmt->toScale(4, RoundingMode::HALF_UP),
                'branch_id' => $branchId,
            ];
        });

        // 2. Single-Transaction Atomic Rust Executor: locks invoices, updates outstanding, posts GL, flips POSTED!
        $idemKey = (string) ($request->header('Idempotency-Key') ?: "payment-post:{$paymentId}");
        $engineSummary = $rustEngine->postPayment($ctx, $paymentId, $idemKey);

        AuditLogger::record($ctx, 'POSTED', 'invoicing.payment', $paymentId, [
            'payment_no' => $paymentSnapshot['payment_no'],
            'payment_method' => $paymentSnapshot['payment_method'],
            'amount' => $paymentSnapshot['amount'],
            'currency' => $paymentSnapshot['currency'],
        ]);

        // 3. Post-commit Bridge Hook (non-GL listeners)
        $bridgeOutcomes = $hookBus->dispatch('invoicing.payment.posted', $ctx, [
            'payment' => $paymentSnapshot,
            'engine_summary' => $engineSummary,
        ]);

        $refreshed = TenantDb::transaction($ctx, static fn (): ?object => DB::selectOne(
            'SELECT * FROM invoicing.payment_entries WHERE company_id = ?::uuid AND id = ?::uuid',
            [$ctx->companyId, $paymentId]
        ));

        return response()->json([
            'data' => $refreshed,
            'engine_summary' => $engineSummary,
            'bridge_outcomes' => $bridgeOutcomes,
        ], 201);
    }

    public function agingReport(Request $request, TenantContext $ctx): JsonResponse
    {
        $direction = (string) $request->query('direction', 'AR_SALES');
        $rows = TenantDb::transaction($ctx, static fn (): array => DB::select(
            <<<'SQL'
            SELECT
                p.id AS partner_id,
                p.code AS partner_code,
                p.name AS partner_name,
                COALESCE(SUM(inv.outstanding_amount) FILTER (WHERE CURRENT_DATE <= inv.due_date), 0) AS current_not_due,
                COALESCE(SUM(inv.outstanding_amount) FILTER (WHERE CURRENT_DATE - inv.due_date BETWEEN 1 AND 30), 0) AS days_1_30,
                COALESCE(SUM(inv.outstanding_amount) FILTER (WHERE CURRENT_DATE - inv.due_date BETWEEN 31 AND 60), 0) AS days_31_60,
                COALESCE(SUM(inv.outstanding_amount) FILTER (WHERE CURRENT_DATE - inv.due_date > 60), 0) AS days_over_60,
                COALESCE(SUM(inv.outstanding_amount), 0) AS total_outstanding
            FROM invoicing.invoices inv
            JOIN master.partners p ON p.id = inv.partner_id
            WHERE inv.company_id = ?::uuid
              AND inv.invoice_direction = ?
              AND inv.outstanding_amount > 0
              AND inv.status IN ('POSTED', 'PARTIALLY_PAID')
            GROUP BY p.id, p.code, p.name
            ORDER BY total_outstanding DESC
            SQL,
            [$ctx->companyId, $direction]
        ));

        return response()->json(['direction' => $direction, 'data' => $rows]);
    }
}
