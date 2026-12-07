<?php

declare(strict_types=1);

namespace ErpQu\Platform\Kernel;

/**
 * Tenant-Aware Hook & Event Bus for Auto-Bridge Modules.
 *
 * Allows standalone domain modules (e.g. `Sales`, `Invoicing`, `Pos`, `Procurement`)
 * to expose lifecycle extension points WITHOUT importing any peer module.
 * A registered Bridge hook ONLY executes if its owning `bridgeId` is active
 * in the current request's `TenantContext::$effectiveModules`!
 */
final class BridgeHookBus
{
    /**
     * @var array<string, list<array{bridgeId: string, callback: callable(TenantContext, array<string, mixed>): mixed}>>
     */
    private array $listeners = [];

    /**
     * @param callable(TenantContext, array<string, mixed>): mixed $callback
     */
    public function registerForBridge(string $bridgeId, string $hookName, callable $callback): void
    {
        $this->listeners[$hookName][] = [
            'bridgeId' => $bridgeId,
            'callback' => $callback,
        ];
    }

    /**
     * Dispatches a hook only to Bridges currently enabled on `$ctx->effectiveModules`.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed> Keyed by bridgeId -> callback result
     */
    public function dispatch(string $hookName, TenantContext $ctx, array $payload = []): array
    {
        $results = [];
        foreach (($this->listeners[$hookName] ?? []) as $entry) {
            if ($ctx->hasModuleOrBridge($entry['bridgeId'])) {
                $results[$entry['bridgeId']] = ($entry['callback'])($ctx, $payload);
            }
        }

        return $results;
    }
}
