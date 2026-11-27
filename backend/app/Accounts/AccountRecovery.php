<?php

declare(strict_types=1);

namespace App\Accounts;

use App\Approval\ApprovalPolicyChanges;
use App\Approval\ApprovalPolicySources;
use App\Authorization\AccountRecoveryAccess;
use App\Authorization\AuthorizationBoundary;
use App\Authorization\AuthorizationVersion;
use App\Clients\ClientActivation;
use App\Communication\BusinessNotifications;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use SensitiveParameter;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Sole administrative password/MFA recovery writer for non-installation accounts. */
final class AccountRecovery
{
    /** Credential recovery never changes the independent account lifecycle state. */
    public const RECOVERABLE_STATES = ['Active', 'Locked', 'Suspended', 'Deactivated'];

    /** Shared by proof verification and delivery; terminal/unverified accounts cannot recover. */
    public static function eligibleSetup(Builder $query, bool $provider): void
    {
        AuthorizationBoundary::unambiguousAccount($query, 'account.user_id')
            ->where(fn (Builder $state) => $state->where(['setup.purpose' => 'setup', 'account.state' => 'Pending Verification'])
                ->orWhere(fn (Builder $recovery) => $recovery->where('setup.purpose', 'recovery')
                    ->whereIn('account.state', self::RECOVERABLE_STATES)));
        if ($provider) {
            $query->whereExists(fn (Builder $business) => $business->selectRaw('1')->from('business_identities as setup_provider')
                ->whereColumn('setup_provider.id', 'account.provider_id')
                ->where('setup_provider.kind', 'Sub-Portal')->where('setup_provider.operational_state', 'Active'));
        } else {
            $query->whereExists(fn (Builder $business) => $business->selectRaw('1')->from('customer_tenants as setup_tenant')
                ->join('business_identities as setup_organization', 'setup_organization.id', '=', 'setup_tenant.organization_id')
                ->whereColumn('setup_tenant.id', 'account.tenant_id')
                ->where('setup_organization.kind', 'Organization')->where('setup_organization.operational_state', '!=', 'Closed'));
        }
    }

    /** A pending recovery removes normal authority even for an otherwise Active account. */
    public static function pendingProofs(bool $provider): Builder
    {
        return DB::table($provider ? 'provider_user_setups' : 'organization_user_setups')->where('purpose', 'recovery');
    }

    public function __construct(private readonly AccountRecoveryAccess $access) {}

    /** Exact non-secret context for configured approval and execution. */
    public function plan(string $actor, string $business, array $input): array
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        $input = validator($input, [
            'code' => 'required|regex:/^[A-Z]{2}[0-9]{4}$/D',
            'reason' => 'required|string|max:500',
            'replace_authenticator' => 'sometimes|boolean',
        ])->validate();
        $input['replace_authenticator'] = (bool) ($input['replace_authenticator'] ?? false);
        abort_unless(trim($input['reason']) !== '', 422);
        $context = $this->context($actor, $business, true);
        $target = $this->target($context, $input['code']);
        abort_if($target === null, 404);
        $this->access->requireTarget($context['authority'], $actor, $business, $target->user_id, $input['replace_authenticator']);
        SetupDelivery::requireMailer();
        $previous = DB::table($context['setups'])->where('user_id', $target->user_id)->lockForUpdate()->first();
        $factor = DB::table('user_authenticators')->where('user_id', $target->user_id)->lockForUpdate()->first();
        $this->requireIssueAvailable($previous);
        if ($input['replace_authenticator']) {
            abort_unless($factor?->secret !== null || ($factor?->reenrollment_required ?? false), 409, 'This account has no authenticator to replace.');
        }
        // Include sensitive credential state only in a one-way fingerprint; never persist secrets,
        // password hashes, or authenticator material in the approval plan or audit.
        $state = [$context, $target->state, $target->session_version, $target->email, $target->password,
            $previous, $factor, AuthorizationVersion::businessEpochs(array_values(array_unique([$business, $context['provider_id']]))),
            AuthorizationVersion::accountEpochs([$actor, $target->user_id])];

