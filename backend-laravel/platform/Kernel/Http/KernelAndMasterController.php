<?php

declare(strict_types=1);

namespace ErpQu\Platform\Kernel\Http;

use ErpQu\Platform\Kernel\AuditLogger;
use ErpQu\Platform\Kernel\AuthTokenService;
use ErpQu\Platform\Kernel\ModuleRegistry;
use ErpQu\Platform\Kernel\Pagination;
use ErpQu\Platform\Kernel\RbacService;
use ErpQu\Platform\Kernel\RustEngineClient;
use ErpQu\Platform\Kernel\TenantContext;
use ErpQu\Platform\Kernel\TenantDb;
use ErpQu\Platform\Master\PricingAndUomService;
use ErpQu\Platform\Studio\CustomFieldValidator;
use ErpQu\Platform\Studio\PrintTemplateEngine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Ring 0 Kernel & Unified Master Data REST Controller.
 * Powers Multi-Tenant Bootstrap, Live Module/Auto-Bridge Toggling, Unified Partners,
 * Multi-UoM Catalog + Barcodes, Wholesale Pricing Calculation, Studio Custom Fields,
 * Immutable Audit Trail Viewing, OpenAPI 3.1 Discovery, and Sandboxed Twig Print Previews.
 */
final class KernelAndMasterController
{
    /**
     * Public endpoint: `GET /api/v1/kernel/catalog`
     * Lists all available commercial modules and auto-bridges registered in the platform.
     */
    public function moduleCatalog(ModuleRegistry $registry): JsonResponse
    {
        return response()->json([
            'manifests' => array_values($registry->allManifests()),
        ]);
    }

