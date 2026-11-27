<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Accounts\AccountProvisioning;
use App\Accounts\SetupDelivery;
use App\Accounts\SetupOtpPolicy;
use App\Approval\ApprovalPolicyChanges;
use App\Authorization\AuthorizationBoundary;
use App\Authorization\MainPortalAccess;
use App\Authorization\OrganizationOnboardingAccess;
use App\Configuration\OrganizationCredentialPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class OrganizationUserController
{
    public function __construct(
        private readonly MainPortalAccess $access,
        private readonly OrganizationCredentialPolicy $policy,
        private readonly OrganizationOnboardingAccess $onboarding,
    ) {}

    public function effectivePolicy(string $tenant): JsonResponse
    {
        $this->onboarding->requireFor($tenant);

        return response()->json($this->policy->resolve($tenant))->header('Cache-Control', 'no-store');
    }

    public function configureProvider(Request $request, string $provider): JsonResponse
    {
        $this->access->requirePermission('organization_users.manage');
        abort_unless(DB::table('business_identities')->where('id', $provider)->whereIn('kind', ['Main Portal', 'Sub-Portal'])->exists(), 404);
        $input = $request->validate(['mode' => ['required', Rule::in(OrganizationCredentialPolicy::MODES)]]);
        DB::transaction(function () use ($provider, $input): void {
            AuthorizationBoundary::lockAuthorityInputs();
            $this->access->requirePermission(MainPortalAccess::ADMINISTRATION_PERMISSION);
            abort_unless(DB::table('business_identities')->where('id', $provider)->whereIn('kind', ['Main Portal', 'Sub-Portal'])->lockForUpdate()->first(['id']) !== null, 404);
            DB::table('provider_credential_defaults')->upsert([
                'provider_id' => $provider, 'mode' => $input['mode'],
            ], ['provider_id'], ['mode']);
            $this->record($provider, 'organization_user.provider_default_changed');
        });

        return response()->json($input);
    }

    public function configure(Request $request, string $tenant): JsonResponse
    {
        $this->access->requirePermission('organization_users.manage');
        abort_unless(DB::table('customer_tenants')->where('id', $tenant)->exists(), 404);
        $input = $request->validate(['mode' => ['required', Rule::in([...OrganizationCredentialPolicy::MODES, 'inherit'])]]);
        DB::transaction(function () use ($tenant, $input): void {
            AuthorizationBoundary::lockAuthorityInputs();
            $this->access->requirePermission(MainPortalAccess::ADMINISTRATION_PERMISSION);
            abort_unless(DB::table('customer_tenants')->where('id', $tenant)->lockForUpdate()->first(['id']) !== null, 404);
            if ($input['mode'] === 'inherit') {
                DB::table('organization_credential_policies')->where('tenant_id', $tenant)->delete();
            } else {
                DB::table('organization_credential_policies')->upsert([
                    'tenant_id' => $tenant, 'mode' => $input['mode'],
                ], ['tenant_id'], ['mode']);
            }
            $this->record($tenant, 'organization_user.policy_changed');
        });

        return $this->effectivePolicy($tenant);
    }

    public function store(Request $request, string $tenant, ApprovalPolicyChanges $changes): JsonResponse
    {
        $this->onboarding->requireFor($tenant);
        $input = $request->validate([
            'email' => 'required|email|max:254',
            'business_id' => 'required|uuid',
            'actions' => 'required|array|list|max:'.AccountProvisioning::maxCustomerActions(),
            'actions.*' => 'required|string|distinct',
            'reason' => 'sometimes|required|string|max:500',
            'independent_reviewers' => 'missing', 'reviewers' => 'missing',
        ]);
        $result = $changes->submitProvisioning((string) Auth::id(), $input['business_id'], $tenant, $input['email'], $input['actions'], $input);

        return $this->provisioningResponse($tenant, $result, 201);
    }

    public function provisioningApprovals(string $tenant, string $business, ApprovalPolicyChanges $changes): JsonResponse
    {
        abort_unless(Auth::check(), 401);

        return response()->json($changes->provisioningInbox((string) Auth::id(), $business, $tenant))->header('Cache-Control', 'no-store');
    }

    public function decideProvisioning(Request $request, string $tenant, string $business, string $change, ApprovalPolicyChanges $changes): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $decision = $request->validate(['decision' => 'required|in:approve,reject'])['decision'];

        return $this->provisioningResponse($tenant, $changes->decideProvisioning((string) Auth::id(), $business, $tenant, $change, $decision), 200);
    }

    private function provisioningResponse(string $tenant, array $result, int $success): JsonResponse
    {
        if (isset($result['user_code'])) {
            $result['delivery'] = $this->issue($tenant, $result['user_code'], $result['_provisioning_actor'] ?? null) ? 'sent' : 'failed';
        }
        unset($result['_provisioning_actor']);

        return response()->json($result, ($result['status'] ?? null) === 'pending' ? 202 : $success)->header('Cache-Control', 'no-store');
    }

    public function reissue(Request $request, string $tenant): JsonResponse
    {
        $this->onboarding->requireFor($tenant);
        $input = $request->validate(['code' => 'required|regex:/^[A-Z]{2}[0-9]{4}$/']);
        SetupDelivery::requireMailer();
        $sent = $this->issue($tenant, $input['code']);

        return response()->json(['delivery' => $sent ? 'sent' : 'failed']);
    }

    public function revokeOnboarding(Request $request, string $tenant): JsonResponse
    {
        $this->access->requirePermission('organization_users.manage');
        $data = $request->validate([
            'code' => 'required|regex:/^[A-Z]{2}[0-9]{4}$/',
            'permission' => ['sometimes', Rule::in(AccountProvisioning::ROOT_ACTIONS)],
            'reviewers' => 'missing', 'independent_reviewers' => 'missing',
            'reason' => 'required|string|max:500',
        ]);
        $organization = DB::table('customer_tenants')->where('id', $tenant)->value('organization_id');
        abort_if($organization === null, 404);
        $result = app(ApprovalPolicyChanges::class)->submitRootGrant((string) Auth::id(), $tenant, $organization, $data['code'],
            $data['permission'] ?? OrganizationOnboardingAccess::PERMISSION, false, $data['reason'], requireExisting: true);

        return ($result['status'] ?? null) === 'pending'
            ? response()->json($result, 202)->header('Cache-Control', 'no-store')
            : response()->json(['status' => 'revoked']);
    }

    private function issue(string $tenant, string $code, ?string $provisioningActor = null): bool
    {
        [$temporary, $otp] = DB::transaction(function () use ($tenant, $code, $provisioningActor): array {
            AuthorizationBoundary::lockAuthorityInputs();
            $organization = DB::table('customer_tenants')->where('id', $tenant)->value('organization_id');
            abort_if($organization === null || DB::table('business_identities')->where(['id' => $organization, 'kind' => 'Organization'])->where('operational_state', '!=', 'Closed')->lockForUpdate()->first(['id']) === null, 404);
            $issuer = $provisioningActor ?? (string) Auth::id();
            $mainPortal = $this->onboarding->authorityFor($issuer, $tenant, lock: true);
            abort_if($mainPortal === null, 403);
            $account = AuthorizationBoundary::unambiguousAccount(
                DB::table('customer_accounts')->join('users', 'users.id', '=', 'customer_accounts.user_id')
                    ->where('tenant_id', $tenant)->where('state', 'Pending Verification')->where('code', $code),
                'customer_accounts.user_id',
            )->select('users.id')->lockForUpdate()->first();
            abort_if($account === null, 404);
            if (! $mainPortal) {
                OrganizationOnboardingAccess::requireLocalCredentialTarget($issuer, $account->id);
            }
            $setup = DB::table('organization_user_setups')->where(['user_id' => $account->id, 'purpose' => 'setup']);
            $previous = $setup->lockForUpdate()->first();
            abort_if($previous === null || ($provisioningActor !== null && (int) $previous->issue_count !== 0), 409);
            abort_if($previous->issue_count >= 4 || ($previous->last_issued_at !== null && now()->subMinute()->lt($previous->last_issued_at)), 429);
            $mode = $previous->mode;
            $temporary = $mode !== 'otp' ? Str::random(32) : null;
            $otp = $mode !== 'temporary_password' ? sprintf('%06d', random_int(0, 999999)) : null;
            $issuedAt = now();
            $setup->update([
                'issue_count' => $previous->issue_count + 1,
                'last_issued_at' => $issuedAt,
                'temporary_hash' => $temporary ? Hash::make($temporary) : null,
                'otp_hash' => $otp !== null ? Hash::make($otp) : null,
                'temporary_expires_at' => $temporary ? now()->addMinutes(15) : null,
                'otp_expires_at' => $otp !== null ? $issuedAt->copy()->addMinutes(SetupOtpPolicy::minutes()) : null,
                'session_digest' => null, 'session_expires_at' => null,
            ]);
            $this->record($account->id, 'organization_user.credentials_reissued');

            return [$temporary, $otp];
        }, attempts: 3);

        return SetupDelivery::send($tenant, $code, $temporary, $otp);
    }

    private function record(string $subject, string $action): void
    {
        DB::table('portal_events')->insert([
            'id' => Str::uuid7()->toString(), 'action' => $action, 'subject_id' => $subject,
            'actor_id' => Auth::id(), 'recorded_at' => now(),
        ]);
    }
}
