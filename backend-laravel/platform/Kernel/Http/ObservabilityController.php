<?php

declare(strict_types=1);

namespace ErpQu\Platform\Kernel\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Production Readiness Probe (`/api/v1/health`) and Prometheus Metrics (`/api/v1/metrics`).
 */
final class ObservabilityController
{
    /**
     * `GET /api/v1/health`
     * Verifies PostgreSQL (`erpqu_app`), Redis cache, Rust `engine-daemon`, and Rust `pos-sync-gateway`.
     */
    public function health(): JsonResponse
    {
        $checks = [
            'postgres' => $this->checkPostgres(),
            'redis' => $this->checkRedis(),
            'rust_engine_daemon' => $this->checkHttpHealth((string) config('erpqu.rust_engine.http_rpc_url', 'http://127.0.0.1:50052') . '/health'),
            'rust_pos_gateway' => $this->checkHttpHealth((string) config('erpqu.pos_gateway.url', 'http://127.0.0.1:8185') . '/health'),
        ];

        $allOk = true;
        foreach ($checks as $c) {
            if ($c['status'] !== 'ok') {
                $allOk = false;
                break;
            }
        }

        return response()->json([
            'service' => 'erpqu-laravel-platform',
            'status' => $allOk ? 'healthy' : 'degraded',
            'timestamp' => gmdate('c'),
            'runtime' => PHP_SAPI,
            'checks' => $checks,
        ], $allOk ? 200 : 503);
    }

    /**
     * `GET /api/v1/metrics`
     * Exposes Prometheus text exposition format (0.0.4) for scraping.
     */
    public function metrics(): Response
    {
        $pg = $this->checkPostgres();
        $redis = $this->checkRedis();
        $engine = $this->checkHttpHealth((string) config('erpqu.rust_engine.http_rpc_url', 'http://127.0.0.1:50052') . '/health');
        $pos = $this->checkHttpHealth((string) config('erpqu.pos_gateway.url', 'http://127.0.0.1:8185') . '/health');

        $memBytes = memory_get_usage(true);
        $opcacheEnabled = function_exists('opcache_get_status') && is_array(@opcache_get_status(false)) ? 1 : 0;

        $lines = [
            '# HELP erpqu_dependency_up Readiness status of ErpQu dependencies (1=up, 0=down).',
            '# TYPE erpqu_dependency_up gauge',
            sprintf('erpqu_dependency_up{component="postgres"} %d', $pg['status'] === 'ok' ? 1 : 0),
            sprintf('erpqu_dependency_up{component="redis"} %d', $redis['status'] === 'ok' ? 1 : 0),
            sprintf('erpqu_dependency_up{component="rust_engine_daemon"} %d', $engine['status'] === 'ok' ? 1 : 0),
            sprintf('erpqu_dependency_up{component="rust_pos_gateway"} %d', $pos['status'] === 'ok' ? 1 : 0),
            '# HELP erpqu_dependency_probe_ms Latency of readiness probes in milliseconds.',
            '# TYPE erpqu_dependency_probe_ms gauge',
            sprintf('erpqu_dependency_probe_ms{component="postgres"} %.2f', $pg['latency_ms']),
            sprintf('erpqu_dependency_probe_ms{component="redis"} %.2f', $redis['latency_ms']),
            sprintf('erpqu_dependency_probe_ms{component="rust_engine_daemon"} %.2f', $engine['latency_ms']),
            sprintf('erpqu_dependency_probe_ms{component="rust_pos_gateway"} %.2f', $pos['latency_ms']),
            '# HELP erpqu_php_memory_bytes Current PHP worker memory usage in bytes.',
            '# TYPE erpqu_php_memory_bytes gauge',
            sprintf('erpqu_php_memory_bytes %d', $memBytes),
            '# HELP erpqu_php_opcache_enabled Whether Zend OPcache is active (1=enabled, 0=disabled).',
            '# TYPE erpqu_php_opcache_enabled gauge',
            sprintf('erpqu_php_opcache_enabled %d', $opcacheEnabled),
        ];

        return response(implode("\n", $lines) . "\n", 200, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
        ]);
    }

    /**
     * @return array{status: string, latency_ms: float, error?: string}
     */
    private function checkPostgres(): array
    {
        $t0 = hrtime(true);
        try {
            DB::selectOne('SELECT 1 AS ok');

            return ['status' => 'ok', 'latency_ms' => round((hrtime(true) - $t0) / 1_000_000, 2)];
        } catch (Throwable $e) {
            return [
                'status' => 'error',
                'latency_ms' => round((hrtime(true) - $t0) / 1_000_000, 2),
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * @return array{status: string, latency_ms: float, error?: string}
     */
    private function checkRedis(): array
    {
        $t0 = hrtime(true);
        try {
            Cache::put('erpqu:health:ping', 'ok', 10);
            $ok = Cache::get('erpqu:health:ping') === 'ok';

            return ['status' => $ok ? 'ok' : 'error', 'latency_ms' => round((hrtime(true) - $t0) / 1_000_000, 2)];
        } catch (Throwable $e) {
            return [
                'status' => 'error',
                'latency_ms' => round((hrtime(true) - $t0) / 1_000_000, 2),
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * @return array{status: string, latency_ms: float, error?: string}
     */
    private function checkHttpHealth(string $url): array
    {
        $t0 = hrtime(true);
        try {
            $res = Http::timeout(2)->acceptJson()->get($url);

            return [
                'status' => $res->successful() ? 'ok' : 'error',
                'latency_ms' => round((hrtime(true) - $t0) / 1_000_000, 2),
            ];
        } catch (Throwable $e) {
            return [
                'status' => 'error',
                'latency_ms' => round((hrtime(true) - $t0) / 1_000_000, 2),
                'error' => $e->getMessage(),
            ];
        }
    }
}
