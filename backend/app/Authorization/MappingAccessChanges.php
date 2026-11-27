<?php

declare(strict_types=1);

namespace App\Authorization;

use App\Accounts\AccountProvisioning;
use App\Approval\ApprovalPolicyChanges;
use App\Approval\ApprovalPolicySources;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** The existing direct mapping access and delegation writers, with frozen operation plans. */
final class MappingAccessChanges
{
    public function __construct(private readonly OrganizationAccessDelegation $delegations, private readonly MainPortalAccess $portal) {}

    /** The same tenant binding covers the Organization root and its existing mapping businesses. */
    public static function businessKind(string $tenant, string $business): string
    {
        if (DB::table('customer_tenants as tenant')->join('business_identities as entity', 'entity.id', '=', 'tenant.organization_id')
            ->where(['tenant.id' => $tenant, 'entity.id' => $business, 'entity.kind' => 'Organization'])->exists()) {
            return 'Organization';
        }

        return OrganizationBusinessRoles::businessKind($tenant, $business);
    }

    public static function maxDirectActions(): int
    {
        return max(MappingPermissions::maxActions(includeRetained: true), count(AccountProvisioning::ROOT_ACTIONS) + count(OrganizationTimePresentationAccess::PERMISSIONS));
    }

    /** Existing root writers have deliberately different governing authority; neither grants scope. */
    public function rootGrantCapabilities(string $actor): array
    {
        $presentation = $this->portal->allows($actor, 'global_business_settings.manage') ? array_values(OrganizationTimePresentationAccess::PERMISSIONS) : [];
        $onboarding = $this->portal->allows($actor, MainPortalAccess::ADMINISTRATION_PERMISSION) ? AccountProvisioning::ROOT_ACTIONS : [];

        return ['additions' => $presentation, 'removals' => [...$presentation, ...$onboarding]];
    }

    private function rootSnapshot(string $actor, array $binding): array
    {
        $capabilities = $this->rootGrantCapabilities($actor);
        abort_if($capabilities['removals'] === [], 403);
        $snapshot = $this->snapshot($binding);
        $snapshot['actions'] = array_values(array_intersect($snapshot['actions'], $capabilities['removals']));

        return $snapshot;
    }

    public function show(string $actor, string $tenant, string $code, string $business): array
    {
        if (self::businessKind($tenant, $business) === 'Organization') {
            abort_if($this->rootGrantCapabilities($actor)['removals'] === [], 403);

            return $this->rootSnapshot($actor, $this->binding($tenant, $code, $business));
        }
        $management = app(EntityRoleAccess::class)->directManagementAuthority($actor, $business);
        if ($management === null || $this->portal->allows($actor, MainPortalAccess::ADMINISTRATION_PERMISSION)) {
            $delegation = $this->delegations->requireForActor($actor, $tenant, $business);
            $binding = $this->binding($tenant, $code, $business);
            abort_if($delegation !== null && $binding['user_id'] === $actor, 403);
        } else {
            $binding = $this->binding($tenant, $code, $business);
            $this->requireManagedTarget($actor, $binding);
        }

        return $this->snapshot($binding);
    }

    /** Used by the existing access picker; never substitutes for grant and target validation. */
    public function canManage(string $actor, string $tenant, string $business): bool
    {
        if (self::businessKind($tenant, $business) === 'Organization') {
            return $this->rootGrantCapabilities($actor)['removals'] !== [];
        }
        if (app(EntityRoleAccess::class)->directManagementAuthority($actor, $business) !== null) {
            return true;
        }
        try {
            $this->delegations->requireForActor($actor, $tenant, $business);

            return true;
        } catch (HttpExceptionInterface $exception) {
            if ($exception->getStatusCode() !== 403) {
                throw $exception;
            }

            return false;
        }
    }

