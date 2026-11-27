<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Accounts\SetupDelivery;
use App\Accounts\SetupOtpPolicy;
use App\Approval\ApprovalPolicyChanges;
use App\Authorization\AuthorizationBoundary;
use App\Authorization\MainPortalAccess;
use App\Authorization\ProviderAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final class ProviderUserController
{
    public function __construct(private readonly MainPortalAccess $portal, private readonly ProviderAccess $access) {}

    public function store(Request $request, string $provider, ApprovalPolicyChanges $changes): JsonResponse
    {
        $this->portal->requirePermission('provider_users.manage');
        $input = $request->validate([
            'email' => 'required|email|max:254', 'permission' => 'required|in:'.ProviderAccess::DIRECTORY,
            'reason' => 'sometimes|required|string|max:500',
            'independent_reviewers' => 'missing', 'reviewers' => 'missing',
        ]);
        $result = $changes->submitProvisioning((string) Auth::id(), $provider, null, $input['email'], [$input['permission']], $input);

        return $this->provisioningResponse($provider, $result, 201);
    }

    public function provisioningApprovals(string $provider, ApprovalPolicyChanges $changes): JsonResponse
    {
        abort_unless(Auth::check(), 401);

        return response()->json($changes->provisioningInbox((string) Auth::id(), $provider, null))->header('Cache-Control', 'no-store');
    }

    public function decideProvisioning(Request $request, string $provider, string $change, ApprovalPolicyChanges $changes): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $decision = $request->validate(['decision' => 'required|in:approve,reject'])['decision'];

        return $this->provisioningResponse($provider, $changes->decideProvisioning((string) Auth::id(), $provider, null, $change, $decision), 200);
    }

    private function provisioningResponse(string $provider, array $result, int $success): JsonResponse
    {
        if (isset($result['user_code'])) {
            $result['delivery'] = $this->issue($provider, $result['user_code'], $result['_provisioning_actor'] ?? null) ? 'sent' : 'failed';
        }
        unset($result['_provisioning_actor']);

        return response()->json($result, ($result['status'] ?? null) === 'pending' ? 202 : $success)->header('Cache-Control', 'no-store');
    }

    public function reissue(Request $request, string $provider): JsonResponse
    {
        $this->portal->requirePermission('provider_users.manage');
        $input = $request->validate(['code' => 'required|regex:/^[A-Z]{2}[0-9]{4}$/']);
        SetupDelivery::requireMailer();

        return response()->json(['delivery' => $this->issue($provider, $input['code']) ? 'sent' : 'failed']);
    }

    public function organizations(): JsonResponse
    {
        $user = Auth::id();
        abort_if($user === null, 401);
        $provider = $this->access->directoryFor((string) $user);
        abort_if($provider === null, 403);
        $organizations = DB::table('customer_tenants as tenant')
            ->join('business_identities as organization', 'organization.id', '=', 'tenant.organization_id')
            ->where('tenant.provider_id', $provider->id)
            ->whereIn('tenant.provider_id', $this->access->directoryScope((string) $user)->select('provider.id'))
            ->where('organization.kind', 'Organization')
            ->orderBy('tenant.id')->simplePaginate(30, [
                'tenant.id as tenant_id', 'organization.id', 'organization.professional_name', 'organization.operational_state',
            ]);

        return response()->json($organizations)->header('Cache-Control', 'no-store');
    }

    private function issue(string $provider, string $code, ?string $provisioningActor = null): bool
    {
        $otp = DB::transaction(function () use ($provider, $code, $provisioningActor): string {
            AuthorizationBoundary::lockAuthorityInputs();
            abort_unless($this->portal->allows($provisioningActor ?? (string) Auth::id(), 'provider_users.manage'), 403);
            $this->requireActiveProvider($provider);
            $account = $this->account($provider, $code)->where('account.state', 'Pending Verification')
                ->lockForUpdate()->first(['account.user_id']);
            abort_if($account === null, 404);
            $setup = DB::table('provider_user_setups')->where(['user_id' => $account->user_id, 'purpose' => 'setup']);
            $prior = $setup->lockForUpdate()->first();
            abort_if($prior === null || ($provisioningActor !== null && (int) $prior->issue_count !== 0), 409);
            abort_if($prior->issue_count >= 4 || ($prior->last_issued_at !== null && now()->subMinute()->lt($prior->last_issued_at)), 429);
            $otp = sprintf('%06d', random_int(0, 999999));
            $issuedAt = now();
            $setup->update([
                'issue_count' => $prior->issue_count + 1, 'last_issued_at' => $issuedAt, 'otp_hash' => Hash::make($otp),
                'otp_expires_at' => $issuedAt->copy()->addMinutes(SetupOtpPolicy::minutes()), 'session_digest' => null, 'session_expires_at' => null,
            ]);
            $this->record('provider_user.setup_code_issued', $account->user_id, $provider);

            return $otp;
        }, attempts: 3);

        return SetupDelivery::send($provider, $code, null, $otp, provider: true);
    }

    private function requireActiveProvider(string $provider): void
    {
        abort_unless(DB::table('business_identities')->where(['id' => $provider, 'kind' => 'Sub-Portal', 'operational_state' => 'Active'])
            ->lockForUpdate()->first(['id']) !== null, 404);
    }

    private function account(string $provider, string $code): Builder
    {
        return AuthorizationBoundary::unambiguousAccount(
            DB::table('provider_accounts as account')->join('users', 'users.id', '=', 'account.user_id')
                ->where('account.provider_id', $provider)->where('users.code', $code),
            'account.user_id',
        );
    }

    private function record(string $action, string $user, string $provider, array $details = []): void
    {
        $event = Str::uuid7()->toString();
        DB::table('portal_events')->insert([
            'id' => $event, 'action' => $action, 'actor_id' => Auth::id(),
            'subject_id' => $user, 'recorded_at' => now(),
            'details' => json_encode(['provider_id' => $provider, ...$details], JSON_THROW_ON_ERROR),
        ]);
    }
}