    /**
     * Public endpoint: `GET /api/v1/openapi.json`
     * Exposes machine-readable OpenAPI 3.1 contract for ErpQu Dual-Engine APIs.
     */
    public function openApiSpec(ModuleRegistry $registry): JsonResponse
    {
        $modules = array_values(array_map(
            static fn (array $m): string => (string) ($m['id'] ?? ''),
            $registry->allManifests()
        ));

        return response()->json([
            'openapi' => '3.1.0',
            'info' => [
                'title' => 'ErpQu Composable ERP API',
                'version' => '2.0.0',
                'description' => 'Dual-Engine Modular Monolith (Laravel 12 + Rust Core Engines + PostgreSQL 17 Fail-Closed RLS).',
            ],
            'servers' => [['url' => '/api/v1']],
            'components' => [
                'securitySchemes' => [
                    'bearerAuth' => ['type' => 'http', 'scheme' => 'bearer', 'bearerFormat' => 'JWT'],
                ],
                'parameters' => [
                    'CompanyIdHeader' => ['name' => 'X-Company-Id', 'in' => 'header', 'required' => false, 'schema' => ['type' => 'string', 'format' => 'uuid']],
                    'BranchIdHeader' => ['name' => 'X-Branch-Id', 'in' => 'header', 'required' => false, 'schema' => ['type' => 'string', 'format' => 'uuid']],
                    'IdempotencyKeyHeader' => ['name' => 'Idempotency-Key', 'in' => 'header', 'required' => false, 'schema' => ['type' => 'string']],
                ],
                'schemas' => [
                    'DomainError' => [
                        'type' => 'object',
                        'required' => ['error', 'message'],
                        'properties' => [
                            'error' => ['type' => 'string'],
                            'message' => ['type' => 'string'],
                            'details' => ['type' => 'object'],
                        ],
                    ],
                    'PaginationMeta' => [
                        'type' => 'object',
                        'properties' => [
                            'page' => ['type' => 'integer'],
                            'per_page' => ['type' => 'integer'],
                            'total' => ['type' => 'integer'],
                            'last_page' => ['type' => 'integer'],
                        ],
                    ],
                ],
            ],
            'security' => [['bearerAuth' => []]],
            'x-erpqu-registered-modules' => $modules,
            'paths' => [
                '/health' => ['get' => ['summary' => 'Readiness probe (PostgreSQL, Redis, Rust Engine & POS Gateway)', 'security' => []]],
                '/metrics' => ['get' => ['summary' => 'Prometheus exposition metrics (0.0.4)', 'security' => []]],
                '/auth/login' => ['post' => ['summary' => 'Authenticate user & issue scoped JWT', 'security' => []]],
                '/kernel/catalog' => ['get' => ['summary' => 'List commercial modules & auto-bridges', 'security' => []]],
                '/kernel/bootstrap' => ['get' => ['summary' => 'Fetch active company, branches, RBAC, modules, UoMs, tax groups & custom fields']],
                '/kernel/modules/toggle' => ['post' => ['summary' => 'Activate/deactivate commercial module & optional Rust GL backfill']],
                '/kernel/audit-logs' => ['get' => ['summary' => 'Paginated immutable audit trail (`kernel.audit_logs`)']],
                '/master/partners' => ['get' => ['summary' => 'List partners (paginated)'], 'post' => ['summary' => 'Create business partner']],
                '/master/items' => ['get' => ['summary' => 'List items with Multi-UoM conversions & tax rates (paginated)'], 'post' => ['summary' => 'Create item with UoM conversions']],
                '/master/items/barcode/{barcode}' => ['get' => ['summary' => 'Resolve barcode to exact item, UoM & tax rate']],
                '/master/pricing/quote-line' => ['post' => ['summary' => 'Calculate cascading wholesale discounts & VAT']],
                '/studio/custom-fields' => ['get' => ['summary' => 'List custom field definitions'], 'post' => ['summary' => 'Create Clean-Core JSONB custom field']],
                '/studio/print-preview' => ['post' => ['summary' => 'Render Sandboxed Twig HTML print template']],
                '/sales/orders' => ['get' => ['summary' => 'List Sales Orders (paginated)'], 'post' => ['summary' => 'Create Sales Order']],
                '/sales/orders/{id}/approve' => ['post' => ['summary' => 'Approve Sales Order (SoD, Credit Limit & Rust ATP)']],
                '/procurement/purchase-orders' => ['get' => ['summary' => 'List Purchase Orders (paginated)'], 'post' => ['summary' => 'Create Purchase Order']],
                '/procurement/purchase-orders/{id}/approve' => ['post' => ['summary' => 'Approve Purchase Order (Maker-Checker SoD)']],
                '/procurement/landed-costs' => ['post' => ['summary' => 'Create & atomically post Landed Cost Voucher via Rust']],
                '/inventory/warehouses' => ['get' => ['summary' => 'List warehouses'], 'post' => ['summary' => 'Create warehouse']],
                '/inventory/balances' => ['get' => ['summary' => 'List ATP stock balances (paginated)']],
                '/inventory/ledger' => ['get' => ['summary' => 'List append-only Stock Ledger Entries (paginated)']],
                '/inventory/documents' => ['get' => ['summary' => 'List stock documents (paginated)'], 'post' => ['summary' => 'Create stock document']],
                '/inventory/documents/{id}/post' => ['post' => ['summary' => 'Atomically post Stock Document & Perpetual GL via Rust']],
                '/inventory/documents/{id}/reverse' => ['post' => ['summary' => 'Atomically reverse Stock Document & restore FIFO layers via Rust']],
                '/invoicing/invoices' => ['get' => ['summary' => 'List AR/AP Invoices & Credit Notes (paginated)'], 'post' => ['summary' => 'Create Draft Invoice / Credit Note']],
                '/invoicing/invoices/{id}/post' => ['post' => ['summary' => 'Atomically post Invoice & GL via Rust (3-Way Match gated)']],
                '/invoicing/payments' => ['post' => ['summary' => 'Create & atomically post AR/AP Payment Allocation & GL via Rust']],
                '/invoicing/aging' => ['get' => ['summary' => 'AR/AP Aging Report']],
                '/accounting/coa' => ['get' => ['summary' => 'List Chart of Accounts (paginated)'], 'post' => ['summary' => 'Create COA account']],
                '/accounting/determination-rules' => ['get' => ['summary' => 'List SAP Account Determination Matrix rules'], 'post' => ['summary' => 'Create determination rule']],
                '/accounting/journals' => ['post' => ['summary' => 'Create & atomically post double-entry Journal Voucher via Rust']],
                '/accounting/reports/trial-balance' => ['get' => ['summary' => 'Real-time Trial Balance']],
                '/pos/terminals' => ['get' => ['summary' => 'List POS terminals'], 'post' => ['summary' => 'Create POS terminal']],
                '/pos/shifts' => ['get' => ['summary' => 'List POS shifts (paginated)']],
                '/pos/shifts/open' => ['post' => ['summary' => 'Open cashier shift']],
                '/pos/shifts/{id}/summary' => ['get' => ['summary' => 'Get live shift sales & refund summary']],
                '/pos/shifts/{id}/settle' => ['post' => ['summary' => 'Settle shift with cash-only drawer variance & multi-tender invoicing']],
                '/pos/sync-offline-batch' => ['post' => ['summary' => 'Forward offline receipt batch to Rust pos-sync-gateway']],
                '/bridges/inventory-accounting/reconciliation' => ['get' => ['summary' => 'Inventory Sub-Ledger vs GL Asset Reconciliation']],
                '/bridges/invoicing-accounting/reconciliation' => ['get' => ['summary' => 'AR/AP Sub-Ledger vs GL Control Account Reconciliation']],
            ],
        ]);
    }

