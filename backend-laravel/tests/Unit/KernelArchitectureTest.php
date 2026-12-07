<?php

declare(strict_types=1);

namespace Tests\Unit;

use ErpQu\Platform\Kernel\AuthTokenService;
use ErpQu\Platform\Kernel\ModuleRegistry;
use ErpQu\Platform\Kernel\TenantContext;
use ErpQu\Platform\Studio\PrintTemplateEngine;
use Tests\TestCase;

final class KernelArchitectureTest extends TestCase
{
    public function test_auto_bridge_resolver_activates_exact_glue_modules(): void
    {
        /** @var ModuleRegistry $registry */
        $registry = $this->app->make(ModuleRegistry::class);

        // Discovers 6 commercial modules + 8 auto-bridges = 14 manifests
        $this->assertCount(14, $registry->allManifests());

        // Case 1: SME buys ONLY `pos` -> zero bridges needed
        $posOnly = $registry->resolveEffectiveModulesForTenant(['pos']);
        $this->assertSame(['pos'], $posOnly);

        // Case 2: SME upgrades with `inventory` -> `bridge.pos_inventory` auto-activates!
        $posAndInv = $registry->resolveEffectiveModulesForTenant(['pos', 'inventory']);
        $this->assertContains('bridge.pos_inventory', $posAndInv);
        $this->assertNotContains('bridge.inventory_accounting', $posAndInv);

        // Case 3: Wholesale Distributor buys `sales`, `inventory`, `invoicing`, `accounting`
        $enterprise = $registry->resolveEffectiveModulesForTenant([
            'sales',
            'inventory',
            'invoicing',
            'accounting',
        ]);
        $this->assertContains('bridge.sales_inventory', $enterprise);
        $this->assertContains('bridge.sales_invoicing', $enterprise);
        $this->assertContains('bridge.invoicing_accounting', $enterprise);
        $this->assertContains('bridge.inventory_accounting', $enterprise);
        $this->assertNotContains('bridge.procure_inventory', $enterprise);
    }

    public function test_tenant_context_hmac_signature_matches_rust_engine_spec(): void
    {
        $ctx = new TenantContext(
            tenantId: '0193a200-0000-7000-8000-000000000001',
            companyId: '0193a200-0000-7000-8000-000000000002',
            branchId: '0193a200-0000-7000-8000-000000000003',
            actorUserId: '0193a200-0000-7000-8000-000000000004',
            effectiveModules: ['inventory', 'accounting', 'bridge.inventory_accounting'],
            requestId: 'req-001',
        );

        $secret = 'change_me_min_32_chars_internal_rpc_hmac_secret';
        $rpc = $ctx->toRustRpcContext($secret);

        $expectedPayload = '0193a200-0000-7000-8000-000000000001:0193a200-0000-7000-8000-000000000002:0193a200-0000-7000-8000-000000000003:0193a200-0000-7000-8000-000000000004:req-001';
        $this->assertSame(hash_hmac('sha256', $expectedPayload, $secret), $rpc['hmac_signature']);
        $this->assertTrue($ctx->hasModuleOrBridge('bridge.inventory_accounting'));
    }

    public function test_jwt_issue_and_verify_roundtrip(): void
    {
        $svc = new AuthTokenService('super-secret-jwt-key-with-at-least-32-characters');
        $jwt = $svc->issueToken(
            '0193a200-0000-7000-8000-000000000001',
            '0193a200-0000-7000-8000-000000000002',
            null,
            '0193a200-0000-7000-8000-000000000004',
            ['role' => 'DIRECTOR']
        );

        $claims = $svc->verifyToken($jwt);
        $this->assertSame('0193a200-0000-7000-8000-000000000001', $claims['tid']);
        $this->assertSame('DIRECTOR', $claims['role']);
    }

    public function test_studio_print_engine_renders_pos_and_wholesale_documents(): void
    {
        /** @var PrintTemplateEngine $printer */
        $printer = $this->app->make(PrintTemplateEngine::class);

        $html = $printer->renderDocumentHtml('pos.receipt', [
            'company' => ['legal_name' => 'PT Retail Nusantara'],
            'branch' => ['name' => 'Toko Kemang'],
            'doc' => ['receipt_no' => 'POS/2026/0099', 'grand_total' => 45000],
            'lines' => [
                ['item_name' => 'Indomie Goreng', 'qty' => 10, 'uom_code' => 'PCS', 'unit_price' => 4500, 'line_total' => 45000],
            ],
        ]);

        $this->assertStringContainsString('PT Retail Nusantara', $html);
        $this->assertStringContainsString('POS/2026/0099', $html);
        $this->assertStringContainsString('Rp 45.000', $html);
    }
}
