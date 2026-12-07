<?php

declare(strict_types=1);

namespace ErpQu\Platform\Kernel;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * RBAC Permission Enforcement Middleware (`erpqu.perm:<permission_code>`).
 * Verifies the authenticated actor holds the required permission in the active company/branch scope.
 */
final class RequirePermissionMiddleware
{
    public function handle(Request $request, Closure $next, string $requiredPermission): Response
    {
        /** @var TenantContext|null $ctx */
        $ctx = app()->bound(TenantContext::class) ? app(TenantContext::class) : null;

        if ($ctx === null || !$ctx->hasPermission($requiredPermission)) {
            return response()->json([
                'error' => 'insufficient_permission',
                'permission' => $requiredPermission,
                'message' => "Permission '{$requiredPermission}' is required for this operation.",
            ], 403);
        }

        return $next($request);
    }
}
