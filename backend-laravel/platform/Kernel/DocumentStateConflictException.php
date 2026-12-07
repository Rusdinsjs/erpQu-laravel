<?php

declare(strict_types=1);

namespace ErpQu\Platform\Kernel;

/**
 * HTTP 409 Conflict — invalid document lifecycle state transition or duplicate fulfillment
 * (e.g. approving an already-APPROVED SO, settling a SETTLED shift, double-billing a PO).
 */
final class DocumentStateConflictException extends DomainException
{
    /**
     * @param array<string, mixed> $details
     */
    public function __construct(
        string $message,
        string $errorCode = 'document_state_conflict',
        array $details = [],
    ) {
        parent::__construct($message, $errorCode, 409, $details);
    }
}
