<?php

declare(strict_types=1);

namespace ErpQu\Platform\Kernel;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Commercial License Gate Middleware (`erpqu.module:<module_code>`).
 * Prevents tenants from invoking routes of modules they have not activated/purchased.
 */
final class RequireModuleMiddleware
{
    public function handle(Request $request, Closure $next, string $requiredModule): Response
    {
        /** @var TenantContext|null $ctx */
        $ctx = app()->bound(TenantContext::class) ? app(TenantContext::class) : null;

        if ($ctx === null || !$ctx->hasModuleOrBridge($requiredModule)) {
            return response()->json([
                'error' => 'module_not_licensed',
                'module' => $requiredModule,
                'message' => "Module '{$requiredModule}' is not enabled on your ErpQu subscription.",
            ], 403);
        }

        return $next($request);
    }
}
