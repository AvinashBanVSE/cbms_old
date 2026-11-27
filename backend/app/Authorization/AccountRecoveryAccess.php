<?php

declare(strict_types=1);

namespace App\Authorization;

use App\Accounts\BusinessOwnerAccounts;
use App\Accounts\PortalOwnerAccount;
use Illuminate\Support\Facades\DB;

/** Recovery-specific hierarchy. Ownership designation does not confer a permission. */
final class AccountRecoveryAccess
{
    public const PROVIDER_OWNER_RECOVERY = 'provider.organizations.recover_owner';

    public const PROTECTED_RECOVERY = 'organization_users.recover_protected';

    public function __construct(private readonly MainPortalAccess $portal, private readonly OrganizationOnboardingAccess $onboarding, private readonly ProviderAccess $provider) {}

    public function organizationAuthority(string $actor, string $tenant, bool $lock = false): string
    {
        $query = DB::table('customer_tenants')->where('id', $tenant);
        if ($lock) {
            AuthorizationBoundary::lockAuthorityInputs();
            $query->lockForUpdate();
        }
        $context = $query->first();
        if ($this->portal->allows($actor, MainPortalAccess::ADMINISTRATION_PERMISSION)) {
            return 'main';
        }
        abort_if($context === null, 403);
        if ($this->provider->allows($actor, $context->provider_id, self::PROVIDER_OWNER_RECOVERY)) {
            return 'provider';
        }
        abort_unless($this->onboarding->authorityFor($actor, $tenant, $lock, OrganizationOnboardingAccess::RECOVERY) === false, 403);
        if (BusinessOwnerAccounts::isOwner($context->organization_id, $actor)) {
            return 'owner';
        }

        return $this->onboarding->authorityFor($actor, $tenant, $lock, self::PROTECTED_RECOVERY) === false ? 'delegated' : 'local';
    }

    public function providerAuthority(string $actor): string
    {
        abort_unless($this->portal->allows($actor, 'provider_users.manage'), 403);

        return 'main';
    }

    public function requireTarget(string $authority, string $actor, string $business, string $target, bool $replace): void
    {
        abort_if($actor === $target || PortalOwnerAccount::binding()->where('owner_user_id', $target)->exists(), 403);
        $owner = BusinessOwnerAccounts::isOwner($business, $target);
        if ($authority === 'provider') {
            abort_unless($owner, 404);
        } elseif ($authority === 'delegated') {
            // Delegation never grants recovery over the legal Owner; that remains with the parent.
            abort_if($owner, 403);
        } elseif ($authority === 'local') {
            abort_if($owner || $replace, 403);
            OrganizationOnboardingAccess::requireLocalCredentialTarget($actor, $target);
        } else {
            abort_unless(in_array($authority, ['main', 'owner'], true), 403);
        }
    }
}
