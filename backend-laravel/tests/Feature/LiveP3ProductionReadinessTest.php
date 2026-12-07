<?php

declare(strict_types=1);

namespace Tests\Feature;

use ErpQu\Platform\Kernel\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Live P3 Enterprise Production Readiness Verification Suite:
 *  1. End-to-End Request Correlation (`X-Request-Id` + `X-Response-Time-Ms`)
 *  2. Readiness Health (`/api/v1/health`) & Prometheus Metrics (`/api/v1/metrics` + Rust `/metrics`)
 *  3. FrankenPHP/Octane Worker Multi-Tenant State Isolation (alternating Tenant A <-> Tenant B in 1 PHP process)
 *  4. Database-Level Non-Overlapping Accounting Period Exclusion (`0930` `btree_gist`)
 *  5. Live Multi-Currency USD AR Invoice + FX Rate Payment + Credit Note -> Zero AR/GL Reconciliation Variance!
 */
final class LiveP3ProductionReadinessTest extends TestCase
{
    public function test_p3_observability_worker_isolation_non_overlapping_periods_and_multicurrency_fx(): void
    {
        // 1. Readiness Probe & Prometheus Metrics (Laravel + Both Rust Daemons)
        $traceId = 'erpqu-p3-trace-' . Str::uuid7();
        $health = $this->withHeaders(['X-Request-Id' => $traceId])
            ->getJson('/api/v1/health')
            ->assertStatus(200)
            ->assertHeader('X-Request-Id', $traceId)
            ->assertJsonPath('status', 'healthy')
            ->assertJsonPath('checks.postgres.status', 'ok')
            ->assertJsonPath('checks.redis.status', 'ok')
            ->assertJsonPath('checks.rust_engine_daemon.status', 'ok')
            ->assertJsonPath('checks.rust_pos_gateway.status', 'ok');

        $this->assertNotEmpty($health->headers->get('X-Response-Time-Ms'));

        $laravelMetrics = $this->get('/api/v1/metrics')->assertStatus(200);
        $this->assertStringContainsString('erpqu_dependency_up{component="postgres"} 1', (string) $laravelMetrics->getContent());
        $this->assertStringContainsString('erpqu_dependency_up{component="rust_engine_daemon"} 1', (string) $laravelMetrics->getContent());

        $engineMetrics = Http::timeout(3)->get(rtrim((string) config('erpqu.rust_engine.http_rpc_url'), '/') . '/metrics');
        $this->assertTrue($engineMetrics->successful());
        $this->assertStringContainsString('erpqu_engine_rpc_requests_total', $engineMetrics->body());

        $posMetrics = Http::timeout(3)->get(rtrim((string) config('erpqu.pos_gateway.url'), '/') . '/metrics');
        $this->assertTrue($posMetrics->successful());
        $this->assertStringContainsString('erpqu_pos_sync_batches_total', $posMetrics->body());

        // 2. Provision TWO completely separate tenants (Tenant A & Tenant B) to verify Worker State Isolation
        [$tenantA, $companyA, $jwtA] = $this->provisionTenant('P3A', 'PT Tenant Alpha');
        [$tenantB, $companyB, $jwtB] = $this->provisionTenant('P3B', 'PT Tenant Beta');

        // Create Customer in Tenant A
        $custAId = (string) $this->withToken($jwtA)
            ->postJson('/api/v1/master/partners', [
                'code' => 'CUST-ALPHA-USD',
                'name' => 'Alpha Overseas Customer',
                'is_customer' => true,
                'partner_group' => 'EXPORT',
                'credit_limit' => 500000000,
            ])
            ->assertStatus(201)
            ->json('data.id');

        // Worker Isolation Check: TenantContext MUST NOT remain bound after request completes!
        $this->assertFalse(app()->bound(TenantContext::class), 'TenantContext leaked after request A!');

        // Alternating request as Tenant B in the exact same PHP process must see ZERO of Tenant A's data
        $partnersB = $this->withToken($jwtB)
            ->getJson('/api/v1/master/partners?search=ALPHA')
            ->assertStatus(200)
            ->json('data');
        $this->assertCount(0, $partnersB, 'Fail-closed RLS & worker isolation must hide Tenant A partners from Tenant B');
        $this->assertFalse(app()->bound(TenantContext::class), 'TenantContext leaked after request B!');

        // 3. Verify Database-Level Non-Overlapping Accounting Period Exclusion Constraint (0930)
        $adminDb = $this->migratorConnection();
        $fyA = (string) $adminDb->selectOne(
            "SELECT id FROM accounting.fiscal_years WHERE company_id = ?::uuid AND year_code = 'FY2026'",
            [$companyA]
        )->id;

        $overlapBlocked = false;
        try {
            $adminDb->insert(
                <<<'SQL'
                INSERT INTO accounting.accounting_periods (
                    tenant_id, company_id, fiscal_year_id, period_code, start_date, end_date, period_status
                )
                VALUES (?::uuid, ?::uuid, ?::uuid, '2026-OVERLAP', '2026-06-15', '2026-07-15', 'OPEN')
                SQL,
                [$tenantA, $companyA, $fyA]
            );
        } catch (QueryException $e) {
            $overlapBlocked = str_contains($e->getMessage(), 'ex_accounting_periods_no_overlap');
        }
        $this->assertTrue($overlapBlocked, 'PostgreSQL btree_gist exclusion must reject overlapping fiscal periods');

        // 4. Multi-Currency USD AR Invoice (@15,500) + Payment (@16,000) -> Realized FX Gain Rp 50,000 + Zero AR/GL Variance!
        $usdInvId = (string) $this->withToken($jwtA)
            ->postJson('/api/v1/invoicing/invoices', [
                'invoice_direction' => 'AR_SALES',
                'invoice_kind' => 'INVOICE',
                'partner_id' => $custAId,
                'invoice_date' => '2026-08-01',
                'due_date' => '2026-08-31',
                'currency' => 'USD',
                'exchange_rate' => 15500,
                'lines' => [
                    ['description' => 'Export License USD', 'qty' => 1, 'unit_price' => 100, 'tax_rate_pct' => 0],
                ],
            ])
            ->assertStatus(201)
            ->json('data.id');

        $this->withToken($jwtA)
            ->postJson("/api/v1/invoicing/invoices/{$usdInvId}/post")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'POSTED')
            ->assertJsonPath('data.gl_posted', true);

