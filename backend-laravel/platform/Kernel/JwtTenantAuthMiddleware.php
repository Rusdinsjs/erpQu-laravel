<?php

declare(strict_types=1);

namespace ErpQu\Platform\Kernel;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Authenticates JWT Bearer Token, binds connection-scoped PostgreSQL RLS context,
 * resolves active commercial modules + Auto-Bridges, and guarantees session scrub in `finally`.
 *
 * Avoids wrapping the entire HTTP lifecycle in one long DB transaction so that
 * Laravel commits local status updates BEFORE invoking synchronous Rust Engine RPCs (zero lock contention!).
 */
final class JwtTenantAuthMiddleware
{
    public function __construct(
        private readonly AuthTokenService $tokenService,
        private readonly ModuleRegistry $moduleRegistry,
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
        $companyId = (string) ($claims['cid'] ?? '');
        $branchId = isset($claims['bid']) && $claims['bid'] !== '' ? (string) $claims['bid'] : null;
        $userId = (string) ($claims['sub'] ?? '');

        if ($request->hasHeader('X-Company-Id')) {
            $companyId = (string) $request->header('X-Company-Id');
        }
        if ($request->hasHeader('X-Branch-Id')) {
            $branchId = (string) $request->header('X-Branch-Id');
        }

        if ($tenantId === '' || $companyId === '' || $userId === '') {
            return response()->json(['error' => 'invalid_claims', 'message' => 'Incomplete tenant/company JWT claims.'], 403);
        }

        // Bind session-level RLS GUCs (`is_local = false`) for this request, scrubbed in `finally`
        DB::select(
            <<<'SQL'
            SELECT
                set_config('app.tenant_id', ?, false),
                set_config('app.company_id', ?, false),
                set_config('app.branch_id', ?, false),
                set_config('app.actor_id', ?, false)
            SQL,
            [$tenantId, $companyId, $branchId ?? '', $userId]
        );

        try {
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

            $ctx = (new TenantContext(
                tenantId: $tenantId,
                companyId: $companyId,
                branchId: $branchId,
                actorUserId: $userId,
                effectiveModules: $effective,
            ))->withGeneratedRequestId();

            app()->instance(TenantContext::class, $ctx);
            $request->attributes->set('tenant_context', $ctx);

            return $next($request);
        } finally {
            DB::select(
                <<<'SQL'
                SELECT
                    set_config('app.tenant_id', '', false),
                    set_config('app.company_id', '', false),
                    set_config('app.branch_id', '', false),
                    set_config('app.actor_id', '', false)
                SQL
            );
        }
    }
}
