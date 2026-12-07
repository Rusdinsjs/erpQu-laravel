<?php

declare(strict_types=1);

use ErpQu\Platform\Kernel\Http\KernelAndMasterController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    // Public Discovery & Authentication
    Route::get('/kernel/catalog', [KernelAndMasterController::class, 'moduleCatalog']);
    Route::post('/auth/login', [KernelAndMasterController::class, 'login']);

    // Authenticated + PostgreSQL Row-Level Security (RLS) Protected Endpoints
    Route::middleware(['erpqu.auth'])->group(function (): void {
        Route::get('/kernel/bootstrap', [KernelAndMasterController::class, 'bootstrap']);
        Route::post('/kernel/modules/toggle', [KernelAndMasterController::class, 'toggleModule']);

        // Ring 0 Unified Master Data (Shared across all commercial modules without cross-coupling)
        Route::get('/master/partners', [KernelAndMasterController::class, 'listPartners']);
        Route::post('/master/partners', [KernelAndMasterController::class, 'createPartner']);

        Route::post('/master/items', [KernelAndMasterController::class, 'createItem']);
        Route::get('/master/items/barcode/{barcode}', [KernelAndMasterController::class, 'scanBarcode']);
        Route::post('/master/pricing/quote-line', [KernelAndMasterController::class, 'quoteCommercialLine']);

        // Studio Print Preview (HTML / Thermal / Dot-Matrix)
        Route::post('/studio/print-preview', [KernelAndMasterController::class, 'printPreview']);
    });
});
