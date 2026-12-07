<?php

declare(strict_types=1);

namespace ErpQu\Modules\Sales;

use ErpQu\Modules\Sales\Http\SalesController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class SalesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::prefix('api/v1/sales')
            ->middleware(['api', 'erpqu.auth', 'erpqu.module:sales'])
            ->group(function (): void {
                Route::get('/orders', [SalesController::class, 'listOrders'])
                    ->middleware(['erpqu.perm:sales.orders.read']);
                Route::post('/orders', [SalesController::class, 'createOrder'])
                    ->middleware(['erpqu.perm:sales.orders.write']);
                Route::get('/orders/{id}', [SalesController::class, 'getOrder'])
                    ->middleware(['erpqu.perm:sales.orders.read']);
                Route::post('/orders/{id}/approve', [SalesController::class, 'approveOrder'])
                    ->middleware(['erpqu.perm:sales.orders.approve']);
            });
    }
}
