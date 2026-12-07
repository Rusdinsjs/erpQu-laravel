<?php

declare(strict_types=1);

namespace ErpQu\Modules\Pos;

use ErpQu\Modules\Pos\Http\PosController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class PosServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::prefix('api/v1/pos')
            ->middleware(['api', 'erpqu.auth', 'erpqu.module:pos'])
            ->group(function (): void {
                Route::get('/terminals', [PosController::class, 'listTerminals']);
                Route::post('/terminals', [PosController::class, 'createTerminal']);
                Route::post('/shifts/open', [PosController::class, 'openShift']);
                Route::get('/shifts/{id}/summary', [PosController::class, 'shiftSummary']);
                Route::post('/shifts/{id}/settle', [PosController::class, 'settleShift']);
                Route::post('/sync-offline-batch', [PosController::class, 'syncOfflineBatch']);
            });
    }
}
