<?php

declare(strict_types=1);

namespace Tests\Unit;

use ErpQu\Platform\Kernel\AuthTokenService;
use ErpQu\Platform\Kernel\ModuleRegistry;
use ErpQu\Platform\Kernel\TenantContext;
use ErpQu\Platform\Studio\PrintTemplateEngine;
use ErpQu\Platform\Studio\UnsafeTemplateException;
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

    public function test_tenant_context_hmac_signature_and_rbac_permission_matching(): void
    {
        $ctx = new TenantContext(
            tenantId: '0193a200-0000-7000-8000-000000000001',
            companyId: '0193a200-0000-7000-8000-000000000002',
            branchId: '0193a200-0000-7000-8000-000000000003',
            actorUserId: '0193a200-0000-7000-8000-000000000004',
            effectiveModules: ['inventory', 'accounting', 'bridge.inventory_accounting'],
            requestId: 'req-001',
            roles: ['SALES_STAFF'],
            permissions: ['sales.*', 'master.partners.read'],
        );

        $secret = 'change_me_min_32_chars_internal_rpc_hmac_secret';
        $rpc = $ctx->toRustRpcContext($secret);

        $expectedPayload = '0193a200-0000-7000-8000-000000000001:0193a200-0000-7000-8000-000000000002:0193a200-0000-7000-8000-000000000003:0193a200-0000-7000-8000-000000000004:req-001';
        $this->assertSame(hash_hmac('sha256', $expectedPayload, $secret), $rpc['hmac_signature']);
        $this->assertTrue($ctx->hasModuleOrBridge('bridge.inventory_accounting'));
        $this->assertTrue($ctx->hasRole('SALES_STAFF'));
        $this->assertFalse($ctx->hasRole('DIRECTOR'));
        $this->assertTrue($ctx->hasPermission('sales.orders.write'));
        $this->assertTrue($ctx->hasPermission('master.partners.read'));
        $this->assertFalse($ctx->hasPermission('accounting.journal.post'));
        $this->assertFalse($ctx->hasPermission('kernel.modules.manage'));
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

    public function test_studio_print_engine_renders_pos_and_custom_sandboxed_twig_templates(): void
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

        $customHtml = $printer->renderDocumentHtml(
            'sales.order',
            [
                'doc' => ['order_no' => 'SO-001', 'grand_total' => 125000],
                'lines' => [['name' => 'Teh Kotak', 'qty' => 5]],
            ],
            '<h1>{{ doc.order_no }}</h1>{% for l in lines %}<p>{{ l.name }}: {{ l.qty }}</p>{% endfor %}<b>Rp {{ doc.grand_total|money_id(0) }}</b>'
        );

        $this->assertStringContainsString('<h1>SO-001</h1>', $customHtml);
        $this->assertStringContainsString('<p>Teh Kotak: 5</p>', $customHtml);
        $this->assertStringContainsString('<b>Rp 125.000</b>', $customHtml);
    }

    public function test_studio_print_engine_blocks_ssti_and_rce_payloads(): void
    {
        /** @var PrintTemplateEngine $printer */
        $printer = $this->app->make(PrintTemplateEngine::class);

        $attackPayloads = [
            'blade_php_directive' => "@php system('id'); @endphp",
            'raw_php_tag' => "<?php echo 'pwned'; ?>",
            'twig_map_callable_rce' => "{{ ['id']|map('system')|join }}",
            'twig_filter_callable_rce' => "{{ ['id']|filter('system')|join }}",
            'twig_reduce_callable_rce' => "{{ ['id']|reduce('system') }}",
            'twig_constant_leak' => "{{ constant('PHP_VERSION') }}",
            'twig_include_lfi' => "{{ include('/etc/passwd') }}",
            'twig_self_sandbox_escape' => "{{ _self.env.registerUndefinedFilterCallback('exec') }}",
        ];

        foreach ($attackPayloads as $label => $payload) {
            try {
                $printer->renderDocumentHtml('pos.receipt', ['doc' => ['receipt_no' => 'X']], $payload);
                $this->fail("SSTI/RCE payload '{$label}' MUST be rejected by Twig Sandbox!");
            } catch (UnsafeTemplateException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }
}
