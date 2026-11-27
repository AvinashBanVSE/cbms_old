<?php

declare(strict_types=1);

namespace App\Authorization;

/** Typed, restrictive policy for the approved mapping transaction and disclosure context. */
final readonly class MappingContextPolicy
{
    /** @param array<string, array{fields: list<string>}> $transactions
     * @param  list<string>  $sharedFields
     */
    private function __construct(private array $transactions, private array $sharedFields) {}

    /** An unavailable or malformed required policy is indeterminate, never permissive. */
    public static function resolve(mixed $definition): ?self
    {
        if (! is_array($definition)) {
            return null;
        }

        $transactions = $definition['allowed_transactions'] ?? null;
        $shared = $definition['shared_data_fields'] ?? null;
        if (! is_array($transactions) || ! self::validFields($shared)) {
            return null;
        }

        $normalized = [];
        foreach ($transactions as $verb => $rule) {
            if (! is_string($verb) || trim($verb) === '' || ! is_array($rule)
                || ! self::validFields($rule['fields'] ?? null)) {
                return null;
            }
            $normalized[$verb] = ['fields' => $rule['fields']];
        }

        return new self($normalized, $shared);
    }

    /** @param list<string> $fields */
    public function permitsTransaction(string $verb, array $fields): bool
    {
        return isset($this->transactions[$verb]) && self::contains($this->transactions[$verb]['fields'], $fields);
    }

    /** @param list<string> $fields */
    public function permitsDisclosure(array $fields): bool
    {
        return self::contains($this->sharedFields, $fields);
    }

    /** @return array{allowed_transactions: array<string, array{fields: list<string>}>, shared_data_fields: list<string>} */
    public function catalogue(): array
    {
        return ['allowed_transactions' => $this->transactions, 'shared_data_fields' => $this->sharedFields];
    }

    private static function validFields(mixed $fields): bool
    {
        if (! is_array($fields) || ! array_is_list($fields)) {
            return false;
        }
        foreach ($fields as $field) {
            if (! is_string($field) || trim($field) === '') {
                return false;
            }
        }

        return true;
    }

    private static function contains(array $allowed, array $requested): bool
    {
        if (! self::validFields($requested)) {
            return false;
        }
        foreach ($requested as $field) {
            if (! in_array($field, $allowed, true)) {
                return false;
            }
        }

        return true;
    }
}
