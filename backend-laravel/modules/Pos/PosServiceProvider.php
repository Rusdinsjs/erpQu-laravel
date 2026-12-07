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
                Route::get('/terminals', [PosController::class, 'listTerminals'])
                    ->middleware(['erpqu.perm:pos.terminals.read']);
                Route::post('/terminals', [PosController::class, 'createTerminal'])
                    ->middleware(['erpqu.perm:pos.terminals.manage']);
                Route::get('/shifts', [PosController::class, 'listShifts'])
                    ->middleware(['erpqu.perm:pos.shifts.operate']);
                Route::post('/shifts/open', [PosController::class, 'openShift'])
                    ->middleware(['erpqu.perm:pos.shifts.operate']);
                Route::get('/shifts/{id}/summary', [PosController::class, 'shiftSummary'])
                    ->middleware(['erpqu.perm:pos.shifts.operate']);
                Route::post('/shifts/{id}/settle', [PosController::class, 'settleShift'])
                    ->middleware(['erpqu.perm:pos.shifts.settle']);
                Route::post('/sync-offline-batch', [PosController::class, 'syncOfflineBatch'])
                    ->middleware(['erpqu.perm:pos.shifts.operate']);
            });
    }
}
