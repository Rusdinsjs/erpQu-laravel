<?php

declare(strict_types=1);

namespace ErpQu\Modules\Procurement;

use ErpQu\Modules\Procurement\Http\ProcurementController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class ProcurementServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::prefix('api/v1/procurement')
            ->middleware(['api', 'erpqu.auth', 'erpqu.module:procurement'])
            ->group(function (): void {
                Route::get('/purchase-orders', [ProcurementController::class, 'listPurchaseOrders'])
                    ->middleware(['erpqu.perm:procurement.po.read']);
                Route::post('/purchase-orders', [ProcurementController::class, 'createPurchaseOrder'])
                    ->middleware(['erpqu.perm:procurement.po.write']);
                Route::get('/purchase-orders/{id}', [ProcurementController::class, 'getPurchaseOrder'])
                    ->middleware(['erpqu.perm:procurement.po.read']);
                Route::post('/purchase-orders/{id}/approve', [ProcurementController::class, 'approvePurchaseOrder'])
                    ->middleware(['erpqu.perm:procurement.po.approve']);
                Route::post('/landed-costs', [ProcurementController::class, 'createAndPostLandedCost'])
                    ->middleware(['erpqu.perm:procurement.landed_cost.post']);
            });
    }
}
