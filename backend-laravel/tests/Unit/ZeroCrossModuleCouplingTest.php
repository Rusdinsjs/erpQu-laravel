<?php

declare(strict_types=1);

namespace Tests\Unit;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\TestCase;

/**
 * Automated Architectural Boundary Gate for ErpQu Modular Monolith.
 *
 * Enforces two iron rules across `backend-laravel/modules/*`:
 * 1. Zero Cross-Module Coupling: A commercial module MUST NEVER reference `ErpQu\Modules\<OtherModule>`.
 * 2. Single-Transaction Rust Ledger Executor: PHP modules MUST NEVER `INSERT` or `UPDATE` directly into
 *    `inventory.stock_ledger_entries`, `inventory.stock_balances`, or `accounting.gl_entries`.
 */
final class ZeroCrossModuleCouplingTest extends TestCase
{
    public function test_commercial_modules_have_zero_peer_module_imports_and_zero_direct_ledger_writes(): void
    {
        $modulesRoot = base_path('modules');
        $moduleDirs = glob($modulesRoot . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [];
        $this->assertNotEmpty($moduleDirs);

        $violations = [];
        $forbiddenLedgerPatterns = [
            '/INSERT\s+INTO\s+inventory\.stock_ledger_entries/i',
            '/UPDATE\s+inventory\.stock_ledger_entries/i',
            '/INSERT\s+INTO\s+inventory\.stock_balances/i',
            '/UPDATE\s+inventory\.stock_balances/i',
            '/INSERT\s+INTO\s+accounting\.gl_entries/i',
            '/UPDATE\s+accounting\.gl_entries/i',
        ];

        foreach ($moduleDirs as $modDir) {
            $modName = basename($modDir);
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($modDir));

            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $source = (string) file_get_contents($file->getPathname());

                // 1. Check cross-module PHP namespace usage
                if (preg_match_all('/ErpQu\\\\Modules\\\\([A-Za-z0-9_]+)/', $source, $matches)) {
                    foreach ($matches[1] as $referencedMod) {
                        if ($referencedMod !== $modName) {
                            $violations[] = "{$file->getPathname()} illegally imports peer module 'ErpQu\\Modules\\{$referencedMod}'";
                        }
                    }
                }

                // 2. Check forbidden direct SQL writes to Rust-owned ledger tables
                foreach ($forbiddenLedgerPatterns as $regex) {
                    if (preg_match($regex, $source)) {
                        $violations[] = "{$file->getPathname()} illegally mutates Rust-owned ledger table ({$regex})";
                    }
                }
            }
        }

        $this->assertSame([], $violations, "Architecture Boundary Violations:\n" . implode("\n", $violations));
    }
}
