<?php

declare(strict_types=1);

namespace App\Accounts;

use App\Approval\ApprovalPolicyChanges;
use App\Approval\ApprovalPolicySources;
use App\Authorization\AssignedScope;
use App\Authorization\AuthorizationAudit;
use App\Authorization\AuthorizationBoundary;
use App\Authorization\AuthorizationVersion;
use App\Authorization\EffectiveGrants;
use App\Authorization\MainPortalAccess;
use App\Authorization\OrganizationBusinessRoles;
use App\Authorization\PermissionCatalogue;
use App\Clients\ClientActivation;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** Shared administrative account lifecycle for Organization, Sub-Portal, and Main Portal user accounts. */
final class AccountLifecycle
{
    private const TRANSITIONS = [
        'Pending Verification' => ['Terminated'],
        'Active' => ['Suspended', 'Deactivated', 'Terminated'],
        'Locked' => ['Active', 'Suspended', 'Deactivated', 'Terminated'],
        'Suspended' => ['Active', 'Deactivated', 'Terminated'],
        'Deactivated' => ['Active', 'Terminated'],
        'Terminated' => [],
    ];

    public function __construct(private readonly MainPortalAccess $access) {}

    public function canManage(string $actor, bool $provider, bool $portal = false): bool
    {
        return $this->access->allows($actor, $portal ? MainPortalAccess::ADMINISTRATION_PERMISSION : ($provider ? 'provider_users.manage' : MainPortalAccess::ADMINISTRATION_PERMISSION));
    }

    public function business(string $scope, bool $provider, bool $portal = false): string
    {
        if ($portal) {
            abort_unless(DB::table('business_identities')->where(['id' => $scope, 'kind' => 'Main Portal'])->exists(), 404);

            return $scope;
        }
        $business = $provider ? $scope : DB::table('customer_tenants')->where('id', $scope)->value('organization_id');
        abort_unless(is_string($business) && DB::table('business_identities')->where(['id' => $business,
            'kind' => $provider ? 'Sub-Portal' : 'Organization'])->exists(), 404);

        return $business;
    }

    public function show(string $actor, string $scope, string $code, bool $provider = false): array
    {
        abort_unless($this->canManage($actor, $provider), 403);
        $business = $this->business($scope, $provider);
        $account = $this->account($scope, $code, $provider)->first();
        abort_if($account === null, 404);

        return $this->representation($account->state, $business, $account->user_id);
    }

    public function showPortal(string $actor, string $portal, string $code): array
    {
        abort_unless($this->canManage($actor, false, true), 403);
        $this->business($portal, false, true);
        $account = $this->portalAccount($portal, $code)->first();
        abort_if($account === null, 404);

        return $this->representation($account->state, $portal, $account->user_id);
    }

    public function restrictPortal(string $actor, string $portal, string $code, array $input): array
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        abort_unless($this->canManage($actor, false, true), 403);
        $this->business($portal, false, true);
        AuthorizationBoundary::lockAuthorityInputs();
        abort_unless($this->canManage($actor, false, true), 403);
        $account = $this->portalAccount($portal, $code)->lockForUpdate()->first();
        abort_if($account === null, 404);
        $this->validateTransition($account, $input['expected_state'], $input['state']);
        abort_unless(trim($input['reason']) !== '', 422);
        $next = $input['state'];
        DB::table('portal_user_accounts')->where('user_id', $account->user_id)->update(['state' => $next, 'session_version' => (int) $account->session_version + 1]);
        if (in_array($next, ['Suspended', 'Deactivated', 'Terminated'], true)) {
            DB::table('portal_user_setups')->where('user_id', $account->user_id)->update(['temporary_hash' => null, 'temporary_expires_at' => null, 'otp_hash' => null, 'otp_expires_at' => null, 'session_digest' => null, 'session_expires_at' => null]);
        }
        if ($next === 'Terminated') {
            DB::table('users')->where('id', $account->user_id)->update(['password' => Hash::make(Str::random(64))]);
            DB::table('portal_user_setups')->where('user_id', $account->user_id)->delete();
        }
        AuthorizationVersion::bump($portal);
        app(AuthorizationAudit::class)->audit('portal_user.state_changed', $account->user_id, $actor, ['business_id' => $portal, 'from' => $account->state, 'to' => $next, 'reason' => $input['reason']]);

