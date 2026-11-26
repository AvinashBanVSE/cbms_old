<?php

declare(strict_types=1);

namespace App\Authorization;

/** Legal verification evidence is restricted to the existing verification operation. */
final class LegalIdentityProjection
{
    private const VERIFICATION_FIELDS = [
        'legal_name' => 'normal',
        'evidence_reference' => 'sensitive',
        'evidence_reviewed' => 'normal',
    ];

    public static function permitsVerification(bool $manual, ?DataClassification $clearance): bool
    {
        $fields = ['legal_name', 'evidence_reference'];
        if ($manual) {
            $fields[] = 'evidence_reviewed';
        }

        return ClassifiedFields::resolve(self::VERIFICATION_FIELDS)?->permits($fields, $clearance) ?? false;
    }

    /** @return array<string, scalar|null> */
    public static function receipt(array $record, ?DataClassification $clearance, bool $association = false): array
    {
        $fields = $association ? ['legal_identity_id' => 'normal'] : ['id' => 'normal'];

        return ClassifiedFields::resolve($fields)?->project($record, $clearance) ?? [];
    }
}
