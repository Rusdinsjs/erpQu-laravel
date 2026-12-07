<?php

declare(strict_types=1);

namespace ErpQu\Platform\Kernel;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Authenticates JWT Bearer Token, validates company/branch RBAC scopes (`kernel.user_role_scopes`),
 * resolves active commercial modules + Auto-Bridges strictly inside a transaction-local RLS context
 * (`is_local = true`), and clears container-bound TenantContext in `finally` (Octane-safe!).
 */
final class JwtTenantAuthMiddleware
{
    public function __construct(
        private readonly AuthTokenService $tokenService,
        private readonly ModuleRegistry $moduleRegistry,
        private readonly RbacService $rbacService,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $bearer = $request->bearerToken();
        if ($bearer === null || $bearer === '') {
            return response()->json(['error' => 'unauthenticated', 'message' => 'Missing Bearer token.'], 401);
        }

        try {
            $claims = $this->tokenService->verifyToken($bearer);
        } catch (Throwable $e) {
            return response()->json(['error' => 'invalid_token', 'message' => $e->getMessage()], 401);
        }

        $tenantId = (string) ($claims['tid'] ?? '');
        $tokenCompanyId = (string) ($claims['cid'] ?? '');
        $companyId = $tokenCompanyId;
        $branchId = isset($claims['bid']) && $claims['bid'] !== '' ? (string) $claims['bid'] : null;
        $userId = (string) ($claims['sub'] ?? '');

        $companyOverridden = false;
        $branchOverridden = false;

        if ($request->hasHeader('X-Company-Id')) {
            $headerCompany = trim((string) $request->header('X-Company-Id'));
            if (!Str::isUuid($headerCompany)) {
                return response()->json(['error' => 'invalid_scope_header', 'message' => 'X-Company-Id must be a valid UUID.'], 400);
            }
            $companyOverridden = ($headerCompany !== $tokenCompanyId);
            $companyId = $headerCompany;
        }

        if ($request->hasHeader('X-Branch-Id')) {
            $headerBranch = trim((string) $request->header('X-Branch-Id'));
            if ($headerBranch === '') {
                $branchId = null;
            } elseif (!Str::isUuid($headerBranch)) {
                return response()->json(['error' => 'invalid_scope_header', 'message' => 'X-Branch-Id must be a valid UUID.'], 400);
            } else {
                $branchId = $headerBranch;
            }
            $branchOverridden = true;
        } elseif ($companyOverridden) {
            // Switching company via header without specifying a branch resets the old company's branch
            $branchId = null;
        }

        if (!Str::isUuid($tenantId) || !Str::isUuid($companyId) || !Str::isUuid($userId)) {
            return response()->json(['error' => 'invalid_claims', 'message' => 'Incomplete or malformed tenant/company JWT claims.'], 403);
        }
        if ($branchId !== null && !Str::isUuid($branchId)) {
            return response()->json(['error' => 'invalid_claims', 'message' => 'Malformed branch UUID claim.'], 403);
        }

        try {
            $resolved = TenantDb::transactionForRawContext(
                $tenantId,
                $companyId,
                $branchId,
                $userId,
                function () use ($tenantId, $companyId, $branchId, $userId, $companyOverridden, $branchOverridden): array {
                    $userRow = DB::selectOne(
                        'SELECT id, is_active FROM kernel.users WHERE tenant_id = ?::uuid AND id = ?::uuid',
                        [$tenantId, $userId]
                    );
                    if ($userRow === null || !(bool) $userRow->is_active) {
                        return ['error_status' => 401, 'error_code' => 'user_inactive', 'message' => 'Authenticated user is missing or inactive.'];
                    }

                    $scopeAuth = $this->rbacService->authorizeScope(
                        tenantId: $tenantId,
                        userId: $userId,
                        companyId: $companyId,
                        branchId: $branchId,
                        resolveBranchIfMissing: $companyOverridden && !$branchOverridden,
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
                        [$tenantId, $companyId]
                    );

                    /** @var list<string> $licensed */
                    $licensed = array_map(static fn (object $r): string => (string) $r->module_code, $rows);
                    $effective = $this->moduleRegistry->resolveEffectiveModulesForTenant($licensed);

                    return [
                        'branch_id' => $scopeAuth['branch_id'],
                        'roles' => $scopeAuth['roles'],
                        'permissions' => $scopeAuth['permissions'],
                        'effective' => $effective,
                    ];
                }
            );
        } catch (ScopeAccessDeniedException $e) {
            return response()->json([
                'error' => $e->errorCode,
                'message' => $e->getMessage(),
            ], 403);
        }

        if (isset($resolved['error_status'])) {
            return response()->json([
                'error' => $resolved['error_code'],
                'message' => $resolved['message'],
            ], (int) $resolved['error_status']);
        }

        $requestId = (string) ($request->attributes->get('request_id') ?? '');

        $ctx = (new TenantContext(
            tenantId: $tenantId,
            companyId: $companyId,
            branchId: $resolved['branch_id'],
            actorUserId: $userId,
            effectiveModules: $resolved['effective'],
            requestId: $requestId,
            roles: $resolved['roles'],
            permissions: $resolved['permissions'],
        ))->withGeneratedRequestId();

        app()->instance(TenantContext::class, $ctx);
        $request->attributes->set('tenant_context', $ctx);

        try {
            return $next($request);
        } finally {
            app()->forgetInstance(TenantContext::class);
        }
    }
}
