<?php

declare(strict_types=1);

namespace ErpQu\Platform\Studio;

use ErpQu\Platform\Kernel\BusinessRuleViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Clean-Core Metadata Custom Fields Validator (ERPNext DocType DNA).
 * Validates `custom_data` JSONB payloads against `kernel.custom_field_definitions`.
 */
final class CustomFieldValidator
{
    /**
     * @param array<string, mixed> $customData
     * @return array<string, mixed> Sanitized & default-filled custom_data ready for PostgreSQL JSONB
     */
    public function validateAndNormalize(string $targetDoctype, array $customData): array
    {
        $definitions = DB::select(
            <<<'SQL'
            SELECT field_key, field_label, field_type, is_required, default_value, options_json
            FROM kernel.custom_field_definitions
            WHERE target_doctype = ?
            ORDER BY sort_order ASC
            SQL,
            [$targetDoctype]
        );

        $normalized = $customData;

        foreach ($definitions as $def) {
            $key = (string) $def->field_key;
            $label = (string) $def->field_label;
            $type = (string) $def->field_type;
            $required = (bool) $def->is_required;

            if (!array_key_exists($key, $normalized) || $normalized[$key] === null || $normalized[$key] === '') {
                if ($def->default_value !== null && $def->default_value !== '') {
                    $normalized[$key] = $this->castDefault((string) $def->default_value, $type);
                } elseif ($required) {
                    throw new BusinessRuleViolationException(
                        "Custom field '{$label}' ({$key}) is required.",
                        'invalid_custom_field',
                        ['field_key' => $key]
                    );
                } else {
                    continue;
                }
            }

            $val = $normalized[$key];
            $this->assertType($key, $label, $type, $val, (string) $def->options_json);
        }

        return $normalized;
    }

    private function castDefault(string $raw, string $type): mixed
    {
        return match ($type) {
            'NUMBER' => (int) $raw,
            'BOOLEAN' => in_array(strtolower($raw), ['1', 'true', 'yes'], true),
            default => $raw,
        };
    }

    private function assertType(string $key, string $label, string $type, mixed $val, string $optionsJson): void
    {
        switch ($type) {
            case 'TEXT':
                if (!is_string($val)) {
                    throw new BusinessRuleViolationException("Custom field '{$label}' ({$key}) must be text.", 'invalid_custom_field', ['field_key' => $key]);
                }
                break;

            case 'NUMBER':
            case 'DECIMAL':
                if (!is_numeric($val)) {
                    throw new BusinessRuleViolationException("Custom field '{$label}' ({$key}) must be numeric.", 'invalid_custom_field', ['field_key' => $key]);
                }
                break;

            case 'BOOLEAN':
                if (!is_bool($val)) {
                    throw new BusinessRuleViolationException("Custom field '{$label}' ({$key}) must be boolean.", 'invalid_custom_field', ['field_key' => $key]);
                }
                break;

            case 'DATE':
                if (!is_string($val) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) {
                    throw new BusinessRuleViolationException("Custom field '{$label}' ({$key}) must be YYYY-MM-DD.", 'invalid_custom_field', ['field_key' => $key]);
                }
                break;

            case 'SELECT':
                /** @var array{choices?: list<string>} $opts */
                $opts = json_decode($optionsJson, true) ?: [];
                $choices = $opts['choices'] ?? [];
                if ($choices !== [] && (!is_string($val) || !in_array($val, $choices, true))) {
                    throw new BusinessRuleViolationException(
                        "Custom field '{$label}' ({$key}) must be one of: " . implode(', ', $choices),
                        'invalid_custom_field',
                        ['field_key' => $key]
                    );
                }
                break;
        }
    }
}
