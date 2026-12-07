<?php

declare(strict_types=1);

namespace ErpQu\Platform\Kernel;

use Illuminate\Support\Facades\DB;

/**
 * Immutable Append-Only Audit Trail Logger (`kernel.audit_logs`).
 *
 * Writes inside the active RLS-scoped transaction; role `erpqu_app` has strictly
 * `INSERT`/`SELECT` privileges on `kernel.audit_logs` (zero `UPDATE`/`DELETE`).
 */
final class AuditLogger
{
    /**
     * Records an immutable audit event inside an already-open RLS transaction.
     *
     * @param array<string, mixed> $diff
     */
    public static function recordInTx(
        TenantContext $ctx,
        string $action,
        string $doctype,
        string $documentId,
        array $diff = [],
    ): void {
        $payload = array_merge($diff, [
            'request_id' => $ctx->requestId,
            'branch_id' => $ctx->branchId,
        ]);

        DB::insert(
            <<<'SQL'
            INSERT INTO kernel.audit_logs (
                tenant_id, company_id, actor_user_id, action, doctype, document_id, diff_json
            )
            VALUES (?::uuid, ?::uuid, ?::uuid, ?, ?, ?::uuid, ?::jsonb)
            SQL,
            [
                $ctx->tenantId,
                $ctx->companyId,
                $ctx->actorUserId,
                $action,
                $doctype,
                $documentId,
                json_encode($payload, JSON_THROW_ON_ERROR),
            ]
        );
    }

    /**
     * Records an immutable audit event in its own short RLS-scoped transaction.
     *
     * @param array<string, mixed> $diff
     */
    public static function record(
        TenantContext $ctx,
        string $action,
        string $doctype,
        string $documentId,
        array $diff = [],
    ): void {
        TenantDb::transaction($ctx, static function () use ($ctx, $action, $doctype, $documentId, $diff): void {
            self::recordInTx($ctx, $action, $doctype, $documentId, $diff);
        });
    }
}
