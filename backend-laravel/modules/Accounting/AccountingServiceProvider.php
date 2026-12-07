<?php

declare(strict_types=1);

namespace ErpQu\Modules\Accounting;

use ErpQu\Modules\Accounting\Http\AccountingController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class AccountingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::prefix('api/v1/accounting')
            ->middleware(['api', 'erpqu.auth', 'erpqu.module:accounting'])
            ->group(function (): void {
                Route::get('/coa', [AccountingController::class, 'listChartOfAccounts']);
                Route::post('/coa', [AccountingController::class, 'createAccount']);
                Route::get('/determination-rules', [AccountingController::class, 'listDeterminationRules']);
                Route::post('/determination-rules', [AccountingController::class, 'createDeterminationRule']);
                Route::post('/journals', [AccountingController::class, 'createAndPostJournal']);
                Route::get('/reports/trial-balance', [AccountingController::class, 'trialBalance']);
            });
    }
}
