<?php

declare(strict_types=1);

namespace App\Authorization;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** The authoritative relational effective-grant query shared by action and discovery paths. */
final class EffectiveGrants
{
    /** @return Builder Effective {business_id, action} rows for one principal. */
    public static function for(string $user, ?string $business, ?string $target = null): Builder
    {
        return self::forPrincipals($user, $business, $target)->select('grant.business_id', 'grant.action')->distinct();
    }

    /**
     * Effective {user_id, business_id, action} rows. A null user is for correlated, cross-principal
     * checks (e.g. a delegation issuer), not an unbounded response to an application caller.
     * Each grant is bound to its own principal and entity before catalogue and deny evaluation.
     */
    public static function forPrincipals(?string $user, ?string $business = null, ?string $target = null, bool $evidence = false): Builder
    {
        $sources = self::candidates($user, $business, $evidence);
        $query = DB::table('business_identities as entity')
            ->joinSub($sources, 'grant', 'grant.business_id', '=', 'entity.id')
            ->join('users as grant_principal', 'grant_principal.id', '=', 'grant.user_id')
            ->join('permission_definitions as definition', 'definition.code', '=', 'grant.action')
            ->joinSub(PermissionCatalogue::registeredApplicability(), 'applicability', function ($join): void {
                $join->on('applicability.permission_id', '=', 'definition.id')
                    ->on('applicability.entity_kind', '=', 'entity.kind');
            })
            ->where('definition.active', true)
            ->select('grant.user_id', 'grant.business_id', 'grant.action');

        if ($evidence) {
            $query->addSelect('grant.source', 'grant.role_id');
        }

        AuthorizationBoundary::apply($query, 'entity', 'grant.user_id');
        if ($target !== null) {
            RecordTargets::constrain($query, 'entity', 'grant.action', $target);
        }
        $denyPredicate = self::denyBlocks('grant.user_id', 'grant.business_id', 'grant.action', $target);
        if ($evidence) {
            // Keep candidate provenance even when an applicable deny defeats the grant.
            // The same predicate determines whether each candidate survives enforcement.
            $restriction = DB::query();
            $denyPredicate($restriction);

            return $query->selectSub($restriction->limit(1), 'blocked');
        }

        return $query->whereNotExists($denyPredicate);
    }

    /** Stored positive candidates before catalogue availability, boundary and deny checks.
     * For change-impact analysis only; never an authorization decision.
     */
    public static function candidates(?string $user, ?string $business = null, bool $evidence = false): Builder
    {
        $portal = DB::table('portal_grants as portal_grant')
            ->join('business_identities as portal_entity', 'portal_entity.id', '=', 'portal_grant.business_id')
            ->where('portal_entity.kind', 'Main Portal')
            ->when($user !== null, fn (Builder $query) => $query->where('portal_grant.user_id', $user))
            ->when($business !== null, fn (Builder $query) => $query->where('portal_grant.business_id', $business))
            ->select('portal_grant.user_id', 'portal_grant.business_id', 'portal_grant.permission as action');

        $provider = DB::table('provider_account_permissions as provider_grant')
            ->join('provider_accounts as provider_account', 'provider_account.user_id', '=', 'provider_grant.user_id')
            ->join('business_identities as provider_entity', 'provider_entity.id', '=', 'provider_account.provider_id')
            ->where('provider_entity.kind', 'Sub-Portal')
            ->when($user !== null, fn (Builder $query) => $query->where('provider_grant.user_id', $user))
            ->when($business !== null, fn (Builder $query) => $query->where('provider_account.provider_id', $business))
            ->select('provider_grant.user_id', 'provider_account.provider_id as business_id', 'provider_grant.permission as action');

        $customer = DB::table('customer_permissions as customer_grant')
            ->join('business_identities as customer_entity', 'customer_entity.id', '=', 'customer_grant.business_id')
            ->whereIn('customer_entity.kind', AuthorizationBoundary::CUSTOMER_KINDS)
            ->when($user !== null, fn (Builder $query) => $query->where('customer_grant.user_id', $user))
            ->when($business !== null, fn (Builder $query) => $query->where('customer_grant.business_id', $business))
            ->select('customer_grant.user_id', 'customer_grant.business_id', 'customer_grant.action');

        $roles = OrganizationBusinessRoles::candidates($user)
            ->when($business !== null, fn (Builder $query) => $query->where('role.business_id', $business))
            ->select('assignment.user_id', 'role.business_id', 'permission.action');

        if ($evidence) {
            $portal->selectRaw("'portal_direct' as source, NULL as role_id");
            $provider->selectRaw("'provider_direct' as source, NULL as role_id");
            $customer->selectRaw("'customer_direct' as source, NULL as role_id");
            $roles->selectRaw("'governed_role' as source, CAST(role.id AS VARCHAR(36)) as role_id");
        }

        // Deduplicate equivalent positive grants across all sources before applying restrictions.
        return $portal->union($provider)->union($customer)->union($roles);
    }

    /** Each restriction belongs to exactly its own principal, entity and action (D1). */
    public static function denyBlocks(string $principal, string $business, string $action, ?string $target): \Closure
    {
        return function (Builder $deny) use ($principal, $business, $action, $target): void {
            $deny->selectRaw('1')->from('entity_permission_denies as restriction')
                ->whereColumn('restriction.user_id', $principal)
                ->whereColumn('restriction.business_id', $business)
                ->whereColumn('restriction.action', $action)
                ->where(fn (Builder $expiry) => $expiry->whereNull('restriction.expires_at')->orWhere('restriction.expires_at', '>', now()))
                ->whereNotExists(EntityRoleAccess::carvesOut('restriction.id', $target));
        };
    }
}
