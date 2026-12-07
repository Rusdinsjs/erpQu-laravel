<?php

declare(strict_types=1);

namespace ErpQu\Platform\Kernel;

/**
 * Structured rejection forwarded from Rust Core Engines (`engine-daemon` / `pos-sync-gateway`),
 * preserving semantic HTTP 4xx status codes (422/409/403) instead of masking them as HTTP 500.
 */
final class RustEngineRejectionException extends DomainException
{
    /**
     * @param array<string, mixed> $details
     */
    public function __construct(
        string $endpoint,
        string $rustErrorCode,
        string $rustMessage,
        int $upstreamStatus = 422,
        array $details = [],
    ) {
        $httpStatus = ($upstreamStatus >= 400 && $upstreamStatus < 500) ? $upstreamStatus : 502;
        parent::__construct(
            "Rust Core Engine rejected [{$endpoint}]: {$rustMessage}",
            $rustErrorCode !== '' ? $rustErrorCode : 'rust_engine_rejected',
            $httpStatus,
            array_merge(['endpoint' => $endpoint], $details),
        );
    }
}
