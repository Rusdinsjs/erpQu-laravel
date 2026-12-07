<?php

declare(strict_types=1);

namespace ErpQu\Bridges\PosInventory;

use ErpQu\Platform\Kernel\TenantContext;
use ErpQu\Platform\Kernel\TenantDb;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Auto-Bridge: `pos` <-> `inventory` (`bridge.pos_inventory`).
 * Exposes retail shelf-shortage reconciliation queue populated by Rust `pos-sync-gateway`.
 */
final class PosInventoryBridgeProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::prefix('api/v1/bridges/pos-inventory')
            ->middleware(['api', 'erpqu.auth', 'erpqu.module:bridge.pos_inventory', 'erpqu.perm:pos.shifts.operate'])
            ->get('/shifts/{shiftId}/shortage-reconciliations', function (string $shiftId, TenantContext $ctx): JsonResponse {
                $rows = TenantDb::transaction($ctx, static fn (): array => DB::select(
                    <<<'SQL'
                    SELECT id, receipt_no, sold_at, grand_total, stock_sync_status
                    FROM pos.transactions
                    WHERE company_id = ?::uuid
                      AND shift_id = ?::uuid
                      AND stock_sync_status = 'SHORTAGE_RECON_REQUIRED'
                    ORDER BY sold_at ASC
                    SQL,
                    [$ctx->companyId, $shiftId]
                ));

                return response()->json(['data' => $rows]);
            });
    }
}
