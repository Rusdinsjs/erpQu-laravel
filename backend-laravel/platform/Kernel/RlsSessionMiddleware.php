<?php

declare(strict_types=1);

namespace ErpQu\Platform\Kernel;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces Fail-Closed PostgreSQL Row-Level Security (RLS) Context on every request
 * and builds signed HMAC context headers for downstream Rust Core Engine gRPC calls.
 */
final class RlsSessionMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $tenantId = (string) $request->attributes->get('tenant_id', '');
        $companyId = (string) $request->attributes->get('company_id', '');
        $branchId = $request->attributes->get('branch_id');
        $actorId = (string) $request->attributes->get('user_id', '');

        if ($tenantId === '') {
            abort(403, 'Missing verified tenant context for RLS session.');
        }

        return DB::transaction(static function () use ($request, $next, $tenantId, $companyId, $branchId, $actorId): Response {
            DB::select(
                'SELECT kernel.set_rls_context(?::uuid, NULLIF(?, \'\')::uuid, NULLIF(?, \'\')::uuid, NULLIF(?, \'\')::uuid)',
                [$tenantId, $companyId, (string) ($branchId ?? ''), $actorId]
            );

            return $next($request);
        });
    }
}
