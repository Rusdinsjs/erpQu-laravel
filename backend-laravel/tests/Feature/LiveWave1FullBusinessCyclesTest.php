<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Full End-to-End Wave-1 Business Cycles Verification:
 * - Commercial License Gate (`403 module_not_licensed` when module not purchased)
 * - Procure-to-Pay (PO -> Maker-Checker SoD -> Rust 3-Way Match Block & Pass -> GR -> Bill -> AP Payment)
 * - Order-to-Cash (SO Wholesale 5%+2% -> Credit Limit & Rust ATP Reserve -> DO + COGS -> AR Invoice -> AR Receipt)
 * - Zero Variance Sub-Ledger vs General Ledger Reconciliation & Balanced Trial Balance!
 */
final class LiveWave1FullBusinessCyclesTest extends TestCase
{
    public function test_end_to_end_p2p_3way_match_o2c_wholesale_and_balanced_trial_balance(): void
    {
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
        $staffId = (string) Str::uuid7();
        $directorId = (string) Str::uuid7();
        $slug = 'dist-puncak-' . substr($tenantId, -6);
        $passHash = password_hash('ErpQuWave1#2026', PASSWORD_BCRYPT);

        $adminDb = DB::connection('migrator_admin');
        $adminDb->insert("INSERT INTO kernel.tenants (id, slug, name) VALUES (?::uuid, ?, 'PT Puncak Distribusi Retail')", [$tenantId, $slug]);
        $adminDb->insert("INSERT INTO kernel.companies (id, tenant_id, code, legal_name, is_pkp, costing_method) VALUES (?::uuid, ?::uuid, 'PD01', 'PT Puncak Distribusi Retail', TRUE, 'MOVING_AVG')", [$companyId, $tenantId]);
        $adminDb->insert("INSERT INTO kernel.branches (id, tenant_id, company_id, code, name, branch_type) VALUES (?::uuid, ?::uuid, ?::uuid, 'DC-BDG', 'DC Bandung', 'DISTRIBUTION_DEPO')", [$branchId, $tenantId, $companyId]);
        $adminDb->insert(
            "INSERT INTO kernel.users (id, tenant_id, email, full_name, password_hash) VALUES (?::uuid, ?::uuid, 'staff@puncak.id', 'Rina Staff', ?), (?::uuid, ?::uuid, 'director@puncak.id', 'Hendra Direktur', ?)",
            [$staffId, $tenantId, $passHash, $directorId, $tenantId, $passHash]
        );
        $adminDb->select('SELECT kernel.seed_indonesia_trading_preset(?::uuid, ?::uuid)', [$tenantId, $companyId]);

        $directorRole = $adminDb->selectOne("SELECT id FROM kernel.roles WHERE tenant_id = ?::uuid AND code = 'DIRECTOR'", [$tenantId]);
        $staffRole = $adminDb->selectOne("SELECT id FROM kernel.roles WHERE tenant_id = ?::uuid AND code = 'OPERATIONS_STAFF'", [$tenantId]);
        $adminDb->insert(
            'INSERT INTO kernel.user_role_scopes (tenant_id, user_id, role_id, company_id, branch_id) VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, NULL), (?::uuid, ?::uuid, ?::uuid, ?::uuid, NULL)',
            [$tenantId, $directorId, $directorRole->id, $companyId, $tenantId, $staffId, $staffRole->id, $companyId]
        );

        // Initially enable ONLY `sales` + `invoicing` (SME Tier — NO `accounting` yet!)
        foreach (['sales', 'invoicing'] as $m) {
            $adminDb->insert(
                "INSERT INTO kernel.tenant_modules (tenant_id, company_id, module_code, is_enabled) VALUES (?::uuid, ?::uuid, ?, TRUE)",
                [$tenantId, $companyId, $m]
            );
        }

        $staffJwt = (string) $this->postJson('/api/v1/auth/login', [
            'tenant_id' => $tenantId,
            'email' => 'staff@puncak.id',
            'password' => 'ErpQuWave1#2026',
        ])->assertOk()->json('access_token');

        $directorJwt = (string) $this->postJson('/api/v1/auth/login', [
            'tenant_id' => $tenantId,
            'email' => 'director@puncak.id',
            'password' => 'ErpQuWave1#2026',
        ])->assertOk()->json('access_token');

        $staffHeaders = ['Authorization' => "Bearer {$staffJwt}"];
        $directorHeaders = ['Authorization' => "Bearer {$directorJwt}"];

        // 1. License Gate Proof: Unpurchased `accounting` module MUST return 403!
        $this->withHeaders($directorHeaders)
            ->getJson('/api/v1/accounting/reports/trial-balance')
            ->assertStatus(403)
            ->assertJsonPath('error', 'module_not_licensed');

        // 2. Activate full Distribution + Enterprise FI Suite (`inventory`, `procurement`, `accounting`)
        foreach (['inventory', 'procurement', 'accounting'] as $mod) {
            $this->withHeaders($directorHeaders)->postJson('/api/v1/kernel/modules/toggle', [
                'module_code' => $mod,
                'is_enabled' => true,
            ])->assertOk();
        }

        // 3. Setup Warehouse, Vendor, Customer (Credit Limit Rp 20,000,000), & Multi-UoM Item (1 CTN = 24 PCS)
        $whId = (string) $this->withHeaders($directorHeaders)->postJson('/api/v1/inventory/warehouses', [
            'code' => 'WH-BDG-01',
            'name' => 'Gudang Utama Bandung',
            'warehouse_type' => 'MAIN_DC',
        ])->assertCreated()->json('data.id');

        $vendorId = (string) $this->withHeaders($directorHeaders)->postJson('/api/v1/master/partners', [
            'code' => 'VEND-MAYORA',
            'name' => 'PT Mayora Principal',
            'is_vendor' => true,
            'partner_group' => 'PRINCIPAL',
        ])->assertCreated()->json('data.id');

        $customerId = (string) $this->withHeaders($directorHeaders)->postJson('/api/v1/master/partners', [
            'code' => 'CUST-GROSIR-01',
            'name' => 'Grosir Berkah Jaya',
            'is_customer' => true,
            'partner_group' => 'GT_WARUNG',
            'credit_limit' => 20000000,
        ])->assertCreated()->json('data.id');

        [$catId, $uomPcsId, $uomCtnId] = DB::transaction(function () use ($tenantId): array {
            DB::select('SELECT kernel.set_rls_context(?::uuid, NULL, NULL, NULL)', [$tenantId]);
            $cId = (string) Str::uuid7();
            DB::insert("INSERT INTO master.item_categories (id, tenant_id, code, name) VALUES (?::uuid, ?::uuid, 'BISCUIT', 'Biskuit & Wafer')", [$cId, $tenantId]);
            $pcs = DB::selectOne("SELECT id FROM master.uoms WHERE code = 'PCS'")->id;
            $ctn = DB::selectOne("SELECT id FROM master.uoms WHERE code = 'CTN'")->id;

            return [$cId, (string) $pcs, (string) $ctn];
        });

        $itemId = (string) $this->withHeaders($directorHeaders)->postJson('/api/v1/master/items', [
            'sku' => 'ROMA-KELAPA-300',
            'name' => 'Biskuit Roma Kelapa 300g',
            'category_id' => $catId,
            'base_uom_id' => $uomPcsId,
            'base_selling_price' => 10000,
            'uom_conversions' => [
                ['uom_id' => $uomCtnId, 'conversion_factor' => 24, 'barcode' => '8996001300991'],
            ],
        ])->assertCreated()->json('data.id');

        // ====================================================================
        // 4. PROCURE-TO-PAY (P2P) + 3-WAY MATCH + PERPETUAL INVENTORY
        // ====================================================================
        // Staff creates PO: 10 CTN (= 240 PCS) @ Rp 144,000 / CTN (= Rp 6,000 / PCS)
        $poId = (string) $this->withHeaders($staffHeaders)->postJson('/api/v1/procurement/purchase-orders', [
            'vendor_id' => $vendorId,
            'order_date' => '2026-12-07',
            'lines' => [
                ['item_id' => $itemId, 'uom_id' => $uomCtnId, 'qty' => 10, 'unit_price' => 144000],
            ],
        ])->assertCreated()->json('data.id');

        // Director approves PO (Passes Maker-Checker SoD!)
        $this->withHeaders($directorHeaders)
            ->postJson("/api/v1/procurement/purchase-orders/{$poId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'APPROVED');

        // Create Vendor Bill BEFORE receiving goods -> Posting MUST fail 3-Way Match!
        $billId = (string) $this->withHeaders($staffHeaders)
            ->postJson("/api/v1/bridges/procure-invoicing/purchase-orders/{$poId}/create-bill", [
                'invoice_date' => '2026-12-07',
                'due_date' => '2026-12-31',
            ])->assertCreated()->json('data.invoice_id');

        $this->withHeaders($directorHeaders)
            ->postJson("/api/v1/invoicing/invoices/{$billId}/post")
            ->assertStatus(422)
            ->assertJsonPath('error', 'three_way_match_failed'); // Blocked by 3-Way Match QTY_EXCEEDS_RECEIPT

        // Receive Goods via Bridge (`bridge.procure_inventory`) & Post via Rust!
        $grId = (string) $this->withHeaders($staffHeaders)
            ->postJson("/api/v1/bridges/procure-inventory/purchase-orders/{$poId}/create-receipt", [
                'warehouse_id' => $whId,
                'posting_date' => '2026-12-07',
            ])->assertCreated()->json('data.goods_receipt_id');

        $this->withHeaders($directorHeaders)
            ->postJson("/api/v1/inventory/documents/{$grId}/post")
            ->assertOk()
            ->assertJsonPath('data.gl_posted', true);

        // Now post the Vendor Bill -> 3-Way Match PASSES & clears GR/IR Clearing in General Ledger!
        $billPostRes = $this->withHeaders($directorHeaders)
            ->postJson("/api/v1/invoicing/invoices/{$billId}/post")
            ->assertOk();
        $this->assertTrue((bool) $billPostRes->json('data.three_way_match_ok'));
        $this->assertTrue((bool) $billPostRes->json('data.gl_posted'));
        $billGrandTotal = (string) $billPostRes->json('data.grand_total');

        // Pay Vendor Bill -> AP Invoice becomes PAID!
        $this->withHeaders($directorHeaders)->postJson('/api/v1/invoicing/payments', [
            'payment_type' => 'PAY_AP',
            'partner_id' => $vendorId,
            'payment_method' => 'BANK_TRANSFER',
            'payment_date' => '2026-12-07',
            'amount' => $billGrandTotal,
            'allocations' => [
                ['invoice_id' => $billId, 'allocated_amount' => $billGrandTotal],
            ],
        ])->assertCreated()->assertJsonPath('data.gl_posted', true);

        // ====================================================================
        // 5. ORDER-TO-CASH (O2C) WHOLESALE + ATP RESERVATION + COGS + AR RECEIPT
        // ====================================================================
        // Staff creates Wholesale SO: 4 CTN (= 96 PCS) @ Rp 240,000 / CTN with Disc 5% + 2%
        $soId = (string) $this->withHeaders($staffHeaders)->postJson('/api/v1/sales/orders', [
            'customer_id' => $customerId,
            'order_date' => '2026-12-07',
            'lines' => [
                [
                    'item_id' => $itemId,
                    'uom_id' => $uomCtnId,
                    'qty' => 4,
                    'unit_price' => 240000,
                    'disc_1_pct' => 5,
                    'disc_2_pct' => 2,
                ],
            ],
        ])->assertCreated()->json('data.id');

        // Director approves SO -> checks Credit Limit & reserves 96 PCS ATP Stock in Rust!
        $soApprove = $this->withHeaders($directorHeaders)
            ->postJson("/api/v1/sales/orders/{$soId}/approve", ['warehouse_id' => $whId])
            ->assertOk();
        $this->assertTrue((bool) $soApprove->json('data.bridge_outcomes.bridge\.sales_inventory.reserved')
            || (($soApprove->json('data.bridge_outcomes')['bridge.sales_inventory']['reserved'] ?? false) === true));

        // Create Delivery Order via Bridge & Post via Rust (Deducts 96 PCS -> 144 PCS left, posts COGS GL!)
        $doId = (string) $this->withHeaders($staffHeaders)
            ->postJson("/api/v1/bridges/sales-inventory/orders/{$soId}/create-delivery", [
                'warehouse_id' => $whId,
                'posting_date' => '2026-12-07',
            ])->assertCreated()->json('data.delivery_order_id');

        $this->withHeaders($directorHeaders)
            ->postJson("/api/v1/inventory/documents/{$doId}/post")
            ->assertOk()
            ->assertJsonPath('data.gl_posted', true);

        // Create AR Invoice via Bridge, Post GL, and Receive Customer Payment!
        $arInvId = (string) $this->withHeaders($staffHeaders)
            ->postJson("/api/v1/bridges/sales-invoicing/orders/{$soId}/create-invoice", [
                'invoice_date' => '2026-12-07',
                'due_date' => '2026-12-21',
            ])->assertCreated()->json('data.invoice_id');

        $arPost = $this->withHeaders($directorHeaders)
            ->postJson("/api/v1/invoicing/invoices/{$arInvId}/post")
            ->assertOk()
            ->assertJsonPath('data.gl_posted', true);
        $arGrand = (string) $arPost->json('data.grand_total');

        $this->withHeaders($directorHeaders)->postJson('/api/v1/invoicing/payments', [
            'payment_type' => 'RECEIVE_AR',
            'partner_id' => $customerId,
            'payment_method' => 'BANK_BCA',
            'payment_date' => '2026-12-07',
            'amount' => $arGrand,
            'allocations' => [
                ['invoice_id' => $arInvId, 'allocated_amount' => $arGrand],
            ],
        ])->assertCreated()->assertJsonPath('data.gl_posted', true);

        // ====================================================================
        // 6. ENTERPRISE AUDIT GATES: ZERO INVENTORY VARIANCE & BALANCED TRIAL BALANCE
        // ====================================================================
        // Remaining Stock: 240 - 96 = 144 PCS @ Rp 6,000 = Rp 864,000.0000 in BOTH Sub-Ledger and GL!
        $this->withHeaders($directorHeaders)
            ->getJson('/api/v1/bridges/inventory-accounting/reconciliation')
            ->assertOk()
            ->assertJsonPath('is_reconciled', true)
            ->assertJsonPath('subledger_stock_value', '864000.0000')
            ->assertJsonPath('gl_inventory_asset_balance', '864000.0000')
            ->assertJsonPath('variance', '0.0000');

        $tb = $this->withHeaders($directorHeaders)
            ->getJson('/api/v1/accounting/reports/trial-balance')
            ->assertOk()
            ->assertJsonPath('is_balanced', true);

        $this->assertSame($tb->json('total_debit'), $tb->json('total_credit'));
    }
}