    /** Project the existing writer's action authority; final execution still validates the full target and plan. */
    public function actionChoices(string $actor, string $tenant, string $business): array
    {
        $kind = self::businessKind($tenant, $business);
        if ($kind === 'Organization') {
            $root = $this->rootGrantCapabilities($actor);

            return ['data' => array_values(array_intersect($root['additions'], PermissionCatalogue::actions($kind, assignable: true))),
                'removable' => array_values(array_intersect($root['removals'], PermissionCatalogue::actions($kind))), 'scope_editable' => false];
        }
        $selectable = MappingPermissions::assignableActions($kind) ?? [];
        $removable = PermissionCatalogue::actions($kind, 'mapping');
        if ($this->portal->allows($actor, MainPortalAccess::ADMINISTRATION_PERMISSION)) {
            return ['data' => $selectable, 'removable' => $removable, 'scope_editable' => true];
        }
        $roles = app(EntityRoleAccess::class);
        $delegated = fn (array $actions): bool => $this->delegations->activeAssignments($actor, $actions)
            ->where('grant.tenant_id', $tenant)->where('grant.business_id', $business)->exists();
        $manager = $roles->directManagementAuthority($actor, $business) !== null;

        return ['data' => array_values(array_filter($selectable, fn (string $action): bool => $manager
            ? $roles->canManageDirectActions($actor, $business, [$action], []) : $delegated([$action]))),
            'removable' => array_values(array_filter($removable, fn (string $action): bool => $manager
                ? $roles->canManageDirectActions($actor, $business, [], [$action]) : $delegated([$action]))),
            'scope_editable' => $delegated([])];
    }

    private function requireManagedTarget(string $actor, array $binding): void
    {
        abort_unless($binding['user_id'] !== $actor && AuthorizationBoundary::allows($binding['user_id'], $binding['business_id']), 403);
    }

    private function binding(string $tenant, string $code, string $business): array
    {
        self::businessKind($tenant, $business);
        $user = AuthorizationBoundary::unambiguousAccount(
            DB::table('customer_accounts as account')->join('users', 'users.id', '=', 'account.user_id')
                ->where('account.tenant_id', $tenant)->where('users.code', $code),
            'account.user_id',
        )->value('account.user_id');
        abort_if($user === null, 404);

        return ['user_id' => $user, 'business_id' => $business];
    }

    private function snapshot(array $binding): array
    {
        return [
            'associated' => (bool) DB::table('customer_business_associations')->where($binding)->value('active'),
            'in_scope' => AssignedScope::contains($binding['user_id'], $binding['business_id']),
            'actions' => DB::table('customer_permissions')->where($binding)->orderBy('action')->pluck('action')->all(),
        ];
    }

