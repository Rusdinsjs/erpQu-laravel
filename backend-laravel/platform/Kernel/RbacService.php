<?php

declare(strict_types=1);

namespace ErpQu\Platform\Kernel;

use Illuminate\Support\Facades\DB;

/**
 * Multi-Company & Multi-Branch RBAC Scope Resolver (`kernel.roles` + `kernel.user_role_scopes`).
 * Enforces Fail-Closed access control: users MUST hold at least one matching role scope
 * for the target company and branch.
 */
final class RbacService
{
    /**
     * Resolves and authorizes the initial `(company_id, branch_id, roles, permissions)` scope during login.
     * Must be executed inside an active tenant RLS transaction.
     *
     * @return array{company_id: string, branch_id: ?string, roles: list<string>, permissions: list<string>}
     */
    public function resolveLoginScope(
        string $tenantId,
        string $userId,
        ?string $requestedCompanyId,
        ?string $requestedBranchId,
    ): array {
        $scopes = $this->fetchUserScopes($tenantId, $userId);
        if ($scopes === []) {
            throw new ScopeAccessDeniedException(
                'no_role_assigned',
                'User has no active RBAC role scope assigned in this tenant.'
            );
        }

        $companyId = $requestedCompanyId;
        if ($companyId === null) {
            $hasGlobalCompanyScope = false;
            $explicitCompanyIds = [];
            foreach ($scopes as $s) {
                if ($s->company_id === null) {
                    $hasGlobalCompanyScope = true;
                    break;
                }
                $explicitCompanyIds[] = (string) $s->company_id;
            }

            if ($hasGlobalCompanyScope) {
                $comp = DB::selectOne(
                    'SELECT id FROM kernel.companies WHERE tenant_id = ?::uuid AND is_active = TRUE ORDER BY created_at ASC LIMIT 1',
                    [$tenantId]
                );
            } else {
                $explicitCompanyIds = array_values(array_unique($explicitCompanyIds));
                $placeholders = implode(',', array_fill(0, count($explicitCompanyIds), '?::uuid'));
                $comp = DB::selectOne(
                    "SELECT id FROM kernel.companies WHERE tenant_id = ?::uuid AND is_active = TRUE AND id IN ({$placeholders}) ORDER BY created_at ASC LIMIT 1",
                    array_merge([$tenantId], $explicitCompanyIds)
                );
            }

            if ($comp === null) {
                throw new ScopeAccessDeniedException(
                    'no_authorized_company',
                    'No active authorized company is configured for this user.'
                );
            }
            $companyId = (string) $comp->id;
        }

        $branchId = $requestedBranchId;
        if ($branchId === null) {
            $branchId = $this->resolveDefaultAuthorizedBranch($tenantId, $companyId, $scopes);
        }

        $auth = $this->authorizeWithLoadedScopes($tenantId, $companyId, $branchId, $scopes);

        return [
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'roles' => $auth['roles'],
            'permissions' => $auth['permissions'],
        ];
    }

    /**
     * Authorizes a user against a target `(companyId, branchId)` on every authenticated API request.
     * Must be executed inside an active tenant RLS transaction.
     *
     * @return array{branch_id: ?string, roles: list<string>, permissions: list<string>}
     */
    public function authorizeScope(
        string $tenantId,
        string $userId,
        string $companyId,
        ?string $branchId,
        bool $resolveBranchIfMissing = false,
    ): array {
        $scopes = $this->fetchUserScopes($tenantId, $userId);
        if ($scopes === []) {
            throw new ScopeAccessDeniedException(
                'no_role_assigned',
                'User has no active RBAC role scope assigned in this tenant.'
            );
        }

        $effectiveBranchId = $branchId;
        if ($effectiveBranchId === null && $resolveBranchIfMissing) {
            $effectiveBranchId = $this->resolveDefaultAuthorizedBranch($tenantId, $companyId, $scopes);
        }

        $auth = $this->authorizeWithLoadedScopes($tenantId, $companyId, $effectiveBranchId, $scopes);

        return [
            'branch_id' => $effectiveBranchId,
            'roles' => $auth['roles'],
            'permissions' => $auth['permissions'],
        ];
    }

