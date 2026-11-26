<?php

declare(strict_types=1);

namespace App\Authorization;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Current entity-specific clearance; never an action grant or a substitute for scope. */
final class EffectiveClearance
{
    private static function directSensitive(): Builder
    {
        return DB::table('user_clearance_grants as clearance')
            ->where('clearance.classification', DataClassification::Sensitive->value);
    }

    private static function roleSensitive(string $user): Builder
    {
        return OrganizationBusinessRoles::assignedRoles($user)
            ->join('role_clearance_grants as clearance', 'clearance.role_id', '=', 'role.id')
            ->where('clearance.classification', DataClassification::Sensitive->value);
    }

    /** Stored clearance impact, not an effective access decision; scope may currently block it. */
    public static function retainedSensitive(string $user, string $business): bool
    {
        return self::directSensitive()->where('clearance.user_id', $user)->where('clearance.business_id', $business)->exists()
            || self::roleSensitive($user)->where('role.business_id', $business)->exists();
    }

    public static function resolve(string $user, string $business): ?DataClassification
    {
        if (! Str::isUuid($user) || ! Str::isUuid($business)) {
            return null;
        }

        $direct = self::directSensitive()
            ->whereColumn('clearance.user_id', 'principal.id')
            ->whereColumn('clearance.business_id', 'entity.id')
            ->selectRaw('1');

        $roles = self::roleSensitive($user)
            ->whereColumn('role.business_id', 'entity.id')
            ->whereColumn('assignment.user_id', 'principal.id')
            ->selectRaw('1');

        $query = AuthorizationBoundary::apply(
            DB::table('business_identities as entity')->crossJoin('users as principal')
                ->where('entity.id', $business)->where('principal.id', $user),
            'entity',
            'principal.id',
        );
        // One statement: eligibility and both clearance sources use the same database snapshot.
        $row = $query->select('entity.id')->selectSub($direct->limit(1), 'direct_sensitive')
            ->selectSub($roles->limit(1), 'role_sensitive')->first();

        if ($row === null) {
            return null;
        }

        return $row->direct_sensitive !== null || $row->role_sensitive !== null
            ? DataClassification::Sensitive
            : DataClassification::Normal;
    }
}