        return $this->representation($next, $portal, $account->user_id);
    }

    /** Bind a restoration to the exact account, business, session epoch and retained authority. */
    public function restorationPlan(string $actor, string $scope, string $code, string $expected, bool $provider = false): array
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        abort_unless($this->canManage($actor, $provider), 403);
        $businessId = $this->business($scope, $provider);
        AuthorizationBoundary::lockStructuralBusiness($businessId);
        abort_unless($this->canManage($actor, $provider), 403);
        $business = DB::table('business_identities')->where('id', $businessId)->first();
        abort_if($business === null, 404);
        $context = $provider ? $business : DB::table('customer_tenants')->where(['id' => $scope, 'organization_id' => $businessId])->lockForUpdate()->first();
        abort_if($context === null, 404);
        $account = $this->account($scope, $code, $provider)->lockForUpdate()->first();
        abort_if($account === null, 404);
        $this->validateTransition($account, $expected, 'Active');
        $user = $account->user_id;
        // Reuse the raw candidate query; a suspended user's effective grant query is intentionally empty.
        $grants = DB::query()->fromSub(EffectiveGrants::candidates($user, evidence: true), 'candidate')
            ->orderBy('business_id')->orderBy('action')->orderBy('source')->orderBy('role_id')->get()->all();
        $roleIds = OrganizationBusinessRoles::assignedRoles($user)->orderBy('role.id')->pluck('role.id')->all();
        $authority = [
            $context, $business, $account, $grants,
            DB::table('organization_business_roles')->whereIn('id', $roleIds)->orderBy('id')->get(['id', 'version'])->all(),
            DB::table('entity_role_grant_limits')->whereIn('role_id', $roleIds)->orderBy('role_id')->orderBy('action')->get()->all(),
            DB::table('role_clearance_grants')->whereIn('role_id', $roleIds)->orderBy('role_id')->get()->all(),
            DB::table('user_clearance_grants')->where('user_id', $user)->orderBy('business_id')->get()->all(),
            AuthorizationVersion::accountEpochs([$actor, $user]),
            AssignedScope::explicitTargets($user),
            DB::table('authorization_scope_profiles')->where('user_id', $user)->first(),
            DB::table('authorization_scope_kinds')->where('user_id', $user)->orderBy('entity_kind')->get()->all(),
            DB::table('authorization_scope_exclusions')->where('user_id', $user)->orderBy('business_id')->get()->all(),
            DB::table('customer_business_associations')->where('user_id', $user)->orderBy('business_id')->get()->all(),
            DB::table('entity_permission_denies')->where('user_id', $user)->orderBy('id')->get()->all(),
            DB::table('entity_deny_exceptions')->where('user_id', $user)->orderBy('id')->get()->all(),
            DB::table('entity_deny_exception_targets as target')->join('entity_deny_exceptions as exception', 'exception.id', '=', 'target.exception_id')
                ->where('exception.user_id', $user)->orderBy('target.exception_id')->orderBy('target.target_id')->get(['target.*'])->all(),
            DB::table('organization_access_delegations')->where('recipient_id', $user)->orderBy('id')->get()->all(),
            DB::table('business_identities')->where('parent_id', $business->id)->orderBy('id')->get()->all(),
            DB::table('entity_authorization_versions')->orderBy('business_id')->get()->all(),
            PermissionCatalogue::revision(),
            ApprovalPolicySources::fingerprint($business->id, $actor, ApprovalPolicySources::RESTORE_ACCOUNT),
        ];

        return ['tenant_id' => $provider ? null : $scope, 'business_id' => $business->id, 'user_id' => $user, 'code' => $code,
            'expected_state' => $expected, 'state' => 'Active', 'session_version' => (int) $account->session_version,
            'fingerprint' => hash('sha256', json_encode($authority, JSON_THROW_ON_ERROR))];
    }

    public function restrict(string $actor, string $scope, string $code, array $input, bool $provider = false): array
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        abort_unless($this->canManage($actor, $provider), 403);
        abort_if($input['state'] === 'Active', 422, 'Use the configured restoration workflow.');
        app(ApprovalPolicyChanges::class)->lockCatalogue();
        $business = $this->business($scope, $provider);
        AuthorizationBoundary::lockStructuralBusiness($business);
        abort_unless($this->canManage($actor, $provider), 403);
        $account = $this->account($scope, $code, $provider)->lockForUpdate()->first();
        abort_if($account === null, 404);
        $this->validateTransition($account, $input['expected_state'], $input['state']);
        // A compromised owner may be suspended; irreversible termination must not orphan the owner binding.
        abort_if($input['state'] === 'Terminated' && BusinessOwnerAccounts::isOwner($business, $account->user_id), 409,
            'Replace the designated Owner Account before termination.');

        return $this->apply($actor, $business, $account, $input['state'], $input['reason'], $provider);
    }

    /** Revalidate the exact plan and configured policy, including direct execution without stages. */
    public function restore(string $actor, array $plan, string $reason, ?string $approval): array
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        $provider = $plan['tenant_id'] === null;
        $scope = $provider ? $plan['business_id'] : $plan['tenant_id'];
        abort_unless($this->restorationPlan($actor, $scope, $plan['code'], $plan['expected_state'], $provider) === $plan, 409);
        if ($approval === null) {
            abort_unless(ApprovalPolicySources::resolve($plan['business_id'], ApprovalPolicySources::RESTORE_ACCOUNT, $actor)['stages'] === [], 422, 'Configured approval is required.');
        } else {
            app(ApprovalPolicyChanges::class)->requireCompletedPlan($actor, ApprovalPolicySources::RESTORE_ACCOUNT, $plan, $approval, $reason);
        }
        $account = $this->account($scope, $plan['code'], $provider)->lockForUpdate()->first();

        return $this->apply($actor, $plan['business_id'], $account, 'Active', $reason, $provider, $approval);
    }

    private function validateTransition(object $account, string $expected, string $next): void
    {
        abort_unless($account->state === $expected && in_array($next, self::TRANSITIONS[$account->state] ?? [], true), 409);
    }

    private function apply(string $actor, string $business, object $account, string $next, string $reason, bool $provider, ?string $approval = null): array
    {
        abort_unless(trim($reason) !== '', 422, 'An account lifecycle change requires a reason.');
        $id = $account->user_id;
        DB::table($provider ? 'provider_accounts' : 'customer_accounts')->where('user_id', $id)->update([
            'state' => $next, 'session_version' => (int) $account->session_version + 1,
        ]);
        $tokens = $next === 'Active' ? 0 : ClientActivation::revokeUserInstances($id);
        if (in_array($next, ['Suspended', 'Deactivated'], true)) {
            DB::table($provider ? 'provider_user_setups' : 'organization_user_setups')->where(['user_id' => $id, 'purpose' => 'recovery'])->update([
                'temporary_hash' => null, 'temporary_expires_at' => null, 'otp_hash' => null, 'otp_expires_at' => null,
                'session_digest' => null, 'session_expires_at' => null,
            ]);
        }
        if ($next === 'Terminated') {
            DB::table('users')->where('id', $id)->update(['password' => Hash::make(Str::random(64))]);
            Authenticator::revokeForTermination($id);
            DB::table($provider ? 'provider_user_setups' : 'organization_user_setups')->where('user_id', $id)->delete();
            if (! $provider) {
                DB::table('customer_business_associations')->where('user_id', $id)->update(['active' => false]);
            }
        }
        AuthorizationVersion::bump($business);
        app(AuthorizationAudit::class)->audit($provider ? 'provider_user.state_changed' : 'organization_user.state_changed', $id, $actor, [
            'business_id' => $business, ($provider ? 'provider_id' : 'tenant_id') => $provider ? $business : $account->tenant_id,
            'from' => $account->state, 'to' => $next, 'reason' => $reason, 'approval_id' => $approval, 'revoked_user_tokens' => $tokens,
        ]);

        return $this->representation($next, $business, $id);
    }

    public function accounts(string $scope, bool $provider = false): Builder
    {
        return AuthorizationBoundary::unambiguousAccount(
            DB::table(($provider ? 'provider_accounts' : 'customer_accounts').' as account')->join('users', 'users.id', '=', 'account.user_id')
                ->where($provider ? 'account.provider_id' : 'account.tenant_id', $scope),
            'account.user_id',
        );
    }

    public function account(string $scope, string $code, bool $provider = false): Builder
    {
        return $this->accounts($scope, $provider)->where('users.code', $code)->select('account.*');
    }

    private function portalAccount(string $portal, string $code): Builder
    {
        return AuthorizationBoundary::unambiguousAccount(
            DB::table('portal_user_accounts as account')->join('users', 'users.id', '=', 'account.user_id')
                ->where('account.portal_id', $portal)->where('users.code', $code),
            'account.user_id',
        )->select('account.*');
    }

    private function representation(string $state, string $business, string $user): array
    {
        $transitions = self::TRANSITIONS[$state] ?? [];
        if (BusinessOwnerAccounts::isOwner($business, $user)) {
            $transitions = array_values(array_diff($transitions, ['Terminated']));
        }

        return ['state' => $state, 'allowed_transitions' => $transitions];
    }
}
