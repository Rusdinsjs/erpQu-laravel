<?php

declare(strict_types=1);

namespace ErpQu\Platform\Kernel;

/**
 * HTTP 422 Unprocessable Entity — domain business rule or validation failure
 * (e.g. 3-Way Match discrepancy, Credit Limit exceeded, SoD violation, invalid custom field).
 */
final class BusinessRuleViolationException extends DomainException
{
    /**
     * @param array<string, mixed> $details
     */
    public function __construct(
        string $message,
        string $errorCode = 'business_rule_violation',
        array $details = [],
    ) {
        parent::__construct($message, $errorCode, 422, $details);
    }
}
