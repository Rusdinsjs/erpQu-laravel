<?php

declare(strict_types=1);

namespace ErpQu\Platform\Kernel;

use Illuminate\Support\Facades\DB;

/**
 * Transaction-Scoped PostgreSQL Row-Level Security (RLS) Execution Guard (Iron Rule #4).
 *
 * Binds `app.tenant_id`, `app.company_id`, `app.branch_id`, and `app.actor_id` using
 * `kernel.set_rls_context(...)` (`is_local = true`) strictly inside the PostgreSQL transaction.
 * Safe for FrankenPHP/Octane long-lived workers, PgBouncer transaction pooling, and aborted transactions.
 */
final class TenantDb
{
    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function transaction(TenantContext $ctx, callable $callback): mixed
    {
        return DB::transaction(static function () use ($ctx, $callback): mixed {
            self::bindRlsContextInActiveTx(
                $ctx->tenantId,
                $ctx->companyId,
                $ctx->branchId,
                $ctx->actorUserId
            );

            return $callback();
        });
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function transactionForRawContext(
        string $tenantId,
        ?string $companyId,
        ?string $branchId,
        ?string $actorUserId,
        callable $callback,
    ): mixed {
        return DB::transaction(static function () use ($tenantId, $companyId, $branchId, $actorUserId, $callback): mixed {
            self::bindRlsContextInActiveTx($tenantId, $companyId, $branchId, $actorUserId);

            return $callback();
        });
    }

    public static function bindRlsContextInActiveTx(
        string $tenantId,
        ?string $companyId = null,
        ?string $branchId = null,
        ?string $actorUserId = null,
    ): void {
        DB::select(
            "SELECT kernel.set_rls_context(?::uuid, NULLIF(?, '')::uuid, NULLIF(?, '')::uuid, NULLIF(?, '')::uuid)",
            [
                $tenantId,
                $companyId ?? '',
                $branchId ?? '',
                $actorUserId ?? '',
            ]
        );
    }
}
