<?php

declare(strict_types=1);

namespace App\Authorization;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Trusted resource attributes for mapping-type transaction and disclosure policies. */
final class TrustedMappingContext
{
    /** Resolve only a live relationship between active, structurally valid participants. */
    public static function activeType(string $mappingId, ?string $participant = null): ?string
    {
        if (! Str::isUuid($mappingId) || ($participant !== null && ! Str::isUuid($participant))) {
            return null;
        }

        $type = self::activeQuery()->where('mapping.id', $mappingId)
            ->when($participant !== null, fn (Builder $query) => $query->where(
                fn (Builder $endpoint) => $endpoint->where('mapping.shop_id', $participant)
                    ->orWhere('mapping.distributor_id', $participant),
            ))->value('mapping.mapping_type');

        return is_string($type) && $type !== '' ? $type : null;
    }

    /** Shared live relationship predicate; callers add their own exact resource binding. */
    public static function activeQuery(): Builder
    {
        return DB::table('distributor_shop_mappings as mapping')
            ->join('business_identities as shop', 'shop.id', '=', 'mapping.shop_id')
            ->join('business_identities as distributor', 'distributor.id', '=', 'mapping.distributor_id')
            ->join('business_identities as shop_parent', 'shop_parent.id', '=', 'shop.parent_id')
            ->join('business_identities as distributor_parent', 'distributor_parent.id', '=', 'distributor.parent_id')
            ->where('mapping.state', 'Active')
            ->where('shop.kind', 'Shop')
            ->where('distributor.kind', 'Distributor')
            ->where('shop_parent.kind', 'Organization')
            ->where('distributor_parent.kind', 'Organization')
            ->where('shop.operational_state', 'Active')
            ->where('distributor.operational_state', 'Active')
            ->where('shop_parent.operational_state', 'Active')
            ->where('distributor_parent.operational_state', 'Active');
    }
}
