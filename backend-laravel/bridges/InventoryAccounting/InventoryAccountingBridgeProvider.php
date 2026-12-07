<?php

declare(strict_types=1);

namespace ErpQu\Bridges\InventoryAccounting;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use ErpQu\Platform\Kernel\TenantContext;
use ErpQu\Platform\Kernel\TenantDb;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Auto-Bridge: `inventory` <-> `accounting` (`bridge.inventory_accounting`).
 *
 * Note: Atomic Perpetual GL Posting on Goods Receipt & Delivery Order is executed
 * inside the single Rust transaction (`RustEngineClient::postStockDocument` automatically
 * sets `post_accounting_gl = true` whenever `bridge.inventory_accounting` is active!).
 * This Bridge exposes the Sub-Ledger vs General Ledger Inventory Reconciliation Audit endpoint.
 */
final class InventoryAccountingBridgeProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::prefix('api/v1/bridges/inventory-accounting')
            ->middleware(['api', 'erpqu.auth', 'erpqu.module:bridge.inventory_accounting', 'erpqu.perm:accounting.reports.read'])
            ->get('/reconciliation', function (TenantContext $ctx): JsonResponse {
                [$subLedger, $glLedger] = TenantDb::transaction($ctx, static function () use ($ctx): array {
                    $sub = DB::selectOne(
                        'SELECT COALESCE(SUM(stock_value), 0) AS total_stock_value FROM inventory.stock_balances WHERE company_id = ?::uuid',
                        [$ctx->companyId]
                    );

                    $gl = DB::selectOne(
                        <<<'SQL'
                        SELECT COALESCE(SUM(gl.debit - gl.credit), 0) AS gl_inventory_balance
                        FROM accounting.gl_entries gl
                        JOIN accounting.chart_of_accounts c ON c.id = gl.account_id
                        WHERE gl.company_id = ?::uuid AND c.account_role = 'INVENTORY_ASSET'
                        SQL,
                        [$ctx->companyId]
                    );

                    return [$sub, $gl];
                });

                $subVal = BigDecimal::of((string) ($subLedger->total_stock_value ?? '0'))->toScale(4, RoundingMode::HALF_UP);
                $glVal = BigDecimal::of((string) ($glLedger->gl_inventory_balance ?? '0'))->toScale(4, RoundingMode::HALF_UP);
                $variance = $subVal->minus($glVal)->toScale(4, RoundingMode::HALF_UP);

                return response()->json([
                    'is_reconciled' => $variance->isZero(),
                    'subledger_stock_value' => (string) $subVal,
                    'gl_inventory_asset_balance' => (string) $glVal,
                    'variance' => (string) $variance,
                ]);
            });
    }
}
