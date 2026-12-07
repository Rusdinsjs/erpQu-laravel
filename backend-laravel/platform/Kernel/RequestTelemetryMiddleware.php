<?php

declare(strict_types=1);

namespace ErpQu\Platform\Kernel;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * End-to-End Request Correlation (`X-Request-Id`), Latency Telemetry, & Structured Logging.
 * Propagates the exact same `request_id` into `TenantContext` and Rust RPC calls.
 */
final class RequestTelemetryMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $incoming = trim((string) $request->header('X-Request-Id', ''));
        $requestId = ($incoming !== '' && preg_match('/^[A-Za-z0-9._-]{8,64}$/', $incoming) === 1)
            ? $incoming
            : (string) Str::uuid7();

        $request->attributes->set('request_id', $requestId);
        $startedAt = hrtime(true);

        /** @var Response $response */
        $response = $next($request);

        $durationMs = round((hrtime(true) - $startedAt) / 1_000_000, 2);
        $response->headers->set('X-Request-Id', $requestId);
        $response->headers->set('X-Response-Time-Ms', number_format($durationMs, 2, '.', ''));

        $ctx = $request->attributes->get('tenant_context');
        $tenantId = $ctx instanceof TenantContext ? $ctx->tenantId : null;
        $companyId = $ctx instanceof TenantContext ? $ctx->companyId : null;

        Log::info('erpqu.http_request', [
            'request_id' => $requestId,
            'method' => $request->getMethod(),
            'path' => $request->getPathInfo(),
            'status' => $response->getStatusCode(),
            'duration_ms' => $durationMs,
            'tenant_id' => $tenantId,
            'company_id' => $companyId,
        ]);

        return $response;
    }
}