        return ['input' => $input, 'user_id' => $target->user_id, 'context_fingerprint' => hash('sha256', json_encode($state, JSON_THROW_ON_ERROR))];
    }

    /** Discover only the relevant jurisdiction; exact account/owner checks remain in plan(). */
    public function allowed(string $actor, string $business): bool
    {
        try {
            $this->context($actor, $business, false);

            return true;
        } catch (HttpExceptionInterface $exception) {
            if (in_array($exception->getStatusCode(), [403, 404], true)) {
                return false;
            }
            throw $exception;
        }
    }

    private function context(string $actor, string $business, bool $lock): array
    {
        if ($lock) {
            AuthorizationBoundary::lockStructuralBusiness($business);
        }
        $entity = DB::table('business_identities')->where('id', $business)->first(['kind', 'operational_state']);
        abort_unless($entity !== null && $entity->operational_state !== 'Closed' && in_array($entity->kind, ['Organization', 'Sub-Portal'], true), 404);
        $provider = $entity->kind === 'Sub-Portal';
        if ($provider) {
            $authority = $this->access->providerAuthority($actor);
            abort_unless($entity->operational_state === 'Active', 404);
            $scope = $business;
            $providerId = $business;
        } else {
            $tenant = DB::table('customer_tenants')->where('organization_id', $business)->first();
            abort_if($tenant === null, 404);
            $authority = $this->access->organizationAuthority($actor, $tenant->id, $lock);
            $scope = $tenant->id;
            $providerId = $tenant->provider_id;
        }

        return ['business_id' => $business, 'scope' => $scope, 'provider' => $provider, 'provider_id' => $providerId,
            'authority' => $authority, 'accounts' => $provider ? 'provider_accounts' : 'customer_accounts',
            'setups' => $provider ? 'provider_user_setups' : 'organization_user_setups', 'scope_column' => $provider ? 'provider_id' : 'tenant_id'];
    }

    private function target(array $context, string $code): ?object
    {
        return AuthorizationBoundary::unambiguousAccount(
            DB::table($context['accounts'].' as account')->join('users', 'users.id', '=', 'account.user_id')
                ->where('account.'.$context['scope_column'], $context['scope'])->whereIn('account.state', self::RECOVERABLE_STATES)->where('users.code', $code),
            'account.user_id',
        )->lockForUpdate()->first(['account.user_id', 'account.state', 'account.session_version', 'users.email', 'users.password']);
    }

    private function requireIssueAvailable(?object $previous): bool
    {
        $recent = $previous?->last_issued_at !== null && now()->subHour()->lt($previous->last_issued_at);
        abort_if($recent && ($previous->issue_count >= 4 || now()->subMinute()->lt($previous->last_issued_at)), 429);

        return $recent;
    }

    /** Invoked only by the existing typed operation transaction; the proof is validated again at this writer. */
    public function execute(string $actor, array $plan, ?string $approval): array
    {
        app(ApprovalPolicyChanges::class)->requireConfigurationExecution($actor, ApprovalPolicySources::RECOVER_ACCOUNT, $plan, $approval);
        $business = $plan['business_id'];
        $input = $plan['input'];
        $context = $this->context($actor, $business, true);
        $target = $this->target($context, $input['code']);
        abort_unless($target !== null && $target->user_id === $plan['user_id'], 409);
        $user = $target->user_id;
        $previous = DB::table($context['setups'])->where('user_id', $user)->lockForUpdate()->first();
        $recent = $this->requireIssueAvailable($previous);
        if ($input['replace_authenticator']) {
            $factor = DB::table('user_authenticators')->where('user_id', $user)->lockForUpdate()->first();
            abort_unless($factor?->secret !== null || ($factor?->reenrollment_required ?? false), 409);
            DB::table('user_authenticators')->where('user_id', $user)->update([
                'secret' => null, 'last_used_step' => null, 'reenrollment_required' => true,
                'version' => (int) $factor->version + 1,
            ]);
        }
        $secret = Str::random(32);
        DB::table($context['setups'])->upsert([
            'user_id' => $user, 'purpose' => 'recovery', 'mode' => 'temporary_password',
            'issue_count' => $recent ? $previous->issue_count + 1 : 1, 'last_issued_at' => now(),
            'prior_password_hash' => $previous?->prior_password_hash ?? $target->password,
            'temporary_hash' => Hash::make($secret), 'temporary_expires_at' => now()->addMinutes(15),
            'otp_hash' => null, 'otp_expires_at' => null, 'session_digest' => null, 'session_expires_at' => null,
        ], ['user_id']);
        DB::table('users')->where('id', $user)->update(['password' => Hash::make(Str::random(64))]);
        DB::table($context['accounts'])->where('user_id', $user)->increment('session_version');
        $tokens = ClientActivation::revokeUserInstances($user);
        $eventId = (string) Str::uuid7();
        DB::table('portal_events')->insert([
            'id' => $eventId, 'actor_id' => $actor, 'subject_id' => $user,
            'action' => $input['replace_authenticator'] ? 'authenticator.replacement_started' : 'account.password_recovery_started',
            'recorded_at' => now(),
            'details' => json_encode([$context['scope_column'] => $context['scope'], 'business_id' => $business,
                'reason' => $input['reason'], 'source' => 'api', 'authority' => $context['authority'], 'approval_id' => $approval,
                'attempt_id' => $eventId, 'result' => 'initiated', 'revoked_user_tokens' => $tokens,
                'account_state_before' => $target->state, 'account_state_after' => $target->state,
                'session_version_before' => (int) $target->session_version, 'session_version_after' => (int) $target->session_version + 1], JSON_THROW_ON_ERROR),
        ]);
        BusinessNotifications::record($business, 'account.recovery_started', $eventId);

        // In-memory handoff only: the workflow removes this before returning any public response.
        return ['_recovery_delivery' => ['scope' => $context['scope'], 'provider' => $context['provider'], 'scope_column' => $context['scope_column'],
            'code' => $input['code'], 'secret' => $secret, 'event_id' => $eventId, 'user_id' => $user, 'actor' => $actor]];
    }

    public function deliver(#[SensitiveParameter] array $delivery): string
    {
        $sent = false;
        try {
            $sent = SetupDelivery::send($delivery['scope'], $delivery['code'], $delivery['secret'], null, provider: $delivery['provider']);
        } catch (Throwable) {
            // A committed recovery remains recoverable through the authorized reissue flow.
            // Never expose transport exceptions, recipient information or credentials.
        } finally {
            DB::table('portal_events')->insert([
                'id' => (string) Str::uuid7(), 'actor_id' => $delivery['actor'], 'subject_id' => $delivery['user_id'],
                'action' => 'account.recovery_delivery', 'recorded_at' => now(),
                'details' => json_encode([$delivery['scope_column'] => $delivery['scope'], 'recovery_event_id' => $delivery['event_id'],
                    'delivery' => $sent ? 'sent' : 'failed', 'source' => 'api'], JSON_THROW_ON_ERROR),
            ]);
        }

        return $sent ? 'sent' : 'failed';
    }
}
