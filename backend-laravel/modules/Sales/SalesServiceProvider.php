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
                Route::get('/orders', [SalesController::class, 'listOrders']);
                Route::post('/orders', [SalesController::class, 'createOrder']);
                Route::get('/orders/{id}', [SalesController::class, 'getOrder']);
                Route::post('/orders/{id}/approve', [SalesController::class, 'approveOrder']);
            });
    }
}
