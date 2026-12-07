<?php

declare(strict_types=1);

namespace ErpQu\Platform\Kernel;

use RuntimeException;

/**
 * Manifest-Driven Module & Auto-Bridge Resolver (Odoo-inspired Commercial Modularity).
 *
 * Scans `modules/` (purchasable standalone modules) and `bridges/` (hidden glue modules),
 * evaluates a Tenant's active module entitlements from `kernel.tenant_modules`,
 * and automatically activates every Bridge whose `requires` set is satisfied.
 */
final class ModuleRegistry
{
    /** @var array<string, array<string, mixed>> */
    private array $manifests = [];

    public function discoverFromDirectories(string $modulesPath, string $bridgesPath): void
    {
        foreach ([$modulesPath, $bridgesPath] as $baseDir) {
            $pattern = rtrim($baseDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . 'module.json';
            foreach (glob($pattern) ?: [] as $manifestFile) {
                $raw = file_get_contents($manifestFile);
                if ($raw === false) {
                    throw new RuntimeException("Unable to read module manifest: {$manifestFile}");
                }
                /** @var array<string, mixed> $decoded */
                $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                $id = (string) ($decoded['id'] ?? '');
                if ($id === '') {
                    throw new RuntimeException("Manifest missing canonical 'id': {$manifestFile}");
                }
                $this->manifests[$id] = $decoded;
            }
        }
    }

    /**
     * Given the list of commercial modules enabled for a Tenant (e.g. ['sales', 'inventory']),
     * returns the full effective execution list including satisfied Auto-Bridges
     * (e.g. ['sales', 'inventory', 'bridge.sales_inventory']).
     *
     * @param list<string> $licensedModules
     * @return list<string>
     */
    public function resolveEffectiveModulesForTenant(array $licensedModules): array
    {
        $active = array_fill_keys($licensedModules, true);

        // Iteratively resolve transitive dependencies & auto_install bridge modules
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($this->manifests as $id => $manifest) {
                if (isset($active[$id])) {
                    continue;
                }

                $isAutoBridge = (($manifest['type'] ?? 'module') === 'bridge')
                    && (($manifest['auto_install'] ?? false) === true);

                if (!$isAutoBridge) {
                    continue;
                }

                /** @var list<string> $requires */
                $requires = $manifest['requires'] ?? [];
                if ($requires === []) {
                    continue;
                }

                $allSatisfied = true;
                foreach ($requires as $reqId) {
                    if (!isset($active[$reqId])) {
                        $allSatisfied = false;
                        break;
                    }
                }

                if ($allSatisfied) {
                    $active[$id] = true;
                    $changed = true;
                }
            }
        }

        return array_keys($active);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function allManifests(): array
    {
        return $this->manifests;
    }
}
