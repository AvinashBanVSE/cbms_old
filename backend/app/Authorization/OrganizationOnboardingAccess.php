<?php

declare(strict_types=1);

namespace App\Authorization;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class OrganizationOnboardingAccess
{
    public const PERMISSION = 'organization_users.provision';

    public const RECOVERY = 'organization_users.recover';

    public function __construct(private readonly MainPortalAccess $portal) {}

    /**
     * Returns whether the caller is acting under Main Portal authority.
     */
    public function requireFor(string $tenant, bool $lock = false, string $permission = self::PERMISSION): bool
    {
        $user = Auth::id();
        abort_if($user === null, 401);
        $authority = $this->authorityFor((string) $user, $tenant, $lock, $permission);
        abort_if($authority === null, 403);

        return $authority;
    }

    /** True for Main Portal, false for the exact customer onboarding authority, null if denied. */
    public function authorityFor(string $user, string $tenant, bool $lock = false, string $permission = self::PERMISSION): ?bool
    {
        if ($lock) {
            AuthorizationBoundary::lockAuthorityInputs();
            DB::table('customer_tenants')->where('id', $tenant)->lockForUpdate()->first(['id']);
        }
        if ($this->portal->allows($user, MainPortalAccess::ADMINISTRATION_PERMISSION)) {
            return true;
        }
        // The effective-grant subquery contains UNION sources; lock the concrete inputs,
        // not the derived authorization result.
        $authorized = $this->assignments($user, $permission)->where('tenant.id', $tenant);

        return $authorized->first(['tenant.id']) !== null ? false : null;
    }

    /** Retained administrative grants are a restriction on local credential issuance, not effective authority. */
    public static function requireLocalCredentialTarget(string $actor, string $target): void
    {
        abort_if($actor === $target || DB::query()->fromSub(EffectiveGrants::candidates($target), 'retained_grants')
            ->whereIn('retained_grants.action', [self::PERMISSION, self::RECOVERY, AccountRecoveryAccess::PROTECTED_RECOVERY])->exists(), 403);
    }

    public function contextFor(string $user, string $permission = self::PERMISSION): ?object
    {
        return $this->assignments($user, $permission)->first(['tenant.id as tenant_id', 'organization.professional_name']);
    }

    private function assignments(string $user, string $permission): Builder
    {
        return DB::table('customer_accounts as account')
            ->join('customer_tenants as tenant', 'tenant.id', '=', 'account.tenant_id')
            ->join('business_identities as organization', 'organization.id', '=', 'tenant.organization_id')
            ->join('customer_business_associations as association', function ($join): void {
                $join->on('association.user_id', '=', 'account.user_id')->on('association.business_id', '=', 'organization.id')
                    ->where('association.active', true);
            })->joinSub(CustomerPermissionGrants::forUser($user), 'permission', function ($join) use ($permission): void {
                $join->on('permission.user_id', '=', 'account.user_id')->on('permission.business_id', '=', 'organization.id')
                    ->where('permission.action', $permission);
            })
            ->where('account.user_id', $user)->where('account.state', 'Active')
            ->whereIn('permission.action', PermissionCatalogue::actions('Organization'))
            ->where('organization.kind', 'Organization')->where('organization.operational_state', 'Active');
    }
}
