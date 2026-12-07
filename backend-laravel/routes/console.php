<?php

declare(strict_types=1);

use ErpQu\Platform\Kernel\RustEngineClient;
use ErpQu\Platform\Kernel\TenantContext;
use ErpQu\Platform\Kernel\TenantDb;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

Artisan::command('erpqu:seed-demo', function (): void {
    Config::set('database.connections.migrator_admin', array_merge(
        config('database.connections.pgsql'),
        [
            'username' => (string) config('erpqu.db_migrator.username', 'erpqu_migrator'),
            'password' => (string) config('erpqu.db_migrator.password', ''),
        ]
    ));

    $adminDb = DB::connection('migrator_admin');
    $existing = $adminDb->selectOne("SELECT id FROM kernel.tenants WHERE slug = 'nusantara-demo'");
    if ($existing !== null) {
        $existingTenantId = (string) $existing->id;
        // Idempotently backfill RBAC role & scope for demo admin on pre-P0 databases
        $adminDb->transaction(static function () use ($adminDb, $existingTenantId): void {
            $adminDb->select('SELECT kernel.seed_default_rbac_roles(?::uuid)', [$existingTenantId]);
            $adminUser = $adminDb->selectOne("SELECT id FROM kernel.users WHERE tenant_id = ?::uuid AND email = 'admin@erpqu.id'", [$existingTenantId]);
            $adminRole = $adminDb->selectOne("SELECT id FROM kernel.roles WHERE tenant_id = ?::uuid AND code = 'TENANT_ADMIN'", [$existingTenantId]);
            if ($adminUser !== null && $adminRole !== null) {
                $adminDb->statement(
                    <<<'SQL'
                    INSERT INTO kernel.user_role_scopes (tenant_id, user_id, role_id, company_id, branch_id)
                    VALUES (?::uuid, ?::uuid, ?::uuid, NULL, NULL)
                    ON CONFLICT DO NOTHING
                    SQL,
                    [$existingTenantId, $adminUser->id, $adminRole->id]
                );
            }
        });

        $this->info("Demo tenant already exists (RBAC verified)! Tenant ID: {$existing->id}");
        $this->info('Login Email: admin@erpqu.id | Password: password');

        return;
    }

    $tenantId = '0193a200-0000-7000-8000-000000000100';
    $companyId = '0193a200-0000-7000-8000-000000000101';
    $branchId = '0193a200-0000-7000-8000-000000000102';
    $adminId = '0193a200-0000-7000-8000-000000000103';
    $hash = password_hash('password', PASSWORD_BCRYPT);

    $adminDb->transaction(static function () use ($adminDb, $tenantId, $companyId, $branchId, $adminId, $hash): void {
        $adminDb->insert("INSERT INTO kernel.tenants (id, slug, name) VALUES (?::uuid, 'nusantara-demo', 'PT Nusantara Distribusi & Retail')", [$tenantId]);
        $adminDb->insert("INSERT INTO kernel.companies (id, tenant_id, code, legal_name, is_pkp, costing_method) VALUES (?::uuid, ?::uuid, 'NDR01', 'PT Nusantara Distribusi & Retail', TRUE, 'MOVING_AVG')", [$companyId, $tenantId]);
        $adminDb->insert("INSERT INTO kernel.branches (id, tenant_id, company_id, code, name, branch_type) VALUES (?::uuid, ?::uuid, ?::uuid, 'JKT-HQ', 'Depo & Toko Utama Jakarta', 'DISTRIBUTION_DEPO')", [$branchId, $tenantId, $companyId]);
        $adminDb->insert("INSERT INTO kernel.users (id, tenant_id, email, full_name, password_hash) VALUES (?::uuid, ?::uuid, 'admin@erpqu.id', 'Administrator ErpQu', ?)", [$adminId, $tenantId, $hash]);
        $adminDb->select('SELECT kernel.seed_indonesia_trading_preset(?::uuid, ?::uuid)', [$tenantId, $companyId]);

        $adminRole = $adminDb->selectOne("SELECT id FROM kernel.roles WHERE tenant_id = ?::uuid AND code = 'TENANT_ADMIN'", [$tenantId]);
        if ($adminRole !== null) {
            $adminDb->statement(
                'INSERT INTO kernel.user_role_scopes (tenant_id, user_id, role_id, company_id, branch_id) VALUES (?::uuid, ?::uuid, ?::uuid, NULL, NULL) ON CONFLICT DO NOTHING',
                [$tenantId, $adminId, $adminRole->id]
            );
        }

        foreach (['sales', 'pos', 'inventory', 'procurement', 'invoicing', 'accounting'] as $mod) {
            $adminDb->insert("INSERT INTO kernel.tenant_modules (tenant_id, company_id, module_code, is_enabled) VALUES (?::uuid, ?::uuid, ?, TRUE)", [$tenantId, $companyId, $mod]);
        }
    });

    $grId = (string) Str::uuid7();
    TenantDb::transactionForRawContext($tenantId, $companyId, $branchId, $adminId, static function () use ($tenantId, $companyId, $branchId, $adminId, $grId): void {
        $whId = (string) Str::uuid7();
        DB::insert("INSERT INTO inventory.warehouses (id, tenant_id, company_id, branch_id, code, name, warehouse_type) VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, 'WH-JKT-01', 'Gudang Distribusi & Toko JKT', 'MAIN_DC')", [$whId, $tenantId, $companyId, $branchId]);

        $catId = (string) Str::uuid7();
        DB::insert("INSERT INTO master.item_categories (id, tenant_id, code, name) VALUES (?::uuid, ?::uuid, 'FMCG', 'Produk Konsumen Cepat Saji')", [$catId, $tenantId]);

        $pcsId = (string) DB::selectOne("SELECT id FROM master.uoms WHERE code = 'PCS'")->id;
        $ctnId = (string) DB::selectOne("SELECT id FROM master.uoms WHERE code = 'CTN'")->id;

        $item1 = (string) Str::uuid7();
        DB::insert("INSERT INTO master.items (id, tenant_id, sku, name, category_id, base_uom_id, base_selling_price) VALUES (?::uuid, ?::uuid, 'INDOMIE-GRG', 'Indomie Goreng Spesial 85g', ?::uuid, ?::uuid, 3500)", [$item1, $tenantId, $catId, $pcsId]);
        DB::insert("INSERT INTO master.item_uom_conversions (tenant_id, item_id, uom_id, conversion_factor, barcode, is_default_sales) VALUES (?::uuid, ?::uuid, ?::uuid, 1, '8998866200011', TRUE), (?::uuid, ?::uuid, ?::uuid, 40, '8998866200040', FALSE)", [$tenantId, $item1, $pcsId, $tenantId, $item1, $ctnId]);

        $item2 = (string) Str::uuid7();
        DB::insert("INSERT INTO master.items (id, tenant_id, sku, name, category_id, base_uom_id, base_selling_price) VALUES (?::uuid, ?::uuid, 'TEH-KOTAK-250', 'Teh Kotak Melati 250ml', ?::uuid, ?::uuid, 4500)", [$item2, $tenantId, $catId, $pcsId]);
        DB::insert("INSERT INTO master.item_uom_conversions (tenant_id, item_id, uom_id, conversion_factor, barcode, is_default_sales) VALUES (?::uuid, ?::uuid, ?::uuid, 1, '8998009010011', TRUE), (?::uuid, ?::uuid, ?::uuid, 24, '8998009010024', FALSE)", [$tenantId, $item2, $pcsId, $tenantId, $item2, $ctnId]);

        DB::insert("INSERT INTO master.partners (tenant_id, code, name, is_customer, partner_group, credit_limit) VALUES (?::uuid, 'CUST-AGEN-01', 'Agen Sembako Sumber Rejeki', TRUE, 'GT_WARUNG', 50000000)", [$tenantId]);
        DB::insert("INSERT INTO master.partners (tenant_id, code, name, is_vendor, partner_group) VALUES (?::uuid, 'VEND-INDOFOOD', 'PT Indofood Distribusi Utama', TRUE, 'PRINCIPAL')", [$tenantId]);

        // Post Opening Goods Receipt via Rust Core Engine so stock & GL are immediately populated!
        DB::insert("INSERT INTO inventory.stock_documents (id, tenant_id, company_id, branch_id, doc_no, doc_type, status, posting_date, target_warehouse_id, created_by) VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, 'GR/JKT-HQ/202612/00001', 'GOODS_RECEIPT', 'SUBMITTED', '2026-12-07', ?::uuid, ?::uuid)", [$grId, $tenantId, $companyId, $branchId, $whId, $adminId]);
        DB::insert("INSERT INTO inventory.stock_document_lines (tenant_id, document_id, line_no, item_id, uom_id, conversion_factor, qty, base_qty, unit_cost) VALUES (?::uuid, ?::uuid, 1, ?::uuid, ?::uuid, 40, 20, 800, 100000), (?::uuid, ?::uuid, 2, ?::uuid, ?::uuid, 24, 15, 360, 72000)", [$tenantId, $grId, $item1, $ctnId, $tenantId, $grId, $item2, $ctnId]);
    });

    try {
        /** @var RustEngineClient $rust */
        $rust = app(RustEngineClient::class);
        $ctx = (new TenantContext($tenantId, $companyId, $branchId, $adminId, ['inventory', 'accounting', 'bridge.inventory_accounting']))->withGeneratedRequestId();
        $rust->postStockDocument($ctx, $grId, 'demo-opening-gr');
    } catch (Throwable $e) {
        $this->warn('Note: Rust daemon was not reachable during opening post: ' . $e->getMessage());
    }

    $this->info('============================================================');
    $this->info('ErpQu Demo Tenant Seeded Successfully!');
    $this->info("Tenant ID : {$tenantId}");
    $this->info('Email     : admin@erpqu.id');
    $this->info('Password  : password');
    $this->info('Barcodes  : 8998866200011 (Indomie PCS), 8998866200040 (Indomie CTN=40)');
    $this->info('            8998009010011 (Teh Kotak PCS), 8998009010024 (Teh Kotak CTN=24)');
    $this->info('============================================================');
})->purpose('Seed Indonesian Trading, Distribution & Retail Demo Tenant');
