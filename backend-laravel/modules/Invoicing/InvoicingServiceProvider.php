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
                Route::get('/invoices', [InvoicingController::class, 'listInvoices'])
                    ->middleware(['erpqu.perm:invoicing.invoices.read']);
                Route::post('/invoices', [InvoicingController::class, 'createInvoice'])
                    ->middleware(['erpqu.perm:invoicing.invoices.write']);
                Route::post('/invoices/{id}/post', [InvoicingController::class, 'postInvoice'])
                    ->middleware(['erpqu.perm:invoicing.invoices.post']);
                Route::post('/payments', [InvoicingController::class, 'createAndPostPayment'])
                    ->middleware(['erpqu.perm:invoicing.payments.post']);
                Route::get('/aging', [InvoicingController::class, 'agingReport'])
                    ->middleware(['erpqu.perm:invoicing.invoices.read']);
            });
    }
}
