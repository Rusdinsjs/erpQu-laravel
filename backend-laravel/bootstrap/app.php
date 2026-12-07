<?php

use ErpQu\Platform\Kernel\ApprovalAuthorizationException;
use ErpQu\Platform\Kernel\DomainException;
use ErpQu\Platform\Kernel\JwtTenantAuthMiddleware;
use ErpQu\Platform\Kernel\RequestTelemetryMiddleware;
use ErpQu\Platform\Kernel\RequireModuleMiddleware;
use ErpQu\Platform\Kernel\RequirePermissionMiddleware;
use ErpQu\Platform\Kernel\ScopeAccessDeniedException;
use ErpQu\Platform\Studio\UnsafeTemplateException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prependToGroup('api', RequestTelemetryMiddleware::class);
        $middleware->alias([
            'erpqu.auth' => JwtTenantAuthMiddleware::class,
            'erpqu.module' => RequireModuleMiddleware::class,
            'erpqu.perm' => RequirePermissionMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (DomainException $e, Request $request) {
            $body = [
                'error' => $e->errorCode,
                'message' => $e->getMessage(),
            ];
            if ($e->details !== []) {
                $body['details'] = $e->details;
            }

            return response()->json($body, $e->httpStatus);
        });

        $exceptions->render(function (UnsafeTemplateException $e, Request $request) {
            return response()->json([
                'error' => 'unsafe_print_template',
                'message' => $e->getMessage(),
            ], 422);
        });

        $exceptions->render(function (ScopeAccessDeniedException $e, Request $request) {
            return response()->json([
                'error' => $e->errorCode,
                'message' => $e->getMessage(),
            ], 403);
        });

        $exceptions->render(function (ApprovalAuthorizationException $e, Request $request) {
            return response()->json([
                'error' => 'approval_role_required',
                'message' => $e->getMessage(),
            ], 403);
        });

        $exceptions->render(function (UniqueConstraintViolationException $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'error' => 'duplicate_resource',
                    'message' => 'A conflicting record with the same unique key already exists.',
                ], 409);
            }

            return null;
        });
    })->create();
