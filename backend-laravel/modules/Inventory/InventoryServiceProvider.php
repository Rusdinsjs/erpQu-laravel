<?php

declare(strict_types=1);

namespace ErpQu\Modules\Inventory;

use ErpQu\Modules\Inventory\Http\InventoryController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class InventoryServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::prefix('api/v1/inventory')
            ->middleware(['api', 'erpqu.auth', 'erpqu.module:inventory'])
            ->group(function (): void {
                Route::get('/warehouses', [InventoryController::class, 'listWarehouses']);
                Route::post('/warehouses', [InventoryController::class, 'createWarehouse']);
                Route::get('/balances', [InventoryController::class, 'listBalances']);
                Route::get('/ledger', [InventoryController::class, 'listLedger']);
                Route::get('/documents', [InventoryController::class, 'listDocuments']);
                Route::post('/documents', [InventoryController::class, 'createDocument']);
                Route::post('/documents/{id}/post', [InventoryController::class, 'postDocument']);
                Route::post('/documents/{id}/reverse', [InventoryController::class, 'reverseDocument']);
            });
    }
}
