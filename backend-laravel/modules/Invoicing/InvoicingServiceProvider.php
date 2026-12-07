<?php

declare(strict_types=1);

namespace ErpQu\Modules\Invoicing;

use ErpQu\Modules\Invoicing\Http\InvoicingController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class InvoicingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::prefix('api/v1/invoicing')
            ->middleware(['api', 'erpqu.auth', 'erpqu.module:invoicing'])
            ->group(function (): void {
                Route::get('/invoices', [InvoicingController::class, 'listInvoices']);
                Route::post('/invoices', [InvoicingController::class, 'createInvoice']);
                Route::post('/invoices/{id}/post', [InvoicingController::class, 'postInvoice']);
                Route::post('/payments', [InvoicingController::class, 'createAndPostPayment']);
                Route::get('/aging', [InvoicingController::class, 'agingReport']);
            });
    }
}
