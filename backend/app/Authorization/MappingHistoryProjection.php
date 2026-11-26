<?php

declare(strict_types=1);

namespace App\Authorization;

/** Existing participant history metadata only; never disclose actor or internal operation data. */
final class MappingHistoryProjection
{
    private const FIELDS = [
        'id' => 'normal',
        'action' => 'normal',
        'recorded_at' => 'normal',
    ];

    /** @return list<string> */
    public static function columns(): array
    {
        return array_keys(self::FIELDS);
    }

    /** @return array<string, scalar|null> */
    public static function project(array $entry, ?DataClassification $clearance): array
    {
        return ClassifiedFields::resolve(self::FIELDS)?->project($entry, $clearance) ?? [];
    }

    /** Only the existing typed mapping catalogue metadata is eligible for disclosure. */
    public static function type(string $code, mixed $definition, ?DataClassification $clearance): ?array
    {
        if ($clearance === null || ! $clearance->covers(DataClassification::Normal)
            || ! is_array($definition) || ! is_string($definition['name'] ?? null)
            || trim($definition['name']) === '') {
            return null;
        }

        $policy = MappingContextPolicy::resolve($definition);
        if ($policy === null) {
            return null;
        }

        return ['code' => $code, 'name' => $definition['name'], ...$policy->catalogue()];
    }
}
