<?php

declare(strict_types=1);

namespace App\Authorization;

/** Explicit self-context metadata contract; never a source of authorization. */
final class AuthorizationContextProjection
{
    private const IDENTITY = ['id' => 'normal', 'code' => 'normal', 'email' => 'normal'];

    private const DECISION = [
        'business_id' => 'normal', 'kind' => 'normal', 'source' => 'normal',
        'catalogue_version' => 'normal', 'authority_version' => 'normal',
    ];

    public static function identityColumns(): array
    {
        return array_keys(self::IDENTITY);
    }

    /** Authenticated self identity is not a business-data grant. */
    public static function identity(array $identity): array
    {
        return self::flat(self::IDENTITY, $identity, DataClassification::Normal);
    }

    public static function decision(AuthorizationDecision $decision, ?DataClassification $clearance): ?array
    {
        if ($clearance === null || $decision->source !== 'central_evaluator') {
            return null;
        }
        $row = $decision->toArray();
        $tiers = [];
        foreach ($decision->precedence as $action => $entry) {
            $tiers[$action] = self::flat(['tier' => 'normal'], $entry, $clearance) + [
                'reason' => isset($entry['reason']) ? 'Explicit deny' : null,
            ];
        }
        $sources = [];
        foreach ($decision->grantSources as $action => $entries) {
            $sources[$action] = array_map(
                fn (array $entry): array => self::flat(['source' => 'normal', 'role_id' => 'normal', 'effective' => 'normal'], $entry, $clearance),
                $entries,
            );
        }

        return self::flat(self::DECISION, $row, $clearance) + [
            'allowed' => self::strings($decision->allowed),
            'denied' => self::strings($decision->denied),
            // Free-form administrative reasons are not classified for self-context disclosure.
            'deny_reasons' => array_fill_keys(array_keys($decision->denyReasons), 'Explicit deny'),
            'precedence' => $tiers,
            'grant_sources' => $sources,
            'clearance' => $clearance->value,
        ];
    }

    public static function entitlements(array $row, ?DataClassification $clearance): ?array
    {
        if ($clearance === null) {
            return null;
        }
        $result = self::flat(['business_id' => 'normal'], $row, $clearance) + [
            'feature_codes' => self::strings($row['feature_codes'] ?? []),
        ];
        if (isset($row['capacities']) && is_array($row['capacities'])) {
            $result['capacities'] = array_filter($row['capacities'], fn ($value): bool => is_int($value) && $value >= 0);
        }

        return $result;
    }

    public static function provider(array $row, ?DataClassification $clearance): ?array
    {
        return $clearance === null ? null : self::flat(['id' => 'normal', 'professional_name' => 'normal'], $row, $clearance);
    }

    private static function flat(array $fields, array $row, DataClassification $clearance): array
    {
        return ClassifiedFields::resolve($fields)?->project($row, $clearance) ?? [];
    }

    private static function strings(array $values): array
    {
        return array_values(array_filter($values, 'is_string'));
    }
}