    public function plan(string $actor, string $operation, string $tenant, string $business, string $code, array $input): array
    {
        abort_unless(in_array($operation, ApprovalPolicySources::MAPPING_ACCESS_OPERATIONS, true), 422);
        $kind = self::businessKind($tenant, $business);
        AuthorizationBoundary::lockStructuralBusiness($business);
        if ($kind === 'Organization') {
            abort_unless($operation === ApprovalPolicySources::DIRECT_ACCESS, 422);

            return $this->rootPlan($actor, $tenant, $business, $code, $input);
        }
        $management = null;
        $roles = app(EntityRoleAccess::class);
        if ($operation === ApprovalPolicySources::DELEGATE_ACCESS) {
            abort_unless($this->portal->allows($actor, MainPortalAccess::ADMINISTRATION_PERMISSION), 403);
        } elseif (! $this->portal->allows($actor, MainPortalAccess::ADMINISTRATION_PERMISSION)) {
            $management = $roles->directManagementAuthority($actor, $business);
            if ($management === null) {
                $this->delegations->requireForActor($actor, $tenant, $business);
            }
        }
        $entity = DB::table('business_identities')->where('id', $business)->first();
        abort_if($entity === null, 404);
        $binding = $this->binding($tenant, $code, $business);
        $account = DB::table('customer_accounts')->where('user_id', $binding['user_id'])->lockForUpdate()->first();
        abort_if($account === null, 404);
        $actions = array_values($input['actions']);
        sort($actions, SORT_STRING);
        $user = $binding['user_id'];
        $before = $this->snapshot($binding);
        $roleActions = OrganizationBusinessRoles::permissionsFor($user)->where('role.business_id', $business)->orderBy('permission.action')->pluck('permission.action')->all();
        $roleVersions = OrganizationBusinessRoles::assignedRoles($user)->where('role.business_id', $business)->orderBy('role.id')->get(['role.id', 'role.version'])->all();
        $retainedLimits = OrganizationBusinessRoles::assignedRoles($user)->where('role.business_id', $business)
            ->join('entity_role_grant_limits as limits', 'limits.role_id', '=', 'role.id')
            ->orderBy('role.id')->orderBy('limits.action')->get(['role.id', 'limits.action'])->all();
        $retainedSensitive = EffectiveClearance::retainedSensitive($user, $business);
        $profile = DB::table('authorization_scope_profiles')->where('user_id', $user)->first();
        $delegation = null;
        if ($operation === ApprovalPolicySources::DELEGATE_ACCESS) {
            PermissionCatalogue::requireActiveGrantMutation($actions);
            MappingPermissions::validate($entity->kind, $actions);
            if ($account->state !== 'Active' || ! AuthorizationBoundary::allows($user, $business)) {
                throw ValidationException::withMessages(['code' => 'Select an active Organization user with association and scope for this business.']);
            }
            $minutes = (int) $input['minutes'];
            abort_unless($minutes >= 1 && $minutes <= 43200 && $actions !== [], 422);
            $after = ['actions' => $actions, 'minutes' => $minutes];
            $expansion = true;
        } else {
            $after = ['associated' => (bool) $input['associated'], 'in_scope' => (bool) $input['in_scope'], 'actions' => $actions];
            $boundaryChanged = $before['associated'] !== $after['associated'] || $before['in_scope'] !== $after['in_scope'];
            $needed = $boundaryChanged ? array_merge($before['actions'], $actions, $roleActions)
                : array_merge(array_diff($before['actions'], $actions), array_diff($actions, $before['actions']));
            // This permission only manages mapping grants, never associations or independent scope.
            // Boundary changes still require the existing explicitly authorized delegation/portal path.
            if ($management !== null && ! $boundaryChanged) {
                $this->requireManagedTarget($actor, $binding);
                abort_unless($roles->canManageDirectActions($actor, $business,
                    array_diff($actions, $before['actions']), array_diff($before['actions'], $actions)), 403);
            } else {
                $management = null;
                $delegation = $this->delegations->requireForActor($actor, $tenant, $business, $needed, lock: true);
            }
            if ($delegation !== null) {
                abort_if($user === $actor || DB::table('organization_access_delegations')->where('recipient_id', $user)
                    ->where('business_id', $business)->whereNull('revoked_at')->where('ends_at', '>', now())->exists(), 403);
            }
            abort_if($profile !== null && $before['in_scope'] !== $after['in_scope'], 409, 'Use the governed scope profile to change assigned scope.');
            $boundaryExpansion = (! $before['associated'] && $after['associated']) || (! $before['in_scope'] && $after['in_scope']);
            // Mapping-only delegation cannot change the boundary of retained grant administration or Sensitive clearance.
            abort_if($delegation !== null && $boundaryChanged && ($retainedLimits !== [] || $retainedSensitive), 403,
                'This boundary change requires the existing governing administrative authority.');
            $expandedActions = array_diff($actions, $before['actions']);
            PermissionCatalogue::requireActiveGrantMutation(
                [...$expandedActions, ...array_diff($before['actions'], $actions)],
                array_intersect($before['actions'], $actions),
            );
            // A mapping grant writer must not delete retained grants belonging to another domain.
            abort_unless(array_diff(array_diff($before['actions'], $actions), PermissionCatalogue::actions($entity->kind, 'mapping')) === [], 422,
                'Retain non-mapping permissions; they are managed through their own authorized operation.');
            // Unchanged inactive grants remain stored; authorized removal of a nonassignable active grant is allowed.
            // Scope/association changes do not create new grants. The current governing
            // or delegation boundary above controls retained authority independently.
            MappingPermissions::validate($entity->kind, $expandedActions);
            if ($boundaryExpansion) {
                $expandedActions = array_unique([...$expandedActions, ...$actions, ...$roleActions]);
            }
            // Scope/association widening is an access expansion, not an ordinary role grant.
            $expansion = $boundaryExpansion || $expandedActions !== [];
        }
        $fingerprint = hash('sha256', json_encode([
            $entity, DB::table('customer_tenants')->where('id', $tenant)->first(), $account, $before, $after,
            $profile, $roleActions, $roleVersions, $retainedLimits, $retainedSensitive, $management,
            AuthorizationVersion::businessEpochs([$business]), AuthorizationVersion::accountEpochs([$actor, $user]),
            DB::table('authorization_scope_exclusions')->where('user_id', $user)->orderBy('business_id')->get()->all(),
            DB::table('authorization_scope_kinds')->where('user_id', $user)->orderBy('entity_kind')->get()->all(),
            DB::table('organization_access_delegations')->where('business_id', $business)->where('recipient_id', $user)->orderBy('id')->get()->all(),
            $delegation === null ? null : DB::table('organization_access_delegations')->where('id', $delegation)->first(),
            PermissionCatalogue::revision(), $expansion ? ApprovalPolicySources::fingerprint($business, $actor, $operation) : null,
        ], JSON_THROW_ON_ERROR));

        return ['operation' => $operation, 'tenant_id' => $tenant, 'business_id' => $business, 'code' => $code, 'user_id' => $user,
            'before' => $before, 'after' => $after, 'delegation_id' => $delegation, 'management_authority' => $management, 'governed' => $expansion, 'fingerprint' => $fingerprint];
    }

