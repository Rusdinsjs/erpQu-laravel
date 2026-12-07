<?php

declare(strict_types=1);

use ErpQu\Platform\Kernel\TenantContext;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

/**
 * ErpQu Native FrankenPHP Worker Mode Entrypoint.
 *
 * Keeps the Laravel 12 application kernel resident in memory across HTTP requests for
 * sub-millisecond dispatch latency while strictly enforcing multi-tenant state isolation:
 * - Clears container-bound `TenantContext` & scoped singletons in `finally` after EVERY request
 * - Periodically triggers garbage collection & recycles the worker after `ERPQU_WORKER_MAX_REQUESTS`
 */

ignore_user_abort(true);

require __DIR__ . '/../vendor/autoload.php';

/** @var Application $app */
$app = require_once __DIR__ . '/../bootstrap/app.php';
/** @var HttpKernel $kernel */
$kernel = $app->make(HttpKernel::class);

$maxRequests = (int) ($_SERVER['ERPQU_WORKER_MAX_REQUESTS'] ?? 500);
if ($maxRequests <= 0) {
    $maxRequests = 500;
}

$handler = static function () use ($app, $kernel): void {
    $request = Request::capture();
    $response = null;

    try {
        $response = $kernel->handle($request);
        $response->send();
    } finally {
        if ($response !== null) {
            $kernel->terminate($request, $response);
        }
        // Fail-closed worker isolation: never allow TenantContext or request-scoped instances to leak
        $app->forgetInstance(TenantContext::class);
        $app->forgetScopedInstances();
        $app->forgetInstance('request');
    }
};

// Graceful fallback if invoked outside FrankenPHP worker SAPI
if (!function_exists('frankenphp_handle_request')) {
    $handler();
    exit(0);
}

$handled = 0;
while ($handled < $maxRequests && frankenphp_handle_request($handler)) {
    $handled++;
    if (($handled % 100) === 0) {
        gc_collect_cycles();
    }
}
