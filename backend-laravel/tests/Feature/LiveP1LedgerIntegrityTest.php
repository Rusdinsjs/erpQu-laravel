<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Live P1 Ledger Integrity, Append-Only Valuation, Landed Cost, POS Sync & Zero Split-Brain E2E Suite.
 *
 * Exercises full HTTP APIs end-to-end across Laravel 12 <-> PostgreSQL 17 RLS <-> Rust `engine-daemon` & `pos-sync-gateway`:
 * 1. P2P with 10% PO Line Discount -> Net GR Cost -> Accurate Bill Discount -> GR/IR Clearing == 0.0000 & duplicate conversion guards.
 * 2. Landed Cost Voucher (`BY_VALUE`) on partially delivered receipt -> 100% Append-Only SLE + COGS Reallocation + Rp 0.0000 Sub-Ledger/GL variance.
 * 3. POS Offline Batch Sync (CASH + QRIS + Refund + SAVEPOINT-isolated invalid receipt) -> Perpetual COGS GL + Cash-only drawer + Multi-Tender Shift Settlement.
 * 4. AR Credit Note, Non-Inventory Service AP Bill (`PURCHASE_EXPENSE`), Closed-Period Split-Brain Rollback, 3-Way Match Non-Item Line Block, & Unbilled SO Credit Limit Exposure.
 */
