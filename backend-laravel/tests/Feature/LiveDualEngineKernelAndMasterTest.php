<?php

declare(strict_types=1);

namespace Tests\Feature;

use ErpQu\Platform\Kernel\RustEngineClient;
use ErpQu\Platform\Kernel\TenantContext;
use ErpQu\Platform\Workflow\WorkflowEngineService;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Live Dual-Engine Integration Test:
 * Laravel 12 (FrankenPHP pdo_pgsql as `erpqu_app` RLS) <-> PostgreSQL 17 <-> Live Rust `engine-daemon`!
 */
final class LiveDualEngineKernelAndMasterTest extends TestCase
{
    public function test_full_kernel_login_autobridge_multiuom_pricing_and_live_rust_posting(): void
    {
        // 1. Bootstrap a fresh Tenant + Company + Branch + Admin User using migration role once
        Config::set('database.connections.migrator_admin', array_merge(
            config('database.connections.pgsql'),
            [
                'username' => env('DB_MIGRATE_USER', 'erpqu_migrator'),
                'password' => env('DB_MIGRATE_PASSWORD', 'change_me_migrator_dev_only'),
            ]
        ));

        $tenantId = (string) Str::uuid7();
        $companyId = (string) Str::uuid7();
        $branchId = (string) Str::uuid7();
        $creatorId = (string) Str::uuid7();
        $approverId = (string) Str::uuid7();
        $slug = 'grosir-jaya-' . substr($tenantId, -6);
        $passHash = password_hash('SecretErpQu#2026', PASSWORD_BCRYPT);

        $adminDb = DB::connection('migrator_admin');
        $adminDb->insert(
            "INSERT INTO kernel.tenants (id, slug, name) VALUES (?::uuid, ?, 'PT Grosir Jaya Abadi')",
            [$tenantId, $slug]
        );
        $adminDb->insert(
            "INSERT INTO kernel.companies (id, tenant_id, code, legal_name, is_pkp, costing_method) VALUES (?::uuid, ?::uuid, 'GJ01', 'PT Grosir Jaya Abadi', TRUE, 'MOVING_AVG')",
            [$companyId, $tenantId]
        );
        $adminDb->insert(
            "INSERT INTO kernel.branches (id, tenant_id, company_id, code, name, branch_type) VALUES (?::uuid, ?::uuid, ?::uuid, 'DEPO-SBY', 'Depo Surabaya', 'DISTRIBUTION_DEPO')",
            [$branchId, $tenantId, $companyId]
        );
        $adminDb->insert(
            "INSERT INTO kernel.users (id, tenant_id, email, full_name, password_hash) VALUES (?::uuid, ?::uuid, 'admin@grosirjaya.id', 'Budi Direktur', ?), (?::uuid, ?::uuid, 'staff@grosirjaya.id', 'Siti Admin', ?)",
            [$approverId, $tenantId, $passHash, $creatorId, $tenantId, $passHash]
        );
        $adminDb->select('SELECT kernel.seed_indonesia_trading_preset(?::uuid, ?::uuid)', [$tenantId, $companyId]);

        $directorRole = $adminDb->selectOne("SELECT id FROM kernel.roles WHERE tenant_id = ?::uuid AND code = 'DIRECTOR'", [$tenantId]);
        $staffRole = $adminDb->selectOne("SELECT id FROM kernel.roles WHERE tenant_id = ?::uuid AND code = 'OPERATIONS_STAFF'", [$tenantId]);
        $adminDb->insert(
            'INSERT INTO kernel.user_role_scopes (tenant_id, user_id, role_id, company_id, branch_id) VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, NULL), (?::uuid, ?::uuid, ?::uuid, ?::uuid, NULL)',
            [$tenantId, $approverId, $directorRole->id, $companyId, $tenantId, $creatorId, $staffRole->id, $companyId]
        );

        // Start with ONLY `inventory` licensed (Accounting NOT active yet)
        $adminDb->insert(
            "INSERT INTO kernel.tenant_modules (tenant_id, company_id, module_code, is_enabled) VALUES (?::uuid, ?::uuid, 'inventory', TRUE)",
            [$tenantId, $companyId]
        );

        // 2. Login via Laravel REST API (`erpqu_app` RLS connection!)
        $loginRes = $this->postJson('/api/v1/auth/login', [
            'tenant_id' => $tenantId,
            'email' => 'admin@grosirjaya.id',
            'password' => 'SecretErpQu#2026',
        ])->assertOk();

        $jwt = (string) $loginRes->json('access_token');
        $this->assertNotEmpty($jwt);
        $this->assertSame(['inventory'], $loginRes->json('context.effective_modules_and_bridges'));

        $headers = ['Authorization' => "Bearer {$jwt}"];

        // 3. Live Commercial Upgrade: Toggle ON `accounting` -> `bridge.inventory_accounting` MUST auto-activate!
        $toggleRes = $this->withHeaders($headers)->postJson('/api/v1/kernel/modules/toggle', [
            'module_code' => 'accounting',
            'is_enabled' => true,
        ])->assertOk();

        $effective = $toggleRes->json('effective_modules_and_bridges');
        $this->assertContains('inventory', $effective);
        $this->assertContains('accounting', $effective);
        $this->assertContains('bridge.inventory_accounting', $effective);

        // 4. Create Unified Partner & Multi-UoM Item (PCS + CTN=24 PCS with Barcode) via Master API
        $partnerRes = $this->withHeaders($headers)->postJson('/api/v1/master/partners', [
            'code' => 'VEND-UNILEVER',
            'name' => 'PT Principal Distribusi',
            'is_vendor' => true,
            'partner_group' => 'PRINCIPAL',
        ])->assertCreated();
        $this->assertSame('VEND-UNILEVER', $partnerRes->json('data.code'));

        $uomPcsId = (string) DB::transaction(function () use ($tenantId): string {
            DB::select('SELECT kernel.set_rls_context(?::uuid, NULL, NULL, NULL)', [$tenantId]);
            $catId = (string) Str::uuid7();
            DB::insert("INSERT INTO master.item_categories (id, tenant_id, code, name) VALUES (?::uuid, ?::uuid, 'BEVERAGE', 'Minuman Kemasan')", [$catId, $tenantId]);

            return (string) DB::selectOne("SELECT id FROM master.uoms WHERE code = 'PCS'")->id;
        });

        [$catId, $uomCtnId] = DB::transaction(function () use ($tenantId): array {
            DB::select('SELECT kernel.set_rls_context(?::uuid, NULL, NULL, NULL)', [$tenantId]);
            $cat = DB::selectOne("SELECT id FROM master.item_categories WHERE code = 'BEVERAGE'");
            $ctn = DB::selectOne("SELECT id FROM master.uoms WHERE code = 'CTN'");

            return [(string) $cat->id, (string) $ctn->id];
        });

        $barcodeCtn = '8999999' . random_int(100000, 999999);
        $itemRes = $this->withHeaders($headers)->postJson('/api/v1/master/items', [
            'sku' => 'TEH-KOTAK-250',
            'name' => 'Teh Kotak 250ml',
            'category_id' => $catId,
            'base_uom_id' => $uomPcsId,
            'base_selling_price' => 4000,
            'tax_group_code' => 'PPN_11',
            'uom_conversions' => [
                [
                    'uom_id' => $uomCtnId,
                    'conversion_factor' => 24,
                    'barcode' => $barcodeCtn,
                ],
            ],
        ])->assertCreated();
        $itemId = (string) $itemRes->json('data.id');

        // 5. Verify Instant Barcode Lookup & Wholesale Cascading Discount (5% + 2% + PPN 11%)
        $this->withHeaders($headers)
            ->getJson("/api/v1/master/items/barcode/{$barcodeCtn}")
            ->assertOk()
            ->assertJsonPath('data.uom_code', 'CTN')
            ->assertJsonPath('data.conversion_factor', '24.000000');

        // 10 CTN @ Rp 100,000 = 1,000,000 -> -5% = 950,000 -> -2% = 931,000 DPP -> +11% PPN (102,410) = 1,033,410!
        $quoteRes = $this->withHeaders($headers)->postJson('/api/v1/master/pricing/quote-line', [
            'item_id' => $itemId,
            'uom_id' => $uomCtnId,
            'qty' => 10,
            'override_unit_price' => 100000,
            'override_disc_1_pct' => 5,
            'override_disc_2_pct' => 2,
        ])->assertOk();

        $this->assertSame('240.000000', $quoteRes->json('data.base_qty'));
        $this->assertSame('931000.0000', $quoteRes->json('data.net_before_tax'));
        $this->assertSame('102410.0000', $quoteRes->json('data.tax_amount'));
        $this->assertSame('1033410.0000', $quoteRes->json('data.line_total'));

        // 6. Verify Maker-Checker SoD & NumberSeries, then call LIVE Rust `engine-daemon` over HTTP-RPC!
        $ctx = (new TenantContext(
            tenantId: $tenantId,
            companyId: $companyId,
            branchId: $branchId,
            actorUserId: $approverId,
            effectiveModules: $effective,
        ))->withGeneratedRequestId();

        $stockDocId = (string) Str::uuid7();
        DB::transaction(function () use ($ctx, $creatorId, $stockDocId, $itemId, $uomCtnId): void {
            DB::select('SELECT kernel.set_rls_context(?::uuid, ?::uuid, ?::uuid, ?::uuid)', [
                $ctx->tenantId,
                $ctx->companyId,
                $ctx->branchId,
                $ctx->actorUserId,
            ]);

            /** @var WorkflowEngineService $wf */
            $wf = $this->app->make(WorkflowEngineService::class);
            $docNo = $wf->nextDocumentNumber($ctx, 'inventory.stock_document', 'GR/{BRANCH}/{YYYY}/', 'DEPO-SBY');
            $this->assertStringStartsWith('GR/DEPO-SBY/', $docNo);

            // Approver != Creator -> passes Maker-Checker SoD!
            $wf->recordApprovalDecision($ctx, 'inventory.stock_document', $stockDocId, $creatorId, '720000', 1, 'APPROVED');

            $whId = (string) Str::uuid7();
            DB::insert(
                "INSERT INTO inventory.warehouses (id, tenant_id, company_id, branch_id, code, name, warehouse_type) VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, 'WH-SBY', 'Gudang Depo SBY', 'MAIN_DC')",
                [$whId, $ctx->tenantId, $ctx->companyId, $ctx->branchId]
            );

            DB::insert(
                "INSERT INTO inventory.stock_documents (id, tenant_id, company_id, branch_id, doc_no, doc_type, status, posting_date, target_warehouse_id) VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, 'GOODS_RECEIPT', 'SUBMITTED', '2026-12-07', ?::uuid)",
                [$stockDocId, $ctx->tenantId, $ctx->companyId, $ctx->branchId, $docNo, $whId]
            );

            // 10 CTN (240 PCS) @ Rp 72,000 / CTN (= Rp 3,000 / PCS, total Rp 720,000)
            DB::insert(
                "INSERT INTO inventory.stock_document_lines (tenant_id, document_id, line_no, item_id, uom_id, conversion_factor, qty, base_qty, unit_cost) VALUES (?::uuid, ?::uuid, 1, ?::uuid, ?::uuid, 24, 10, 240, 72000)",
                [$ctx->tenantId, $stockDocId, $itemId, $uomCtnId]
            );
        });

        // LIVE CALL FROM LARAVEL 12 -> RUST ENGINE DAEMON (:50052)!
        /** @var RustEngineClient $rustClient */
        $rustClient = $this->app->make(RustEngineClient::class);
        $postResult = $rustClient->postStockDocument($ctx, $stockDocId, "idem-laravel-rust-{$stockDocId}");

        $this->assertSame('POSTED', $postResult['new_status']);
        $this->assertTrue($postResult['gl_posted']);
        $this->assertCount(1, $postResult['stock_ledger_entry_ids']);
        $this->assertCount(2, $postResult['gl_entry_ids']);
    }
}