    /** Root direct grants are a subset writer, never an association or scope writer. */
    private function rootPlan(string $actor, string $tenant, string $business, string $code, array $input): array
    {
        abort_unless(self::businessKind($tenant, $business) === 'Organization', 404);
        $capabilities = $this->rootGrantCapabilities($actor);
        abort_if($capabilities['removals'] === [], 403);
        $binding = $this->binding($tenant, $code, $business);
        $user = $binding['user_id'];
        $account = DB::table('customer_accounts')->where(['user_id' => $user, 'tenant_id' => $tenant])->lockForUpdate()->first();
        abort_if($account === null, 404);
        $before = $this->rootSnapshot($actor, $binding);
        $actions = array_values($input['actions']);
        sort($actions, SORT_STRING);
        $after = ['associated' => (bool) $input['associated'], 'in_scope' => (bool) $input['in_scope'], 'actions' => $actions];
        abort_unless($before['associated'] === $after['associated'] && $before['in_scope'] === $after['in_scope'], 422,
            'Organization direct grant changes cannot modify association or scope.');
        $additions = array_diff($actions, $before['actions']);
        $removals = array_diff($before['actions'], $actions);
        abort_unless(count(array_unique($actions)) === count($actions) && array_diff($additions, $capabilities['additions']) === []
            && array_diff($removals, $capabilities['removals']) === [], 403);
        PermissionCatalogue::requireActiveGrantMutation([...$additions, ...$removals], array_intersect($before['actions'], $actions));
        abort_unless(array_diff($additions, PermissionCatalogue::actions('Organization', assignable: true)) === [], 422);
        $governed = $before !== $after;
        $fingerprint = hash('sha256', json_encode([
            DB::table('business_identities')->where('id', $business)->first(), $account,
            DB::table('customer_tenants')->where('id', $tenant)->first(), $before, $after, $capabilities,
            AuthorizationVersion::businessEpochs([$business]), AuthorizationVersion::accountEpochs([$actor, $user]),
            PermissionCatalogue::revision(), ApprovalPolicySources::fingerprint($business, $actor, ApprovalPolicySources::DIRECT_ACCESS),
        ], JSON_THROW_ON_ERROR));

        return ['operation' => ApprovalPolicySources::DIRECT_ACCESS, 'tenant_id' => $tenant, 'business_id' => $business,
            'code' => $code, 'user_id' => $user, 'before' => $before, 'after' => $after, 'delegation_id' => null,
            'management_authority' => 'root', 'governed' => $governed, 'fingerprint' => $fingerprint];
    }

