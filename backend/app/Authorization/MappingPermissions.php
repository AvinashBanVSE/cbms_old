<?php

declare(strict_types=1);

namespace App\Authorization;

use Illuminate\Validation\ValidationException;

final class MappingPermissions
{
    public static function maxActions(bool $includeRetained = false): int
    {
        if ($includeRetained) {
            return max(PermissionCatalogue::registeredActionCount('Shop'),
                PermissionCatalogue::registeredActionCount('Distributor'));
        }

        return max(count(self::assignableActions('Shop') ?? []),
            count(self::assignableActions('Distributor') ?? []));
    }

    public static function assignableActions(?string $kind): ?array
    {
        return in_array($kind, ['Shop', 'Distributor'], true) ? PermissionCatalogue::actions($kind, 'mapping', true) : null;
    }

    public static function validate(?string $kind, array $actions): void
    {
        $allowed = self::assignableActions($kind);
        if ($allowed === null || array_diff($actions, $allowed)) {
            throw ValidationException::withMessages([
                'actions' => 'Select permitted actions for a Shop or Distributor in this Organization.',
            ]);
        }
    }
}
