<?php

declare(strict_types=1);

namespace App\Authorization;

use App\Accounts\AccountRecovery;
use App\Accounts\PortalOwnerAccount;
use App\Accounts\PortalUserAccount;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ProviderAccess
{
    public const DIRECTORY = 'provider.organizations.view';

    /**
     * Delegates the action-level decision to the central evaluator, so Sub-Portal authority is a
     * presentation of one authoritative policy rather than an independent check.
     */
    public function allows(string $user, string $business, string $action): bool
    {
        $decision = app(AuthorizationEvaluator::class)->decide($user, $business);

        return $decision->kind === 'Sub-Portal' && $decision->allows($action);
    }

    /**
     * The provider directory context this user may read, discovered through the one authoritative
     * grant resolver. Returns null when the user holds no effective Sub-Portal directory grant.
     */
    public function directoryFor(string $user): ?object
    {
        return $this->directoryScope($user)->select('provider.id', 'provider.professional_name')->first();
    }

    /**
     * Query-level scope of the provider directory: the user's effective Sub-Portal directory grants
     * through `EffectiveGrants` (direct provider grant plus role grant), bounded to an active provider
     * relationship and an active Sub-Portal, and overlaid with explicit prohibitions. This is the list
     * counterpart of the action-level decision, on the same deny predicate.
     */
    public function directoryScope(string $user): Builder
    {
        return DB::table('business_identities as provider')
            ->join('provider_accounts as account', function ($join) use ($user): void {
                $join->on('account.provider_id', '=', 'provider.id')
                    ->where('account.user_id', $user)->where('account.state', 'Active');
            })
            ->joinSub(EffectiveGrants::for($user, null), 'grant', 'grant.business_id', '=', 'provider.id')
            ->where('provider.kind', 'Sub-Portal')->where('provider.operational_state', 'Active')
            ->where('grant.action', self::DIRECTORY)
            ->select('provider.id');
    }

    public static function sessionAccount(string $user): ?object
    {
        $owner = PortalOwnerAccount::sessionAccount($user);
        if ($owner !== null) {
            return $owner;
        }
        $portalUser = PortalUserAccount::sessionAccount($user);
        if ($portalUser !== null) {
            $setup = DB::table('portal_user_setups')->where('user_id', $user)->first(['temporary_hash', 'temporary_expires_at']);
            if ($setup?->temporary_hash !== null && $setup?->temporary_expires_at !== null && now()->lt($setup->temporary_expires_at)) {
                $portalUser->state = 'Password Change Required';
            }

            return $portalUser;
        }
        if (! AuthorizationBoundary::hasUnambiguousAccount($user)) {
            return (object) ['state' => 'Suspended', 'session_version' => -1];
        }
        $account = DB::table('customer_accounts')->where('user_id', $user)->first(['state', 'session_version']);
        $provider = $account === null;

        $account ??= DB::table('provider_accounts as account')
            ->join('business_identities as provider', 'provider.id', '=', 'account.provider_id')
            ->where('account.user_id', $user)->select('account.session_version')
            ->selectRaw("CASE WHEN provider.kind = 'Sub-Portal' AND provider.operational_state = 'Active' THEN account.state ELSE 'Suspended' END AS state")
            ->first();
        if ($account?->state === 'Active' && AccountRecovery::pendingProofs($provider)->where('user_id', $user)->exists()) {
            $account->state = 'Password Change Required';
        }

        return $account;
    }
}
