<?php

declare(strict_types=1);

namespace App\Accounts;

use App\Approval\ApprovalPolicyChanges;
use App\Approval\ApprovalPolicySources;
use App\Authorization\AuthorizationAudit;
use App\Authorization\AuthorizationBoundary;
use App\Authorization\AuthorizationVersion;
use App\Authorization\MainPortalAccess;
use App\Authorization\MappingPermissions;
use App\Authorization\OrganizationOnboardingAccess;
use App\Authorization\PermissionCatalogue;
use App\Authorization\ProviderAccess;
use App\Configuration\OrganizationCredentialPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** The existing Organization and Sub-Portal account provisioning boundaries and sole grant writer. */
final class AccountProvisioning
{
    public function __construct(private readonly MainPortalAccess $access, private readonly OrganizationCredentialPolicy $credentials, private readonly OrganizationOnboardingAccess $onboarding, private readonly AuthorizationAudit $audit) {}

    public const ROOT_ACTIONS = [OrganizationOnboardingAccess::PERMISSION, OrganizationOnboardingAccess::RECOVERY];

    public static function maxCustomerActions(): int
    {
        return max(count(self::ROOT_ACTIONS), MappingPermissions::maxActions());
    }

    /** The supported account provisioning selections, shared by discovery and the writer. */
    public static function assignableActions(string $kind): array
    {
        $supported = match ($kind) {
            'Sub-Portal' => [ProviderAccess::DIRECTORY],
            'Organization' => self::ROOT_ACTIONS,
            default => MappingPermissions::assignableActions($kind) ?? [],
        };

        return array_values(array_intersect($supported, PermissionCatalogue::actions($kind, assignable: true)));
    }

    public function allowed(string $actor, string $business, ?string $tenant): bool
    {
        if ($tenant === null) {
            return $this->access->allows($actor, 'provider_users.manage');
        }
        $authority = $this->onboarding->authorityFor($actor, $tenant);
        if ($authority === null) {
            return false;
        }
        $root = DB::table('customer_tenants')->where('id', $tenant)->value('organization_id');

        return $root === null ? $authority : ($business !== $root || $authority);
    }

    /** Validate the exact existing jurisdiction and freeze all relevant account creation inputs. */
    public function plan(string $actor, string $business, ?string $tenant, string $email, array $actions): array
    {
        abort_unless($this->allowed($actor, $business, $tenant), 403);
        abort_if(! DB::table('business_identities')->where('id', $business)->exists(), $tenant === null ? 404 : 422);
        AuthorizationBoundary::lockStructuralBusiness($business);
        abort_unless($this->allowed($actor, $business, $tenant), 403);
        $entity = DB::table('business_identities')->where('id', $business)->first();
        abort_if($entity === null, $tenant === null ? 404 : 422);
        if ($tenant === null) {
            abort_unless($entity->kind === 'Sub-Portal' && $entity->operational_state === 'Active', 404);
            $mode = ['mode' => 'otp', 'source' => null];
            $context = null;
        } else {
            $context = DB::table('customer_tenants')->where('id', $tenant)->lockForUpdate()->first();
            abort_if($context === null, 404);
            if ($context->organization_id === $business) {
                abort_unless($entity->kind === 'Organization' && $entity->operational_state !== 'Closed', 422);
            } else {
                // The original onboarding jurisdiction permits only direct mapping businesses in this tenant.
                MappingPermissions::validate($entity->parent_id === $context->organization_id && $entity->operational_state !== 'Closed' ? $entity->kind : null, $actions);
            }
            $mode = $this->credentials->resolve($tenant);
            abort_if($mode['mode'] === null, 409, 'Configure an applicable credential setup policy first.');
        }
        $actions = array_values($actions);
        sort($actions, SORT_STRING);
        PermissionCatalogue::requireActiveGrantMutation($actions);
        if ($actions === [] || count(array_unique($actions)) !== count($actions) || array_diff($actions, self::assignableActions($entity->kind)) !== []) {
            throw ValidationException::withMessages(['actions' => 'Select active, assignable permissions for this account type.']);
        }
        $email = Str::lower($email);
        $accounts = $tenant === null ? 'provider_accounts' : 'customer_accounts';
        $column = $tenant === null ? 'provider_id' : 'tenant_id';
        if (DB::table($accounts.' as account')->join('users', 'users.id', '=', 'account.user_id')->where('account.'.$column, $tenant ?? $business)->whereRaw('LOWER(users.email) = ?', [$email])->exists()) {
            throw ValidationException::withMessages(['email' => 'This email is unavailable.']);
        }
        SetupDelivery::requireMailer();

        return ['business_id' => $business, 'tenant_id' => $tenant, 'email' => $email, 'actions' => $actions, 'mode' => $mode['mode'],
            'context_fingerprint' => hash('sha256', json_encode([$entity, $context, $mode, AuthorizationVersion::businessEpochs([$business]), AuthorizationVersion::accountEpochs([$actor])], JSON_THROW_ON_ERROR))];
    }

    /** Only the governed submission/decision owner calls this writer, inside its transaction. */
    public function create(string $actor, array $plan, ?string $approval): string
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        // Revalidate at the writer as well; direct callers cannot bypass the configured policy.
        $current = $this->plan($actor, $plan['business_id'], $plan['tenant_id'], $plan['email'], $plan['actions']);
        abort_unless($current === $plan, 409, 'Account provisioning changed. Resubmit the request.');
        if ($approval === null) {
            abort_unless(ApprovalPolicySources::resolve($plan['business_id'], ApprovalPolicySources::PROVISION, $actor)['stages'] === [], 422);
        } else {
            app(ApprovalPolicyChanges::class)->requireCompletedPlan($actor, ApprovalPolicySources::PROVISION, $plan, $approval);
        }
        $code = UserCode::allocate();
        $user = Str::uuid7()->toString();
        $business = $plan['business_id'];
        $tenant = $plan['tenant_id'];
        DB::table('users')->insert(['id' => $user, 'code' => $code, 'email' => $plan['email'], 'password' => Hash::make(Str::random(64))]);
        if ($tenant === null) {
            DB::table('provider_accounts')->insert(['user_id' => $user, 'provider_id' => $business, 'state' => 'Pending Verification']);
            DB::table('provider_account_permissions')->insert(['user_id' => $user, 'permission' => $plan['actions'][0]]);
            DB::table('entity_user_scopes')->insert(['user_id' => $user, 'business_id' => $business]);
            DB::table('provider_user_setups')->insert(['user_id' => $user, 'mode' => $plan['mode']]);
        } else {
            DB::table('customer_accounts')->insert(['user_id' => $user, 'tenant_id' => $tenant, 'state' => 'Pending Verification']);
            DB::table('organization_user_setups')->insert(['user_id' => $user, 'mode' => $plan['mode']]);
            $binding = ['user_id' => $user, 'business_id' => $business];
            DB::table('customer_business_associations')->insert([...$binding, 'active' => true]);
            DB::table('customer_business_scopes')->insert($binding);
            foreach ($plan['actions'] as $action) {
                DB::table('customer_permissions')->insert([...$binding, 'action' => $action]);
            }
        }
        AuthorizationVersion::bump($business);
        $this->audit->audit($tenant === null ? 'provider_user.provisioned' : 'organization_user.provisioned', $user, $actor, [
            'business_id' => $business, 'tenant_id' => $tenant, 'approval_id' => $approval,
            ...($tenant === null ? ['provider_id' => $business] : []),
        ]);

        return $code;
    }
}