        $this->withToken($jwtA)
            ->postJson('/api/v1/invoicing/payments', [
                'payment_type' => 'RECEIVE_AR',
                'partner_id' => $custAId,
                'payment_method' => 'BANK_TRANSFER',
                'payment_date' => '2026-08-15',
                'currency' => 'USD',
                'exchange_rate' => 16000,
                'amount' => 100,
                'allocations' => [
                    ['invoice_id' => $usdInvId, 'allocated_amount' => 100],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'POSTED');

        // Also post an IDR AR Credit Note to verify Credit Note + FX live Trial Balance parity
        $cnId = (string) $this->withToken($jwtA)
            ->postJson('/api/v1/invoicing/invoices', [
                'invoice_direction' => 'AR_SALES',
                'invoice_kind' => 'CREDIT_NOTE',
                'partner_id' => $custAId,
                'invoice_date' => '2026-08-16',
                'due_date' => '2026-08-16',
                'currency' => 'IDR',
                'exchange_rate' => 1,
                'lines' => [
                    ['description' => 'Rebate Credit Note', 'qty' => 1, 'unit_price' => 100000, 'tax_rate_pct' => 11],
                ],
            ])
            ->assertStatus(201)
            ->json('data.id');

        $this->withToken($jwtA)
            ->postJson("/api/v1/invoicing/invoices/{$cnId}/post")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'POSTED');

        // Verify Trial Balance is 100% balanced & Realized FX Gain (710100) has exact 50,000 Credit!
        $tb = $this->withToken($jwtA)
            ->getJson('/api/v1/accounting/reports/trial-balance?from_date=2026-08-01&to_date=2026-08-31')
            ->assertStatus(200)
            ->assertJsonPath('is_balanced', true)
            ->json();

        $fxAcc = collect($tb['accounts'])->firstWhere('account_code', '710100');
        $this->assertNotNull($fxAcc, 'Expected Realized FX account 710100 in Trial Balance');
        $this->assertSame('50000.0000', number_format((float) $fxAcc['total_credit'], 4, '.', ''));

        // Verify AR/AP Sub-Ledger vs GL Control Reconciliation is 100% ZERO variance!
        $this->withToken($jwtA)
            ->getJson('/api/v1/bridges/invoicing-accounting/reconciliation')
            ->assertStatus(200)
            ->assertJsonPath('is_reconciled', true)
            ->assertJsonPath('ar_variance', '0.0000')
            ->assertJsonPath('ap_variance', '0.0000');
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function provisionTenant(string $code, string $name): array
    {
        $adminDb = $this->migratorConnection();
        $tenantId = (string) Str::uuid7();
        $companyId = (string) Str::uuid7();
        $branchId = (string) Str::uuid7();
        $userId = (string) Str::uuid7();
        $email = strtolower($code) . '-' . substr(str_replace('-', '', $tenantId), -6) . '@erpqu.test';
        $hash = password_hash('P3SecurePass!', PASSWORD_BCRYPT);

        $adminDb->transaction(static function () use ($adminDb, $tenantId, $companyId, $branchId, $userId, $code, $name, $email, $hash): void {
            $adminDb->insert('INSERT INTO kernel.tenants (id, slug, name) VALUES (?::uuid, ?, ?)', [$tenantId, strtolower($code) . '-' . $tenantId, $name]);
            $adminDb->insert("INSERT INTO kernel.companies (id, tenant_id, code, legal_name, costing_method) VALUES (?::uuid, ?::uuid, ?, ?, 'MOVING_AVG')", [$companyId, $tenantId, $code, $name]);
            $adminDb->insert("INSERT INTO kernel.branches (id, tenant_id, company_id, code, name, branch_type) VALUES (?::uuid, ?::uuid, ?::uuid, 'HQ', 'Head Office', 'DISTRIBUTION_DEPO')", [$branchId, $tenantId, $companyId]);
            $adminDb->insert('INSERT INTO kernel.users (id, tenant_id, email, full_name, password_hash) VALUES (?::uuid, ?::uuid, ?, ?, ?)', [$userId, $tenantId, $email, "Admin {$code}", $hash]);
            $adminDb->select('SELECT kernel.seed_indonesia_trading_preset(?::uuid, ?::uuid)', [$tenantId, $companyId]);

            $roleId = (string) $adminDb->selectOne("SELECT id FROM kernel.roles WHERE tenant_id = ?::uuid AND code = 'TENANT_ADMIN'", [$tenantId])->id;
            $adminDb->insert('INSERT INTO kernel.user_role_scopes (tenant_id, user_id, role_id, company_id, branch_id) VALUES (?::uuid, ?::uuid, ?::uuid, NULL, NULL)', [$tenantId, $userId, $roleId]);

            foreach (['invoicing', 'accounting', 'inventory'] as $mod) {
                $adminDb->insert('INSERT INTO kernel.tenant_modules (tenant_id, company_id, module_code, is_enabled) VALUES (?::uuid, ?::uuid, ?, TRUE)', [$tenantId, $companyId, $mod]);
            }
        });

        $jwt = (string) $this->postJson('/api/v1/auth/login', [
            'tenant_id' => $tenantId,
            'email' => $email,
            'password' => 'P3SecurePass!',
        ])->assertStatus(200)->json('access_token');

        return [$tenantId, $companyId, $jwt];
    }

    private function migratorConnection(): \Illuminate\Database\ConnectionInterface
    {
        Config::set('database.connections.p3_migrator', array_merge(
            config('database.connections.pgsql'),
            [
                'username' => (string) config('erpqu.db_migrator.username', 'erpqu_migrator'),
                'password' => (string) config('erpqu.db_migrator.password', 'change_me_migrator_dev_only'),
            ]
        ));

        return DB::connection('p3_migrator');
    }
}