    /**
     * `POST /api/v1/auth/login`
     * Authenticates a user under their Tenant RLS context, validates RBAC company/branch scope,
     * and issues a signed JWT.
     */
    public function login(
        Request $request,
        AuthTokenService $tokens,
        ModuleRegistry $registry,
        RbacService $rbac,
    ): JsonResponse {
        $validated = $request->validate([
            'tenant_id' => ['required', 'uuid'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'company_id' => ['nullable', 'uuid'],
            'branch_id' => ['nullable', 'uuid'],
        ]);

        $tenantId = (string) $validated['tenant_id'];

        return TenantDb::transactionForRawContext(
            $tenantId,
            isset($validated['company_id']) ? (string) $validated['company_id'] : null,
            isset($validated['branch_id']) ? (string) $validated['branch_id'] : null,
            null,
            function () use ($validated, $tenantId, $tokens, $registry, $rbac): JsonResponse {
                $user = DB::selectOne(
                    'SELECT id, email, full_name, password_hash, is_active FROM kernel.users WHERE tenant_id = ?::uuid AND email = ?',
                    [$tenantId, $validated['email']]
                );

                if ($user === null || !(bool) $user->is_active || !password_verify((string) $validated['password'], (string) $user->password_hash)) {
                    return response()->json(['error' => 'invalid_credentials', 'message' => 'Invalid email or password.'], 401);
                }

                $scope = $rbac->resolveLoginScope(
                    tenantId: $tenantId,
                    userId: (string) $user->id,
                    requestedCompanyId: isset($validated['company_id']) ? (string) $validated['company_id'] : null,
                    requestedBranchId: isset($validated['branch_id']) ? (string) $validated['branch_id'] : null,
                );

                $companyId = $scope['company_id'];
                $branchId = $scope['branch_id'];

                $modRows = DB::select(
                    <<<'SQL'
                    SELECT DISTINCT module_code
                    FROM kernel.tenant_modules
                    WHERE tenant_id = ?::uuid
                      AND (company_id IS NULL OR company_id = ?::uuid)
                      AND is_enabled = TRUE
                      AND (expires_at IS NULL OR expires_at > NOW())
                    SQL,
                    [$tenantId, $companyId]
                );
                /** @var list<string> $licensed */
                $licensed = array_map(static fn (object $r): string => (string) $r->module_code, $modRows);
                $effective = $registry->resolveEffectiveModulesForTenant($licensed);

                DB::update(
                    'UPDATE kernel.users SET last_login_at = NOW() WHERE tenant_id = ?::uuid AND id = ?::uuid',
                    [$tenantId, $user->id]
                );

                DB::insert(
                    <<<'SQL'
                    INSERT INTO kernel.audit_logs (tenant_id, company_id, actor_user_id, action, doctype, document_id, diff_json)
                    VALUES (?::uuid, ?::uuid, ?::uuid, 'LOGIN', 'kernel.user', ?::uuid, ?::jsonb)
                    SQL,
                    [
                        $tenantId,
                        $companyId,
                        $user->id,
                        $user->id,
                        json_encode(['email' => $user->email, 'branch_id' => $branchId, 'roles' => $scope['roles']], JSON_THROW_ON_ERROR),
                    ]
                );

                $jwt = $tokens->issueToken($tenantId, $companyId, $branchId, (string) $user->id, [
                    'email' => $user->email,
                    'name' => $user->full_name,
                ]);

                return response()->json([
                    'access_token' => $jwt,
                    'token_type' => 'Bearer',
                    'user' => [
                        'id' => $user->id,
                        'email' => $user->email,
                        'full_name' => $user->full_name,
                        'roles' => $scope['roles'],
                    ],
                    'context' => [
                        'tenant_id' => $tenantId,
                        'company_id' => $companyId,
                        'branch_id' => $branchId,
                        'licensed_modules' => $licensed,
                        'effective_modules_and_bridges' => $effective,
                    ],
                ]);
            }
        );
    }

    /**
     * `GET /api/v1/kernel/bootstrap`
     * Dynamic UI payload for React 19 Web Admin & POS: returns company, accessible companies,
     * branches, active commercial modules, Auto-Bridges, RBAC roles/permissions, UoMs,
     * tax groups, item categories, and custom JSONB field schemas.
     */
    public function bootstrap(TenantContext $ctx): JsonResponse
    {
        return TenantDb::transaction($ctx, static function () use ($ctx): JsonResponse {
            $company = DB::selectOne('SELECT id, code, legal_name, base_currency, costing_method, is_pkp FROM kernel.companies WHERE id = ?::uuid', [$ctx->companyId]);
            $branches = DB::select('SELECT id, code, name, branch_type FROM kernel.branches WHERE company_id = ?::uuid AND is_active = TRUE ORDER BY code', [$ctx->companyId]);
            $customFields = DB::select('SELECT id, target_doctype, field_key, field_label, field_type, is_required, default_value, options_json, sort_order FROM kernel.custom_field_definitions ORDER BY target_doctype, sort_order');

            // Accessible companies for Company Switcher UI (strictly scoped by RBAC)
            $hasGlobalScope = DB::selectOne(
                'SELECT 1 AS ok FROM kernel.user_role_scopes WHERE tenant_id = ?::uuid AND user_id = ?::uuid AND company_id IS NULL LIMIT 1',
                [$ctx->tenantId, $ctx->actorUserId]
            );
            $accessibleCompanies = $hasGlobalScope !== null
                ? DB::select('SELECT id, code, legal_name, base_currency, costing_method FROM kernel.companies WHERE tenant_id = ?::uuid AND is_active = TRUE ORDER BY code', [$ctx->tenantId])
                : DB::select(
                    <<<'SQL'
                    SELECT DISTINCT c.id, c.code, c.legal_name, c.base_currency, c.costing_method
                    FROM kernel.companies c
                    JOIN kernel.user_role_scopes urs ON urs.company_id = c.id AND urs.tenant_id = c.tenant_id
                    WHERE c.tenant_id = ?::uuid AND urs.user_id = ?::uuid AND c.is_active = TRUE
                    ORDER BY c.code
                    SQL,
                    [$ctx->tenantId, $ctx->actorUserId]
                );

            $uoms = DB::select('SELECT id, code, name, precision FROM master.uoms ORDER BY code');
            $taxGroups = DB::select('SELECT id, code, name, rate_pct, is_withholding FROM master.tax_groups WHERE is_active = TRUE ORDER BY code');
            $categories = DB::select('SELECT id, code, name FROM master.item_categories ORDER BY code');

            return response()->json([
                'tenant_id' => $ctx->tenantId,
                'company' => $company,
                'accessible_companies' => $accessibleCompanies,
                'active_branch_id' => $ctx->branchId,
                'branches' => $branches,
                'roles' => $ctx->roles,
                'permissions' => $ctx->permissions,
                'effective_modules_and_bridges' => $ctx->effectiveModules,
                'custom_fields' => $customFields,
                'uoms' => $uoms,
                'tax_groups' => $taxGroups,
                'item_categories' => $categories,
            ]);
        });
    }

    /**
     * `GET /api/v1/kernel/audit-logs`
     * Paginated viewer for immutable `kernel.audit_logs`.
     */
    public function listAuditLogs(Request $request, TenantContext $ctx): JsonResponse
    {
        $pg = Pagination::fromRequest($request, 50, 200);
        $doctype = trim((string) $request->query('doctype', ''));
        $action = trim((string) $request->query('action', ''));
        $documentId = trim((string) $request->query('document_id', ''));

        [$rows, $total] = TenantDb::transaction($ctx, static function () use ($ctx, $pg, $doctype, $action, $documentId): array {
            $where = 'WHERE a.company_id = ?::uuid';
            $params = [$ctx->companyId];

            if ($doctype !== '') {
                $where .= ' AND a.doctype = ?';
                $params[] = $doctype;
            }
            if ($action !== '') {
                $where .= ' AND a.action = ?';
                $params[] = $action;
            }
            if ($documentId !== '') {
                $where .= ' AND a.document_id = ?::uuid';
                $params[] = $documentId;
            }

            $countRow = DB::selectOne("SELECT COUNT(*) AS cnt FROM kernel.audit_logs a {$where}", $params);
            $total = (int) ($countRow->cnt ?? 0);

            $rows = DB::select(
                <<<SQL
                SELECT
                    a.id, a.action, a.doctype, a.document_id, a.actor_user_id,
                    u.email AS actor_email, u.full_name AS actor_name,
                    a.diff_json, a.created_at
                FROM kernel.audit_logs a
                LEFT JOIN kernel.users u ON u.id = a.actor_user_id
                {$where}
                ORDER BY a.created_at DESC
                LIMIT ? OFFSET ?
                SQL,
                array_merge($params, [$pg['per_page'], $pg['offset']])
            );

            return [$rows, $total];
        });

        return response()->json([
            'data' => $rows,
            'meta' => Pagination::meta($pg['page'], $pg['per_page'], $total),
        ]);
    }

    /**
     * `POST /api/v1/kernel/outbox/relay`
     * Synchronously flushes pending tenant-scoped `kernel.outbox_events` to NATS JetStream via Rust Engine.
     */
    public function relayOutbox(Request $request, TenantContext $ctx, RustEngineClient $rustEngine): JsonResponse
    {
        $batchSize = max(1, min(200, (int) $request->input('batch_size', 50)));
        $summary = $rustEngine->relayOutbox($ctx, $batchSize);

        return response()->json(['data' => $summary]);
    }

    /**
     * `POST /api/v1/kernel/modules/toggle`
     * Activates or deactivates a commercial module (`sales`, `pos`, `inventory`, `invoicing`, `procurement`, `accounting`)
     * and optionally runs the Rust Historical GL Backfill when upgrading to `accounting`!
     */
    public function toggleModule(
        Request $request,
        TenantContext $ctx,
        ModuleRegistry $registry,
        RustEngineClient $rustEngine,
    ): JsonResponse {
        $data = $request->validate([
            'module_code' => ['required', 'string'],
            'is_enabled' => ['required', 'boolean'],
            'backfill_invoicing_from' => ['nullable', 'date_format:Y-m-d'],
            'backfill_invoicing_to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        [$licensed, $effective] = TenantDb::transaction($ctx, static function () use ($data, $ctx, $registry): array {
            DB::statement(
                <<<'SQL'
                INSERT INTO kernel.tenant_modules (tenant_id, company_id, module_code, is_enabled, activated_at)
                VALUES (?::uuid, ?::uuid, ?, ?, NOW())
                ON CONFLICT (tenant_id, company_id, module_code)
                DO UPDATE SET is_enabled = EXCLUDED.is_enabled, activated_at = NOW()
                SQL,
                [$ctx->tenantId, $ctx->companyId, $data['module_code'], $data['is_enabled']]
            );

            $rows = DB::select(
                <<<'SQL'
                SELECT DISTINCT module_code
                FROM kernel.tenant_modules
                WHERE tenant_id = ?::uuid
                  AND (company_id IS NULL OR company_id = ?::uuid)
                  AND is_enabled = TRUE
                  AND (expires_at IS NULL OR expires_at > NOW())
                SQL,
                [$ctx->tenantId, $ctx->companyId]
            );
            /** @var list<string> $licensed */
            $licensed = array_map(static fn (object $r): string => (string) $r->module_code, $rows);
            $effective = $registry->resolveEffectiveModulesForTenant($licensed);

            AuditLogger::recordInTx($ctx, $data['is_enabled'] ? 'MODULE_ENABLED' : 'MODULE_DISABLED', 'kernel.tenant_module', $ctx->companyId, [
                'module_code' => $data['module_code'],
                'is_enabled' => (bool) $data['is_enabled'],
            ]);

            return [$licensed, $effective];
        });

        $backfillResult = null;
        if (
            $data['module_code'] === 'accounting'
            && $data['is_enabled'] === true
            && !empty($data['backfill_invoicing_from'])
            && !empty($data['backfill_invoicing_to'])
        ) {
            $backfillResult = $rustEngine->backfillInvoicingHistory(
                $ctx,
                (string) $data['backfill_invoicing_from'],
                (string) $data['backfill_invoicing_to'],
                false
            );
        }

        return response()->json([
            'licensed_modules' => $licensed,
            'effective_modules_and_bridges' => $effective,
            'backfill_result' => $backfillResult,
        ]);
    }

    /**
     * `GET /api/v1/master/partners`
     */
    public function listPartners(Request $request, TenantContext $ctx): JsonResponse
    {
        $role = $request->query('role'); // 'customer' | 'vendor' | null
        $pg = Pagination::fromRequest($request, 100, 200);

        [$rows, $total] = TenantDb::transaction($ctx, static function () use ($role, $pg): array {
            $where = 'WHERE is_active = TRUE';
            $params = [];
            if ($role === 'customer') {
                $where .= ' AND is_customer = TRUE';
            } elseif ($role === 'vendor') {
                $where .= ' AND is_vendor = TRUE';
            }
            if ($pg['search'] !== '') {
                $where .= ' AND (code ILIKE ? OR name ILIKE ?)';
                $like = '%' . $pg['search'] . '%';
                $params[] = $like;
                $params[] = $like;
            }

            $countRow = DB::selectOne("SELECT COUNT(*) AS cnt FROM master.partners {$where}", $params);
            $total = (int) ($countRow->cnt ?? 0);

            $rows = DB::select(
                "SELECT id, code, name, is_customer, is_vendor, partner_group, tax_id_npwp, payment_term_days, credit_limit, custom_data FROM master.partners {$where} ORDER BY code ASC LIMIT ? OFFSET ?",
                array_merge($params, [$pg['per_page'], $pg['offset']])
            );

            return [$rows, $total];
        });

        return response()->json([
            'data' => $rows,
            'meta' => Pagination::meta($pg['page'], $pg['per_page'], $total),
        ]);
    }

    /**
     * `POST /api/v1/master/partners`
     */
    public function createPartner(Request $request, TenantContext $ctx, CustomFieldValidator $cfValidator): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40'],
            'name' => ['required', 'string', 'max:200'],
            'is_customer' => ['boolean'],
            'is_vendor' => ['boolean'],
            'partner_group' => ['nullable', 'string', 'max:50'],
            'tax_id_npwp' => ['nullable', 'string', 'max:32'],
            'payment_term_days' => ['nullable', 'integer', 'min:0'],
            'credit_limit' => ['nullable', 'numeric', 'min:0'],
            'custom_data' => ['nullable', 'array'],
        ]);

        return TenantDb::transaction($ctx, static function () use ($data, $ctx, $cfValidator): JsonResponse {
            $customJson = json_encode(
                $cfValidator->validateAndNormalize('master.partner', $data['custom_data'] ?? []),
                JSON_THROW_ON_ERROR
            );

            $row = DB::selectOne(
                <<<'SQL'
                INSERT INTO master.partners (
                    tenant_id, code, name, is_customer, is_vendor, partner_group,
                    tax_id_npwp, payment_term_days, credit_limit, custom_data
                )
                VALUES (?::uuid, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb)
                RETURNING id, code, name, is_customer, is_vendor, partner_group
                SQL,
                [
                    $ctx->tenantId,
                    $data['code'],
                    $data['name'],
                    $data['is_customer'] ?? false,
                    $data['is_vendor'] ?? false,
                    $data['partner_group'] ?? 'GENERAL',
                    $data['tax_id_npwp'] ?? null,
                    $data['payment_term_days'] ?? 0,
                    $data['credit_limit'] ?? 0,
                    $customJson,
                ]
            );

            AuditLogger::recordInTx($ctx, 'CREATED', 'master.partner', (string) $row->id, [
                'code' => $row->code,
                'name' => $row->name,
            ]);

            return response()->json(['data' => $row], 201);
        });
    }

    /**
     * `GET /api/v1/master/items`
     * Lists items with base UoM, dynamic tax rate, and Multi-UoM conversions/barcodes (paginated).
     * Used by Web Admin forms and POS Offline-First IndexedDB catalog sync.
     */
    public function listItems(Request $request, TenantContext $ctx): JsonResponse
    {
        $pg = Pagination::fromRequest($request, 100, 500);
        $itemType = trim((string) $request->query('item_type', ''));

        [$rows, $total] = TenantDb::transaction($ctx, static function () use ($pg, $itemType): array {
            $where = 'WHERE i.is_active = TRUE';
            $params = [];

            if ($itemType !== '') {
                $where .= ' AND i.item_type = ?';
                $params[] = $itemType;
            }
            if ($pg['search'] !== '') {
                $where .= ' AND (i.sku ILIKE ? OR i.name ILIKE ?)';
                $like = '%' . $pg['search'] . '%';
                $params[] = $like;
                $params[] = $like;
            }

            $countRow = DB::selectOne("SELECT COUNT(*) AS cnt FROM master.items i {$where}", $params);
            $total = (int) ($countRow->cnt ?? 0);

            $rows = DB::select(
                <<<SQL
                SELECT
                    i.id, i.sku, i.name, i.item_type, i.category_id, cat.code AS category_code, cat.name AS category_name,
                    i.base_uom_id, u.code AS base_uom_code,
                    i.standard_cost, i.base_selling_price, i.tax_group_code,
                    COALESCE(t.rate_pct, 0) AS tax_rate_pct,
                    i.track_batch, i.track_serial, i.custom_data,
                    COALESCE((
                        SELECT json_agg(json_build_object(
                            'uom_id', c.uom_id,
                            'uom_code', cu.code,
                            'conversion_factor', c.conversion_factor,
                            'barcode', c.barcode
                        ) ORDER BY c.conversion_factor ASC)
                        FROM master.item_uom_conversions c
                        JOIN master.uoms cu ON cu.id = c.uom_id
                        WHERE c.item_id = i.id
                    ), '[]'::json) AS uom_conversions
                FROM master.items i
                JOIN master.item_categories cat ON cat.id = i.category_id
                JOIN master.uoms u ON u.id = i.base_uom_id
                LEFT JOIN master.tax_groups t ON t.tenant_id = i.tenant_id AND t.code = i.tax_group_code
                {$where}
                ORDER BY i.sku ASC
                LIMIT ? OFFSET ?
                SQL,
                array_merge($params, [$pg['per_page'], $pg['offset']])
            );

            foreach ($rows as $row) {
                if (is_string($row->uom_conversions)) {
                    $row->uom_conversions = json_decode($row->uom_conversions, true) ?: [];
                }
            }

            return [$rows, $total];
        });

        return response()->json([
            'data' => $rows,
            'meta' => Pagination::meta($pg['page'], $pg['per_page'], $total),
        ]);
    }

    /**
     * `POST /api/v1/master/items`
     * Creates an Item along with its Multi-UoM conversions & per-UoM barcodes atomically.
     */
    public function createItem(Request $request, TenantContext $ctx, CustomFieldValidator $cfValidator): JsonResponse
    {
        $data = $request->validate([
            'sku' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:250'],
            'category_id' => ['required', 'uuid'],
            'item_type' => ['nullable', 'in:STOCK,SERVICE,NON_STOCK_EXPENSE,BUNDLE'],
            'base_uom_id' => ['required', 'uuid'],
            'base_barcode' => ['nullable', 'string', 'max:64'],
            'standard_cost' => ['nullable', 'numeric', 'min:0'],
            'base_selling_price' => ['nullable', 'numeric', 'min:0'],
            'tax_group_code' => ['nullable', 'string', 'max:30'],
            'track_batch' => ['boolean'],
            'track_serial' => ['boolean'],
            'custom_data' => ['nullable', 'array'],
            'uom_conversions' => ['nullable', 'array'],
            'uom_conversions.*.uom_id' => ['required', 'uuid'],
            'uom_conversions.*.conversion_factor' => ['required', 'numeric', 'gt:0'],
            'uom_conversions.*.barcode' => ['nullable', 'string', 'max:64'],
        ]);

        return TenantDb::transaction($ctx, static function () use ($data, $ctx, $cfValidator): JsonResponse {
            $customJson = json_encode(
                $cfValidator->validateAndNormalize('master.item', $data['custom_data'] ?? []),
                JSON_THROW_ON_ERROR
            );

            $item = DB::selectOne(
                <<<'SQL'
                INSERT INTO master.items (
                    tenant_id, sku, name, category_id, item_type, base_uom_id,
                    track_batch, track_serial, standard_cost, base_selling_price, tax_group_code, custom_data
                )
                VALUES (?::uuid, ?, ?, ?::uuid, ?, ?::uuid, ?, ?, ?, ?, ?, ?::jsonb)
                RETURNING id, sku, name, base_uom_id
                SQL,
                [
                    $ctx->tenantId,
                    $data['sku'],
                    $data['name'],
                    $data['category_id'],
                    $data['item_type'] ?? 'STOCK',
                    $data['base_uom_id'],
                    $data['track_batch'] ?? false,
                    $data['track_serial'] ?? false,
                    $data['standard_cost'] ?? 0,
                    $data['base_selling_price'] ?? 0,
                    $data['tax_group_code'] ?? 'PPN_11',
                    $customJson,
                ]
            );

            // Always register 1:1 Base UoM conversion entry for unified barcode scanning
            DB::statement(
                <<<'SQL'
                INSERT INTO master.item_uom_conversions (tenant_id, item_id, uom_id, conversion_factor, barcode, is_default_sales)
                VALUES (?::uuid, ?::uuid, ?::uuid, 1, ?, TRUE)
                ON CONFLICT (item_id, uom_id) DO NOTHING
                SQL,
                [$ctx->tenantId, $item->id, $data['base_uom_id'], $data['base_barcode'] ?? null]
            );

            foreach (($data['uom_conversions'] ?? []) as $conv) {
                DB::statement(
                    <<<'SQL'
                    INSERT INTO master.item_uom_conversions (tenant_id, item_id, uom_id, conversion_factor, barcode)
                    VALUES (?::uuid, ?::uuid, ?::uuid, ?, ?)
                    ON CONFLICT (item_id, uom_id)
                    DO UPDATE SET conversion_factor = EXCLUDED.conversion_factor, barcode = EXCLUDED.barcode
                    SQL,
                    [$ctx->tenantId, $item->id, $conv['uom_id'], $conv['conversion_factor'], $conv['barcode'] ?? null]
                );
            }

            AuditLogger::recordInTx($ctx, 'CREATED', 'master.item', (string) $item->id, [
                'sku' => $item->sku,
                'name' => $item->name,
            ]);

            return response()->json(['data' => $item], 201);
        });
    }

    /**
     * `GET /api/v1/master/items/barcode/{barcode}`
     */
    public function scanBarcode(string $barcode, TenantContext $ctx, PricingAndUomService $pricingService): JsonResponse
    {
        $resolved = TenantDb::transaction($ctx, static fn (): ?array => $pricingService->resolveByBarcode($barcode));
        if ($resolved === null) {
            return response()->json(['error' => 'barcode_not_found', 'barcode' => $barcode], 404);
        }

        return response()->json(['data' => $resolved]);
    }

    /**
     * `POST /api/v1/master/pricing/quote-line`
     */
    public function quoteCommercialLine(Request $request, TenantContext $ctx, PricingAndUomService $pricing): JsonResponse
    {
        $data = $request->validate([
            'item_id' => ['required', 'uuid'],
            'uom_id' => ['required', 'uuid'],
            'qty' => ['required', 'numeric', 'gt:0'],
            'price_list_id' => ['nullable', 'uuid'],
            'partner_group' => ['nullable', 'string'],
            'override_unit_price' => ['nullable', 'numeric', 'min:0'],
            'override_disc_1_pct' => ['nullable', 'numeric', 'between:0,100'],
            'override_disc_2_pct' => ['nullable', 'numeric', 'between:0,100'],
            'override_disc_amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        $quote = TenantDb::transaction($ctx, static fn (): array => $pricing->calculateCommercialLine(
            itemId: (string) $data['item_id'],
            uomId: (string) $data['uom_id'],
            qtyStr: (string) $data['qty'],
            priceListId: isset($data['price_list_id']) ? (string) $data['price_list_id'] : null,
            branchId: $ctx->branchId,
            partnerGroup: isset($data['partner_group']) ? (string) $data['partner_group'] : null,
            overrideUnitPrice: isset($data['override_unit_price']) ? (string) $data['override_unit_price'] : null,
            overrideDisc1Pct: isset($data['override_disc_1_pct']) ? (string) $data['override_disc_1_pct'] : null,
            overrideDisc2Pct: isset($data['override_disc_2_pct']) ? (string) $data['override_disc_2_pct'] : null,
            overrideDiscAmount: isset($data['override_disc_amount']) ? (string) $data['override_disc_amount'] : '0',
        ));

        return response()->json(['data' => $quote]);
    }

    /**
     * `GET /api/v1/studio/custom-fields`
     */
    public function listCustomFields(Request $request, TenantContext $ctx): JsonResponse
    {
        $doctype = trim((string) $request->query('target_doctype', ''));

        $rows = TenantDb::transaction($ctx, static function () use ($doctype): array {
            if ($doctype !== '') {
                return DB::select(
                    'SELECT id, target_doctype, field_key, field_label, field_type, is_required, default_value, options_json, sort_order FROM kernel.custom_field_definitions WHERE target_doctype = ? ORDER BY sort_order ASC',
                    [$doctype]
                );
            }

            return DB::select(
                'SELECT id, target_doctype, field_key, field_label, field_type, is_required, default_value, options_json, sort_order FROM kernel.custom_field_definitions ORDER BY target_doctype ASC, sort_order ASC'
            );
        });

        return response()->json(['data' => $rows]);
    }

    /**
     * `POST /api/v1/studio/custom-fields`
     */
    public function createCustomField(Request $request, TenantContext $ctx): JsonResponse
    {
        $data = $request->validate([
            'target_doctype' => ['required', 'string', 'max:64'],
            'field_key' => ['required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_]*$/'],
            'field_label' => ['required', 'string', 'max:120'],
            'field_type' => ['required', 'in:TEXT,NUMBER,DECIMAL,DATE,DATETIME,BOOLEAN,SELECT'],
            'is_required' => ['boolean'],
            'default_value' => ['nullable', 'string', 'max:250'],
            'options_json' => ['nullable', 'array'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ]);

        $row = TenantDb::transaction($ctx, static function () use ($data, $ctx): object {
            $inserted = DB::selectOne(
                <<<'SQL'
                INSERT INTO kernel.custom_field_definitions (
                    tenant_id, target_doctype, field_key, field_label, field_type,
                    is_required, default_value, options_json, sort_order
                )
                VALUES (?::uuid, ?, ?, ?, ?, ?, ?, ?::jsonb, ?)
                RETURNING id, target_doctype, field_key, field_label, field_type, is_required, default_value, options_json, sort_order
                SQL,
                [
                    $ctx->tenantId,
                    $data['target_doctype'],
                    $data['field_key'],
                    $data['field_label'],
                    $data['field_type'],
                    $data['is_required'] ?? false,
                    $data['default_value'] ?? null,
                    json_encode($data['options_json'] ?? [], JSON_THROW_ON_ERROR),
                    $data['sort_order'] ?? 0,
                ]
            );

            AuditLogger::recordInTx($ctx, 'CREATED', 'studio.custom_field', (string) $inserted->id, [
                'target_doctype' => $inserted->target_doctype,
                'field_key' => $inserted->field_key,
            ]);

            return $inserted;
        });

        return response()->json(['data' => $row], 201);
    }

    /**
     * `POST /api/v1/studio/print-preview`
     * Renders documents strictly inside Twig Sandbox (zero Blade/PHP execution).
     */
    public function printPreview(Request $request, PrintTemplateEngine $printer): Response
    {
        $data = $request->validate([
            'doctype' => ['required', 'string'],
            'context' => ['required', 'array'],
            'custom_template' => ['nullable', 'string', 'max:65536'],
            // Legacy field alias — strictly executed inside Twig Sandbox, never Blade
            'custom_blade' => ['nullable', 'string', 'max:65536'],
        ]);

        $customTpl = isset($data['custom_template'])
            ? (string) $data['custom_template']
            : (isset($data['custom_blade']) ? (string) $data['custom_blade'] : null);

        $html = $printer->renderDocumentHtml(
            (string) $data['doctype'],
            (array) $data['context'],
            $customTpl
        );

        return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }
}
