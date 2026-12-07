<?php

declare(strict_types=1);

namespace ErpQu\Modules\Inventory\Http;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use ErpQu\Platform\Kernel\BridgeHookBus;
use ErpQu\Platform\Kernel\RustEngineClient;
use ErpQu\Platform\Kernel\TenantContext;
use ErpQu\Platform\Studio\CustomFieldValidator;
use ErpQu\Platform\Workflow\WorkflowEngineService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Standalone Inventory & Multi-UoM Warehouse Module (Ring 2).
 * Zero imports to Sales, Procurement, Invoicing, or Accounting!
 * Ledger writes are strictly delegated to `RustEngineClient` (Single-Transaction Executor).
 */
final class InventoryController
{
    public function listWarehouses(TenantContext $ctx): JsonResponse
    {
        $rows = DB::select(
            'SELECT id, branch_id, code, name, warehouse_type, allow_negative FROM inventory.warehouses WHERE company_id = ?::uuid AND is_active = TRUE ORDER BY code',
            [$ctx->companyId]
        );

        return response()->json(['data' => $rows]);
    }

    public function createWarehouse(Request $request, TenantContext $ctx): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => ['nullable', 'uuid'],
            'code' => ['required', 'string', 'max:30'],
            'name' => ['required', 'string', 'max:120'],
            'warehouse_type' => ['nullable', 'in:STORE_FLOOR,MAIN_DC,IN_TRANSIT,BAD_STOCK_QUARANTINE'],
            'allow_negative' => ['boolean'],
        ]);

        $branchId = $data['branch_id'] ?? $ctx->branchId;
        $row = DB::selectOne(
            <<<'SQL'
            INSERT INTO inventory.warehouses (tenant_id, company_id, branch_id, code, name, warehouse_type, allow_negative)
            VALUES (?::uuid, ?::uuid, ?::uuid, ?, ?, ?, ?)
            RETURNING id, branch_id, code, name, warehouse_type, allow_negative
            SQL,
            [
                $ctx->tenantId,
                $ctx->companyId,
                $branchId,
                $data['code'],
                $data['name'],
                $data['warehouse_type'] ?? 'MAIN_DC',
                $data['allow_negative'] ?? false,
            ]
        );

        return response()->json(['data' => $row], 201);
    }

    public function listBalances(Request $request, TenantContext $ctx): JsonResponse
    {
        $warehouseId = $request->query('warehouse_id');
        $params = [$ctx->companyId];
        $filter = '';
        if (is_string($warehouseId) && $warehouseId !== '') {
            $filter = ' AND b.warehouse_id = ?::uuid';
            $params[] = $warehouseId;
        }

        $rows = DB::select(
            <<<SQL
            SELECT
                b.warehouse_id,
                w.code AS warehouse_code,
                b.item_id,
                i.sku,
                i.name AS item_name,
                u.code AS base_uom_code,
                b.batch_no,
                b.qty_on_hand,
                b.qty_reserved,
                GREATEST(b.qty_on_hand - b.qty_reserved, 0) AS qty_available_atp,
                b.moving_avg_cost,
                b.stock_value
            FROM inventory.stock_balances b
            JOIN inventory.warehouses w ON w.id = b.warehouse_id
            JOIN master.items i ON i.id = b.item_id
            JOIN master.uoms u ON u.id = i.base_uom_id
            WHERE b.company_id = ?::uuid {$filter}
            ORDER BY w.code, i.sku
            SQL,
            $params
        );

        return response()->json(['data' => $rows]);
    }

    public function listLedger(Request $request, TenantContext $ctx): JsonResponse
    {
        $itemId = $request->query('item_id');
        $params = [$ctx->companyId];
        $filter = '';
        if (is_string($itemId) && $itemId !== '') {
            $filter = ' AND sle.item_id = ?::uuid';
            $params[] = $itemId;
        }

        $rows = DB::select(
            <<<SQL
            SELECT
                sle.id, sle.posting_date, sle.posting_datetime, sle.voucher_doctype, sle.voucher_no,
                sle.warehouse_id, sle.item_id, sle.tx_qty, sle.base_qty_change, sle.qty_after_tx,
                sle.valuation_rate_base, sle.stock_value_diff, sle.is_reversal
            FROM inventory.stock_ledger_entries sle
            WHERE sle.company_id = ?::uuid {$filter}
            ORDER BY sle.posting_datetime DESC
            LIMIT 200
            SQL,
            $params
        );

        return response()->json(['data' => $rows]);
    }

    public function listDocuments(TenantContext $ctx): JsonResponse
    {
        $rows = DB::select(
            'SELECT id, doc_no, doc_type, status, posting_date, source_warehouse_id, target_warehouse_id, partner_id, source_doctype, source_id, gl_posted FROM inventory.stock_documents WHERE company_id = ?::uuid ORDER BY created_at DESC LIMIT 100',
            [$ctx->companyId]
        );

        return response()->json(['data' => $rows]);
    }

    public function createDocument(
        Request $request,
        TenantContext $ctx,
        WorkflowEngineService $workflow,
        CustomFieldValidator $cfValidator,
    ): JsonResponse {
        $data = $request->validate([
            'doc_type' => ['required', 'in:GOODS_RECEIPT,PURCHASE_RETURN,DELIVERY_ORDER,SALES_RETURN,TRANSFER_OUT,TRANSFER_IN,STOCK_OPNAME_ADJ,OPENING_STOCK'],
            'posting_date' => ['required', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'uuid'],
            'source_warehouse_id' => ['nullable', 'uuid'],
            'target_warehouse_id' => ['nullable', 'uuid'],
            'partner_id' => ['nullable', 'uuid'],
            'source_doctype' => ['nullable', 'string'],
            'source_id' => ['nullable', 'uuid'],
            'notes' => ['nullable', 'string'],
            'custom_data' => ['nullable', 'array'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.item_id' => ['required', 'uuid'],
            'lines.*.uom_id' => ['required', 'uuid'],
            'lines.*.qty' => ['required', 'numeric', 'gt:0'],
            'lines.*.unit_cost' => ['nullable', 'numeric', 'min:0'],
            'lines.*.batch_no' => ['nullable', 'string'],
            'lines.*.expiry_date' => ['nullable', 'date_format:Y-m-d'],
            'lines.*.source_line_id' => ['nullable', 'uuid'],
        ]);

        $branchId = (string) ($data['branch_id'] ?? $ctx->branchId);
        $branchRow = DB::selectOne('SELECT code FROM kernel.branches WHERE id = ?::uuid', [$branchId]);
        $branchCode = $branchRow !== null ? (string) $branchRow->code : 'HQ';

        $prefix = match ($data['doc_type']) {
            'GOODS_RECEIPT' => 'GR/{BRANCH}/{YYYY}{MM}/',
            'DELIVERY_ORDER' => 'DO/{BRANCH}/{YYYY}{MM}/',
            default => 'STK/{BRANCH}/{YYYY}{MM}/',
        };
        $docNo = $workflow->nextDocumentNumber($ctx, 'inventory.stock_document', $prefix, $branchCode);
        $customJson = json_encode(
            $cfValidator->validateAndNormalize('inventory.stock_document', $data['custom_data'] ?? []),
            JSON_THROW_ON_ERROR
        );

        $docId = (string) Str::uuid7();
        DB::insert(
            <<<'SQL'
            INSERT INTO inventory.stock_documents (
                id, tenant_id, company_id, branch_id, doc_no, doc_type, status, posting_date,
                source_warehouse_id, target_warehouse_id, partner_id, source_doctype, source_id,
                notes, custom_data, created_by
            )
            VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?, 'SUBMITTED', ?, NULLIF(?, '')::uuid, NULLIF(?, '')::uuid, NULLIF(?, '')::uuid, ?, NULLIF(?, '')::uuid, ?, ?::jsonb, ?::uuid)
            SQL,
            [
                $docId,
                $ctx->tenantId,
                $ctx->companyId,
                $branchId,
                $docNo,
                $data['doc_type'],
                $data['posting_date'],
                $data['source_warehouse_id'] ?? '',
                $data['target_warehouse_id'] ?? '',
                $data['partner_id'] ?? '',
                $data['source_doctype'] ?? null,
                $data['source_id'] ?? '',
                $data['notes'] ?? null,
                $customJson,
                $ctx->actorUserId,
            ]
        );

        foreach ($data['lines'] as $idx => $line) {
            $convRow = DB::selectOne(
                <<<'SQL'
                SELECT COALESCE(c.conversion_factor, CASE WHEN i.base_uom_id = ?::uuid THEN 1 ELSE NULL END) AS factor
                FROM master.items i
                LEFT JOIN master.item_uom_conversions c ON c.item_id = i.id AND c.uom_id = ?::uuid
                WHERE i.id = ?::uuid
                SQL,
                [$line['uom_id'], $line['uom_id'], $line['item_id']]
            );
            $factor = BigDecimal::of((string) ($convRow->factor ?? '1'));
            $qty = BigDecimal::of((string) $line['qty']);
            $baseQty = $qty->multipliedBy($factor)->toScale(6, RoundingMode::HALF_UP);

            DB::insert(
                <<<'SQL'
                INSERT INTO inventory.stock_document_lines (
                    tenant_id, document_id, line_no, item_id, uom_id, conversion_factor,
                    qty, base_qty, unit_cost, batch_no, expiry_date, source_line_id
                )
                VALUES (?::uuid, ?::uuid, ?, ?::uuid, ?::uuid, ?, ?, ?, ?, ?, ?, NULLIF(?, '')::uuid)
                SQL,
                [
                    $ctx->tenantId,
                    $docId,
                    $idx + 1,
                    $line['item_id'],
                    $line['uom_id'],
                    (string) $factor,
                    (string) $qty,
                    (string) $baseQty,
                    (string) ($line['unit_cost'] ?? 0),
                    (string) ($line['batch_no'] ?? ''),
                    $line['expiry_date'] ?? null,
                    $line['source_line_id'] ?? '',
                ]
            );
        }

        return response()->json([
            'data' => [
                'id' => $docId,
                'doc_no' => $docNo,
                'status' => 'SUBMITTED',
            ],
        ], 201);
    }

    /**
     * Commits pending request reads first, delegates atomic ledger + Perpetual GL execution to Rust Engine,
     * and fires post-commit Bridge Hooks (`bridge.procure_inventory`, `bridge.sales_inventory`).
     */
    public function postDocument(
        string $id,
        Request $request,
        TenantContext $ctx,
        RustEngineClient $rustEngine,
        BridgeHookBus $hookBus,
    ): JsonResponse {
        $idemKey = (string) ($request->header('Idempotency-Key') ?: "stock-post:{$id}");
        $summary = $rustEngine->postStockDocument($ctx, $id, $idemKey);

        $doc = DB::selectOne(
            'SELECT id, doc_no, doc_type, source_doctype, source_id FROM inventory.stock_documents WHERE id = ?::uuid',
            [$id]
        );

        if ($doc !== null) {
            $hookBus->dispatch('inventory.document.posted', $ctx, [
                'document_id' => (string) $doc->id,
                'doc_type' => (string) $doc->doc_type,
                'source_doctype' => $doc->source_doctype,
                'source_id' => $doc->source_id,
                'summary' => $summary,
            ]);
        }

        return response()->json(['data' => $summary]);
    }

    public function reverseDocument(
        string $id,
        Request $request,
        TenantContext $ctx,
        RustEngineClient $rustEngine,
    ): JsonResponse {
        $data = $request->validate([
            'reversal_date' => ['required', 'date_format:Y-m-d'],
        ]);

        $idemKey = (string) ($request->header('Idempotency-Key') ?: "stock-rev:{$id}");
        $summary = $rustEngine->reverseStockDocument($ctx, $id, (string) $data['reversal_date'], $idemKey);

        return response()->json(['data' => $summary]);
    }
}