    /**
     * @return list<object>
     */
    private function fetchUserScopes(string $tenantId, string $userId): array
    {
        return DB::select(
            <<<'SQL'
            SELECT
                urs.company_id,
                urs.branch_id,
                r.code AS role_code,
                r.permissions AS permissions_json
            FROM kernel.user_role_scopes urs
            JOIN kernel.roles r ON r.id = urs.role_id AND r.tenant_id = urs.tenant_id
            WHERE urs.tenant_id = ?::uuid
              AND urs.user_id = ?::uuid
            SQL,
            [$tenantId, $userId]
        );
    }

    /**
     * @param list<object> $scopes
     */
    private function resolveDefaultAuthorizedBranch(string $tenantId, string $companyId, array $scopes): ?string
    {
        $hasAllBranchScope = false;
        $explicitBranchIds = [];
        foreach ($scopes as $s) {
            if ($s->company_id !== null && (string) $s->company_id !== $companyId) {
                continue;
            }
            if ($s->branch_id === null) {
                $hasAllBranchScope = true;
                break;
            }
            $explicitBranchIds[] = (string) $s->branch_id;
        }

        if ($hasAllBranchScope) {
            $br = DB::selectOne(
                'SELECT id FROM kernel.branches WHERE tenant_id = ?::uuid AND company_id = ?::uuid AND is_active = TRUE ORDER BY created_at ASC LIMIT 1',
                [$tenantId, $companyId]
            );

            return $br !== null ? (string) $br->id : null;
        }

        $explicitBranchIds = array_values(array_unique($explicitBranchIds));
        if ($explicitBranchIds === []) {
            return null;
        }

        $placeholders = implode(',', array_fill(0, count($explicitBranchIds), '?::uuid'));
        $br = DB::selectOne(
            "SELECT id FROM kernel.branches WHERE tenant_id = ?::uuid AND company_id = ?::uuid AND is_active = TRUE AND id IN ({$placeholders}) ORDER BY created_at ASC LIMIT 1",
            array_merge([$tenantId, $companyId], $explicitBranchIds)
        );

        return $br !== null ? (string) $br->id : null;
    }

    /**
     * @param list<object> $scopes
     * @return array{roles: list<string>, permissions: list<string>}
     */
    private function authorizeWithLoadedScopes(
        string $tenantId,
        string $companyId,
        ?string $branchId,
        array $scopes,
    ): array {
        $companyExists = DB::selectOne(
            'SELECT id FROM kernel.companies WHERE tenant_id = ?::uuid AND id = ?::uuid AND is_active = TRUE',
            [$tenantId, $companyId]
        );
        if ($companyExists === null) {
            throw new ScopeAccessDeniedException(
                'forbidden_company_scope',
                'Requested company does not exist or is inactive in this tenant.'
            );
        }

        if ($branchId !== null && $branchId !== '') {
            $branchExists = DB::selectOne(
                'SELECT id FROM kernel.branches WHERE tenant_id = ?::uuid AND company_id = ?::uuid AND id = ?::uuid AND is_active = TRUE',
                [$tenantId, $companyId, $branchId]
            );
            if ($branchExists === null) {
                throw new ScopeAccessDeniedException(
                    'forbidden_branch_scope',
                    'Requested branch does not belong to the active company or is inactive.'
                );
            }
        }

        $matchedCompany = false;
        $roles = [];
        $permissions = [];

        foreach ($scopes as $s) {
            $scopeComp = $s->company_id !== null ? (string) $s->company_id : null;
            if ($scopeComp !== null && $scopeComp !== $companyId) {
                continue;
            }
            $matchedCompany = true;

            $scopeBranch = $s->branch_id !== null ? (string) $s->branch_id : null;
            if ($scopeBranch !== null && ($branchId === null || $scopeBranch !== $branchId)) {
                continue;
            }

            $roles[(string) $s->role_code] = true;
            $rawPerms = is_string($s->permissions_json)
                ? json_decode($s->permissions_json, true)
                : $s->permissions_json;
            if (is_array($rawPerms)) {
                foreach ($rawPerms as $p) {
                    if (is_string($p) && $p !== '') {
                        $permissions[$p] = true;
                    }
                }
            }
        }

        if (!$matchedCompany) {
            throw new ScopeAccessDeniedException(
                'forbidden_company_scope',
                'You are not authorized to access the requested company.'
            );
        }

        if ($roles === []) {
            throw new ScopeAccessDeniedException(
                'forbidden_branch_scope',
                'You are not authorized to access the requested branch.'
            );
        }

        return [
            'roles' => array_keys($roles),
            'permissions' => array_keys($permissions),
        ];
    }
}
