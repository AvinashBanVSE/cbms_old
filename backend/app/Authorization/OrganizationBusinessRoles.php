<?php

declare(strict_types=1);

namespace App\Authorization;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class OrganizationBusinessRoles
{
    /** Stored role candidates; not an authorization decision. */
    public static function candidates(?string $user): Builder
    {
        return self::assignedRoles($user)
            ->join('organization_role_permissions as permission', 'permission.role_id', '=', 'role.id');
    }

    /** Current assigned roles independent of whether they contain action permissions. */
    public static function assignedRoles(?string $user): Builder
    {
        return DB::table('organization_role_assignments as assignment')
            ->join('organization_business_roles as role', 'role.id', '=', 'assignment.role_id')
            ->join('business_identities as role_entity', 'role_entity.id', '=', 'role.business_id')
            ->when($user !== null, fn (Builder $query) => $query->where('assignment.user_id', $user))
            ->where('role.archived', false);
    }

    /** Stored assigned role permissions for administrative change-impact analysis, not enforcement. */
    public static function permissionsFor(string $user): Builder
    {
        return self::candidates($user)->select('role.business_id', 'permission.action');
    }

    public static function businessKind(string $tenant, string $business): string
    {
        $kind = DB::table('customer_tenants as tenant')->join('business_identities as business', 'business.parent_id', '=', 'tenant.organization_id')
            ->where('tenant.id', $tenant)->where('business.id', $business)->whereIn('business.kind', ['Shop', 'Distributor'])
            ->value('business.kind');
        abort_if($kind === null, 404);

        return $kind;
    }
}
