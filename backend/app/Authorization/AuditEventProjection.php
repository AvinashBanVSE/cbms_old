<?php

declare(strict_types=1);

namespace App\Authorization;

/** Existing audit-list metadata contract only; raw event payloads are never part of this projection. */
final class AuditEventProjection
{
    private const FIELDS = [
        'id' => 'normal',
        'action' => 'normal',
        'actor_id' => 'normal',
        'subject_id' => 'normal',
        'recorded_at' => 'normal',
    ];

    /** @return list<string> */
    public static function columns(): array
    {
        return array_keys(self::FIELDS);
    }

    /** @return array<string, scalar|null> */
    public static function project(array $event, ?DataClassification $clearance): array
    {
        return ClassifiedFields::resolve(self::FIELDS)?->project($event, $clearance) ?? [];
    }
}
