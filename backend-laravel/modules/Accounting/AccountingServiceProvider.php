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
                Route::get('/coa', [AccountingController::class, 'listChartOfAccounts'])
                    ->middleware(['erpqu.perm:accounting.coa.read']);
                Route::post('/coa', [AccountingController::class, 'createAccount'])
                    ->middleware(['erpqu.perm:accounting.coa.manage']);
                Route::get('/determination-rules', [AccountingController::class, 'listDeterminationRules'])
                    ->middleware(['erpqu.perm:accounting.rules.read']);
                Route::post('/determination-rules', [AccountingController::class, 'createDeterminationRule'])
                    ->middleware(['erpqu.perm:accounting.rules.manage']);
                Route::post('/journals', [AccountingController::class, 'createAndPostJournal'])
                    ->middleware(['erpqu.perm:accounting.journal.post']);
                Route::get('/reports/trial-balance', [AccountingController::class, 'trialBalance'])
                    ->middleware(['erpqu.perm:accounting.reports.read']);
            });
    }
}
