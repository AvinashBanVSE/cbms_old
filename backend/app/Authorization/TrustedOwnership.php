<?php

declare(strict_types=1);

namespace App\Authorization;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Persisted ownership facts only. A common owner is not a permission or assigned scope. */
final class TrustedOwnership
{
    /** @param iterable<string> $businesses */
    public static function links(iterable $businesses): Collection
    {
        return DB::table('ownership_links as link')
            ->join('ownership_holders as holder', 'holder.id', '=', 'link.owner_id')
            ->whereIn('link.business_id', collect($businesses)->all())
            ->orderBy('link.owner_id')
            ->get(['link.id', 'link.business_id', 'link.owner_id'])->groupBy('business_id');
    }

    /** @return list<string> */
    public static function ownerIds(string $business): array
    {
        if (! Str::isUuid($business)) {
            return [];
        }

        return self::links([$business])->get($business, collect())->pluck('owner_id')->all();
    }

    /** @param list<string> $owners */
    public static function validOwnerSet(array $owners): bool
    {
        if ($owners === []) {
            return false;
        }

        foreach ($owners as $owner) {
            if (! is_string($owner) || ! Str::isUuid($owner)) {
                return false;
            }
        }

        return count(array_unique($owners)) === count($owners);
    }

    /** @param list<string> $left @param list<string> $right */
    public static function identicalNonEmptySets(array $left, array $right): bool
    {
        if (! self::validOwnerSet($left) || ! self::validOwnerSet($right)) {
            return false;
        }

        sort($left, SORT_STRING);
        sort($right, SORT_STRING);

        return $left === $right;
    }

    /** A live shared Owner ID, not a common name, user, or mapping. No authority is granted. */
    public static function sharesOwner(string $first, string $second): bool
    {
        if (! Str::isUuid($first) || ! Str::isUuid($second) || $first === $second) {
            return false;
        }

        return DB::table('ownership_links as first_link')
            ->join('ownership_links as second_link', 'second_link.owner_id', '=', 'first_link.owner_id')
            ->join('ownership_holders as holder', 'holder.id', '=', 'first_link.owner_id')
            ->where('first_link.business_id', $first)->where('second_link.business_id', $second)->exists();
    }

    /**
     * The factual Distributor–Shop owner-linked candidate (Master §7.5).
     * This is deliberately not an authority decision: an approved operation-specific governing
     * rule, assigned scope, association and permission are still required. Never use as a grant.
     */
    public static function mappedDistributorShopSharesOwner(string $distributor, string $shop): bool
    {
        if (! Str::isUuid($distributor) || ! Str::isUuid($shop) || $distributor === $shop) {
            return false;
        }

        return TrustedMappingContext::activeQuery()
            ->where('mapping.distributor_id', $distributor)
            ->where('mapping.shop_id', $shop)
            ->whereExists(function (Builder $owners): void {
                $owners->selectRaw('1')->from('ownership_links as distributor_owner')
                    ->join('ownership_links as shop_owner', 'shop_owner.owner_id', '=', 'distributor_owner.owner_id')
                    ->join('ownership_holders as shared_holder', 'shared_holder.id', '=', 'distributor_owner.owner_id')
                    ->whereColumn('distributor_owner.business_id', 'mapping.distributor_id')
                    ->whereColumn('shop_owner.business_id', 'mapping.shop_id');
            })->exists();
    }

}
