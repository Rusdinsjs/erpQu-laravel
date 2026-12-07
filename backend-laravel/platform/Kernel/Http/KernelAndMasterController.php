<?php

declare(strict_types=1);

namespace ErpQu\Platform\Kernel\Http;

use ErpQu\Platform\Kernel\AuthTokenService;
use ErpQu\Platform\Kernel\ModuleRegistry;
use ErpQu\Platform\Kernel\RustEngineClient;
use ErpQu\Platform\Kernel\TenantContext;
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
 * Multi-UoM Catalog + Barcodes, Wholesale Pricing Calculation, and HTML Print Previews.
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
     * Authenticated endpoint: `POST /api/v1/auth/issue-dev-token` (or login via tenantId/userId)
     * Authenticates a user under their Tenant RLS context and issues a signed JWT.
     */
    public function login(Request $request, AuthTokenService $tokens, ModuleRegistry $registry): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => ['required', 'uuid'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'company_id' => ['nullable', 'uuid'],
            'branch_id' => ['nullable', 'uuid'],
        ]);

        return DB::transaction(function () use ($validated, $tokens, $registry): JsonResponse {
            $tenantId = (string) $validated['tenant_id'];
            DB::select("SELECT kernel.set_rls_context(?::uuid, NULL, NULL, NULL)", [$tenantId]);

            $user = DB::selectOne(
                'SELECT id, email, full_name, password_hash, is_active FROM kernel.users WHERE tenant_id = ?::uuid AND email = ?',
                [$tenantId, $validated['email']]
            );

            if ($user === null || !(bool) $user->is_active || !password_verify((string) $validated['password'], (string) $user->password_hash)) {
                return response()->json(['error' => 'invalid_credentials', 'message' => 'Invalid email or password.'], 401);
            }

            $companyId = $validated['company_id'] ?? null;
            if ($companyId === null) {
                $comp = DB::selectOne('SELECT id FROM kernel.companies WHERE tenant_id = ?::uuid AND is_active = TRUE ORDER BY created_at ASC LIMIT 1', [$tenantId]);
                if ($comp === null) {
                    return response()->json(['error' => 'no_company', 'message' => 'Tenant has no active company configured.'], 422);
                }
                $companyId = (string) $comp->id;
            }

            $branchId = $validated['branch_id'] ?? null;
            if ($branchId === null) {
                $br = DB::selectOne('SELECT id FROM kernel.branches WHERE company_id = ?::uuid AND is_active = TRUE ORDER BY created_at ASC LIMIT 1', [$companyId]);
                $branchId = $br !== null ? (string) $br->id : null;
            }

            $modRows = DB::select(
                'SELECT DISTINCT module_code FROM kernel.tenant_modules WHERE tenant_id = ?::uuid AND is_enabled = TRUE',
                [$tenantId]
            );
            /** @var list<string> $licensed */
            $licensed = array_map(static fn (object $r): string => (string) $r->module_code, $modRows);
            $effective = $registry->resolveEffectiveModulesForTenant($licensed);

            $jwt = $tokens->issueToken($tenantId, (string) $companyId, $branchId, (string) $user->id, [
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
                ],
                'context' => [
                    'tenant_id' => $tenantId,
                    'company_id' => $companyId,
                    'branch_id' => $branchId,
                    'licensed_modules' => $licensed,
                    'effective_modules_and_bridges' => $effective,
                ],
            ]);
        });
    }

    /**
     * `GET /api/v1/kernel/bootstrap`
     * Dynamic UI payload for React 19 Web Admin & POS: returns company, branches,
     * active commercial modules, active Auto-Bridges, and custom JSONB field schemas.
     */
    public function bootstrap(TenantContext $ctx): JsonResponse
    {
        $company = DB::selectOne('SELECT id, code, legal_name, base_currency, costing_method, is_pkp FROM kernel.companies WHERE id = ?::uuid', [$ctx->companyId]);
        $branches = DB::select('SELECT id, code, name, branch_type FROM kernel.branches WHERE company_id = ?::uuid AND is_active = TRUE ORDER BY code', [$ctx->companyId]);
        $customFields = DB::select('SELECT target_doctype, field_key, field_label, field_type, is_required, default_value, options_json FROM kernel.custom_field_definitions ORDER BY target_doctype, sort_order');

        return response()->json([
            'tenant_id' => $ctx->tenantId,
            'company' => $company,
            'active_branch_id' => $ctx->branchId,
            'branches' => $branches,
            'effective_modules_and_bridges' => $ctx->effectiveModules,
            'custom_fields' => $customFields,
        ]);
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
            'SELECT DISTINCT module_code FROM kernel.tenant_modules WHERE (company_id IS NULL OR company_id = ?::uuid) AND is_enabled = TRUE',
            [$ctx->companyId]
        );
        /** @var list<string> $licensed */
        $licensed = array_map(static fn (object $r): string => (string) $r->module_code, $rows);
        $effective = $registry->resolveEffectiveModulesForTenant($licensed);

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
    public function listPartners(Request $request): JsonResponse
    {
        $role = $request->query('role'); // 'customer' | 'vendor' | null
        $sql = 'SELECT id, code, name, is_customer, is_vendor, partner_group, tax_id_npwp, payment_term_days, credit_limit, custom_data FROM master.partners WHERE is_active = TRUE';
        if ($role === 'customer') {
            $sql .= ' AND is_customer = TRUE';
        } elseif ($role === 'vendor') {
            $sql .= ' AND is_vendor = TRUE';
        }
        $sql .= ' ORDER BY code ASC LIMIT 200';

        return response()->json(['data' => DB::select($sql)]);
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

        return response()->json(['data' => $row], 201);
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

        return response()->json(['data' => $item], 201);
    }

    /**
     * `GET /api/v1/master/items/barcode/{barcode}`
     */
    public function scanBarcode(string $barcode, PricingAndUomService $pricingService): JsonResponse
    {
        $resolved = $pricingService->resolveByBarcode($barcode);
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

        $quote = $pricing->calculateCommercialLine(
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
        );

        return response()->json(['data' => $quote]);
    }

    /**
     * `POST /api/v1/studio/print-preview`
     */
    public function printPreview(Request $request, PrintTemplateEngine $printer): Response
    {
        $data = $request->validate([
            'doctype' => ['required', 'string'],
            'context' => ['required', 'array'],
            'custom_blade' => ['nullable', 'string'],
        ]);

        $html = $printer->renderDocumentHtml(
            (string) $data['doctype'],
            (array) $data['context'],
            isset($data['custom_blade']) ? (string) $data['custom_blade'] : null
        );

        return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }
}