final class LiveP1LedgerIntegrityTest extends TestCase
{
    public function test_p1_end_to_end_discounted_p2p_landed_cost_pos_sync_and_atomic_invoicing(): void
    {
        Config::set('database.connections.migrator_admin', array_merge(
            config('database.connections.pgsql'),
            [
                'username' => config('database.connections.pgsql.username') === 'erpqu_app'
                    ? (getenv('DB_MIGRATE_USER') ?: 'erpqu_migrator')
                    : config('database.connections.pgsql.username'),
                'password' => getenv('DB_MIGRATE_PASSWORD') ?: 'change_me_migrator_dev_only',
            ]
        ));

        $tenantId = (string) Str::uuid7();
        $companyId = (string) Str::uuid7();
        $branchId = (string) Str::uuid7();
        $staffId = (string) Str::uuid7();
        $directorId = (string) Str::uuid7();
        $slug = 'p1-ledger-' . str_replace('-', '', $tenantId);
        $passHash = password_hash('ErpQuP1#2026', PASSWORD_BCRYPT);

        $adminDb = DB::connection('migrator_admin');
        $adminDb->insert("INSERT INTO kernel.tenants (id, slug, name) VALUES (?::uuid, ?, 'PT P1 Integritas Ledger')", [$tenantId, $slug]);
        $adminDb->insert("INSERT INTO kernel.companies (id, tenant_id, code, legal_name, is_pkp, costing_method) VALUES (?::uuid, ?::uuid, 'P101', 'PT P1 Integritas Ledger', TRUE, 'MOVING_AVG')", [$companyId, $tenantId]);
        $adminDb->insert("INSERT INTO kernel.branches (id, tenant_id, company_id, code, name, branch_type) VALUES (?::uuid, ?::uuid, ?::uuid, 'HO-JKT', 'Head Office Jakarta', 'DISTRIBUTION_DEPO')", [$branchId, $tenantId, $companyId]);
        $adminDb->insert(
            "INSERT INTO kernel.users (id, tenant_id, email, full_name, password_hash) VALUES (?::uuid, ?::uuid, 'staff@p1.id', 'Budi Staff', ?), (?::uuid, ?::uuid, 'director@p1.id', 'Sari Direktur', ?)",
            [$staffId, $tenantId, $passHash, $directorId, $tenantId, $passHash]
        );
        $adminDb->select('SELECT kernel.seed_indonesia_trading_preset(?::uuid, ?::uuid)', [$tenantId, $companyId]);

        $directorRole = $adminDb->selectOne("SELECT id FROM kernel.roles WHERE tenant_id = ?::uuid AND code = 'DIRECTOR'", [$tenantId]);
        $staffRole = $adminDb->selectOne("SELECT id FROM kernel.roles WHERE tenant_id = ?::uuid AND code = 'OPERATIONS_STAFF'", [$tenantId]);
        $cashierRole = $adminDb->selectOne("SELECT id FROM kernel.roles WHERE tenant_id = ?::uuid AND code = 'CASHIER'", [$tenantId]);
        $adminDb->insert(
            'INSERT INTO kernel.user_role_scopes (tenant_id, user_id, role_id, company_id, branch_id) VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, NULL), (?::uuid, ?::uuid, ?::uuid, ?::uuid, NULL), (?::uuid, ?::uuid, ?::uuid, ?::uuid, NULL)',
            [$tenantId, $directorId, $directorRole->id, $companyId, $tenantId, $staffId, $staffRole->id, $companyId, $tenantId, $staffId, $cashierRole->id, $companyId]
        );

        foreach (['sales', 'invoicing', 'inventory', 'procurement', 'accounting', 'pos'] as $m) {
            $adminDb->insert(
                'INSERT INTO kernel.tenant_modules (tenant_id, company_id, module_code, is_enabled) VALUES (?::uuid, ?::uuid, ?, TRUE)',
                [$tenantId, $companyId, $m]
            );
        }

        $staffJwt = (string) $this->postJson('/api/v1/auth/login', [
            'tenant_id' => $tenantId,
            'email' => 'staff@p1.id',
            'password' => 'ErpQuP1#2026',
        ])->assertOk()->json('access_token');

        $directorJwt = (string) $this->postJson('/api/v1/auth/login', [
            'tenant_id' => $tenantId,
            'email' => 'director@p1.id',
            'password' => 'ErpQuP1#2026',
        ])->assertOk()->json('access_token');

        $staffHdr = ['Authorization' => "Bearer {$staffJwt}"];
        $dirHdr = ['Authorization' => "Bearer {$directorJwt}"];

        // Setup Warehouse, Vendor, Customer (Credit Limit Rp 500,000), Stock Item, Service Item
        $whId = (string) $this->postJson('/api/v1/inventory/warehouses', [
            'code' => 'WH-JKT-01',
            'name' => 'Gudang Pusat Jakarta',
            'warehouse_type' => 'MAIN_DC',
        ], $dirHdr)->assertCreated()->json('data.id');

        $vendorId = (string) $this->postJson('/api/v1/master/partners', [
            'code' => 'VEND-P1',
            'name' => 'PT Principal P1',
            'is_vendor' => true,
            'partner_group' => 'PRINCIPAL',
        ], $dirHdr)->assertCreated()->json('data.id');

        $customerId = (string) $this->postJson('/api/v1/master/partners', [
            'code' => 'CUST-P1',
            'name' => 'Toko Retail P1',
            'is_customer' => true,
            'partner_group' => 'GENERAL',
            'credit_limit' => 500000,
        ], $dirHdr)->assertCreated()->json('data.id');

        [$catId, $uomPcsId] = DB::transaction(static function () use ($tenantId): array {
            DB::select('SELECT kernel.set_rls_context(?::uuid, NULL, NULL, NULL)', [$tenantId]);
            $cId = (string) Str::uuid7();
            DB::insert("INSERT INTO master.item_categories (id, tenant_id, code, name) VALUES (?::uuid, ?::uuid, 'CAT-P1', 'Produk P1')", [$cId, $tenantId]);
            $pcs = DB::selectOne("SELECT id FROM master.uoms WHERE code = 'PCS'")->id;

            return [$cId, (string) $pcs];
        });

        $stockItemId = (string) $this->postJson('/api/v1/master/items', [
            'sku' => 'SKU-P1-MAIN',
            'name' => 'Kopi Bubuk Premium 500g',
            'category_id' => $catId,
            'item_type' => 'STOCK',
            'base_uom_id' => $uomPcsId,
            'base_selling_price' => 30000,
        ], $dirHdr)->assertCreated()->json('data.id');

        $serviceItemId = (string) $this->postJson('/api/v1/master/items', [
            'sku' => 'SRV-P1-AUDIT',
            'name' => 'Jasa Audit Keuangan',
            'category_id' => $catId,
            'item_type' => 'SERVICE',
            'base_uom_id' => $uomPcsId,
            'base_selling_price' => 100000,
        ], $dirHdr)->assertCreated()->json('data.id');

        // ====================================================================
        // 1. DISCOUNTED P2P (10% PO Discount) -> GR -> BILL -> PAYMENT -> GR/IR == 0!
        // ====================================================================
        // 10 PCS @ Rp 20,000 with 10% discount -> Net Rp 180,000 + PPN 11% Rp 19,800 = Rp 199,800
        $poId = (string) $this->postJson('/api/v1/procurement/purchase-orders', [
            'vendor_id' => $vendorId,
            'order_date' => '2026-04-01',
            'lines' => [
                ['item_id' => $stockItemId, 'uom_id' => $uomPcsId, 'qty' => 10, 'unit_price' => 20000, 'disc_pct' => 10],
            ],
        ], $staffHdr)->assertCreated()->json('data.id');

        $this->postJson("/api/v1/procurement/purchase-orders/{$poId}/approve", [], $dirHdr)
            ->assertOk()
            ->assertJsonPath('data.status', 'APPROVED');

        $grId = (string) $this->postJson("/api/v1/bridges/procure-inventory/purchase-orders/{$poId}/create-receipt", [
            'warehouse_id' => $whId,
            'posting_date' => '2026-04-01',
        ], $staffHdr)->assertCreated()->json('data.goods_receipt_id');

        $this->postJson("/api/v1/inventory/documents/{$grId}/post", [], $dirHdr)
            ->assertOk()
            ->assertJsonPath('data.gl_posted', true);

        // Duplicate 1-Click create-receipt MUST be blocked (fully received!)
        $this->postJson("/api/v1/bridges/procure-inventory/purchase-orders/{$poId}/create-receipt", [
            'warehouse_id' => $whId,
            'posting_date' => '2026-04-01',
        ], $staffHdr)->assertStatus(409)->assertJsonPath('error', 'po_already_received');

        $billId = (string) $this->postJson("/api/v1/bridges/procure-invoicing/purchase-orders/{$poId}/create-bill", [
            'invoice_date' => '2026-04-01',
            'due_date' => '2026-04-30',
        ], $staffHdr)->assertCreated()->json('data.invoice_id');

        $billPost = $this->postJson("/api/v1/invoicing/invoices/{$billId}/post", [], $dirHdr)
            ->assertOk()
            ->assertJsonPath('data.gl_posted', true)
            ->assertJsonPath('data.three_way_match_ok', true);
        $this->assertSame('199800.0000', (string) $billPost->json('data.grand_total'));

        // Duplicate 1-Click create-bill MUST be blocked (fully billed!)
        $this->postJson("/api/v1/bridges/procure-invoicing/purchase-orders/{$poId}/create-bill", [
            'invoice_date' => '2026-04-01',
            'due_date' => '2026-04-30',
        ], $staffHdr)->assertStatus(409)->assertJsonPath('error', 'po_already_billed');

        // Pay AP Bill
        $this->postJson('/api/v1/invoicing/payments', [
            'payment_type' => 'PAY_AP',
            'partner_id' => $vendorId,
            'payment_method' => 'BANK_TRANSFER',
            'payment_date' => '2026-04-02',
            'amount' => '199800.0000',
            'allocations' => [
                ['invoice_id' => $billId, 'allocated_amount' => '199800.0000'],
            ],
        ], $dirHdr)->assertCreated()->assertJsonPath('data.gl_posted', true);

        // Verify GR/IR Clearing (210150) netted to EXACT 0.0000 (thanks to discounted GR unit_cost = Rp 18,000!)
        $tb1 = $this->getJson('/api/v1/accounting/reports/trial-balance?from_date=2026-01-01&to_date=2026-12-31', $dirHdr)
            ->assertOk()
            ->assertJsonPath('is_balanced', true);
        $grirAccount = collect($tb1->json('accounts'))->firstWhere('account_code', '210150');
        $this->assertNotNull($grirAccount);
        $this->assertSame('0.0000', (string) $grirAccount['net_balance'], 'GR/IR Clearing must net to 0.0000 with PO line discount');

        // ====================================================================
        // 2. DELIVERY OF 4 PCS + ATOMIC LANDED COST VOUCHER (Rp 20,000) -> Rp 0.0000 VARIANCE!
        // ====================================================================
        // SO #1: 4 PCS @ Rp 30,000 = Rp 120,000 + PPN 11% Rp 13,200 = Rp 133,200
        $soId = (string) $this->postJson('/api/v1/sales/orders', [
            'customer_id' => $customerId,
            'order_date' => '2026-04-03',
            'lines' => [
                ['item_id' => $stockItemId, 'uom_id' => $uomPcsId, 'qty' => 4, 'unit_price' => 30000],
            ],
        ], $staffHdr)->assertCreated()->json('data.id');

        $this->postJson("/api/v1/sales/orders/{$soId}/approve", ['warehouse_id' => $whId], $dirHdr)->assertOk();

        // Credit Limit Check includes unbilled APPROVED SO exposure:
        // Limit = 500,000; SO #1 open exposure = 133,200; SO #2 = 400,000 (+PPN = 444,000) -> projected 577,200 > 500,000 -> MUST FAIL!
        $soOverCredit = (string) $this->postJson('/api/v1/sales/orders', [
            'customer_id' => $customerId,
            'order_date' => '2026-04-03',
            'lines' => [
                ['item_id' => $stockItemId, 'uom_id' => $uomPcsId, 'qty' => 2, 'unit_price' => 200000],
            ],
        ], $staffHdr)->assertCreated()->json('data.id');

        $this->postJson("/api/v1/sales/orders/{$soOverCredit}/approve", ['warehouse_id' => $whId], $dirHdr)
            ->assertStatus(422)
            ->assertJsonPath('error', 'credit_limit_exceeded');

        // Deliver 4 PCS (COGS initially 4 x 18,000 = 72,000; 6 PCS remaining = 108,000)
        $doId = (string) $this->postJson("/api/v1/bridges/sales-inventory/orders/{$soId}/create-delivery", [
            'warehouse_id' => $whId,
            'posting_date' => '2026-04-03',
        ], $staffHdr)->assertCreated()->json('data.delivery_order_id');

        $this->postJson("/api/v1/inventory/documents/{$doId}/post", [], $dirHdr)
            ->assertOk()
            ->assertJsonPath('data.gl_posted', true);

        // Duplicate 1-Click create-delivery MUST be blocked (fully delivered!)
        $this->postJson("/api/v1/bridges/sales-inventory/orders/{$soId}/create-delivery", [
            'warehouse_id' => $whId,
            'posting_date' => '2026-04-03',
        ], $staffHdr)->assertStatus(409)->assertJsonPath('error', 'so_already_delivered');

        // Create AR Invoice for SO #1 & verify duplicate create-invoice is blocked!
        $arInvId = (string) $this->postJson("/api/v1/bridges/sales-invoicing/orders/{$soId}/create-invoice", [
            'invoice_date' => '2026-04-03',
            'due_date' => '2026-04-17',
        ], $staffHdr)->assertCreated()->json('data.invoice_id');

        $this->postJson("/api/v1/bridges/sales-invoicing/orders/{$soId}/create-invoice", [
            'invoice_date' => '2026-04-03',
            'due_date' => '2026-04-17',
        ], $staffHdr)->assertStatus(409)->assertJsonPath('error', 'so_already_billed');

        $this->postJson("/api/v1/invoicing/invoices/{$arInvId}/post", [], $dirHdr)
            ->assertOk()
            ->assertJsonPath('data.gl_posted', true);

        // Post Landed Cost Voucher of Rp 20,000 targeting GR #1 (+Rp 2,000/PCS -> unit cost becomes Rp 20,000/PCS)
        // 6 PCS remaining = Rp 120,000; 4 PCS sold COGS reallocated from 72,000 -> 80,000 (+8,000 auto GL adjustment)!
        $this->postJson('/api/v1/procurement/landed-costs', [
            'posting_date' => '2026-04-04',
            'allocation_method' => 'BY_VALUE',
            'total_additional_cost' => '20000.0000',
            'target_receipt_ids' => [$grId],
        ], $dirHdr)
            ->assertCreated()
            ->assertJsonPath('data.status', 'POSTED')
            ->assertJsonPath('data.gl_posted', true);

        $this->getJson('/api/v1/bridges/inventory-accounting/reconciliation', $dirHdr)
            ->assertOk()
            ->assertJsonPath('is_reconciled', true)
            ->assertJsonPath('subledger_stock_value', '120000.0000')
            ->assertJsonPath('gl_inventory_asset_balance', '120000.0000')
            ->assertJsonPath('variance', '0.0000');

        // ====================================================================
        // 3. POS OFFLINE BATCH SYNC (SAVEPOINT ISOLATION + COGS GL) & MULTI-TENDER SETTLEMENT
        // ====================================================================
        $termId = (string) $this->postJson('/api/v1/pos/terminals', [
            'code' => 'POS-P1-01',
            'name' => 'Kasir P1 Utama',
            'default_warehouse_id' => $whId,
        ], $dirHdr)->assertCreated()->json('data.id');

        $shiftId = (string) $this->postJson('/api/v1/pos/shifts/open', [
            'terminal_id' => $termId,
            'opening_cash' => 500000,
        ], $staffHdr)->assertCreated()->json('data.id');

        $syncRes = $this->postJson('/api/v1/pos/sync-offline-batch', [
            'warehouse_id' => $whId,
            'receipts' => [
                // Receipt 1: Sale of 2 PCS @ Rp 30,000 = Rp 60,000 (CASH 40,000 + QRIS 20,000) -> COGS 2 x 20,000 = 40,000!
                [
                    'shift_id' => $shiftId,
                    'client_offline_uuid' => (string) Str::uuid7(),
                    'receipt_no' => 'POS/P1/0001',
                    'customer_id' => null,
                    'sold_at' => '2026-04-05T10:00:00Z',
                    'subtotal' => '60000.0000',
                    'discount_total' => '0.0000',
                    'tax_total' => '0.0000',
                    'grand_total' => '60000.0000',
                    'payments_json' => [
                        ['method' => 'CASH', 'amount' => '40000'],
                        ['method' => 'QRIS', 'amount' => '20000'],
                    ],
                    'is_refund' => false,
                    'lines' => [
                        [
                            'line_no' => 1,
                            'item_id' => $stockItemId,
                            'uom_id' => $uomPcsId,
                            'conversion_factor' => '1',
                            'qty' => '2',
                            'unit_price' => '30000.0000',
                            'discount_amount' => '0.0000',
                            'tax_amount' => '0.0000',
                            'line_total' => '60000.0000',
                        ],
                    ],
                ],
                // Receipt 2: Cash Refund of Rp 30,000 (`is_refund: true`)
                [
                    'shift_id' => $shiftId,
                    'client_offline_uuid' => (string) Str::uuid7(),
                    'receipt_no' => 'POS/P1/REF-0001',
                    'customer_id' => null,
                    'sold_at' => '2026-04-05T10:15:00Z',
                    'subtotal' => '30000.0000',
                    'discount_total' => '0.0000',
                    'tax_total' => '0.0000',
                    'grand_total' => '30000.0000',
                    'payments_json' => [
                        ['method' => 'CASH', 'amount' => '30000'],
                    ],
                    'is_refund' => true,
                    'lines' => [
                        [
                            'line_no' => 1,
                            'item_id' => $stockItemId,
                            'uom_id' => $uomPcsId,
                            'conversion_factor' => '1',
                            'qty' => '1',
                            'unit_price' => '30000.0000',
                            'discount_amount' => '0.0000',
                            'tax_amount' => '0.0000',
                            'line_total' => '30000.0000',
                        ],
                    ],
                ],
                // Receipt 3: Invalid random shift_id -> MUST be isolated via SAVEPOINT without rolling back #1 and #2!
                [
                    'shift_id' => (string) Str::uuid7(),
                    'client_offline_uuid' => (string) Str::uuid7(),
                    'receipt_no' => 'POS/P1/BAD-SHIFT',
                    'customer_id' => null,
                    'sold_at' => '2026-04-05T10:20:00Z',
                    'subtotal' => '10000.0000',
                    'discount_total' => '0.0000',
                    'tax_total' => '0.0000',
                    'grand_total' => '10000.0000',
                    'payments_json' => [['method' => 'CASH', 'amount' => '10000']],
                    'is_refund' => false,
                    'lines' => [],
                ],
            ],
        ], $staffHdr)->assertOk();

        $this->assertSame(2, (int) $syncRes->json('accepted_count'));
        $this->assertSame(1, (int) $syncRes->json('rejected_count'));

        // After POS sold 2 PCS @ Rp 20,000 -> 4 PCS left = Rp 80,000, with Perpetual COGS posted automatically!
        $this->getJson('/api/v1/bridges/inventory-accounting/reconciliation', $dirHdr)
            ->assertOk()
            ->assertJsonPath('is_reconciled', true)
            ->assertJsonPath('subledger_stock_value', '80000.0000')
            ->assertJsonPath('gl_inventory_asset_balance', '80000.0000')
            ->assertJsonPath('variance', '0.0000');

        // Settle POS Shift:
        // Expected cash drawer = opening 500,000 + CASH 40,000 - Refund CASH 30,000 = 510,000.0000 (QRIS 20,000 excluded!)
        $settleRes = $this->postJson("/api/v1/pos/shifts/{$shiftId}/settle", [
            'actual_closing_cash' => 510000,
        ], $dirHdr)
            ->assertOk()
            ->assertJsonPath('data.status', 'SETTLED')
            ->assertJsonPath('data.expected_closing_cash', '510000.0000')
            ->assertJsonPath('data.cash_variance', '0.0000')
            ->assertJsonPath('data.tender_totals.CASH', '10000.0000')
            ->assertJsonPath('data.tender_totals.QRIS', '20000.0000');

        $posBridgeOut = $settleRes->json('data.bridge_outcomes')['bridge.pos_invoicing'] ?? [];
        $this->assertNotEmpty($posBridgeOut['consolidated_invoice_id'] ?? null);
        $this->assertCount(2, $posBridgeOut['consolidated_payment_ids'] ?? [], 'POS shift settlement must post separate CASH & QRIS payments');

        // Verify summary invoice line was inserted for the consolidated POS invoice
        $posInvLines = DB::transaction(static function () use ($tenantId, $companyId, $posBridgeOut): int {
            DB::select('SELECT kernel.set_rls_context(?::uuid, ?::uuid, NULL, NULL)', [$tenantId, $companyId]);
            $row = DB::selectOne('SELECT COUNT(*) AS cnt FROM invoicing.invoice_lines WHERE invoice_id = ?::uuid', [$posBridgeOut['consolidated_invoice_id']]);

            return (int) ($row->cnt ?? 0);
        });
        $this->assertSame(1, $posInvLines);

        // ====================================================================
        // 4. ATOMIC INVOICING: CLOSED-PERIOD ROLLBACK, CREDIT NOTE, SERVICE BILL, NON-ITEM 3-WAY BLOCK
        // ====================================================================
        // 4a. Closed / missing accounting period (2024-01-15) -> fails atomically, invoice stays DRAFT & gl_posted = false!
        $closedInvId = (string) $this->postJson('/api/v1/invoicing/invoices', [
            'invoice_direction' => 'AR_SALES',
            'partner_id' => $customerId,
            'invoice_date' => '2024-01-15',
            'due_date' => '2024-02-15',
            'lines' => [
                ['description' => 'Backdated Closed Period', 'qty' => 1, 'unit_price' => 50000, 'tax_rate_pct' => 0],
            ],
        ], $staffHdr)->assertCreated()->json('data.id');

        $this->postJson("/api/v1/invoicing/invoices/{$closedInvId}/post", [], $dirHdr)
            ->assertStatus(422)
            ->assertJsonPath('error', 'invoice_posting_failed');

        $closedInvState = DB::transaction(static function () use ($tenantId, $companyId, $closedInvId): ?object {
            DB::select('SELECT kernel.set_rls_context(?::uuid, ?::uuid, NULL, NULL)', [$tenantId, $companyId]);

            return DB::selectOne('SELECT status, gl_posted FROM invoicing.invoices WHERE id = ?::uuid', [$closedInvId]);
        });
        $this->assertSame('DRAFT', (string) $closedInvState->status, 'Failed GL posting must NOT leave invoice POSTED (Zero Split-Brain!)');
        $this->assertFalse((bool) $closedInvState->gl_posted);

        // 4b. Non-Inventory Service AP Bill -> debits 510200 (PURCHASE_EXPENSE), NOT 210150 (GR/IR)
        $srvBillId = (string) $this->postJson('/api/v1/invoicing/invoices', [
            'invoice_direction' => 'AP_PURCHASE',
            'partner_id' => $vendorId,
            'invoice_date' => '2026-04-06',
            'due_date' => '2026-04-30',
            'lines' => [
                ['item_id' => $serviceItemId, 'uom_id' => $uomPcsId, 'description' => 'Jasa Audit', 'qty' => 1, 'unit_price' => 250000, 'tax_rate_pct' => 0],
            ],
        ], $staffHdr)->assertCreated()->json('data.id');

        $this->postJson("/api/v1/invoicing/invoices/{$srvBillId}/post", [], $dirHdr)
            ->assertOk()
            ->assertJsonPath('data.gl_posted', true);

        // 4c. AR Credit Note reversing SO #1's Invoice (Rp 133,200) -> nets AR Control to 0!
        $cnId = (string) $this->postJson('/api/v1/invoicing/invoices', [
            'invoice_direction' => 'AR_SALES',
            'invoice_kind' => 'CREDIT_NOTE',
            'partner_id' => $customerId,
            'invoice_date' => '2026-04-06',
            'due_date' => '2026-04-06',
            'lines' => [
                ['description' => 'Retur Penjualan SO #1', 'qty' => 4, 'unit_price' => 30000, 'tax_rate_pct' => 11],
            ],
        ], $staffHdr)->assertCreated()->json('data.id');

        $this->postJson("/api/v1/invoicing/invoices/{$cnId}/post", [], $dirHdr)
            ->assertOk()
            ->assertJsonPath('data.gl_posted', true);

        // 4d. PO-linked AP Bill with non-item hidden fee (`item_id = null`) -> MUST be blocked by 3-Way Match!
        $fraudBillId = (string) $this->postJson('/api/v1/invoicing/invoices', [
            'invoice_direction' => 'AP_PURCHASE',
            'partner_id' => $vendorId,
            'invoice_date' => '2026-04-06',
            'due_date' => '2026-04-30',
            'source_doctype' => 'procurement.po',
            'source_id' => $poId,
            'lines' => [
                ['item_id' => null, 'description' => 'Unapproved Handling Fee', 'qty' => 1, 'unit_price' => 50000, 'tax_rate_pct' => 0],
            ],
        ], $staffHdr)->assertCreated()->json('data.id');

        $this->postJson("/api/v1/invoicing/invoices/{$fraudBillId}/post", [], $dirHdr)
            ->assertStatus(422)
            ->assertJsonPath('error', 'three_way_match_failed');

        // ====================================================================
        // 5. FINAL ENTERPRISE AUDIT GATES (ZERO VARIANCE ACROSS ALL LEDGERS!)
        // ====================================================================
        $this->getJson('/api/v1/bridges/inventory-accounting/reconciliation', $dirHdr)
            ->assertOk()
            ->assertJsonPath('is_reconciled', true)
            ->assertJsonPath('variance', '0.0000');

        $this->getJson('/api/v1/bridges/invoicing-accounting/reconciliation', $dirHdr)
            ->assertOk()
            ->assertJsonPath('is_reconciled', true)
            ->assertJsonPath('ar_variance', '0.0000')
            ->assertJsonPath('ap_variance', '0.0000');

        $finalTb = $this->getJson('/api/v1/accounting/reports/trial-balance?from_date=2026-01-01&to_date=2026-12-31', $dirHdr)
            ->assertOk()
            ->assertJsonPath('is_balanced', true);

        $accounts = collect($finalTb->json('accounts'))->keyBy('account_code');
        $this->assertSame('0.0000', (string) ($accounts['210150']['net_balance'] ?? 'MISSING'), 'GR/IR Clearing stays 0.0000');
        $this->assertSame('250000.0000', (string) ($accounts['510200']['net_balance'] ?? 'MISSING'), 'Non-inventory bill hits PURCHASE_EXPENSE');
        $this->assertSame('0.0000', (string) ($accounts['110200']['net_balance'] ?? 'MISSING'), 'AR Control nets to 0.0000 after Credit Note & POS Settlements');
    }
}
