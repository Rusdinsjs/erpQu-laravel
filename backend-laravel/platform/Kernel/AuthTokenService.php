<?php

declare(strict_types=1);

namespace ErpQu\Platform\Kernel;

use RuntimeException;

/**
 * Lightweight, dependency-free HS256 JWT Token Service for Multi-Tenant ErpQu Sessions.
 */
final class AuthTokenService
{
    public function __construct(
        private readonly string $jwtSecret,
        private readonly int $ttlSeconds = 86400,
    ) {
        if (strlen($this->jwtSecret) < 32) {
            throw new RuntimeException('JWT_SECRET must be at least 32 characters.');
        }
    }

    /**
     * @param array<string, mixed> $extraClaims
     */
    public function issueToken(
        string $tenantId,
        string $companyId,
        ?string $branchId,
        string $userId,
        array $extraClaims = [],
    ): string {
        $now = time();
        $header = $this->base64UrlEncode(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $payload = $this->base64UrlEncode(json_encode(array_merge($extraClaims, [
            'iss' => 'erpqu-kernel',
            'sub' => $userId,
            'tid' => $tenantId,
            'cid' => $companyId,
            'bid' => $branchId,
            'iat' => $now,
            'exp' => $now + $this->ttlSeconds,
        ]), JSON_THROW_ON_ERROR));

        $sig = $this->base64UrlEncode(hash_hmac('sha256', "{$header}.{$payload}", $this->jwtSecret, true));

        return "{$header}.{$payload}.{$sig}";
    }

    /**
     * @return array<string, mixed>
     */
    public function verifyToken(string $jwt): array
    {
        $parts = explode('.', trim($jwt));
        if (count($parts) !== 3) {
            throw new RuntimeException('Malformed JWT structure.');
        }

        [$headerB64, $payloadB64, $sigB64] = $parts;
        $expectedSig = $this->base64UrlEncode(
            hash_hmac('sha256', "{$headerB64}.{$payloadB64}", $this->jwtSecret, true)
        );

        if (!hash_equals($expectedSig, $sigB64)) {
            throw new RuntimeException('Invalid JWT signature.');
        }

        /** @var array<string, mixed> $claims */
        $claims = json_decode($this->base64UrlDecode($payloadB64), true, 512, JSON_THROW_ON_ERROR);

        $exp = (int) ($claims['exp'] ?? 0);
        if ($exp < time()) {
            throw new RuntimeException('JWT token has expired.');
        }

        return $claims;
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $data): string
    {
        $remainder = strlen($data) % 4;
        if ($remainder > 0) {
            $data .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);
        if ($decoded === false) {
            throw new RuntimeException('Invalid base64url encoding in JWT.');
        }

        return $decoded;
    }
}
