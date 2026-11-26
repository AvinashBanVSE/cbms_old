<?php

declare(strict_types=1);

namespace App\Authorization;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** D2: independent assigned scope; an exclusion always subtracts, even from explicit rows. */
final class AssignedScope
{
    public const SELECTORS = ['self', 'selected', 'snapshot', 'future'];

    /** Internal, qualified SQL identifiers only. Membership and grants are separate predicates. */
    public static function apply(Builder $query, string $entity, string $principal): Builder
    {
        return $query->where(function (Builder $scope) use ($entity, $principal): void {
            $scope->where(function (Builder $customer) use ($entity, $principal): void {
                $customer->whereIn($entity.'.kind', AuthorizationBoundary::CUSTOMER_KINDS)
                    ->whereExists(fn (Builder $explicit) => $explicit->selectRaw('1')->from('customer_business_scopes as assigned_customer_scope')
                        ->whereColumn('assigned_customer_scope.user_id', $principal)
                        ->whereColumn('assigned_customer_scope.business_id', $entity.'.id'));
            })->orWhere(function (Builder $platform) use ($entity, $principal): void {
                $platform->whereIn($entity.'.kind', ['Main Portal', 'Sub-Portal'])
                    ->whereExists(fn (Builder $explicit) => $explicit->selectRaw('1')->from('entity_user_scopes as assigned_platform_scope')
                        ->whereColumn('assigned_platform_scope.user_id', $principal)
                        ->whereColumn('assigned_platform_scope.business_id', $entity.'.id'));
            })->orWhere(function (Builder $future) use ($entity, $principal): void {
                $future->whereIn($entity.'.kind', AuthorizationBoundary::CUSTOMER_KINDS)
                    ->whereExists(function (Builder $profile) use ($entity, $principal): void {
                        $profile->selectRaw('1')->from('authorization_scope_profiles as future_scope')
                            ->join('authorization_scope_kinds as future_kind', 'future_kind.user_id', '=', 'future_scope.user_id')
                            ->where('future_scope.selector', 'future')
                            ->whereColumn('future_scope.user_id', $principal)
                            ->whereColumn('future_kind.entity_kind', $entity.'.kind')
                            ->where(function (Builder $anchor) use ($entity): void {
                                $anchor->where(fn (Builder $root) => $root->where($entity.'.kind', 'Organization')->whereColumn('future_scope.anchor_id', $entity.'.id'))
                                    ->orWhere(fn (Builder $child) => $child->whereIn($entity.'.kind', ['Distributor', 'Shop'])->whereColumn('future_scope.anchor_id', $entity.'.parent_id'));
                            });
                    });
            });
        })->whereNotExists(fn (Builder $exclusion) => $exclusion->selectRaw('1')->from('authorization_scope_exclusions as assigned_exclusion')
            ->whereColumn('assigned_exclusion.user_id', $principal)
            ->whereColumn('assigned_exclusion.business_id', $entity.'.id'));
    }

    public static function contains(string $user, string $business): bool
    {
        return self::apply(DB::table('business_identities as scope_entity')->crossJoin('users as scope_principal')
            ->where('scope_entity.id', $business)->where('scope_principal.id', $user), 'scope_entity', 'scope_principal.id')->exists();
    }

    /** Assignment snapshots include explicit rows even if the corresponding membership is currently inactive. */
    public static function explicitTargets(string $user): array
    {
        return DB::table('customer_business_scopes')->where('user_id', $user)->pluck('business_id')
            ->merge(DB::table('entity_user_scopes')->where('user_id', $user)->pluck('business_id'))
            ->unique()->sort()->values()->all();
    }
}
