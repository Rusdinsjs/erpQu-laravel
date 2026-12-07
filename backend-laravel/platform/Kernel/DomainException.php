<?php

declare(strict_types=1);

namespace ErpQu\Platform\Kernel;

use RuntimeException;

/**
 * Base class for structured ErpQu domain exceptions mapped cleanly to HTTP 4xx JSON responses.
 */
abstract class DomainException extends RuntimeException
{
    /**
     * @param array<string, mixed> $details
     */
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly int $httpStatus = 422,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }
}