    public function apply(string $actor, array $plan, ?string $approval = null, ?string $reason = null): array
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        $operation = $plan['operation'];
        abort_unless($this->plan($actor, $operation, $plan['tenant_id'], $plan['business_id'], $plan['code'], $plan['after']) === $plan, 409);
        // Restriction is immediate, but must retain its reason even for non-HTTP callers.
        if ($operation === ApprovalPolicySources::DIRECT_ACCESS) {
            $before = $plan['before'];
            $after = $plan['after'];
            $restricts = ($before['associated'] && ! $after['associated'])
                || ($before['in_scope'] && ! $after['in_scope'])
                || array_diff($before['actions'], $after['actions']) !== [];
            abort_if($restricts && ($reason === null || trim($reason) === '' || mb_strlen($reason) > 500), 422, 'An access restriction requires a reason.');
        }
        if ($approval === null) {
            abort_if($plan['governed'] && ApprovalPolicySources::resolve($plan['business_id'], $operation, $actor)['stages'] !== [], 422, 'Configured approval is required.');
        } else {
            abort_if($reason === null || trim($reason) === '' || mb_strlen($reason) > 500, 422, 'A governed access change requires its recorded reason.');
            app(ApprovalPolicyChanges::class)->requireCompletedPlan($actor, $operation, $plan, $approval, $reason);
        }
        $business = $plan['business_id'];
        $user = $plan['user_id'];
        $after = $plan['after'];
        if ($operation === ApprovalPolicySources::DELEGATE_ACCESS) {
            $id = Str::uuid7()->toString();
            $start = now();
            $end = $start->copy()->addMinutes($after['minutes']);
            DB::table('organization_access_delegations')->insert(['id' => $id, 'tenant_id' => $plan['tenant_id'], 'business_id' => $business,
                'recipient_id' => $user, 'granted_by' => $actor, 'allowed_actions' => json_encode($after['actions'], JSON_THROW_ON_ERROR), 'starts_at' => $start, 'ends_at' => $end]);
            AuthorizationVersion::bump($business);
            $this->audit($actor, $id, 'organization_access.delegated', ['business_id' => $business, 'approval_id' => $approval, 'reason' => $reason]);

            return ['grant_id' => $id, 'ends_at' => $end->toISOString()];
        }
        if ($plan['before'] === $after) {
            return $after;
        }
        $binding = ['user_id' => $user, 'business_id' => $business];
        if ($plan['before']['associated'] !== $after['associated']) {
            DB::table('customer_business_associations')->upsert([...$binding, 'active' => $after['associated']], ['user_id', 'business_id'], ['active']);
        }
        if ($plan['before']['in_scope'] !== $after['in_scope'] && ! DB::table('authorization_scope_profiles')->where('user_id', $user)->exists()) {
            if ($after['in_scope']) {
                DB::table('customer_business_scopes')->insertOrIgnore($binding);
            } else {
                DB::table('customer_business_scopes')->where($binding)->delete();
            }
        }
        DB::table('customer_permissions')->where($binding)
            ->whereIn('action', array_values(array_diff($plan['before']['actions'], $after['actions'])))->delete();
        foreach (array_diff($after['actions'], $plan['before']['actions']) as $action) {
            DB::table('customer_permissions')->insert([...$binding, 'action' => $action]);
        }
        AuthorizationVersion::bump($business);
        if ($plan['management_authority'] === 'root') {
            foreach (array_diff($plan['before']['actions'], $after['actions']) as $action) {
                if (in_array($action, AccountProvisioning::ROOT_ACTIONS, true)) {
                    $this->audit($actor, $user, $action === OrganizationOnboardingAccess::RECOVERY
                        ? 'organization_user.recovery_authority_revoked' : 'organization_user.onboarding_authority_revoked',
                        ['business_id' => $business, 'approval_id' => $approval, 'reason' => $reason]);
                }
            }
            foreach (OrganizationTimePresentationAccess::PERMISSIONS as $setting => $action) {
                if (in_array($action, $plan['before']['actions'], true) !== in_array($action, $after['actions'], true)) {
                    $this->audit($actor, $business, 'global_business_settings.organization_access_changed',
                        ['business_id' => $business, 'user_id' => $user, 'setting' => $setting, 'enabled' => in_array($action, $after['actions'], true),
                            'approval_id' => $approval, 'reason' => $reason]);
                }
            }
        }
        $this->audit($actor, $user, 'organization_user.access_changed', ['tenant_id' => $plan['tenant_id'], 'business_id' => $business,
            'delegation_id' => $plan['delegation_id'], 'management_authority' => $plan['management_authority'], 'before' => $plan['before'], 'after' => $after, 'approval_id' => $approval, 'reason' => $reason]);

        return $after;
    }

    private function audit(string $actor, string $subject, string $action, array $details): void
    {
        app(AuthorizationAudit::class)->audit($action, $subject, $actor, $details);
    }
}
