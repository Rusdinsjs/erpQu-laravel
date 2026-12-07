<?php

declare(strict_types=1);

namespace ErpQu\Platform\Kernel;

use Illuminate\Support\Str;

/**
 * Verified Multi-Tenant & Organizational Context for the active HTTP/Queue request.
 * Signs internal RPC payloads with HMAC-SHA256 matching `erpqu-db-rls` in Rust byte-for-byte.
 */
final readonly class TenantContext
{
    /**
     * @param list<string> $effectiveModules Includes both licensed commercial modules and active Auto-Bridges
     */
    public function __construct(
        public string $tenantId,
        public string $companyId,
        public ?string $branchId,
        public string $actorUserId,
        public array $effectiveModules = [],
        public string $requestId = '',
    ) {
    }

    public function withGeneratedRequestId(): self
    {
        return new self(
            tenantId: $this->tenantId,
            companyId: $this->companyId,
            branchId: $this->branchId,
            actorUserId: $this->actorUserId,
            effectiveModules: $this->effectiveModules,
            requestId: $this->requestId !== '' ? $this->requestId : (string) Str::uuid7(),
        );
    }

    public function hasModuleOrBridge(string $code): bool
    {
        return in_array($code, $this->effectiveModules, true);
    }

    public function computeHmacHex(string $sharedSecret, string $reqId): string
    {
        $branchPart = $this->branchId ?? '';
        $payload = "{$this->tenantId}:{$this->companyId}:{$branchPart}:{$this->actorUserId}:{$reqId}";

        return hash_hmac('sha256', $payload, $sharedSecret);
    }

    /**
     * Builds the signed `context` object expected by `engine-daemon` & `pos-sync-gateway`.
     *
     * @return array<string, string|null>
     */
    public function toRustRpcContext(string $sharedSecret): array
    {
        $reqId = $this->requestId !== '' ? $this->requestId : (string) Str::uuid7();

        return [
            'tenant_id' => $this->tenantId,
            'company_id' => $this->companyId,
            'branch_id' => $this->branchId,
            'actor_user_id' => $this->actorUserId,
            'request_id' => $reqId,
            'hmac_signature' => $this->computeHmacHex($sharedSecret, $reqId),
        ];
    }
}
