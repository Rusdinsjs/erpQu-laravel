<?php

declare(strict_types=1);

namespace Tests\Unit;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\TestCase;

/**
 * Automated Architectural Boundary & Security Gate for ErpQu Modular Monolith.
 *
 * Enforces iron rules across `backend-laravel/modules/*`, `bridges/*`, and `platform/*`:
 * 1. Zero Cross-Module Coupling: A commercial module MUST NEVER reference `ErpQu\Modules\<OtherModule>`.
 * 2. Single-Transaction Rust Ledger Executor & 100% Append-Only Immutability:
 *    PHP code across ALL `modules/`, `bridges/`, and `platform/` MUST NEVER `INSERT`, `UPDATE`, or `DELETE`
 *    directly into `inventory.stock_ledger_entries`, `inventory.stock_balances`, or `accounting.gl_entries`.
 * 3. Config-Cache Safety & Zero Blade SSTI: Runtime PHP code in `platform/`, `modules/`, and `bridges/`
 *    MUST NEVER call `env(...)` directly or execute `Blade::render(...)`.
 */
final class ZeroCrossModuleCouplingTest extends TestCase
{
    public function test_commercial_modules_have_zero_peer_module_imports(): void
    {
        $modulesRoot = base_path('modules');
        $moduleDirs = glob($modulesRoot . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [];
        $this->assertNotEmpty($moduleDirs);

        $violations = [];

        foreach ($moduleDirs as $modDir) {
            $modName = basename($modDir);
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($modDir));

            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $source = $this->stripPhpComments((string) file_get_contents($file->getPathname()));

                if (preg_match_all('/ErpQu\\\\Modules\\\\([A-Za-z0-9_]+)/', $source, $matches)) {
                    foreach ($matches[1] as $referencedMod) {
                        if ($referencedMod !== $modName) {
                            $violations[] = "{$file->getPathname()} illegally imports peer module 'ErpQu\\Modules\\{$referencedMod}'";
                        }
                    }
                }
            }
        }

        $this->assertSame([], $violations, "Cross-Module Coupling Violations:\n" . implode("\n", $violations));
    }

    public function test_all_php_layers_have_zero_direct_writes_to_rust_owned_ledger_tables(): void
    {
        $roots = [base_path('platform'), base_path('modules'), base_path('bridges')];
        $violations = [];
        $forbiddenLedgerPatterns = [
            '/INSERT\s+INTO\s+inventory\.stock_ledger_entries/i',
            '/UPDATE\s+inventory\.stock_ledger_entries/i',
            '/DELETE\s+FROM\s+inventory\.stock_ledger_entries/i',
            '/INSERT\s+INTO\s+inventory\.stock_balances/i',
            '/UPDATE\s+inventory\.stock_balances/i',
            '/DELETE\s+FROM\s+inventory\.stock_balances/i',
            '/INSERT\s+INTO\s+accounting\.gl_entries/i',
            '/UPDATE\s+accounting\.gl_entries/i',
            '/DELETE\s+FROM\s+accounting\.gl_entries/i',
        ];

        foreach ($roots as $root) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));

            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $codeOnly = $this->stripPhpComments((string) file_get_contents($file->getPathname()));

                foreach ($forbiddenLedgerPatterns as $regex) {
                    if (preg_match($regex, $codeOnly)) {
                        $violations[] = "{$file->getPathname()} illegally mutates Rust-owned ledger table ({$regex})";
                    }
                }
            }
        }

        $this->assertSame([], $violations, "Rust Single-Transaction Ledger Violations:\n" . implode("\n", $violations));
    }

    public function test_runtime_code_forbids_direct_env_calls_blade_render_and_session_rls_guc(): void
    {
        $roots = [base_path('platform'), base_path('modules'), base_path('bridges')];
        $violations = [];

        foreach ($roots as $root) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));

            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $source = (string) file_get_contents($file->getPathname());
                $codeOnly = $this->stripPhpComments($source);

                if (preg_match('/\benv\s*\(/', $codeOnly)) {
                    $violations[] = "{$file->getPathname()} calls env() directly outside config/*.php";
                }

                if (preg_match('/Blade::render\s*\(/', $codeOnly)) {
                    $violations[] = "{$file->getPathname()} uses forbidden Blade::render() (use sandboxed Twig PrintTemplateEngine)";
                }

                if (preg_match("/set_config\s*\(\s*'app\.tenant_id'\s*,[^,]+,\s*false\s*\)/i", $codeOnly)) {
                    $violations[] = "{$file->getPathname()} sets session-scoped RLS GUC (must use TenantDb transaction-local kernel.set_rls_context)";
                }
            }
        }

        $this->assertSame([], $violations, "P0 Security & Architecture Gate Violations:\n" . implode("\n", $violations));
    }

    private function stripPhpComments(string $source): string
    {
        $out = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }
                $out .= $token[1];
            } else {
                $out .= $token;
            }
        }

        return $out;
    }
}
