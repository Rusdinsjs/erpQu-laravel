<?php

declare(strict_types=1);

use ErpQu\Platform\Kernel\Http\KernelAndMasterController;
use ErpQu\Platform\Kernel\Http\ObservabilityController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    // Public Discovery, Readiness Probe, Prometheus Metrics, OpenAPI 3.1 & Rate-Limited Auth
    Route::get('/health', [ObservabilityController::class, 'health']);
    Route::get('/metrics', [ObservabilityController::class, 'metrics']);
    Route::get('/kernel/catalog', [KernelAndMasterController::class, 'moduleCatalog']);
    Route::get('/openapi.json', [KernelAndMasterController::class, 'openApiSpec']);
    Route::post('/auth/login', [KernelAndMasterController::class, 'login'])
        ->middleware(['throttle:erpqu-login']);

    // Authenticated + PostgreSQL Row-Level Security (RLS) + RBAC Protected Endpoints
    Route::middleware(['erpqu.auth'])->group(function (): void {
        Route::get('/kernel/bootstrap', [KernelAndMasterController::class, 'bootstrap']);
        Route::get('/kernel/audit-logs', [KernelAndMasterController::class, 'listAuditLogs'])
            ->middleware(['erpqu.perm:kernel.audit.read']);
        Route::post('/kernel/outbox/relay', [KernelAndMasterController::class, 'relayOutbox'])
            ->middleware(['erpqu.perm:kernel.audit.read']);
        Route::post('/kernel/modules/toggle', [KernelAndMasterController::class, 'toggleModule'])
            ->middleware(['erpqu.perm:kernel.modules.manage']);

        // Ring 0 Unified Master Data (Shared across all commercial modules without cross-coupling)
        Route::get('/master/partners', [KernelAndMasterController::class, 'listPartners'])
            ->middleware(['erpqu.perm:master.partners.read']);
        Route::post('/master/partners', [KernelAndMasterController::class, 'createPartner'])
            ->middleware(['erpqu.perm:master.partners.write']);

        Route::get('/master/items', [KernelAndMasterController::class, 'listItems'])
            ->middleware(['erpqu.perm:master.items.read']);
        Route::post('/master/items', [KernelAndMasterController::class, 'createItem'])
            ->middleware(['erpqu.perm:master.items.write']);
        Route::get('/master/items/barcode/{barcode}', [KernelAndMasterController::class, 'scanBarcode'])
            ->middleware(['erpqu.perm:master.items.read']);
        Route::post('/master/pricing/quote-line', [KernelAndMasterController::class, 'quoteCommercialLine'])
            ->middleware(['erpqu.perm:master.pricing.read']);

        // Clean-Core Studio (Custom Fields Metadata + Sandboxed Twig Print Preview)
        Route::get('/studio/custom-fields', [KernelAndMasterController::class, 'listCustomFields'])
            ->middleware(['erpqu.perm:studio.print.preview']);
        Route::post('/studio/custom-fields', [KernelAndMasterController::class, 'createCustomField'])
            ->middleware(['erpqu.perm:studio.custom_fields.manage']);
        Route::post('/studio/print-preview', [KernelAndMasterController::class, 'printPreview'])
            ->middleware(['erpqu.perm:studio.print.preview']);
    });
});
