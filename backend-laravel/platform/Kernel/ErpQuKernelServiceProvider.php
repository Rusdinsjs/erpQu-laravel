<?php

declare(strict_types=1);

namespace ErpQu\Platform\Kernel;

use ErpQu\Platform\Master\PricingAndUomService;
use ErpQu\Platform\Studio\CustomFieldValidator;
use ErpQu\Platform\Studio\PrintTemplateEngine;
use ErpQu\Platform\Workflow\WorkflowEngineService;
use Illuminate\Support\ServiceProvider;

/**
 * Ring 0 Kernel Service Provider.
 * Discovers all commercial `modules/` and `bridges/` manifests, wires core singletons,
 * and dynamically boots installed Module & Bridge ServiceProviders.
 */
final class ErpQuKernelServiceProvider extends ServiceProvider
{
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
            $secret = (string) env('JWT_SECRET', env('INTERNAL_RPC_SHARED_SECRET', 'erpqu-dev-default-jwt-secret-key-min-32-chars'));
            $ttlHours = (int) env('JWT_EXPIRY_HOURS', 24);

            return new AuthTokenService($secret, $ttlHours * 3600);
        });

        $this->app->singleton(RustEngineClient::class, function (): RustEngineClient {
            $baseUrl = (string) env('ENGINE_HTTP_RPC_URL', 'http://127.0.0.1:50052');
            $sharedSecret = (string) env('INTERNAL_RPC_SHARED_SECRET', 'change_me_min_32_chars_internal_rpc_hmac_secret');

            return new RustEngineClient($baseUrl, $sharedSecret);
        });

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
}
