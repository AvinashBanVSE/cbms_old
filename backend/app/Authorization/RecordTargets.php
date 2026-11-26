<?php

declare(strict_types=1);

namespace App\Authorization;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Server-owned record/action registry. Unknown resource types are deliberately fail-closed. */
final class RecordTargets
{
    // Creation has no existing record; it can never be unlocked by an existing-record waiver.
    public const MAPPING_ACTIONS = [
        'mapping.verify', 'mapping.confirm', 'mapping.end', 'mapping.reject',
        'mapping.withdraw', 'mapping.history.view',
    ];

    /** The mapping is a shared record; only its actual Shop or Distributor is a participant. */
    public static function constrain(Builder $query, string $entity, string $actionColumn, string $target): Builder
    {
        if (! Str::isUuid($target)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn($actionColumn, self::MAPPING_ACTIONS)
            ->whereExists(self::participant($entity, $target));
    }

    private static function participant(string $entity, string $target): \Closure
    {
        return function (Builder $record) use ($entity, $target): void {
            $record->selectRaw('1')->from('distributor_shop_mappings as target_mapping')
                ->where('target_mapping.id', $target)
                ->where(function (Builder $participant) use ($entity): void {
                    $participant->where(fn (Builder $shop) => $shop->where($entity.'.kind', 'Shop')
                        ->whereColumn('target_mapping.shop_id', $entity.'.id'))
                        ->orWhere(fn (Builder $distributor) => $distributor->where($entity.'.kind', 'Distributor')
                            ->whereColumn('target_mapping.distributor_id', $entity.'.id'));
                });
        };
    }

    /** Resolve against persisted data, never an ownership claim supplied by the caller. */
    public static function exists(string $business, string $action, string $target): bool
    {
        if (! Str::isUuid($business) || ! Str::isUuid($target) || ! in_array($action, self::MAPPING_ACTIONS, true)) {
            return false;
        }

        return DB::table('business_identities as target_entity')->where('target_entity.id', $business)
            ->whereExists(self::participant('target_entity', $target))->exists();
    }
}
