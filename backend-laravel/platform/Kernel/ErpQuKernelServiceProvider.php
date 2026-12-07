<?php

declare(strict_types=1);

namespace ErpQu\Platform\Kernel;

use ErpQu\Platform\Master\PricingAndUomService;
use ErpQu\Platform\Studio\CustomFieldValidator;
use ErpQu\Platform\Studio\PrintTemplateEngine;
use ErpQu\Platform\Workflow\WorkflowEngineService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

/**
 * Ring 0 Kernel Service Provider.
 * Discovers all commercial `modules/` and `bridges/` manifests, wires core singletons
 * strictly via `config/erpqu.php` (never raw `env()`), enforces fail-fast secret checks,
 * and dynamically boots installed Module & Bridge ServiceProviders.
 */
final class ErpQuKernelServiceProvider extends ServiceProvider
{
    /** @var list<string> */
    private const DEV_SECRET_PLACEHOLDERS = [
        'erpqu-dev-default-jwt-secret-key-min-32-chars',
        'change_me_min_32_chars_internal_rpc_hmac_secret',
    ];

    public function register(): void
    {
        $this->app->singleton(ModuleRegistry::class, function (): ModuleRegistry {
            $registry = new ModuleRegistry();
            $registry->discoverFromDirectories(
                base_path('modules'),
                base_path('bridges')
            );

            return $registry;
        });

        $this->app->singleton(AuthTokenService::class, function (): AuthTokenService {
            $secret = $this->resolveValidatedSecret(
                (string) config('erpqu.jwt.secret', ''),
                'JWT_SECRET',
                'erpqu-dev-default-jwt-secret-key-min-32-chars'
            );
            $ttlHours = max(1, (int) config('erpqu.jwt.expiry_hours', 24));

            return new AuthTokenService($secret, $ttlHours * 3600);
        });

        $this->app->singleton(RustEngineClient::class, function (): RustEngineClient {
            $baseUrl = (string) config('erpqu.rust_engine.http_rpc_url', 'http://127.0.0.1:50052');
            $sharedSecret = $this->resolveValidatedSecret(
                (string) config('erpqu.rust_engine.shared_secret', ''),
                'INTERNAL_RPC_SHARED_SECRET',
                'change_me_min_32_chars_internal_rpc_hmac_secret'
            );
            $timeout = max(1, (int) config('erpqu.rust_engine.timeout_seconds', 15));

            return new RustEngineClient($baseUrl, $sharedSecret, $timeout);
        });

        $this->app->singleton(RbacService::class);
        $this->app->singleton(BridgeHookBus::class);
        $this->app->singleton(WorkflowEngineService::class);
        $this->app->singleton(CustomFieldValidator::class);
        $this->app->singleton(PrintTemplateEngine::class);
        $this->app->singleton(PricingAndUomService::class);

        // Register any concrete Module / Bridge ServiceProviders whose classes are implemented
        /** @var ModuleRegistry $registry */
        $registry = $this->app->make(ModuleRegistry::class);
        foreach ($registry->allManifests() as $manifest) {
            $providerClass = (string) ($manifest['provider'] ?? '');
            if ($providerClass !== '' && class_exists($providerClass)) {
                $this->app->register($providerClass);
            }
        }
    }

    public function boot(): void
    {
        RateLimiter::for('erpqu-login', static function (Request $request): Limit {
            $maxPerMin = max(1, (int) config('erpqu.security.login_rate_limit_per_minute', 10));
            $key = strtolower((string) $request->input('tenant_id', ''))
                . '|' . strtolower((string) $request->input('email', ''))
                . '|' . (string) $request->ip();

            return Limit::perMinute($maxPerMin)->by($key);
        });
    }

    private function resolveValidatedSecret(string $configured, string $envName, string $devFallback): string
    {
        $allowDev = (bool) config('erpqu.security.allow_dev_secrets', false);
        $value = trim($configured);

        if ($value === '') {
            if ($allowDev) {
                return $devFallback;
            }
            throw new RuntimeException("CRITICAL: {$envName} must be configured in production.");
        }

        if (strlen($value) < 32) {
            throw new RuntimeException("CRITICAL: {$envName} must be at least 32 characters.");
        }

        if (!$allowDev && (in_array($value, self::DEV_SECRET_PLACEHOLDERS, true) || str_starts_with($value, 'change_me'))) {
            throw new RuntimeException("CRITICAL: {$envName} cannot use a development placeholder in production.");
        }

        return $value;
    }
}
