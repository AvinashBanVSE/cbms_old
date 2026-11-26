<?php

declare(strict_types=1);

namespace App\Authorization;

/**
 * Explicit, server-owned field inventory for a single resource projection.
 * This is a restrictive data gate, not a resolver of actor clearance or action grants.
 * Callers must supply trusted inventory and effective clearance after independent authorization.
 */
final readonly class ClassifiedFields
{
    /** @param array<string, DataClassification> $fields */
    private function __construct(private array $fields) {}

    /** Resolve a complete inventory; unknown classification values invalidate it. */
    public static function resolve(mixed $definition): ?self
    {
        if (! is_array($definition)) {
            return null;
        }

        $fields = [];
        foreach ($definition as $field => $classification) {
            if (! is_string($field) || trim($field) === '' || ! is_string($classification)) {
                return null;
            }
            $value = DataClassification::tryFrom($classification);
            if ($value === null) {
                return null;
            }
            $fields[$field] = $value;
        }

        return new self($fields);
    }

    /** All explicitly requested fields must be known and covered; suitable for read/write field checks. */
    public function permits(array $requested, ?DataClassification $clearance): bool
    {
        if ($clearance === null || ! array_is_list($requested)) {
            return false;
        }
        foreach ($requested as $field) {
            if (! is_string($field) || ! isset($this->fields[$field])
                || ! $clearance->covers($this->fields[$field])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Flat scalar projection before serialization. Unknown fields and nested values are omitted.
     * Nested resources need their own explicitly classified projection, not an unchecked parent field.
     *
     * @return array<string, scalar|null>
     */
    public function project(array $record, ?DataClassification $clearance): array
    {
        $result = [];
        if ($clearance === null) {
            return $result;
        }
        foreach ($this->fields as $field => $classification) {
            if (! array_key_exists($field, $record) || ! $clearance->covers($classification)) {
                continue;
            }
            $value = $record[$field];
            if ($value === null || is_scalar($value)) {
                $result[$field] = $value;
            }
        }

        return $result;
    }
}
