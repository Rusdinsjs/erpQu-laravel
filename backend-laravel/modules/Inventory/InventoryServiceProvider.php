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
                Route::get('/warehouses', [InventoryController::class, 'listWarehouses'])
                    ->middleware(['erpqu.perm:inventory.read']);
                Route::post('/warehouses', [InventoryController::class, 'createWarehouse'])
                    ->middleware(['erpqu.perm:inventory.warehouses.manage']);
                Route::get('/balances', [InventoryController::class, 'listBalances'])
                    ->middleware(['erpqu.perm:inventory.read']);
                Route::get('/ledger', [InventoryController::class, 'listLedger'])
                    ->middleware(['erpqu.perm:inventory.read']);
                Route::get('/documents', [InventoryController::class, 'listDocuments'])
                    ->middleware(['erpqu.perm:inventory.read']);
                Route::post('/documents', [InventoryController::class, 'createDocument'])
                    ->middleware(['erpqu.perm:inventory.documents.write']);
                Route::post('/documents/{id}/post', [InventoryController::class, 'postDocument'])
                    ->middleware(['erpqu.perm:inventory.documents.post']);
                Route::post('/documents/{id}/reverse', [InventoryController::class, 'reverseDocument'])
                    ->middleware(['erpqu.perm:inventory.documents.post']);
            });
    }
}
