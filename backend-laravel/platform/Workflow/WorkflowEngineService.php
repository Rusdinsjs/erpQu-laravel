<?php

declare(strict_types=1);

namespace ErpQu\Platform\Workflow;

use ErpQu\Platform\Kernel\BusinessRuleViolationException;
use ErpQu\Platform\Kernel\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Atomic Document Number Generator (`kernel.number_series`) & Maker-Checker Approval Matrix Engine.
 */
final class WorkflowEngineService
{
    /**
     * Generates the next gap-free sequential document number inside the active RLS transaction.
     * Pattern example: "SO/{BRANCH}/{YYYY}{MM}/" -> "SO/DEPO-JKT/202612/00001"
     */
    public function nextDocumentNumber(
        TenantContext $ctx,
        string $doctype,
        string $prefixPattern,
        string $branchCode = 'HQ',
        ?\DateTimeInterface $docDate = null,
        int $paddingDigits = 5,
    ): string {
        $date = $docDate ?? new \DateTimeImmutable('now');
        $resolvedPrefix = strtr($prefixPattern, [
            '{BRANCH}' => strtoupper($branchCode),
            '{YYYY}' => $date->format('Y'),
            '{YY}' => $date->format('y'),
            '{MM}' => $date->format('m'),
        ]);

        $row = DB::selectOne(
            <<<'SQL'
            INSERT INTO kernel.number_series (tenant_id, company_id, doctype, prefix_pattern, current_value, padding_digits)
            VALUES (?::uuid, ?::uuid, ?, ?, 1, ?)
            ON CONFLICT (company_id, doctype, prefix_pattern)
            DO UPDATE SET current_value = kernel.number_series.current_value + 1
            RETURNING current_value, padding_digits
            SQL,
            [$ctx->tenantId, $ctx->companyId, $doctype, $resolvedPrefix, $paddingDigits]
        );

        $seq = (int) $row->current_value;
        $pad = (int) $row->padding_digits;

        return $resolvedPrefix . str_pad((string) $seq, $pad, '0', STR_PAD_LEFT);
    }

    /**
     * Evaluates dynamic Approval Matrix and enforces Maker-Checker Segregation of Duties (SoD).
     */
    public function recordApprovalDecision(
        TenantContext $ctx,
        string $doctype,
        string $documentId,
        string $creatorUserId,
        string $documentAmount,
        int $stepOrder,
        string $action,
        ?string $notes = null,
    ): void {
        $rule = DB::selectOne(
            <<<'SQL'
            SELECT enforce_sod, approver_role
            FROM kernel.approval_matrices
            WHERE company_id = ?::uuid
              AND doctype = ?
              AND step_order = ?
              AND is_active = TRUE
              AND min_amount <= ?::numeric
              AND (max_amount IS NULL OR max_amount >= ?::numeric)
            LIMIT 1
            SQL,
            [$ctx->companyId, $doctype, $stepOrder, $documentAmount, $documentAmount]
        );

        $enforceSod = $rule !== null ? (bool) $rule->enforce_sod : true;
        if ($action === 'APPROVED' && $enforceSod && $creatorUserId === $ctx->actorUserId) {
            throw new BusinessRuleViolationException(
                'Segregation of Duties (SoD) violation: document creator cannot approve their own document.',
                'sod_violation',
                ['doctype' => $doctype, 'document_id' => $documentId]
            );
        }

        if ($action === 'APPROVED' && $rule !== null) {
            $requiredRole = trim((string) $rule->approver_role);
            if ($requiredRole !== '' && !$ctx->hasRole($requiredRole)) {
                throw new \ErpQu\Platform\Kernel\ApprovalAuthorizationException(
                    "Approval matrix requires role '{$requiredRole}' for {$doctype} step {$stepOrder}."
                );
            }
        }

        DB::insert(
            <<<'SQL'
            INSERT INTO kernel.approval_logs (
                tenant_id, company_id, doctype, document_id, step_order, action, actor_user_id, notes
            )
            VALUES (?::uuid, ?::uuid, ?, ?::uuid, ?, ?, ?::uuid, ?)
            SQL,
            [$ctx->tenantId, $ctx->companyId, $doctype, $documentId, $stepOrder, $action, $ctx->actorUserId, $notes]
        );
    }
}
