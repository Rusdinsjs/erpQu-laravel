<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Live P0 Security, Multi-Company/Branch RBAC, Approval Matrix, Twig Sandbox SSTI,
 * Module Expiry, Login Rate Limiting, and Transaction Regression Test Suite.
 */
final class LiveP0SecurityAndRbacTest extends TestCase
{
    public function test_p0_security_rbac_scope_isolation_ssti_and_regressions(): void
    {
        Config::set('database.connections.migrator_admin', array_merge(
            config('database.connections.pgsql'),
            [
                'username' => env('DB_MIGRATE_USER', 'erpqu_migrator'),
                'password' => env('DB_MIGRATE_PASSWORD', 'change_me_migrator_dev_only'),
            ]
        ));

        $tenantId = (string) Str::uuid7();
        $compAId = (string) Str::uuid7();
        $compBId = (string) Str::uuid7();
        $branchA1Id = (string) Str::uuid7();
        $branchA2Id = (string) Str::uuid7();
        $branchB1Id = (string) Str::uuid7();

        $adminUserId = (string) Str::uuid7();
        $directorUserId = (string) Str::uuid7();
        $staffUserId = (string) Str::uuid7();
        $cashierUserId = (string) Str::uuid7();

        $slug = 'sec-p0-' . substr($tenantId, -6);
        $passHash = password_hash('ErpQuP0Sec#2026', PASSWORD_BCRYPT);

        $adminDb = DB::connection('migrator_admin');
        $adminDb->insert("INSERT INTO kernel.tenants (id, slug, name) VALUES (?::uuid, ?, 'PT Holding Keamanan')", [$tenantId, $slug]);
        $adminDb->insert(
            "INSERT INTO kernel.companies (id, tenant_id, code, legal_name, is_pkp, costing_method) VALUES (?::uuid, ?::uuid, 'COMP-A', 'PT Anak Usaha A', TRUE, 'MOVING_AVG'), (?::uuid, ?::uuid, 'COMP-B', 'PT Anak Usaha B', TRUE, 'MOVING_AVG')",
            [$compAId, $tenantId, $compBId, $tenantId]
        );
        $adminDb->insert(
            "INSERT INTO kernel.branches (id, tenant_id, company_id, code, name, branch_type) VALUES (?::uuid, ?::uuid, ?::uuid, 'A-BR1', 'Cabang A1', 'DISTRIBUTION_DEPO'), (?::uuid, ?::uuid, ?::uuid, 'A-BR2', 'Cabang A2', 'RETAIL_STORE'), (?::uuid, ?::uuid, ?::uuid, 'B-BR1', 'Cabang B1', 'HQ')",
            [$branchA1Id, $tenantId, $compAId, $branchA2Id, $tenantId, $compAId, $branchB1Id, $tenantId, $compBId]
        );
        $adminDb->insert(
            "INSERT INTO kernel.users (id, tenant_id, email, full_name, password_hash) VALUES (?::uuid, ?::uuid, 'holding@sec.id', 'Holding Admin', ?), (?::uuid, ?::uuid, 'dir@sec.id', 'Direktur A', ?), (?::uuid, ?::uuid, 'staff@sec.id', 'Staff A', ?), (?::uuid, ?::uuid, 'kasir@sec.id', 'Kasir A1', ?)",
            [$adminUserId, $tenantId, $passHash, $directorUserId, $tenantId, $passHash, $staffUserId, $tenantId, $passHash, $cashierUserId, $tenantId, $passHash]
        );

        $adminDb->select('SELECT kernel.seed_indonesia_trading_preset(?::uuid, ?::uuid)', [$tenantId, $compAId]);
        $adminDb->select('SELECT kernel.seed_indonesia_trading_preset(?::uuid, ?::uuid)', [$tenantId, $compBId]);

        $tenantAdminRoleId = (string) $adminDb->selectOne("SELECT id FROM kernel.roles WHERE tenant_id = ?::uuid AND code = 'TENANT_ADMIN'", [$tenantId])->id;
        $directorRoleId = (string) $adminDb->selectOne("SELECT id FROM kernel.roles WHERE tenant_id = ?::uuid AND code = 'DIRECTOR'", [$tenantId])->id;
        $cashierRoleId = (string) $adminDb->selectOne("SELECT id FROM kernel.roles WHERE tenant_id = ?::uuid AND code = 'CASHIER'", [$tenantId])->id;

        // Custom role that has `procurement.po.approve` permission, but role code != DIRECTOR (tests Approval Matrix approver_role!)
        $juniorApproverRoleId = (string) Str::uuid7();
        $adminDb->insert(
            "INSERT INTO kernel.roles (id, tenant_id, code, name, permissions) VALUES (?::uuid, ?::uuid, 'JUNIOR_BUYER', 'Junior Buyer', '[\"procurement.*\",\"sales.*\",\"master.*\",\"inventory.read\"]'::jsonb)",
            [$juniorApproverRoleId, $tenantId]
        );

        // Assign strict scopes:
        // - holding@sec.id -> TENANT_ADMIN across all companies & branches
        // - dir@sec.id     -> DIRECTOR strictly in COMP-A (all branches of COMP-A)
        // - staff@sec.id   -> JUNIOR_BUYER strictly in COMP-A (all branches of COMP-A)
        // - kasir@sec.id   -> CASHIER strictly in COMP-A / Branch A1 ONLY!
        $adminDb->insert(
            <<<'SQL'
            INSERT INTO kernel.user_role_scopes (tenant_id, user_id, role_id, company_id, branch_id) VALUES
                (?::uuid, ?::uuid, ?::uuid, NULL, NULL),
                (?::uuid, ?::uuid, ?::uuid, ?::uuid, NULL),
                (?::uuid, ?::uuid, ?::uuid, ?::uuid, NULL),
                (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid)
            SQL,
            [
                $tenantId, $adminUserId, $tenantAdminRoleId,
                $tenantId, $directorUserId, $directorRoleId, $compAId,
                $tenantId, $staffUserId, $juniorApproverRoleId, $compAId,
                $tenantId, $cashierUserId, $cashierRoleId, $compAId, $branchA1Id,
            ]
        );

        // Enable modules in COMP-A, plus an EXPIRED `accounting` license in COMP-B!
        foreach (['sales', 'pos', 'inventory', 'procurement', 'invoicing', 'accounting'] as $mod) {
            $adminDb->insert(
                'INSERT INTO kernel.tenant_modules (tenant_id, company_id, module_code, is_enabled) VALUES (?::uuid, ?::uuid, ?, TRUE)',
                [$tenantId, $compAId, $mod]
            );
        }
        $adminDb->insert(
            "INSERT INTO kernel.tenant_modules (tenant_id, company_id, module_code, is_enabled, expires_at) VALUES (?::uuid, ?::uuid, 'accounting', TRUE, NOW() - INTERVAL '1 day')",
            [$tenantId, $compBId]
        );

        // Configure Approval Matrix for PO in COMP-A requiring role 'DIRECTOR'
        $adminDb->insert(
            "INSERT INTO kernel.approval_matrices (tenant_id, company_id, doctype, step_order, min_amount, approver_role, enforce_sod, is_active) VALUES (?::uuid, ?::uuid, 'procurement.po', 1, 0, 'DIRECTOR', TRUE, TRUE)",
            [$tenantId, $compAId]
        );

        // 1. Login each actor & verify branch auto-scoping
        $adminJwt = (string) $this->postJson('/api/v1/auth/login', [
            'tenant_id' => $tenantId,
            'email' => 'holding@sec.id',
            'password' => 'ErpQuP0Sec#2026',
        ])->assertOk()->json('access_token');

        $directorJwt = (string) $this->postJson('/api/v1/auth/login', [
            'tenant_id' => $tenantId,
            'email' => 'dir@sec.id',
            'password' => 'ErpQuP0Sec#2026',
        ])->assertOk()->json('access_token');

        $staffJwt = (string) $this->postJson('/api/v1/auth/login', [
            'tenant_id' => $tenantId,
            'email' => 'staff@sec.id',
            'password' => 'ErpQuP0Sec#2026',
        ])->assertOk()->json('access_token');

        $cashierLogin = $this->postJson('/api/v1/auth/login', [
            'tenant_id' => $tenantId,
            'email' => 'kasir@sec.id',
            'password' => 'ErpQuP0Sec#2026',
        ])->assertOk();
        $cashierJwt = (string) $cashierLogin->json('access_token');
        $this->assertSame($branchA1Id, $cashierLogin->json('context.branch_id'));

        // 2. Multi-Company & Multi-Branch IDOR Spoofing MUST fail closed with 403!
        // Cashier cannot login directly into COMP-B or Branch A2
        $this->postJson('/api/v1/auth/login', [
            'tenant_id' => $tenantId,
            'email' => 'kasir@sec.id',
            'password' => 'ErpQuP0Sec#2026',
            'company_id' => $compBId,
        ])->assertStatus(403)->assertJsonPath('error', 'forbidden_company_scope');

        $this->postJson('/api/v1/auth/login', [
            'tenant_id' => $tenantId,
            'email' => 'kasir@sec.id',
            'password' => 'ErpQuP0Sec#2026',
            'company_id' => $compAId,
            'branch_id' => $branchA2Id,
        ])->assertStatus(403)->assertJsonPath('error', 'forbidden_branch_scope');

        // Header spoofing X-Company-Id / X-Branch-Id MUST be blocked with 403!
        $this->getJson('/api/v1/kernel/bootstrap', [
            'Authorization' => "Bearer {$directorJwt}",
            'X-Company-Id' => $compBId,
        ])
            ->assertStatus(403)
            ->assertJsonPath('error', 'forbidden_company_scope');

        $this->getJson('/api/v1/kernel/bootstrap', [
            'Authorization' => "Bearer {$cashierJwt}",
            'X-Branch-Id' => $branchA2Id,
        ])
            ->assertStatus(403)
            ->assertJsonPath('error', 'forbidden_branch_scope');

        // Malformed UUID header returns 400 (never 500!)
        $this->getJson('/api/v1/kernel/bootstrap', [
            'Authorization' => "Bearer {$directorJwt}",
            'X-Company-Id' => 'not-a-uuid',
        ])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_scope_header');

        // Legitimate Holding Admin CAN switch to COMP-B via X-Company-Id (branch auto-resets to B1)
        // AND expired `accounting` module in COMP-B MUST NOT be active!
        $compBBootstrap = $this->getJson('/api/v1/kernel/bootstrap', [
            'Authorization' => "Bearer {$adminJwt}",
            'X-Company-Id' => $compBId,
        ])->assertOk();
        $this->assertSame($compBId, $compBBootstrap->json('company.id'));
        $this->assertSame($branchB1Id, $compBBootstrap->json('active_branch_id'));
        $this->assertNotContains('accounting', $compBBootstrap->json('effective_modules_and_bridges'));

        $this->getJson('/api/v1/accounting/coa', [
            'Authorization' => "Bearer {$adminJwt}",
            'X-Company-Id' => $compBId,
        ])
            ->assertStatus(403)
            ->assertJsonPath('error', 'module_not_licensed');

        // 3. RBAC Permission Gate: Cashier cannot toggle modules, manage COA, or post journals
        $this->postJson('/api/v1/kernel/modules/toggle', ['module_code' => 'accounting', 'is_enabled' => false], ['Authorization' => "Bearer {$cashierJwt}"])
            ->assertStatus(403)
            ->assertJsonPath('error', 'insufficient_permission');

        $this->postJson('/api/v1/accounting/coa', ['code' => '999999', 'name' => 'Rogue Account', 'root_type' => 'EXPENSE'], ['Authorization' => "Bearer {$cashierJwt}"])
            ->assertStatus(403)
            ->assertJsonPath('error', 'insufficient_permission');

        // 4. Studio Print Preview SSTI / RCE Gate returns 422 on attack payloads & 200 on safe Twig
        $this->postJson('/api/v1/studio/print-preview', [
            'doctype' => 'pos.receipt',
            'context' => ['doc' => ['receipt_no' => 'POS-1']],
            'custom_blade' => "@php system('id'); @endphp",
        ], ['Authorization' => "Bearer {$cashierJwt}"])
            ->assertStatus(422)
            ->assertJsonPath('error', 'unsafe_print_template');

        $this->postJson('/api/v1/studio/print-preview', [
            'doctype' => 'pos.receipt',
            'context' => ['doc' => ['receipt_no' => 'POS-1']],
            'custom_template' => "{{ ['id']|map('system')|join }}",
        ], ['Authorization' => "Bearer {$cashierJwt}"])
            ->assertStatus(422)
            ->assertJsonPath('error', 'unsafe_print_template');

        $this->postJson('/api/v1/studio/print-preview', [
            'doctype' => 'pos.receipt',
            'context' => ['doc' => ['receipt_no' => 'POS-OK', 'grand_total' => 25000]],
            'custom_template' => '<div>Struk {{ doc.receipt_no }} - Rp {{ doc.grand_total|money_id(0) }}</div>',
        ], ['Authorization' => "Bearer {$cashierJwt}"])
            ->assertOk()
            ->assertSee('Struk POS-OK - Rp 25.000', false);

        // 5. Approval Matrix `approver_role` Enforcement (DIRECTOR required!)
        $vendorId = (string) $this->withHeaders(['Authorization' => "Bearer {$directorJwt}"])->postJson('/api/v1/master/partners', [
            'code' => 'V-SEC-01',
            'name' => 'PT Vendor Uji',
            'is_vendor' => true,
        ])->assertCreated()->json('data.id');

        $customerId = (string) $this->withHeaders(['Authorization' => "Bearer {$directorJwt}"])->postJson('/api/v1/master/partners', [
            'code' => 'C-SEC-01',
            'name' => 'Toko Uji',
            'is_customer' => true,
        ])->assertCreated()->json('data.id');

        [$catId, $uomPcsId] = DB::transaction(static function () use ($tenantId): array {
            DB::select('SELECT kernel.set_rls_context(?::uuid, NULL, NULL, NULL)', [$tenantId]);
            $cId = (string) Str::uuid7();
            DB::insert("INSERT INTO master.item_categories (id, tenant_id, code, name) VALUES (?::uuid, ?::uuid, 'GEN', 'General')", [$cId, $tenantId]);
            $pcs = DB::selectOne("SELECT id FROM master.uoms WHERE code = 'PCS'")->id;

            return [$cId, (string) $pcs];
        });

        $itemId = (string) $this->withHeaders(['Authorization' => "Bearer {$directorJwt}"])->postJson('/api/v1/master/items', [
            'sku' => 'SKU-SEC-1',
            'name' => 'Barang Uji P0',
            'category_id' => $catId,
            'base_uom_id' => $uomPcsId,
            'base_selling_price' => 10000,
        ])->assertCreated()->json('data.id');

        // Holding Admin creates PO; Junior Buyer (NOT creator, HAS procurement.po.approve perm, but NOT role DIRECTOR) tries to approve -> 403!
        $poId = (string) $this->withHeaders(['Authorization' => "Bearer {$adminJwt}"])->postJson('/api/v1/procurement/purchase-orders', [
            'vendor_id' => $vendorId,
            'order_date' => '2026-12-07',
            'lines' => [
                ['item_id' => $itemId, 'uom_id' => $uomPcsId, 'qty' => 5, 'unit_price' => 5000],
            ],
        ])->assertCreated()->json('data.id');

        $this->withHeaders(['Authorization' => "Bearer {$staffJwt}"])
            ->postJson("/api/v1/procurement/purchase-orders/{$poId}/approve")
            ->assertStatus(403)
            ->assertJsonPath('error', 'approval_role_required');

        // Director (holds DIRECTOR role & != creator) approves successfully!
        $this->withHeaders(['Authorization' => "Bearer {$directorJwt}"])
            ->postJson("/api/v1/procurement/purchase-orders/{$poId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'APPROVED');

        // 6. Regression Test: Approve Sales Order WITHOUT warehouse_id (previously crashed on missing warehouses.created_at)
        $this->withHeaders(['Authorization' => "Bearer {$directorJwt}"])->postJson('/api/v1/inventory/warehouses', [
            'code' => 'WH-A1',
            'name' => 'Gudang A1',
        ])->assertCreated();

        $soId = (string) $this->withHeaders(['Authorization' => "Bearer {$staffJwt}"])->postJson('/api/v1/sales/orders', [
            'customer_id' => $customerId,
            'order_date' => '2026-12-07',
            'lines' => [
                ['item_id' => $itemId, 'uom_id' => $uomPcsId, 'qty' => 2, 'unit_price' => 10000],
            ],
        ])->assertCreated()->json('data.id');

        // Notice: NO warehouse_id passed in body! Must NOT crash with SQL error.
        $this->withHeaders(['Authorization' => "Bearer {$directorJwt}"])
            ->postJson("/api/v1/sales/orders/{$soId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'APPROVED');

        // 7. Regression Test: POS Shift cannot be double-settled
        $termId = (string) $this->withHeaders(['Authorization' => "Bearer {$directorJwt}"])->postJson('/api/v1/pos/terminals', [
            'code' => 'POS-A1',
            'name' => 'Kasir A1',
        ])->assertCreated()->json('data.id');

        $shiftId = (string) $this->withHeaders(['Authorization' => "Bearer {$cashierJwt}"])->postJson('/api/v1/pos/shifts/open', [
            'terminal_id' => $termId,
            'opening_cash' => 100000,
        ])->assertCreated()->json('data.id');

        // Cashier lacks `pos.shifts.settle` -> 403
        $this->withHeaders(['Authorization' => "Bearer {$cashierJwt}"])
            ->postJson("/api/v1/pos/shifts/{$shiftId}/settle", ['actual_closing_cash' => 100000])
            ->assertStatus(403)
            ->assertJsonPath('error', 'insufficient_permission');

        // Director settles once -> 200; second settle MUST be rejected (not double-settled!)
        $this->withHeaders(['Authorization' => "Bearer {$directorJwt}"])
            ->postJson("/api/v1/pos/shifts/{$shiftId}/settle", ['actual_closing_cash' => 100000])
            ->assertOk()
            ->assertJsonPath('data.status', 'SETTLED');

        $this->withHeaders(['Authorization' => "Bearer {$directorJwt}"])
            ->postJson("/api/v1/pos/shifts/{$shiftId}/settle", ['actual_closing_cash' => 100000])
            ->assertStatus(409)
            ->assertJsonPath('error', 'shift_not_open');

        // 8. Login Rate Limiter triggers HTTP 429 after excessive brute-force attempts
        $limit = (int) config('erpqu.security.login_rate_limit_per_minute', 10);
        $got429 = false;
        for ($i = 0; $i < $limit + 3; $i++) {
            $res = $this->postJson('/api/v1/auth/login', [
                'tenant_id' => $tenantId,
                'email' => 'bruteforce@sec.id',
                'password' => 'wrong-password',
            ]);
            if ($res->getStatusCode() === 429) {
                $got429 = true;
                break;
            }
        }
        $this->assertTrue($got429, 'Login endpoint MUST enforce rate limiting (HTTP 429).');
    }
}
