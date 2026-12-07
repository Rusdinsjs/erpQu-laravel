<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Live P2 Platform Completeness Verification Suite:
 * 1. OpenAPI 3.1 contract discovery (`/api/v1/openapi.json`).
 * 2. Enhanced bootstrap metadata (`accessible_companies`, `uoms`, `tax_groups`, `item_categories`).
 * 3. Clean-Core Studio Custom Fields CRUD + HTTP 422 `invalid_custom_field` enforcement.
 * 4. Structured Domain Exceptions: HTTP 422 (`sod_violation`), HTTP 409 (`duplicate_resource`).
 * 5. Paginated Master Items catalog (with `tax_rate_pct` & `uom_conversions`) + paginated Audit Logs API (`kernel.audit_logs`, RBAC-guarded).
 * 6. Live Fail-Closed RLS Outbox Relay -> NATS JetStream (`kernel.outbox_events` transitions to `PUBLISHED`).
 */
final class LiveP2PlatformAndUxTest extends TestCase
{
    public function test_p2_openapi_pagination_custom_fields_audit_logs_domain_exceptions_and_nats_outbox_relay(): void
    {
        // 1. Public OpenAPI 3.1 Spec
        $this->getJson('/api/v1/openapi.json')
            ->assertOk()
            ->assertJsonPath('openapi', '3.1.0')
            ->assertJsonPath('info.title', 'ErpQu Composable ERP API');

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
        $directorId = (string) Str::uuid7();
        $staffId = (string) Str::uuid7();
        $slug = 'p2-platform-' . str_replace('-', '', $tenantId);
        $passHash = password_hash('ErpQuP2#2026', PASSWORD_BCRYPT);

        $adminDb = DB::connection('migrator_admin');
        $adminDb->insert("INSERT INTO kernel.tenants (id, slug, name) VALUES (?::uuid, ?, 'PT P2 Platform Complete')", [$tenantId, $slug]);
        $adminDb->insert("INSERT INTO kernel.companies (id, tenant_id, code, legal_name, is_pkp, costing_method) VALUES (?::uuid, ?::uuid, 'P201', 'PT P2 Platform Complete', TRUE, 'MOVING_AVG')", [$companyId, $tenantId]);
        $adminDb->insert("INSERT INTO kernel.branches (id, tenant_id, company_id, code, name, branch_type) VALUES (?::uuid, ?::uuid, ?::uuid, 'HO-SBY', 'Surabaya HQ', 'DISTRIBUTION_DEPO')", [$branchId, $tenantId, $companyId]);
        $adminDb->insert(
            "INSERT INTO kernel.users (id, tenant_id, email, full_name, password_hash) VALUES (?::uuid, ?::uuid, 'director@p2.id', 'Dewi Direktur', ?), (?::uuid, ?::uuid, 'staff@p2.id', 'Andi Staff', ?)",
            [$directorId, $tenantId, $passHash, $staffId, $tenantId, $passHash]
        );
        $adminDb->select('SELECT kernel.seed_indonesia_trading_preset(?::uuid, ?::uuid)', [$tenantId, $companyId]);

        $directorRole = $adminDb->selectOne("SELECT id FROM kernel.roles WHERE tenant_id = ?::uuid AND code = 'DIRECTOR'", [$tenantId]);
        $staffRole = $adminDb->selectOne("SELECT id FROM kernel.roles WHERE tenant_id = ?::uuid AND code = 'OPERATIONS_STAFF'", [$tenantId]);
        $adminDb->insert(
            'INSERT INTO kernel.user_role_scopes (tenant_id, user_id, role_id, company_id, branch_id) VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, NULL), (?::uuid, ?::uuid, ?::uuid, ?::uuid, NULL)',
            [$tenantId, $directorId, $directorRole->id, $companyId, $tenantId, $staffId, $staffRole->id, $companyId]
        );

        foreach (['sales', 'inventory', 'accounting', 'pos'] as $m) {
            $adminDb->insert(
                'INSERT INTO kernel.tenant_modules (tenant_id, company_id, module_code, is_enabled) VALUES (?::uuid, ?::uuid, ?, TRUE)',
                [$tenantId, $companyId, $m]
            );
        }

        $dirJwt = (string) $this->postJson('/api/v1/auth/login', [
            'tenant_id' => $tenantId,
            'email' => 'director@p2.id',
            'password' => 'ErpQuP2#2026',
        ])->assertOk()->json('access_token');

        $staffJwt = (string) $this->postJson('/api/v1/auth/login', [
            'tenant_id' => $tenantId,
            'email' => 'staff@p2.id',
            'password' => 'ErpQuP2#2026',
        ])->assertOk()->json('access_token');

        $dirHdr = ['Authorization' => "Bearer {$dirJwt}"];
        $staffHdr = ['Authorization' => "Bearer {$staffJwt}"];

        // 2. Enhanced Bootstrap returns companies, branches, UoMs, tax_groups
        $boot = $this->getJson('/api/v1/kernel/bootstrap', $dirHdr)->assertOk();
        $this->assertNotEmpty($boot->json('accessible_companies'));
        $this->assertNotEmpty($boot->json('uoms'));
        $this->assertNotEmpty($boot->json('tax_groups'));
        $uomPcsId = (string) collect($boot->json('uoms'))->firstWhere('code', 'PCS')['id'];

        $catId = DB::transaction(static function () use ($tenantId): string {
            DB::select('SELECT kernel.set_rls_context(?::uuid, NULL, NULL, NULL)', [$tenantId]);
            $id = (string) Str::uuid7();
            DB::insert("INSERT INTO master.item_categories (id, tenant_id, code, name) VALUES (?::uuid, ?::uuid, 'BEV', 'Minuman')", [$id, $tenantId]);

            return $id;
        });

        // 3. Create Item + Duplicate SKU returns HTTP 409 (`duplicate_resource`), and GET /master/items is paginated with tax_rate_pct
        $itemId = (string) $this->postJson('/api/v1/master/items', [
            'sku' => 'TEH-BOTOL-350',
            'name' => 'Teh Botol 350ml',
            'category_id' => $catId,
            'base_uom_id' => $uomPcsId,
            'base_barcode' => '8991002100011',
            'base_selling_price' => 5000,
            'tax_group_code' => 'PPN_11',
        ], $dirHdr)->assertCreated()->json('data.id');

        $this->postJson('/api/v1/master/items', [
            'sku' => 'TEH-BOTOL-350',
            'name' => 'Duplicate SKU',
            'category_id' => $catId,
            'base_uom_id' => $uomPcsId,
        ], $dirHdr)->assertStatus(409)->assertJsonPath('error', 'duplicate_resource');

        $itemsPage = $this->getJson('/api/v1/master/items?page=1&per_page=10&q=TEH', $staffHdr)
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.page', 1);
        $this->assertSame('11.0000', (string) $itemsPage->json('data.0.tax_rate_pct'));
        $this->assertNotEmpty($itemsPage->json('data.0.uom_conversions'));

        // 4. Studio Custom Fields CRUD + HTTP 422 enforcement on Sales Order
        $this->postJson('/api/v1/studio/custom-fields', [
            'target_doctype' => 'sales.order',
            'field_key' => 'sales_channel',
            'field_label' => 'Channel Penjualan',
            'field_type' => 'SELECT',
            'is_required' => true,
            'options_json' => ['choices' => ['GT', 'MT', 'ONLINE']],
        ], $dirHdr)->assertCreated();

        $custId = (string) $this->postJson('/api/v1/master/partners', [
            'code' => 'CST-P2',
            'name' => 'Minimarket P2',
            'is_customer' => true,
        ], $dirHdr)->assertCreated()->json('data.id');

        // Missing required custom field -> HTTP 422 `invalid_custom_field`
        $this->postJson('/api/v1/sales/orders', [
            'customer_id' => $custId,
            'order_date' => '2026-04-10',
            'lines' => [['item_id' => $itemId, 'uom_id' => $uomPcsId, 'qty' => 2, 'unit_price' => 5000]],
        ], $dirHdr)->assertStatus(422)->assertJsonPath('error', 'invalid_custom_field');

        // Valid custom field -> 201, and self-approval by creator -> HTTP 422 `sod_violation`!
        $soId = (string) $this->postJson('/api/v1/sales/orders', [
            'customer_id' => $custId,
            'order_date' => '2026-04-10',
            'custom_data' => ['sales_channel' => 'MT'],
            'lines' => [['item_id' => $itemId, 'uom_id' => $uomPcsId, 'qty' => 2, 'unit_price' => 5000]],
        ], $dirHdr)->assertCreated()->json('data.id');

        $this->postJson("/api/v1/sales/orders/{$soId}/approve", [], $dirHdr)
            ->assertStatus(422)
            ->assertJsonPath('error', 'sod_violation');

        // 5. Audit Logs API: RBAC blocks staff (403), Director gets paginated immutable audit trail!
        $this->getJson('/api/v1/kernel/audit-logs', $staffHdr)->assertStatus(403);

        $auditRes = $this->getJson('/api/v1/kernel/audit-logs?page=1&per_page=20', $dirHdr)->assertOk();
        $this->assertGreaterThanOrEqual(4, (int) $auditRes->json('meta.total'));
        $actions = collect($auditRes->json('data'))->pluck('action')->all();
        $this->assertContains('LOGIN', $actions);
        $this->assertContains('CREATED', $actions);

        // 6. Live Fail-Closed RLS Outbox Relay -> NATS JetStream!
        $whId = (string) $this->postJson('/api/v1/inventory/warehouses', [
            'code' => 'WH-P2',
            'name' => 'Gudang P2',
        ], $dirHdr)->assertCreated()->json('data.id');

        $grId = (string) $this->postJson('/api/v1/inventory/documents', [
            'doc_type' => 'GOODS_RECEIPT',
            'posting_date' => '2026-04-10',
            'target_warehouse_id' => $whId,
            'lines' => [['item_id' => $itemId, 'uom_id' => $uomPcsId, 'qty' => 10, 'unit_cost' => 3000]],
        ], $dirHdr)->assertCreated()->json('data.id');

        $this->postJson("/api/v1/inventory/documents/{$grId}/post", [], $dirHdr)
            ->assertOk()
            ->assertJsonPath('data.gl_posted', true);

        // Flush any remaining pending outbox rows synchronously (background worker may already have published them!)
        $relayRes = $this->postJson('/api/v1/kernel/outbox/relay', ['batch_size' => 50], $dirHdr)->assertOk();
        $this->assertSame(0, (int) $relayRes->json('data.failed'));
        $this->assertSame(0, (int) $relayRes->json('data.dlq'));

        // Verify ALL outbox events for this tenant are now PUBLISHED (zero PENDING stuck!)
        [$totalOutbox, $publishedOutbox] = DB::transaction(static function () use ($tenantId, $companyId): array {
            DB::select('SELECT kernel.set_rls_context(?::uuid, ?::uuid, NULL, NULL)', [$tenantId, $companyId]);
            $row = DB::selectOne(
                "SELECT COUNT(*) AS total, COUNT(*) FILTER (WHERE status = 'PUBLISHED' AND published_at IS NOT NULL) AS pub FROM kernel.outbox_events"
            );

            return [(int) $row->total, (int) $row->pub];
        });
        $this->assertGreaterThanOrEqual(2, $totalOutbox, 'Stock + GL posting must emit transactional outbox events');
        $this->assertSame($totalOutbox, $publishedOutbox, 'All outbox events must be delivered to NATS and marked PUBLISHED');
    }
}
