<?php

declare(strict_types=1);

namespace ErpQu\Platform\Kernel;

use RuntimeException;

final class ScopeAccessDeniedException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
    ) {
        parent::__construct($message);
    }
}
