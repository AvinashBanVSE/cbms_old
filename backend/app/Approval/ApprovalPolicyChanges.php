<?php

declare(strict_types=1);

namespace App\Approval;

use App\Accounts\AccountLifecycle;
use App\Accounts\AccountProvisioning;
use App\Accounts\AccountRecovery;
use App\Authorization\AuthorizationAudit;
use App\Authorization\AuthorizationBoundary;
use App\Authorization\AuthorizationEvaluator;
use App\Authorization\AuthorizationVersion;
use App\Authorization\EffectiveGrants;
use App\Authorization\EntityRoleAccess;
use App\Authorization\MainPortalAccess;
use App\Authorization\MappingAccessChanges;
use App\Authorization\MappingPermissions;
use App\Authorization\OrganizationAccessDelegation;
use App\Authorization\OrganizationBusinessRoles;
use App\Authorization\OrganizationOnboardingAccess;
use App\Authorization\PermissionCatalogue;
use App\Commercial\ModuleAvailability;
use App\Communication\BusinessNotifications;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Governs Main Portal-authorized role policy changes and catalogue availability expansions. */
final class ApprovalPolicyChanges
{
    public const MANAGE = 'organization_roles.approval_policy';

    public const REVIEW_POLICY = 'organization_roles.approval_policy_review';

    public const REVIEW_CATALOGUE = 'approval_operations.review_catalogue_expansion';

    /** Stable review capabilities; operation applicability is owned by ApprovalPolicySources. */
    public const ACTION_REVIEW_PERMISSIONS = [
        ApprovalPolicySources::PROVISION => 'approval_operations.review_account_provision',
        ApprovalPolicySources::RESTORE_ACCOUNT => 'approval_operations.review_account_restore',
        ApprovalPolicySources::DIRECT_ACCESS => 'approval_operations.review_direct_access',
        ApprovalPolicySources::DELEGATE_ACCESS => 'approval_operations.review_delegate_access',
    ];

    public const CONFIGURATION_REVIEW_PERMISSIONS = [
        ApprovalPolicySources::NOTIFICATION_CHANGE => 'approval_operations.review_notification_configuration',
        ApprovalPolicySources::MODULE_AVAILABILITY => 'approval_operations.review_module_availability',
        ApprovalPolicySources::MODULE_OVERRIDE => 'approval_operations.review_module_override',
    ];

    private static function reviewPermission(string $operation): ?string
    {
        if ($operation === ApprovalPolicySources::RECOVER_ACCOUNT) {
            return 'approval_operations.review_account_recovery';
        }
        if ($operation === ApprovalPolicySources::CATALOGUE_EXPANSION) {
            return self::REVIEW_CATALOGUE;
        }
        if ($operation === ApprovalPolicySources::POLICY_CHANGE) {
            return self::REVIEW_POLICY;
        }

        return self::ACTION_REVIEW_PERMISSIONS[$operation] ?? self::CONFIGURATION_REVIEW_PERMISSIONS[$operation]
            ?? EntityRoleAccess::ROLE_REVIEW_PERMISSIONS[$operation]
            ?? EntityRoleAccess::RESTRICTION_REVIEW_PERMISSIONS[$operation]
            ?? EntityRoleAccess::CLEARANCE_REVIEW_PERMISSIONS[$operation]
            ?? ($operation === ApprovalPolicySources::SCOPE ? EntityRoleAccess::SCOPE_REVIEW_PERMISSION : null);
    }

    // Request discriminator only; the effective operation remains CATALOGUE_EXPANSION.
    public const CATALOGUE_POLICY_CHANGE = 'catalogue_policy_change';

    // Request discriminator only; lifecycle policy management resolves POLICY_CHANGE.
    public const LIFECYCLE_POLICY_CHANGE = 'lifecycle_policy_change';

    public function __construct(private readonly MainPortalAccess $access, private readonly AuthorizationAudit $audit) {}

    private function manager(string $actor, ?string $business = null, ?string $operation = null): bool
    {
        if ($this->access->allows($actor, self::MANAGE)) {
            return true;
        }

        return $business !== null && in_array($operation, ApprovalPolicySources::OPERATION_EDITOR_OPERATIONS, true)
            && $this->scopedPolicyAuthority($actor, $business, self::MANAGE);
    }

    private function scopedPolicyAuthority(string $actor, string $business, string $permission): bool
    {
        return app(AuthorizationEvaluator::class)->decide($actor, $business)->allows($permission)
            || AuthorizationBoundary::structuralAuthority($actor, $permission)->where('entity.id', $business)->exists();
    }

    public function canManageAccessPolicy(string $actor, string $business, string $operation): bool
    {
        $this->accessPolicyContext($business, $operation);

        return $this->manager($actor, $business, $operation);
    }

    public function canReviewPolicyChanges(string $actor, string $business): bool
    {
        return $this->access->allows($actor, self::REVIEW_POLICY)
            || $this->scopedPolicyAuthority($actor, $business, self::REVIEW_POLICY);
    }

    public function canReviewCatalogue(string $actor): bool
    {
        return $this->access->allows($actor, self::REVIEW_CATALOGUE);
    }

    /** Resolve the actor's own inherited source; local authority cannot edit a governing source. */
    public function governingSourceOwner(string $actor, string $business): ?string
    {
        $governors = ApprovalPolicySources::inheritedGovernors($business);
        if ($this->manager($actor)) {
            $portal = DB::table('portal_installation')->where('id', 1)->where('stage', 'ready')->value('portal_id');

            return in_array($portal, $governors, true) ? $portal : null;
        }
        if (AuthorizationBoundary::structuralAuthority($actor, self::MANAGE)->where('entity.id', $business)->exists()) {
            return $governors[0] ?? null;
        }

        return null;
    }

    public function canManageGoverningSources(string $actor, string $business): bool
    {
        return $this->governingSourceOwner($actor, $business) !== null;
    }

    private function reviewer(string $actor, string $requester, array $beneficiaries, string $business, string $operation): bool
    {
        if (! ApprovalStages::independent($actor, $requester, $beneficiaries)) {
            return false;
        }

        return $this->policyReviewerAllowed($actor, $business, $operation);
    }

    /** Inbox eligibility shares live reviewer authority and frozen membership with execution. */
    public function inboxReviewer(object $row, string $actor, bool $operationAllowed = true, bool $policyReview = false): bool
    {
        $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
        $stages = ApprovalStages::decode($row->stages);

        return $operationAllowed && ($policyReview
            ? ApprovalStages::independent($actor, $row->requester_id, $payload['beneficiaries'] ?? [])
            : $this->reviewer($actor, $row->requester_id, $payload['beneficiaries'] ?? [], $row->business_id, $row->operation))
            && in_array($actor, $stages[(int) $row->stage]['reviewers'] ?? [], true);
    }

    /** A reviewer who already voted may see the request but cannot vote twice in this stage. */
    public function inboxCanDecide(object $row, string $actor, bool $eligible): bool
    {
        if (! $eligible || ($row->expires_at !== null && now()->gte($row->expires_at))) {
            return false;
        }
        foreach (json_decode($row->votes, true, flags: JSON_THROW_ON_ERROR) as $vote) {
            if ($vote['actor'] === $actor && $vote['stage'] === (int) $row->stage) {
                return false;
            }
        }

        return true;
    }

    /** Bind the exact request, frozen stages and expiry to its live context fingerprint. */
    private function requestFingerprint(object $request, string $context): string
    {
        return ApprovalStages::requestFingerprint(
            [$request->id, $request->business_id, $request->operation, $request->requester_id],
            json_decode($request->payload, true, flags: JSON_THROW_ON_ERROR),
            ApprovalStages::decode($request->stages), $request->expires_at, $context,
        );
    }

    private function requestMatches(object $request, string $context): bool
    {
        return hash_equals($request->fingerprint, $this->requestFingerprint($request, $context));
    }

    /** Every typed request must use the same frozen envelope; old hashes fail closed. */
    private function insertRequest(array $row): void
    {
        $row['fingerprint'] = $this->requestFingerprint((object) $row, $row['fingerprint']);
        DB::table('approval_policy_changes')->insert($row);
    }

    private function current(string $business, string $operation, array $binding = []): ?object
    {
        if (isset($binding['source'])) {
            return DB::table('approval_policy_sources')->where([
                'id' => $binding['source_id'], 'business_id' => $business, 'operation' => $operation,
                'source' => $binding['source'], 'governing_business_id' => $binding['governing_business_id'],
            ])->where('user_id', $binding['user_id'] ?? null)->where('role_id', $binding['role_id'] ?? null)->first();
        }

        return DB::table('role_approval_policies')->where(['business_id' => $business, 'operation' => $operation])->first();
    }

    /** Bind the authorized editor to an exact governing or business-owned subject source. */
    private function governingBinding(string $actor, string $business, string $operation, array $data): array
    {
        $source = $data['source'] ?? null;
        if ($source === null) {
            abort_if(isset($data['source_id']) || isset($data['user_id']) || isset($data['role_id']), 422);

            return [];
        }
        abort_unless(in_array($source, ApprovalPolicySources::SOURCE_KINDS, true), 422);
        abort_if(isset($data['governing_business_id']) || array_key_exists('permits_user_exemption', $data) || array_key_exists('explicit_no_approval', $data), 422);
        abort_if(! empty($data['cancel_pending']), 422, 'Governing changes invalidate requests by fingerprint.');
        $portal = DB::table('portal_installation')->where('id', 1)->where('stage', 'ready')->value('portal_id');
        abort_unless($portal !== null && DB::table('business_identities')->where(['id' => $portal, 'kind' => 'Main Portal'])->exists(), 403);
        $id = $data['source_id'] ?? (string) Str::uuid7();
        abort_unless(is_string($id) && Str::isUuid($id), 422);
        abort_if($source === 'inherited' && $business === $portal, 422, 'A business cannot inherit its own policy. Configure its business default instead.');
        $governor = $source === 'inherited' ? $this->governingSourceOwner($actor, $business) : $business;
        abort_if($governor === null, 403);
        $binding = ['source' => $source, 'source_id' => $id, 'governing_business_id' => $governor];
        if (in_array($source, ['user', 'role'], true)) {
            $column = $source.'_id';
            $other = $source === 'user' ? 'role_id' : 'user_id';
            abort_unless(isset($data[$column]) && is_string($data[$column]) && Str::isUuid($data[$column]) && ! isset($data[$other]), 422);
            $binding['governing_business_id'] = $business;
            $binding[$column] = $data[$column];
            $state = $this->subjectState($business, $binding);
            abort_if($state === null, 404);
            $binding['subject_fingerprint'] = $state['fingerprint'];
            $binding['beneficiaries'] = $state['beneficiaries'];
            abort_if($this->subjectSources($business, $operation, $binding)->where('id', '!=', $id)->exists(), 409, 'A subject policy already exists; specify its id and version.');
        } else {
            abort_if(isset($data['user_id']) || isset($data['role_id']), 422);
        }
        if (isset($data['source_id'])) {
            abort_if($this->current($business, $operation, $binding) === null, 404);
        } elseif ($source === 'inherited') {
            abort_if(DB::table('approval_policy_sources')->where([
                'business_id' => $business, 'operation' => $operation, 'source' => $source, 'governing_business_id' => $governor,
            ])->exists(), 409, 'An inherited source already exists; specify its id and version.');
        }

        return $binding;
    }

    private function subjectSources(string $business, string $operation, array $binding): Builder
    {
        return DB::table('approval_policy_sources')->where([
            'business_id' => $business, 'operation' => $operation, 'source' => $binding['source'],
        ])->where('user_id', $binding['user_id'] ?? null)->where('role_id', $binding['role_id'] ?? null);
    }

    private function subjectRoles(string $business): Builder
    {
        return DB::table('organization_business_roles')->where(['business_id' => $business, 'archived' => false]);
    }

    /** Exact operation-policy subject discovery; the writer still revalidates at submission and decision. */
    public function accessPolicySubjects(string $actor, string $business, string $operation, string $source, string $search): LengthAwarePaginator
    {
        abort_unless($this->canManageAccessPolicy($actor, $business, $operation), 403);
        abort_unless(in_array($source, ['user', 'role'], true), 422);
        if ($source === 'user') {
            $query = AuthorizationBoundary::apply(DB::table('business_identities as entity')->crossJoin('users as principal')
                ->where('entity.id', $business), 'entity', 'principal.id');

            return $query->where('principal.id', '!=', $actor)
                ->when($search !== '', fn (Builder $query) => $query->where('principal.code', 'like', strtoupper($search).'%'))
                ->orderBy('principal.code')->orderBy('principal.id')->paginate(25, ['principal.id', 'principal.code as label']);
        }

        return $this->subjectRoles($business)
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('organization_role_assignments as assignment')
                ->whereColumn('assignment.role_id', 'organization_business_roles.id')->where('assignment.user_id', $actor))
            ->when($search !== '', fn (Builder $query) => $query->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($search).'%']))
            ->orderBy('name')->orderBy('id')->paginate(25, ['id', 'name as label']);
    }

    /** Freeze the exact subject and current affected role membership, independently of the requester. */
    private function subjectState(string $business, array $binding): ?array
    {
        if ($binding['source'] === 'user') {
            $user = $binding['user_id'];
            if (! AuthorizationBoundary::allows($user, $business)) {
                return null;
            }

            return ['beneficiaries' => [$user], 'fingerprint' => ApprovalPolicySources::fingerprint($business, $user)];
        }
        $role = $this->subjectRoles($business)->where('id', $binding['role_id'])->first();
        if ($role === null) {
            return null;
        }
        $members = DB::table('organization_role_assignments')->where('role_id', $role->id)->orderBy('user_id')->pluck('user_id')->all();
        $state = array_map(fn (string $user): string => ApprovalPolicySources::fingerprint($business, $user), $members);

        return ['beneficiaries' => $members, 'fingerprint' => hash('sha256', json_encode([$role, $members, $state], JSON_THROW_ON_ERROR))];
    }

    private function governingCurrent(string $business, string $operation, array $payload, ?object $before): bool
    {
        if (! isset($payload['source'])) {
            return true;
        }
        if (in_array($payload['source'], ['user', 'role'], true)) {
            $state = $this->subjectState($business, $payload);

            return $payload['governing_business_id'] === $business && $state !== null
                && hash_equals($payload['subject_fingerprint'], $state['fingerprint'])
                && $payload['beneficiaries'] === $state['beneficiaries']
                && ! $this->subjectSources($business, $operation, $payload)->where('id', '!=', $payload['source_id'])->exists()
                && ($before !== null || ! DB::table('approval_policy_sources')->where('id', $payload['source_id'])->exists());
        }
        if ($payload['source'] !== 'inherited') {
            return false;
        }
        $governor = $payload['governing_business_id'] ?? null;
        if (! in_array($governor, ApprovalPolicySources::inheritedGovernors($business), true)) {
            return false;
        }
        if ($before === null && DB::table('approval_policy_sources')->where('id', $payload['source_id'])->exists()) {
            return false;
        }

        return $before !== null || ! DB::table('approval_policy_sources')->where([
            'business_id' => $business, 'operation' => $operation, 'source' => 'inherited', 'governing_business_id' => $governor,
        ])->exists();
    }

    /** Bound the prospective composition, including defaults that are currently shadowed. */
    private function validateGoverningCapacity(string $business, string $operation, array $binding, array $stages): void
    {
        $source = $binding['source'] ?? null;
        $roles = $source === 'role' ? count($stages) : 0;
        $local = $this->current($business, $operation);
        $default = $source === null ? count($stages) : max(in_array($source, ['inherited', 'user'], true) ? count($stages) : 0, $local === null ? 0 : count(ApprovalStages::decodePolicy($local->stages)));
        foreach (DB::table('approval_policy_sources')->where(['business_id' => $business, 'operation' => $operation])
            ->when($source !== null, fn (Builder $query) => $query->where('id', '!=', $binding['source_id']))->get() as $row) {
            $count = count(ApprovalStages::decodePolicy($row->stages));
            if ($row->source === 'role') {
                $roles += $count;
            } else {
                $default = max($default, $count);
            }
        }
        abort_if(max($roles, $default) > ApprovalStages::MAX_STAGES, 422, 'The prospective policy composition exceeds the stage limit.');
    }

    /** Resolve the actual existing operation jurisdiction, not a caller-supplied tenant. */
    public function accessPolicyContext(string $business, string $operation): array
    {
        abort_unless(in_array($operation, ApprovalPolicySources::OPERATION_EDITOR_OPERATIONS, true), 404);
        $entity = DB::table('business_identities')->where('id', $business)->first(['id', 'kind', 'parent_id']);
        abort_unless($entity !== null && ApprovalPolicySources::supportsKind($operation, $entity->kind), 404);
        if ($entity->kind === 'Main Portal') {
            abort_unless(DB::table('portal_installation')->where(['id' => 1, 'stage' => 'ready', 'portal_id' => $business])->exists(), 404);
        }
        if (in_array($entity->kind, ['Main Portal', 'Sub-Portal'], true)) {
            return ['business_id' => $business, 'tenant_id' => null, 'kind' => $entity->kind];
        }
        $root = $entity->kind === 'Organization' ? $business : $entity->parent_id;
        $tenant = DB::table('customer_tenants')->where('organization_id', $root)->value('id');
        abort_unless(is_string($tenant), 404);
        if ($entity->kind !== 'Organization') {
            OrganizationBusinessRoles::businessKind($tenant, $business);
        }

        return ['business_id' => $business, 'tenant_id' => $tenant, 'kind' => $entity->kind];
    }

    /** Minimal discovery for the existing policy management jurisdiction. */
    public function accessPolicyTargets(string $actor, string $operation, string $search): Paginator
    {
        abort_unless($this->manager($actor) || EffectiveGrants::for($actor, null)
            ->whereIn('grant.action', [self::MANAGE, self::REVIEW_POLICY])->exists(), 403);

        return $this->accessTargets($operation, $search, fn (array $context): bool => $this->manager($actor, $context['business_id'], $operation)
            || $this->canReviewPolicyChanges($actor, $context['business_id']));
    }

    /** Discovery for authorized action writers and exact operation reviewers, not policy authoring authority. */
    public function accessActionTargets(string $actor, string $operation, string $search): Paginator
    {
        $this->requireActionDiscovery($actor, $operation);

        return $this->accessTargets($operation, $search, fn (array $context): bool => $this->actionTargetAllowed($actor, $operation, $context)
            || $this->accessPolicyReviewerAllowed($actor, $context['business_id'], $operation), true, $actor);
    }

    private function requireActionDiscovery(string $actor, string $operation): void
    {
        abort_unless(in_array($operation, ApprovalPolicySources::ACCESS_POLICY_OPERATIONS, true), 404);
        $permissions = [self::ACTION_REVIEW_PERMISSIONS[$operation]];
        if ($operation === ApprovalPolicySources::PROVISION) {
            $permissions[] = OrganizationOnboardingAccess::PERMISSION;
        } elseif ($operation === ApprovalPolicySources::DIRECT_ACCESS) {
            $permissions[] = EntityRoleAccess::MANAGE_DIRECT_PERMISSIONS;
        }
        abort_unless($this->access->allows($actor, MainPortalAccess::ADMINISTRATION_PERMISSION)
            || (in_array($operation, [ApprovalPolicySources::PROVISION, ApprovalPolicySources::RESTORE_ACCOUNT], true) && $this->access->allows($actor, 'provider_users.manage'))
            || ($operation === ApprovalPolicySources::DIRECT_ACCESS && $this->access->allows($actor, 'global_business_settings.manage'))
            || EffectiveGrants::for($actor, null)->whereIn('grant.action', $permissions)->exists()
            || ($operation === ApprovalPolicySources::DIRECT_ACCESS && app(OrganizationAccessDelegation::class)->activeAssignments($actor)->exists()), 403);
    }

    private function actionTargetAllowed(string $actor, string $operation, array $context): bool
    {
        return match ($operation) {
            ApprovalPolicySources::PROVISION => app(AccountProvisioning::class)->allowed($actor, $context['business_id'], $context['tenant_id']),
            ApprovalPolicySources::RESTORE_ACCOUNT => app(AccountLifecycle::class)->canManage($actor, $context['kind'] === 'Sub-Portal'),
            ApprovalPolicySources::DIRECT_ACCESS => app(MappingAccessChanges::class)->canManage($actor, $context['tenant_id'], $context['business_id']),
            default => $this->access->allows($actor, MainPortalAccess::ADMINISTRATION_PERMISSION),
        };
    }

    /** Reuse the same exact structural context for policy and action discovery. */
    private function accessTargets(string $operation, string $search, callable $allowed, bool $includeTenant = false, ?string $actor = null): Paginator
    {
        abort_unless(in_array($operation, ApprovalPolicySources::OPERATION_EDITOR_OPERATIONS, true), 404);
        $kinds = array_values(array_filter([...AuthorizationBoundary::CUSTOMER_KINDS, 'Sub-Portal', 'Main Portal'],
            fn (string $kind): bool => ApprovalPolicySources::supportsKind($operation, $kind)));
        $page = DB::table('business_identities')->whereIn('kind', $kinds)
            ->when($search !== '', fn (Builder $query) => $query->whereRaw('LOWER(professional_name) LIKE ?', ['%'.mb_strtolower($search).'%']))
            ->orderBy('professional_name')->orderBy('id')->simplePaginate(25, ['id', 'kind', 'professional_name']);
        $page->setCollection($page->getCollection()->filter(function (object $entity) use ($operation, $allowed, $includeTenant, $actor): bool {
            try {
                $context = $this->accessPolicyContext($entity->id, $operation);
                if (! $allowed($context)) {
                    return false;
                }
                if ($includeTenant) {
                    $entity->tenant_id = $context['tenant_id'];
                    $entity->can_execute = $actor !== null && $this->actionTargetAllowed($actor, $operation, $context);
                }

                return true;
            } catch (HttpExceptionInterface $exception) {
                if ($exception->getStatusCode() !== 404) {
                    throw $exception;
                }

                return false;
            }
        })->values());

        return $page;
    }

    /** Informational, operation-bound choices. Writers still validate grantability and exact targets. */
    public function accessActionPermissions(string $actor, string $business, string $operation): array
    {
        abort_unless(in_array($operation, [ApprovalPolicySources::PROVISION, ...ApprovalPolicySources::MAPPING_ACCESS_OPERATIONS], true), 404);
        $this->requireActionDiscovery($actor, $operation);
        $context = $this->accessPolicyContext($business, $operation);
        $execute = $this->actionTargetAllowed($actor, $operation, $context);
        abort_unless($execute || $this->accessPolicyReviewerAllowed($actor, $business, $operation), 403);
        $kind = $context['kind'];
        $labels = PermissionCatalogue::labelsForKind($kind);
        if ($operation === ApprovalPolicySources::DIRECT_ACCESS) {
            $choices = $execute ? app(MappingAccessChanges::class)->actionChoices($actor, $context['tenant_id'], $business)
                : ['data' => [], 'removable' => [], 'scope_editable' => false];

            return [...$choices, 'labels' => (object) $labels, 'inactive' => PermissionCatalogue::inactiveCodes(array_keys($labels)), 'can_execute' => $execute];
        }
        $selectable = $operation === ApprovalPolicySources::PROVISION
            ? AccountProvisioning::assignableActions($kind) : (MappingPermissions::assignableActions($kind) ?? []);

        return ['data' => $execute ? $selectable : [],
            'labels' => (object) $labels, 'inactive' => PermissionCatalogue::inactiveCodes(array_keys($labels)), 'can_execute' => $execute];
    }

    /** Direct access/restoration may target retained accounts; delegation requires live scope. */
    public function accessActionUsers(string $actor, string $business, string $operation, string $search): Paginator
    {
        abort_unless(in_array($operation, [ApprovalPolicySources::RESTORE_ACCOUNT, ...ApprovalPolicySources::MAPPING_ACCESS_OPERATIONS], true), 404);
        $this->requireActionDiscovery($actor, $operation);
        $context = $this->accessPolicyContext($business, $operation);
        $execute = $this->actionTargetAllowed($actor, $operation, $context);
        abort_unless($execute || $this->accessPolicyReviewerAllowed($actor, $business, $operation), 403);
        $provider = $context['kind'] === 'Sub-Portal';
        $query = app(AccountLifecycle::class)->accounts($provider ? $business : $context['tenant_id'], $provider)
            ->when($search !== '', fn (Builder $query) => $query->where('users.code', 'like', $search.'%'));
        if (! $execute) {
            // A review-only user discovers only targets of their current frozen stage, not a tenant directory.
            $codes = [];
            foreach (DB::table('approval_policy_changes')->where(['business_id' => $business, 'operation' => $operation, 'status' => 'pending'])->get() as $row) {
                $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
                if (($payload['plan']['tenant_id'] ?? null) === $context['tenant_id'] && $this->inboxReviewer($row, $actor)) {
                    $codes[] = $payload['plan']['code'];
                }
            }
            $query->whereIn('users.code', array_unique($codes));
        } elseif ($operation === ApprovalPolicySources::DIRECT_ACCESS && $context['kind'] !== 'Organization' && ! $this->access->allows($actor, MainPortalAccess::ADMINISTRATION_PERMISSION)) {
            // Direct managers cannot discover or modify their own grants through this path.
            $query->where('account.user_id', '!=', $actor);
            if (app(EntityRoleAccess::class)->directManagementAuthority($actor, $business) !== null) {
                $query->crossJoin('business_identities as target')->where('target.id', $business);
                AuthorizationBoundary::apply($query, 'target', 'account.user_id');
            }
        } elseif ($operation === ApprovalPolicySources::DELEGATE_ACCESS) {
            $query->crossJoin('business_identities as target')->where('target.id', $business);
            AuthorizationBoundary::apply($query, 'target', 'account.user_id');
        }

        return $query->orderBy('users.code')->simplePaginate(25, ['users.code']);
    }

    /** Discover eligible operation reviewers for configuration, not a frozen quorum. */
    public function accessActionReviewers(string $actor, string $business, string $operation, ?string $code, string $search): Paginator
    {
        $this->requireActionDiscovery($actor, $operation);
        $context = $this->accessPolicyContext($business, $operation);
        abort_unless($this->actionTargetAllowed($actor, $operation, $context), 403);
        $beneficiaries = [];
        if ($operation !== ApprovalPolicySources::PROVISION) {
            abort_if($code === null, 422);
            $provider = $context['kind'] === 'Sub-Portal';
            $user = app(AccountLifecycle::class)->account($provider ? $business : $context['tenant_id'], $code, $provider)->value('account.user_id');
            abort_if($user === null, 404);
            $beneficiaries[] = $user;
        } else {
            abort_if($code !== null, 422);
        }
        $page = $this->reviewerCandidateQuery($actor, $search, $operation)->whereNotIn('users.id', $beneficiaries)->simplePaginate(25, ['users.id', 'users.code']);
        $page->setCollection($page->getCollection()->filter(fn (object $user): bool => $this->reviewer($user->id, $actor, $beneficiaries, $business, $operation))->values());

        return $page;
    }

    public static function accessPolicyRequestType(string $operation): string
    {
        abort_unless(in_array($operation, ApprovalPolicySources::OPERATION_EDITOR_OPERATIONS, true), 404);

        return $operation.'_policy_change';
    }

    /** Exact review authority is distinct from authoring or execution, including in the Main Portal. */
    public function accessPolicyReviewerAllowed(string $actor, string $business, string $operation): bool
    {
        $this->accessPolicyContext($business, $operation);

        if (isset(EntityRoleAccess::ROLE_REVIEW_PERMISSIONS[$operation])) {
            return app(EntityRoleAccess::class)->roleReviewAuthority($actor, $business, $operation);
        }
        if ($operation === ApprovalPolicySources::POLICY_CHANGE) {
            return $this->canReviewPolicyChanges($actor, $business);
        }

        if ($operation === ApprovalPolicySources::SCOPE) {
            return app(EntityRoleAccess::class)->scopeReviewAuthority($actor, $business);
        }
        if (isset(EntityRoleAccess::CLEARANCE_REVIEW_PERMISSIONS[$operation])) {
            return app(EntityRoleAccess::class)->clearanceReviewAuthority($actor, $business, $operation);
        }
        if (isset(EntityRoleAccess::RESTRICTION_REVIEW_PERMISSIONS[$operation])) {
            return app(EntityRoleAccess::class)->restrictionReviewAuthority($actor, $business, $operation);
        }
        if ($operation === ApprovalPolicySources::RECOVER_ACCOUNT) {
            return $this->access->allows($actor, self::reviewPermission($operation))
                || $this->scopedPolicyAuthority($actor, $business, self::reviewPermission($operation));
        }
        if (in_array($operation, ApprovalPolicySources::CONFIGURATION_OPERATIONS, true)) {
            return $this->scopedPolicyAuthority($actor, $business, self::reviewPermission($operation));
        }

        $permission = self::ACTION_REVIEW_PERMISSIONS[$operation];

        return $this->access->allows($actor, $permission)
            || $this->scopedPolicyAuthority($actor, $business, $permission);
    }

    private function policyReviewerAllowed(string $actor, string $business, string $operation): bool
    {
        if (isset(EntityRoleAccess::ROLE_REVIEW_PERMISSIONS[$operation])) {
            return app(EntityRoleAccess::class)->roleReviewAuthority($actor, $business, $operation);
        }

        if ($operation === ApprovalPolicySources::CATALOGUE_EXPANSION) {
            return DB::table('portal_installation')->where(['id' => 1, 'stage' => 'ready', 'portal_id' => $business])->exists()
                && $this->canReviewCatalogue($actor);
        }

        return in_array($operation, ApprovalPolicySources::OPERATION_EDITOR_OPERATIONS, true)
            && $this->accessPolicyReviewerAllowed($actor, $business, $operation);
    }

    private function validReviewers(string $business, string $operation, array $stages): bool
    {
        try {
            $resolved = RoleApprovers::expand($business, $operation, $stages);
        } catch (ValidationException) {
            return false;
        }
        $eligible = fn (string $id): bool => $this->policyReviewerAllowed($id, $business, $operation);
        foreach ($stages as $index => $stage) {
            // Explicit users and role members must have live operation-specific review authority.
            foreach ($stage['reviewers'] as $id) {
                if (! $eligible($id)) {
                    return false;
                }
            }
            if (count(array_filter($resolved[$index]['reviewers'], $eligible)) < $stage['required']) {
                return false;
            }
        }

        return true;
    }

    private function canonical(array $stages): array
    {
        return array_map(function (array $stage): array {
            $reviewers = $stage['reviewers'];
            sort($reviewers, SORT_STRING);
            $roles = $stage['reviewer_roles'] ?? [];
            sort($roles, SORT_STRING);

            return ['reviewers' => $reviewers, 'required' => $stage['required'], ...($roles === [] ? [] : ['reviewer_roles' => $roles])];
        }, $stages);
    }

    /** Existing exact policy is unchanged, or a first non-overriding default cannot remove a requirement. */
    private function doesNotReduceExistingDefault(?object $before, array $payload, string $business): bool
    {
        $old = $before === null ? [] : $this->canonical(ApprovalStages::decodePolicy($before->stages));
        if (RoleApprovers::roleIds([...$old, ...$payload['stages']]) !== []) {
            return false;
        }
        $oldExpiry = $before?->expiry_minutes;
        if ($before !== null && ApprovalStages::unchangedOrShorter($old, $oldExpiry === null ? null : (int) $oldExpiry, $payload['stages'], $payload['expiry_minutes'])) {
            return true;
        }

        // A new business default may suppress an inherited default, even if the current actor
        // has a more specific policy. Conservatively flag the risk when another source exists.
        return ($before === null || $old === []) && ! DB::table('approval_policy_sources')
            ->where(['business_id' => $business, 'operation' => $payload['operation']])->exists()
            && ($before === null || $payload['stages'] !== [])
            && (! isset($payload['source']) || $this->current($business, $payload['operation']) === null);
    }

    /** Configure only the installed portal's catalogue expansion business default. */
    public function submitCataloguePolicy(string $actor, array $stages, array $data): array
    {
        return $this->requestChange($actor, null, ApprovalPolicySources::CATALOGUE_EXPANSION, $stages, $data);
    }

    public function submitAccessPolicy(string $actor, string $business, string $operation, array $stages, array $data): array
    {
        $this->accessPolicyContext($business, $operation);

        return $this->requestChange($actor, $business, $operation, $stages, $data);
    }

    /** Extend the existing source writer to already supported access operations. */
    public function submitAccessSource(string $actor, string $business, string $operation, array $stages, array $data): array
    {
        $this->accessPolicyContext($business, $operation);
        abort_unless(isset($data['source']), 422);

        return $this->requestChange($actor, $business, $operation, $stages, $data, accessSource: true);
    }

    private function policyChangeFingerprint(string $business, string $actor, string $operation): string
    {
        $policy = ApprovalPolicySources::fingerprint($business, $actor, $operation);
        $management = ApprovalPolicySources::fingerprint($business, $actor, ApprovalPolicySources::POLICY_CHANGE);
        $context = in_array($operation, ApprovalPolicySources::OPERATION_EDITOR_OPERATIONS, true)
            ? $this->accessPolicyContext($business, $operation) : null;

        return hash('sha256', json_encode(['independent-policy-change-v2', $policy, $management, PermissionCatalogue::revision(), $context, AuthorizationVersion::businessEpochs([$business]), AuthorizationVersion::accountEpochs([$actor])], JSON_THROW_ON_ERROR));
    }

    private function requestChange(string $actor, ?string $business, string $operation, array $stages, array $data, bool $accessSource = false): array
    {
        abort_if(array_key_exists('permits_user_exemption', $data) || array_key_exists('explicit_no_approval', $data), 422);
        $catalogue = $operation === ApprovalPolicySources::CATALOGUE_EXPANSION;
        abort_unless($catalogue ? $business === null
            : ($business !== null && in_array($operation, ApprovalPolicySources::OPERATION_EDITOR_OPERATIONS, true)), 422);
        abort_if($accessSource && $catalogue, 422);
        $forbidden = ['operation', 'business_id', 'tenant_id', 'governing_business_id'];
        if (! $accessSource) {
            array_push($forbidden, 'source', 'source_id', 'user_id', 'role_id');
        }
        abort_if(array_intersect_key($data, array_flip($forbidden)) !== [], 422);
        abort_if(array_key_exists('cancel_pending', $data) && ($accessSource || $catalogue
            || ! in_array($operation, ApprovalPolicySources::ROLE_OPERATIONS, true)), 422);
        abort_unless(isset($data['expected_version'], $data['reason']) && is_string($data['reason'])
            && trim($data['reason']) !== '' && mb_strlen($data['reason']) <= 1000, 422);
        abort_if(isset($data['expiry_minutes']) && ((int) $data['expiry_minutes'] < 1 || (int) $data['expiry_minutes'] > 525600), 422);
        $stages = $this->canonical(ApprovalStages::decodePolicy(json_encode($stages, JSON_THROW_ON_ERROR)));

        return DB::transaction(function () use ($actor, $business, $operation, $stages, $data, $catalogue): array {
            if ($catalogue) {
                $business = $this->lockCatalogue();
            } else {
                $this->lockCatalogue();
                $this->accessPolicyContext($business, $operation);
            }
            $requestOperation = $catalogue ? self::CATALOGUE_POLICY_CHANGE : self::accessPolicyRequestType($operation);
            abort_unless($this->manager($actor, $business, $operation), 403);
            abort_unless($this->validReviewers($business, $operation, $stages), 422, 'Proposed reviewers must be currently authorized.');
            $binding = $this->governingBinding($actor, $business, $operation, $data);
            $beneficiaries = $binding['beneficiaries'] ?? [];
            abort_if(in_array($actor, $beneficiaries, true), 403, 'An affected subject cannot request its own policy override.');
            $before = $this->current($business, $operation, $binding);
            $this->validateGoverningCapacity($business, $operation, $binding, $stages);
            $version = (int) ($before->version ?? 0);
            abort_unless((int) $data['expected_version'] === $version, 409, 'The policy version changed.');
            $expiry = array_key_exists('expiry_minutes', $data) ? $data['expiry_minutes'] : $before?->expiry_minutes;
            abort_if(! empty($data['cancel_pending']) && ($binding !== [] || ! in_array($operation, ApprovalPolicySources::ROLE_OPERATIONS, true)), 422, 'Cancellation is supported only for default role change policies.');
            $payload = ['operation' => $operation, 'stages' => $stages, 'expiry_minutes' => $expiry === null ? null : (int) $expiry,
                'expected_version' => $version, 'cancel_pending' => (bool) ($data['cancel_pending'] ?? false), 'reason' => $data['reason'], ...$binding];
            // Be conservative about weakening: replacing a nonempty source or introducing an
            // override of another source may reduce protection. Require explicit risk confirmation.
            $oldStages = $before === null ? [] : $this->canonical(ApprovalStages::decodePolicy($before->stages));
            $oldExpiry = $before?->expiry_minutes === null ? null : (int) $before->expiry_minutes;
            $weakening = ($oldStages !== [] && ! ApprovalStages::unchangedOrShorter($oldStages, $oldExpiry, $stages, $payload['expiry_minutes']))
                || ($before === null && ($stages === [] || $binding !== [] || $this->current($business, $operation) !== null
                    || DB::table('approval_policy_sources')->where(['business_id' => $business, 'operation' => $operation])->exists())
                    && ! $this->doesNotReduceExistingDefault($before, $payload, $business))
                || ($operation === ApprovalPolicySources::POLICY_CHANGE && $before === null)
                || (($binding['source'] ?? null) === 'user' && $stages === [] && ! (bool) ($before?->explicit_no_approval ?? false));
            abort_if($weakening && ! in_array($data['risk_confirmed'] ?? false, [true, 1, '1'], true), 422, 'Confirm the security implications before changing this approval policy.');
            $payload['risk_confirmed'] = $weakening;
            $roleFingerprint = RoleApprovers::fingerprint($stages);
            if ($roleFingerprint !== null) {
                $payload['role_approver_fingerprint'] = $roleFingerprint;
            }
            $fingerprint = $this->policyChangeFingerprint($business, $actor, $operation);
            foreach (DB::table('approval_policy_changes')->where(['business_id' => $business, 'operation' => $requestOperation, 'status' => 'pending'])->lockForUpdate()->get() as $pending) {
                if ($pending->expires_at !== null && now()->gte($pending->expires_at)) {
                    $this->finish($pending, $actor, 'expired');
                } elseif (! $this->policyRequestManagerCurrent($pending->requester_id, $business, $operation, json_decode($pending->payload, true, flags: JSON_THROW_ON_ERROR)) || ! $this->requestMatches($pending, $this->policyChangeFingerprint($business, $pending->requester_id, $operation))
                    || ! $this->pendingBindingCurrent($business, $pending, $operation)) {
                    $this->finish($pending, $actor, 'invalidated');
                } else {
                    abort(409, 'A policy change is already pending.');
                }
            }
            // The current policy for configuration changes alone governs this write,
            // including changes to that policy itself. An action policy is not a fallback.
            $policy = ApprovalPolicySources::details($business, ApprovalPolicySources::POLICY_CHANGE, $actor);
            $reviewStages = $policy['stages'];
            abort_if(count($reviewStages) > ApprovalStages::MAX_STAGES, 422, 'Too many approval stages.');
            if ($reviewStages === []) {
                return $this->apply($actor, $business, $payload, $before);
            }
            $reviewStages = ApprovalStages::freeze($reviewStages, $actor, $beneficiaries, fn (string $id): bool => ApprovalStages::independent($id, $actor, $beneficiaries)
                && $this->canReviewPolicyChanges($id, $business), required: true);
            $id = (string) Str::uuid7();
            $this->insertRequest([
                'id' => $id, 'business_id' => $business, 'operation' => $requestOperation, 'requester_id' => $actor,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'fingerprint' => $fingerprint,
                'stages' => json_encode($reviewStages, JSON_THROW_ON_ERROR), 'votes' => '[]',
                'expires_at' => $policy['expiry_minutes'] === null ? null : now()->addMinutes($policy['expiry_minutes']),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->audit('approval_policy.change_requested', $id, $actor, ['business_id' => $business, 'payload' => $payload]);

            return ['id' => $id, 'status' => 'pending', 'version' => $version, ...array_diff_key($binding, array_flip(['subject_fingerprint', 'beneficiaries']))];
        }, attempts: 3);
    }

    private function policyRequestManagerCurrent(string $actor, string $business, string $operation, array $payload): bool
    {
        if (($payload['source'] ?? null) === 'inherited') {
            $governor = $this->governingSourceOwner($actor, $business);

            return $governor !== null && $governor === ($payload['governing_business_id'] ?? null);
        }

        return $this->manager($actor, $business, $operation);
    }

    private function pendingBindingCurrent(string $business, object $pending, string $operation): bool
    {
        $payload = json_decode($pending->payload, true, flags: JSON_THROW_ON_ERROR);

        return ! array_key_exists('permits_user_exemption', $payload) && ! array_key_exists('explicit_no_approval', $payload)
            && $payload['operation'] === $operation
            && $this->governingCurrent($business, $operation, $payload, $this->current($business, $operation, $payload))
            && ($payload['role_approver_fingerprint'] ?? null) === RoleApprovers::fingerprint($payload['stages']);
    }

    public function decideCataloguePolicy(string $actor, string $id, string $decision): array
    {
        abort_unless(in_array($decision, ['approve', 'reject'], true), 422);

        return DB::transaction(function () use ($actor, $id, $decision): array {
            $portal = $this->lockCatalogue();
            $change = DB::table('approval_policy_changes')->where(['id' => $id, 'business_id' => $portal, 'operation' => self::CATALOGUE_POLICY_CHANGE])->lockForUpdate()->first();
            abort_if($change === null, 404);

            return $this->decidePolicyLocked($portal, $change, $actor, $decision, ApprovalPolicySources::CATALOGUE_EXPANSION);
        }, attempts: 3);
    }

    public function decideAccessPolicy(string $actor, string $business, string $operation, string $id, string $decision): array
    {
        abort_unless(in_array($decision, ['approve', 'reject'], true), 422);

        return DB::transaction(function () use ($actor, $business, $operation, $id, $decision): array {
            $this->lockCatalogue();
            $this->accessPolicyContext($business, $operation);
            $change = DB::table('approval_policy_changes')->where(['id' => $id, 'business_id' => $business,
                'operation' => self::accessPolicyRequestType($operation)])->lockForUpdate()->first();
            abort_if($change === null, 404);

            return $this->decidePolicyLocked($business, $change, $actor, $decision, $operation);
        }, attempts: 3);
    }

    private function decidePolicyLocked(string $business, object $change, string $actor, string $decision, string $operation): array
    {
        return $this->decideLocked($change, $actor, $decision,
            function (array $payload) use ($business, $change, $operation): bool {
                $before = $this->current($business, $operation, $payload);

                return ! array_key_exists('permits_user_exemption', $payload) && ! array_key_exists('explicit_no_approval', $payload)
                    && $payload['operation'] === $operation
                    && $this->policyRequestManagerCurrent($change->requester_id, $business, $operation, $payload) && $this->governingCurrent($business, $operation, $payload, $before)
                    && (int) ($before->version ?? 0) === $payload['expected_version']
                    && $this->requestMatches($change, $this->policyChangeFingerprint($business, $change->requester_id, $operation))
                    && ($payload['role_approver_fingerprint'] ?? null) === RoleApprovers::fingerprint($payload['stages'])
                    && $this->validReviewers($business, $operation, $payload['stages']);
            },
            fn (array $payload): array => $this->apply($change->requester_id, $business, $payload, $this->current($business, $operation, $payload), $change->id),
            fn (string $id): bool => $this->canReviewPolicyChanges($id, $business),
            policyReview: true,
        );
    }

    /** Serialize a global catalogue change against concurrent authority writes on PostgreSQL. */
    public function lockCatalogue(): string
    {
        AuthorizationBoundary::lockAuthorityInputs();
        $portal = DB::table('portal_installation')->where('id', 1)->where('stage', 'ready')->lockForUpdate()->value('portal_id');
        abort_unless(is_string($portal) && DB::table('business_identities')->where(['id' => $portal, 'kind' => 'Main Portal'])->exists(), 403);

        return $portal;
    }

    private function catalogueCandidates(string $code, bool $evidence = false): Builder
    {
        return DB::query()->fromSub(EffectiveGrants::candidates(null, evidence: $evidence), 'candidate')->where('action', $code);
    }

    private function catalogueGrantLimits(string $code): Builder
    {
        return DB::table('entity_role_grant_limits as limits')->join('organization_business_roles as role', 'role.id', '=', 'limits.role_id')
            ->where('limits.action', $code)->where('role.archived', false);
    }

    private function catalogueDelegations(string $code): Builder
    {
        // Retained delegation records are included conservatively, even if not currently usable.
        return DB::table('organization_access_delegations')->whereJsonContains('allowed_actions', $code);
    }

    private function catalogueBeneficiaries(string $code): Builder
    {
        return $this->catalogueCandidates($code)->select('user_id')
            ->union($this->catalogueGrantLimits($code)->join('organization_role_assignments as assignment', 'assignment.role_id', '=', 'role.id')->select('assignment.user_id'))
            ->union($this->catalogueDelegations($code)->select('recipient_id as user_id'));
    }

    /** Discover expansion reviewers for policy authoring or an exact affected permission. */
    public function catalogueReviewerCandidates(string $actor, ?string $code, string $search): LengthAwarePaginator
    {
        abort_unless($code === null ? $this->manager($actor) : $this->access->allows($actor, MainPortalAccess::ADMINISTRATION_PERMISSION), 403);
        if ($code !== null) {
            abort_unless(DB::table('permission_definitions')->where('code', $code)->exists(), 404);
        }
        $portal = DB::table('portal_installation')->where(['id' => 1, 'stage' => 'ready'])->value('portal_id');
        abort_unless(is_string($portal), 403);

        return $this->reviewerCandidateQuery($actor, $search, ApprovalPolicySources::CATALOGUE_EXPANSION, $portal)
            ->when($code !== null, fn (Builder $query) => $query->whereNotIn('users.id', $this->catalogueBeneficiaries($code)))
            ->paginate(25, ['users.id', 'users.code']);
    }

    private function reviewerCandidateQuery(string $actor, string $search, string $operation, ?string $business = null): Builder
    {
        $permission = self::reviewPermission($operation);
        abort_unless($permission !== null, 422);
        $principals = EffectiveGrants::forPrincipals(null, $business)->where('grant.action', $permission)->select('grant.user_id')->distinct();

        return DB::table('users')->joinSub($principals, 'reviewer', 'reviewer.user_id', '=', 'users.id')
            ->where('users.id', '!=', $actor)
            ->when($search !== '', fn (Builder $query) => $query->where('users.code', 'like', $search.'%'))
            ->orderBy('users.code')->orderBy('users.id');
    }

    /** Discovery for the existing operation-policy editor; final subject/quorum checks remain at submission. */
    public function accessPolicyReviewerCandidates(string $actor, string $business, string $operation, string $search): Paginator
    {
        abort_unless($this->canManageAccessPolicy($actor, $business, $operation), 403);
        $page = $this->reviewerCandidateQuery($actor, $search, $operation)->simplePaginate(25, ['users.id', 'users.code']);
        $page->setCollection($page->getCollection()->filter(fn (object $user): bool => $this->accessPolicyReviewerAllowed($user->id, $business, $operation))->values());

        return $page;
    }

    /** Discovery is restricted to the existing policy authoring jurisdiction, not a grant of reviewer authority. */
    public function policyReviewerRoles(string $actor, string $business, string $operation, string $search): Paginator
    {
        abort_unless($this->manager($actor, $business, $operation), 403);
        if ($operation === ApprovalPolicySources::CATALOGUE_EXPANSION) {
            abort_unless(DB::table('portal_installation')->where(['id' => 1, 'stage' => 'ready', 'portal_id' => $business])->exists(), 404);
        } else {
            $this->accessPolicyContext($business, $operation);
        }

        return RoleApprovers::candidates($business, $operation, $search,
            fn (string $id): bool => $id !== $actor && $this->policyReviewerAllowed($id, $business, $operation));
    }

    /** Conservative impact includes retained grants even if currently denied or outside scope. */
    private function catalogueImpact(string $code): array
    {
        $rows = $this->catalogueCandidates($code, evidence: true)->orderBy('user_id')->orderBy('business_id')->orderBy('source')->orderBy('role_id')->get();
        $beneficiaries = DB::query()->fromSub($this->catalogueBeneficiaries($code), 'beneficiary')->orderBy('user_id')->pluck('user_id')->all();
        $limits = $this->catalogueGrantLimits($code)->leftJoin('organization_role_assignments as assignment', 'assignment.role_id', '=', 'role.id')
            ->orderBy('role.id')->orderBy('assignment.user_id')->get(['role.id', 'role.business_id', 'role.version', 'assignment.user_id']);
        $delegations = $this->catalogueDelegations($code)->orderBy('id')->get()->all();
        $roles = DB::table('organization_business_roles')->whereIn('id', $rows->pluck('role_id')->filter()->unique()->all())->orderBy('id')->get(['id', 'version']);
        $versions = DB::table('entity_authorization_versions')->orderBy('business_id')->get();
        $boundary = $rows->map(fn (object $row): bool => AuthorizationBoundary::allows($row->user_id, $row->business_id))->all();

        $affectedBusinesses = $rows->pluck('business_id')->merge($limits->pluck('business_id'))
            ->merge(array_column($delegations, 'business_id'))->unique()->values()->all();
        $lifecycle = AuthorizationVersion::businessEpochs($affectedBusinesses);

        return ['beneficiaries' => $beneficiaries, 'fingerprint' => hash('sha256', json_encode([
            $rows, $roles, $limits, $delegations, $versions, $boundary, $lifecycle,
            AuthorizationVersion::accountEpochs($beneficiaries),
        ], JSON_THROW_ON_ERROR))];
    }

    private function catalogueFingerprint(string $portal, string $actor, array $impact): string
    {
        return hash('sha256', json_encode([PermissionCatalogue::revision(), ApprovalPolicySources::fingerprint($portal, $actor, ApprovalPolicySources::CATALOGUE_EXPANSION), $impact], JSON_THROW_ON_ERROR));
    }

    private function provisioningFingerprint(string $actor, array $plan): string
    {
        return hash('sha256', json_encode([$plan, PermissionCatalogue::revision(),
            ApprovalPolicySources::fingerprint($plan['business_id'], $actor, ApprovalPolicySources::PROVISION)], JSON_THROW_ON_ERROR));
    }

    /** Account provisioning uses the same request storage and independent decision state machine. */
    public function submitProvisioning(string $actor, string $business, ?string $tenant, string $email, array $actions, array $data): array
    {
        return DB::transaction(function () use ($actor, $business, $tenant, $email, $actions, $data): array {
            $this->lockCatalogue();
            $writer = app(AccountProvisioning::class);
            $plan = $writer->plan($actor, $business, $tenant, $email, $actions);
            $policy = ApprovalPolicySources::resolve($business, ApprovalPolicySources::PROVISION, $actor);
            if ($policy['stages'] === []) {
                return ['user_code' => $writer->create($actor, $plan, null)];
            }
            abort_unless(isset($data['reason']) && trim($data['reason']) !== '', 422, 'A reason is required for governed account provisioning.');
            $stages = ApprovalStages::freeze(
                $policy['stages'],
                $actor, [], fn (string $id): bool => $this->reviewer($id, $actor, [], $business, ApprovalPolicySources::PROVISION), required: true,
            );
            $id = (string) Str::uuid7();
            $this->insertRequest([
                'id' => $id, 'business_id' => $business, 'operation' => ApprovalPolicySources::PROVISION, 'requester_id' => $actor,
                'payload' => json_encode(['plan' => $plan, 'reason' => $data['reason']], JSON_THROW_ON_ERROR),
                'fingerprint' => $this->provisioningFingerprint($actor, $plan), 'stages' => json_encode($stages, JSON_THROW_ON_ERROR), 'votes' => '[]',
                'expires_at' => $policy['expiry_minutes'] === null ? null : now()->addMinutes($policy['expiry_minutes']),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            // Audit the authorization request without copying account email into the audit log.
            $this->audit->audit('account.provisioning_requested', $id, $actor, ['business_id' => $business, 'tenant_id' => $tenant, 'actions' => $plan['actions']]);

            return ['id' => $id, 'status' => 'pending'];
        }, attempts: 3);
    }

    public function decideProvisioning(string $actor, string $business, ?string $tenant, string $id, string $decision): array
    {
        abort_unless(in_array($decision, ['approve', 'reject'], true), 422);

        return DB::transaction(function () use ($actor, $business, $tenant, $id, $decision): array {
            $this->lockCatalogue();
            $writer = app(AccountProvisioning::class);
            abort_unless($this->accessPolicyReviewerAllowed($actor, $business, ApprovalPolicySources::PROVISION), 403);
            abort_unless($this->accessPolicyContext($business, ApprovalPolicySources::PROVISION)['tenant_id'] === $tenant, 404);
            $change = DB::table('approval_policy_changes')->where(['id' => $id, 'business_id' => $business, 'operation' => ApprovalPolicySources::PROVISION])->lockForUpdate()->first();
            abort_if($change === null, 404);
            $payload = json_decode($change->payload, true, flags: JSON_THROW_ON_ERROR);
            abort_unless(($payload['plan']['business_id'] ?? null) === $business && array_key_exists('tenant_id', $payload['plan']) && $payload['plan']['tenant_id'] === $tenant, 404);

            return $this->decideLocked($change, $actor, $decision,
                function (array $payload) use ($change, $writer, $business, $tenant): bool {
                    $plan = $payload['plan'];
                    try {
                        $current = $writer->plan($change->requester_id, $business, $tenant, $plan['email'], $plan['actions']);
                    } catch (ValidationException) {
                        return false;
                    } catch (HttpExceptionInterface $exception) {
                        if (in_array($exception->getStatusCode(), [403, 404, 409, 422], true)) {
                            return false;
                        }
                        throw $exception;
                    }

                    return $current === $plan && $this->requestMatches($change, $this->provisioningFingerprint($change->requester_id, $current));
                },
                fn (array $payload): array => ['user_code' => $writer->create($change->requester_id, $payload['plan'], $id),
                    '_provisioning_actor' => $change->requester_id],
            );
        }, attempts: 3);
    }

    public function provisioningInbox(string $actor, string $business, ?string $tenant): array
    {
        abort_unless($this->accessPolicyContext($business, ApprovalPolicySources::PROVISION)['tenant_id'] === $tenant, 404);
        abort_unless(app(AccountProvisioning::class)->allowed($actor, $business, $tenant)
            || $this->accessPolicyReviewerAllowed($actor, $business, ApprovalPolicySources::PROVISION), 403);
        $result = [];
        foreach (DB::table('approval_policy_changes')->where(['business_id' => $business, 'operation' => ApprovalPolicySources::PROVISION, 'status' => 'pending'])->orderBy('id')->get() as $row) {
            $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            if (($payload['plan']['business_id'] ?? null) !== $business || ! array_key_exists('tenant_id', $payload['plan']) || $payload['plan']['tenant_id'] !== $tenant) {
                continue;
            }
            $eligible = $this->inboxReviewer($row, $actor);
            if ($row->requester_id !== $actor && ! $eligible) {
                continue;
            }
            $result[] = ['id' => $row->id, 'status' => $row->status, 'stage' => (int) $row->stage, 'can_decide' => $this->inboxCanDecide($row, $actor, $eligible),
                'requester_id' => $row->requester_id, 'expires_at' => $row->expires_at, 'payload' => [
                    'plan' => array_intersect_key($payload['plan'], array_flip(['business_id', 'tenant_id', 'email', 'actions', 'mode'])),
                    'reason' => $payload['reason'],
                ]];
        }

        return $result;
    }

    /** D3: restoration follows the configured approval policy. */
    public function submitAccountRestoration(string $actor, string $tenant, string $code, array $input, bool $provider = false): array
    {
        return DB::transaction(function () use ($actor, $tenant, $code, $input, $provider): array {
            $this->lockCatalogue();
            $plan = app(AccountLifecycle::class)->restorationPlan($actor, $tenant, $code, $input['expected_state'], $provider);
            abort_unless(isset($input['reason']) && trim($input['reason']) !== '', 422, 'An account restoration requires a reason.');
            $business = $plan['business_id'];
            $beneficiaries = [$plan['user_id']];
            $policy = ApprovalPolicySources::resolve($business, ApprovalPolicySources::RESTORE_ACCOUNT, $actor);
            if ($policy['stages'] === []) {
                return app(AccountLifecycle::class)->restore($actor, $plan, $input['reason'], null);
            }
            $stages = ApprovalStages::freeze($policy['stages'],
                $actor, $beneficiaries, fn (string $id): bool => $this->reviewer($id, $actor, $beneficiaries, $business, ApprovalPolicySources::RESTORE_ACCOUNT), required: true);
            $id = (string) Str::uuid7();
            $this->insertRequest([
                'id' => $id, 'business_id' => $business, 'operation' => ApprovalPolicySources::RESTORE_ACCOUNT, 'requester_id' => $actor,
                'payload' => json_encode(['plan' => $plan, 'reason' => $input['reason'], 'beneficiaries' => $beneficiaries], JSON_THROW_ON_ERROR),
                'fingerprint' => $plan['fingerprint'], 'stages' => json_encode($stages, JSON_THROW_ON_ERROR), 'votes' => '[]',
                'expires_at' => $policy['expiry_minutes'] === null ? null : now()->addMinutes($policy['expiry_minutes']),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->audit($provider ? 'provider_user.restoration_requested' : 'organization_user.restoration_requested', $id, $actor, ['business_id' => $business, 'tenant_id' => $plan['tenant_id'], 'user_id' => $plan['user_id']]);

            return ['id' => $id, 'status' => 'pending'];
        }, attempts: 3);
    }

    public function decideAccountRestoration(string $actor, string $tenant, string $code, string $id, string $decision, bool $provider = false): array
    {
        abort_unless(in_array($decision, ['approve', 'reject'], true), 422);

        return DB::transaction(function () use ($actor, $tenant, $code, $id, $decision, $provider): array {
            $this->lockCatalogue();
            $business = app(AccountLifecycle::class)->business($tenant, $provider);
            abort_unless($this->accessPolicyReviewerAllowed($actor, $business, ApprovalPolicySources::RESTORE_ACCOUNT), 403);
            $change = DB::table('approval_policy_changes')->where(['id' => $id, 'business_id' => $business, 'operation' => ApprovalPolicySources::RESTORE_ACCOUNT])->lockForUpdate()->first();
            abort_if($change === null, 404);
            $payload = json_decode($change->payload, true, flags: JSON_THROW_ON_ERROR);
            abort_unless($payload['plan']['tenant_id'] === ($provider ? null : $tenant) && $payload['plan']['code'] === $code
                && $payload['plan']['business_id'] === $change->business_id, 404);
            $writer = app(AccountLifecycle::class);

            return $this->decideLocked($change, $actor, $decision,
                function (array $payload) use ($change, $writer, $tenant, $code, $provider): bool {
                    try {
                        $current = $writer->restorationPlan($change->requester_id, $tenant, $code, $payload['plan']['expected_state'], $provider);
                    } catch (ValidationException) {
                        return false;
                    } catch (HttpExceptionInterface $exception) {
                        if (in_array($exception->getStatusCode(), [403, 404, 409, 422], true)) {
                            return false;
                        }
                        throw $exception;
                    }

                    return $current === $payload['plan'] && $this->requestMatches($change, $current['fingerprint']);
                },
                fn (array $payload): array => $writer->restore($change->requester_id, $payload['plan'], $payload['reason'], $id),
            );
        }, attempts: 3);
    }

    public function accountRestorationInbox(string $actor, string $tenant, string $code, bool $provider = false): array
    {
        $business = app(AccountLifecycle::class)->business($tenant, $provider);
        $context = $this->accessPolicyContext($business, ApprovalPolicySources::RESTORE_ACCOUNT);
        $canExecute = $this->actionTargetAllowed($actor, ApprovalPolicySources::RESTORE_ACCOUNT, $context);
        abort_unless($canExecute || $this->accessPolicyReviewerAllowed($actor, $business, ApprovalPolicySources::RESTORE_ACCOUNT), 403);
        // Reviewer-only discovery must not reveal whether arbitrary user codes exist.
        if ($canExecute) {
            abort_unless(app(AccountLifecycle::class)->account($tenant, $code, $provider)->exists(), 404);
        }
        $result = [];
        foreach (DB::table('approval_policy_changes')->where(['business_id' => $business, 'operation' => ApprovalPolicySources::RESTORE_ACCOUNT, 'status' => 'pending'])->orderBy('id')->get() as $row) {
            $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            if ($payload['plan']['tenant_id'] !== ($provider ? null : $tenant) || $payload['plan']['code'] !== $code) {
                continue;
            }
            $eligible = $this->inboxReviewer($row, $actor);
            if ($actor !== $row->requester_id && ! $eligible) {
                continue;
            }
            $result[] = ['id' => $row->id, 'status' => $row->status, 'stage' => (int) $row->stage, 'can_decide' => $this->inboxCanDecide($row, $actor, $eligible),
                'requester_id' => $row->requester_id, 'expires_at' => $row->expires_at,
                'payload' => ['expected_state' => $payload['plan']['expected_state'], 'state' => 'Active', 'reason' => $payload['reason']]];
        }

        return $result;
    }

    /** Single-permission Organization entry points compose with the same locked direct-access writer. */
    public function submitRootGrant(string $actor, string $tenant, string $business, string $code, string $action, bool $enabled, ?string $reason = null, bool $requireExisting = false): array
    {
        return DB::transaction(function () use ($actor, $tenant, $business, $code, $action, $enabled, $reason, $requireExisting): array {
            $this->lockCatalogue();
            AuthorizationBoundary::lockStructuralBusiness($business);
            abort_unless(MappingAccessChanges::businessKind($tenant, $business) === 'Organization', 404);
            $writer = app(MappingAccessChanges::class);
            $capabilities = $writer->rootGrantCapabilities($actor);
            abort_unless(in_array($action, $capabilities[$enabled ? 'additions' : 'removals'], true), 403);
            $current = $writer->show($actor, $tenant, $code, $business);
            PermissionCatalogue::requireActiveGrantMutation([$action]);
            abort_if($requireExisting && ! in_array($action, $current['actions'], true), 404);
            $current['actions'] = $enabled ? array_values(array_unique([...$current['actions'], $action])) : array_values(array_diff($current['actions'], [$action]));

            return $this->submitMappingAccessLocked($actor, ApprovalPolicySources::DIRECT_ACCESS, $tenant, $business, $code, [...$current, 'reason' => $reason]);
        }, attempts: 3);
    }

    /** Direct access and delegation share the existing typed independent decision state machine. */
    public function submitMappingAccess(string $actor, string $operation, string $tenant, string $business, string $code, array $input): array
    {
        return DB::transaction(function () use ($actor, $operation, $tenant, $business, $code, $input): array {
            $this->lockCatalogue();

            return $this->submitMappingAccessLocked($actor, $operation, $tenant, $business, $code, $input);
        }, attempts: 3);
    }

    private function submitMappingAccessLocked(string $actor, string $operation, string $tenant, string $business, string $code, array $input): array
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        $writer = app(MappingAccessChanges::class);
        $plan = $writer->plan($actor, $operation, $tenant, $business, $code, $input);
        if (! $plan['governed']) {
            return $writer->apply($actor, $plan, reason: $input['reason'] ?? null);
        }
        $policy = ApprovalPolicySources::resolve($business, $operation, $actor);
        if ($policy['stages'] === []) {
            return $writer->apply($actor, $plan, reason: $input['reason'] ?? null);
        }
        abort_unless(isset($input['reason']) && is_string($input['reason']) && trim($input['reason']) !== '' && mb_strlen($input['reason']) <= 500, 422, 'A reason is required for governed access.');
        $beneficiaries = [$plan['user_id']];
        $stages = ApprovalStages::freeze($policy['stages'],
            $actor, $beneficiaries, fn (string $id): bool => $this->reviewer($id, $actor, $beneficiaries, $business, $operation), required: true);
        $payload = ['plan' => $plan, 'reason' => $input['reason'], 'beneficiaries' => $beneficiaries];
        foreach (DB::table('approval_policy_changes')->where(['business_id' => $business, 'operation' => $operation,
            'requester_id' => $actor, 'status' => 'pending'])->where(fn ($live) => $live->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderBy('id')->get() as $pending) {
            if (json_decode($pending->payload, true, flags: JSON_THROW_ON_ERROR) === $payload
                && ApprovalStages::decode($pending->stages) === $stages && $this->requestMatches($pending, $plan['fingerprint'])) {
                return ['id' => $pending->id, 'status' => 'pending'];
            }
        }
        $id = (string) Str::uuid7();
        $this->insertRequest([
            'id' => $id, 'business_id' => $business, 'operation' => $operation, 'requester_id' => $actor,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'fingerprint' => $plan['fingerprint'], 'stages' => json_encode($stages, JSON_THROW_ON_ERROR), 'votes' => '[]',
            'expires_at' => $policy['expiry_minutes'] === null ? null : now()->addMinutes($policy['expiry_minutes']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit->audit('organization_access.change_requested', $id, $actor, ['business_id' => $business, 'operation' => $operation, 'user_id' => $plan['user_id']]);

        return ['id' => $id, 'status' => 'pending'];
    }

    public function decideMappingAccess(string $actor, string $operation, string $tenant, string $business, ?string $code, string $id, string $decision): array
    {
        abort_unless(in_array($operation, ApprovalPolicySources::MAPPING_ACCESS_OPERATIONS, true) && in_array($decision, ['approve', 'reject'], true), 422);

        return DB::transaction(function () use ($actor, $operation, $tenant, $business, $code, $id, $decision): array {
            $this->lockCatalogue();
            if ($operation === ApprovalPolicySources::DIRECT_ACCESS) {
                MappingAccessChanges::businessKind($tenant, $business);
            } else {
                OrganizationBusinessRoles::businessKind($tenant, $business);
            }
            abort_unless($this->accessPolicyReviewerAllowed($actor, $business, $operation), 403);
            $change = DB::table('approval_policy_changes')->where(['id' => $id, 'business_id' => $business, 'operation' => $operation])->lockForUpdate()->first();
            abort_if($change === null, 404);
            $payload = json_decode($change->payload, true, flags: JSON_THROW_ON_ERROR);
            abort_unless($payload['plan']['tenant_id'] === $tenant && $payload['plan']['business_id'] === $business
                && ($code === null || $payload['plan']['code'] === $code), 404);
            $writer = app(MappingAccessChanges::class);

            return $this->decideLocked($change, $actor, $decision,
                function (array $payload) use ($change, $writer, $operation, $tenant, $business): bool {
                    try {
                        $current = $writer->plan($change->requester_id, $operation, $tenant, $business, $payload['plan']['code'], $payload['plan']['after']);
                    } catch (ValidationException) {
                        return false;
                    } catch (HttpExceptionInterface $exception) {
                        if (in_array($exception->getStatusCode(), [403, 404, 409, 422], true)) {
                            return false;
                        }
                        throw $exception;
                    }

                    return $current === $payload['plan'] && $this->requestMatches($change, $current['fingerprint']);
                },
                fn (array $payload): array => $writer->apply($change->requester_id, $payload['plan'], $id, $payload['reason']),
            );
        }, attempts: 3);
    }

    public function mappingAccessInbox(string $actor, string $operation, string $tenant, string $business, ?string $code): array
    {
        abort_unless(in_array($operation, ApprovalPolicySources::MAPPING_ACCESS_OPERATIONS, true), 422);
        if ($operation === ApprovalPolicySources::DIRECT_ACCESS) {
            MappingAccessChanges::businessKind($tenant, $business);
        } else {
            OrganizationBusinessRoles::businessKind($tenant, $business);
        }
        if (! $this->accessPolicyReviewerAllowed($actor, $business, $operation)) {
            if ($operation === ApprovalPolicySources::DIRECT_ACCESS) {
                app(MappingAccessChanges::class)->show($actor, $tenant, (string) $code, $business);
            } else {
                abort_unless($this->actionTargetAllowed($actor, $operation, $this->accessPolicyContext($business, $operation)), 403);
            }
        }
        if ($code !== null && $this->access->allows($actor, MainPortalAccess::ADMINISTRATION_PERMISSION)) {
            abort_unless(app(AccountLifecycle::class)->account($tenant, $code)->exists(), 404);
        }
        $result = [];
        foreach (DB::table('approval_policy_changes')->where(['business_id' => $business, 'operation' => $operation, 'status' => 'pending'])->orderBy('id')->get() as $row) {
            $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            if ($payload['plan']['tenant_id'] !== $tenant || ($code !== null && $payload['plan']['code'] !== $code)) {
                continue;
            }
            $eligible = $this->inboxReviewer($row, $actor);
            if ($actor !== $row->requester_id && ! $eligible) {
                continue;
            }
            $result[] = ['id' => $row->id, 'status' => $row->status, 'stage' => (int) $row->stage, 'can_decide' => $this->inboxCanDecide($row, $actor, $eligible),
                'requester_id' => $row->requester_id, 'expires_at' => $row->expires_at,
                'payload' => ['code' => $payload['plan']['code'], 'before' => $payload['plan']['before'], 'after' => $payload['plan']['after'], 'reason' => $payload['reason']]];
        }

        return $result;
    }

    /** The existing catalogue editor remains the only entry point for writes. */
    public function changeCatalogue(string $actor, string $code, array $data): array
    {
        return DB::transaction(function () use ($actor, $code, $data): array {
            $portal = $this->lockCatalogue();
            abort_unless($this->access->allows($actor, MainPortalAccess::ADMINISTRATION_PERMISSION), 403);
            $data = PermissionCatalogue::validateChangeInput($data);
            $before = DB::table('permission_definitions')->where('code', $code)->lockForUpdate()->first();
            abort_if($before === null || (int) $before->version !== (int) $data['expected_version'], 409, 'The permission catalogue changed. Reload and retry.');
            $payload = ['code' => $code, 'name' => $data['name'], 'active' => (bool) $data['active'], 'assignable' => (bool) $data['assignable'], 'expected_version' => (int) $data['expected_version']];
            if (isset($data['reason'])) {
                $payload['reason'] = $data['reason'];
            }
            if (PermissionCatalogue::restrictsDefinition($before, $payload['active'], $payload['assignable'])) {
                abort_unless(isset($data['reason']) && trim($data['reason']) !== '', 422, 'A reason is required for catalogue restrictions.');
            }
            if (! PermissionCatalogue::expandsDefinition($before, $payload['active'], $payload['assignable'])) {
                return ['data' => $this->applyCatalogue($actor, $before, $payload), 'updated_by' => $actor];
            }
            abort_unless(isset($data['reason']) && trim($data['reason']) !== '', 422, 'A reason is required for a governed catalogue change.');
            $impact = $this->catalogueImpact($code);
            $payload['reason'] = $data['reason'];
            $payload['beneficiaries'] = $impact['beneficiaries'];
            $operation = ApprovalPolicySources::CATALOGUE_EXPANSION;
            $policy = ApprovalPolicySources::resolve($portal, $operation, $actor);
            if ($policy['stages'] === []) {
                return ['data' => $this->applyCatalogue($actor, $before, $payload), 'updated_by' => $actor];
            }
            $stages = ApprovalStages::freeze($policy['stages'], $actor, $payload['beneficiaries'], fn (string $id): bool => $this->reviewer($id, $actor, $payload['beneficiaries'], $portal, $operation), required: true);
            $fingerprint = $this->catalogueFingerprint($portal, $actor, $impact);
            $id = (string) Str::uuid7();
            $this->insertRequest([
                'id' => $id, 'business_id' => $portal, 'operation' => $operation, 'requester_id' => $actor,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'fingerprint' => $fingerprint,
                'stages' => json_encode($stages, JSON_THROW_ON_ERROR), 'votes' => '[]',
                'expires_at' => $policy['expiry_minutes'] === null ? null : now()->addMinutes($policy['expiry_minutes']),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->audit('authorization.catalogue_expansion_requested', $id, $actor, ['code' => $code, 'payload' => $payload]);

            return ['id' => $id, 'status' => 'pending', 'version' => $payload['expected_version']];
        }, attempts: 3);
    }

    public function decideCatalogue(string $actor, string $id, string $decision): array
    {
        abort_unless(in_array($decision, ['approve', 'reject'], true), 422);

        return DB::transaction(function () use ($actor, $id, $decision): array {
            $portal = $this->lockCatalogue();
            $change = DB::table('approval_policy_changes')->where(['id' => $id, 'business_id' => $portal, 'operation' => ApprovalPolicySources::CATALOGUE_EXPANSION])->lockForUpdate()->first();
            abort_if($change === null, 404);

            return $this->decideLocked($change, $actor, $decision,
                function (array $payload) use ($portal, $change): bool {
                    $before = DB::table('permission_definitions')->where('code', $payload['code'])->lockForUpdate()->first();
                    $impact = $this->catalogueImpact($payload['code']);

                    return $before !== null && (int) $before->version === $payload['expected_version']
                        && ! array_key_exists('context_changes', $payload)
                        && PermissionCatalogue::expandsDefinition($before, $payload['active'], $payload['assignable'])
                        && $this->access->allows($change->requester_id, MainPortalAccess::ADMINISTRATION_PERMISSION)
                        && $payload['beneficiaries'] === $impact['beneficiaries']
                        && $this->requestMatches($change, $this->catalogueFingerprint($portal, $change->requester_id, $impact));
                },
                fn (array $payload): array => ['data' => $this->applyCatalogue($change->requester_id, DB::table('permission_definitions')->where('code', $payload['code'])->first(), $payload, $id)],
            );
        }, attempts: 3);
    }

    private function applyCatalogue(string $actor, object $before, array $payload, ?string $change = null): object
    {
        abort_if(array_key_exists('context_changes', $payload), 409, 'Permission applicability is not editable.');
        if ($change === null && PermissionCatalogue::expandsDefinition($before, $payload['active'], $payload['assignable'])) {
            $portal = DB::table('portal_installation')->where('id', 1)->where('stage', 'ready')->value('portal_id');
            abort_unless(is_string($portal) && ApprovalPolicySources::resolve($portal, ApprovalPolicySources::CATALOGUE_EXPANSION, $actor)['stages'] === [], 422, 'Configured approval is required.');
        }
        DB::table('permission_definitions')->where('id', $before->id)->update([
            'name' => $payload['name'], 'active' => $payload['active'], 'assignable' => $payload['assignable'], 'version' => (int) $before->version + 1,
        ]);
        // Check the actual post-write administration or console-recovery path inside the locked transaction.
        // Recovery must respect the same active/assignable catalogue state.
        $this->access->requireAdministrativePath();
        $portal = DB::table('portal_installation')->where('id', 1)->where('stage', 'ready')->value('portal_id');
        $this->audit->audit('authorization.catalogue_changed', $before->id, $actor, ['business_id' => $portal, 'code' => $before->code, 'before' => (array) $before, 'after' => $payload, 'change_id' => $change]);

        return DB::table('permission_definitions')->where('id', $before->id)->first();
    }

    /** Configurable settings use the existing typed request store and decision engine. */
    private function configurationAllowed(string $actor, string $business, string $operation): bool
    {
        if ($operation === ApprovalPolicySources::RECOVER_ACCOUNT) {
            return app(AccountRecovery::class)->allowed($actor, $business);
        }
        if ($operation === ApprovalPolicySources::NOTIFICATION_CHANGE) {
            return BusinessNotifications::manageable($actor)->where('id', $business)->exists();
        }

        return in_array($operation, [ApprovalPolicySources::MODULE_AVAILABILITY, ApprovalPolicySources::MODULE_OVERRIDE], true)
            && $this->access->allows($actor, 'commercial.manage');
    }

    public function configurationTargets(string $actor, string $operation, string $search): Paginator
    {
        abort_unless(in_array($operation, ApprovalPolicySources::TYPED_SETTING_AND_RECOVERY_OPERATIONS, true), 404);

        $page = $this->accessTargets($operation, $search, fn (array $context): bool => $this->configurationAllowed($actor, $context['business_id'], $operation)
            || $this->accessPolicyReviewerAllowed($actor, $context['business_id'], $operation));
        if ($operation === ApprovalPolicySources::RECOVER_ACCOUNT) {
            $page->getCollection()->each(function (object $entity) use ($actor, $operation): void {
                $context = $this->accessPolicyContext($entity->id, $operation);
                $entity->tenant_id = $context['tenant_id'];
                $entity->can_execute = $this->configurationAllowed($actor, $entity->id, $operation);
            });
        }

        return $page;
    }

    private function configurationPlan(string $actor, string $business, string $operation, array $input): array
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        abort_unless(in_array($operation, ApprovalPolicySources::TYPED_SETTING_AND_RECOVERY_OPERATIONS, true), 404);
        // Same global lock as policy editors, catalogue writes and other typed approvals.
        // This prevents a configured-policy or authority mutation racing direct execution.
        $this->lockCatalogue();
        $this->accessPolicyContext($business, $operation);
        abort_unless($this->configurationAllowed($actor, $business, $operation), 403);
        $state = match ($operation) {
            ApprovalPolicySources::RECOVER_ACCOUNT => app(AccountRecovery::class)->plan($actor, $business, $input),
            ApprovalPolicySources::NOTIFICATION_CHANGE => BusinessNotifications::plan($actor, $business, $input),
            default => app(ModuleAvailability::class)->plan($actor, $business, $operation, $input),
        };
        $targets = [$business];
        if (isset($state['input']['target_business'])) {
            $targets[] = $state['input']['target_business'];
        }

        return ['business_id' => $business, 'operation' => $operation, 'input' => $state['input'],
            ...(isset($state['user_id']) ? ['user_id' => $state['user_id']] : []),
            'fingerprint' => hash('sha256', json_encode([$state, PermissionCatalogue::revision(),
                AuthorizationVersion::businessEpochs($targets), AuthorizationVersion::accountEpochs([$actor]),
                ApprovalPolicySources::fingerprint($business, $actor, $operation)], JSON_THROW_ON_ERROR))];
    }

    public function submitConfiguration(string $actor, string $business, string $operation, array $input): array
    {
        $result = DB::transaction(function () use ($actor, $business, $operation, $input): array {
            $plan = $this->configurationPlan($actor, $business, $operation, $input);
            $policy = ApprovalPolicySources::resolve($business, $operation, $actor);
            if ($policy['stages'] === []) {
                return $this->executeConfiguration($actor, $operation, $plan, null);
            }
            $beneficiaries = isset($plan['user_id']) ? [$plan['user_id']] : [];
            $stages = ApprovalStages::freeze($policy['stages'], $actor, $beneficiaries,
                fn (string $reviewer): bool => $this->reviewer($reviewer, $actor, $beneficiaries, $business, $operation), required: true);
            // Retrying an identical still-valid submission does not create another pending request.
            foreach (DB::table('approval_policy_changes')->where(['business_id' => $business, 'operation' => $operation,
                'requester_id' => $actor, 'status' => 'pending'])->lockForUpdate()->get() as $pending) {
                if ($pending->expires_at !== null && now()->gte($pending->expires_at)) {
                    $this->finish($pending, $actor, 'expired');

                    continue;
                }
                $stored = json_decode($pending->payload, true, flags: JSON_THROW_ON_ERROR);
                if (($stored['plan'] ?? null) === $plan && $this->requestMatches($pending, $plan['fingerprint'])
                    && ApprovalStages::decode($pending->stages) === $stages) {
                    return ['id' => $pending->id, 'status' => 'pending'];
                }
            }
            $id = (string) Str::uuid7();
            $this->insertRequest(['id' => $id, 'business_id' => $business, 'operation' => $operation, 'requester_id' => $actor,
                'payload' => json_encode(['plan' => $plan, 'beneficiaries' => $beneficiaries], JSON_THROW_ON_ERROR), 'fingerprint' => $plan['fingerprint'],
                'stages' => json_encode($stages, JSON_THROW_ON_ERROR), 'votes' => '[]',
                'expires_at' => $policy['expiry_minutes'] === null ? null : now()->addMinutes($policy['expiry_minutes']),
                'created_at' => now(), 'updated_at' => now()]);
            $this->audit->audit($operation === ApprovalPolicySources::RECOVER_ACCOUNT ? 'account.recovery_requested' : 'configuration.change_requested', $id, $actor, ['business_id' => $business, 'operation' => $operation, 'target_user_id' => $plan['user_id'] ?? null]);

            return ['id' => $id, 'status' => 'pending'];
        }, attempts: 3);

        return $this->finalizeTypedOperation($result);
    }

    /** The actual writers independently require the same current plan and completed vote proof. */
    public function requireConfigurationExecution(string $actor, string $operation, array $plan, ?string $approval): void
    {
        abort_unless($this->configurationPlan($actor, $plan['business_id'], $operation, $plan['input']) === $plan, 409);
        if ($approval === null) {
            abort_unless(ApprovalPolicySources::resolve($plan['business_id'], $operation, $actor)['stages'] === [], 422, 'Configured approval is required.');
        } else {
            $this->requireCompletedPlan($actor, $operation, $plan, $approval);
        }
    }

    private function executeConfiguration(string $actor, string $operation, array $plan, ?string $approval): array
    {
        return match ($operation) {
            ApprovalPolicySources::RECOVER_ACCOUNT => app(AccountRecovery::class)->execute($actor, $plan, $approval),
            ApprovalPolicySources::NOTIFICATION_CHANGE => BusinessNotifications::apply($actor, $plan, $approval),
            default => app(ModuleAvailability::class)->execute($actor, $operation, $plan, $approval),
        };
    }

    /** Deliver only after the writer and approval outcome commit. Never return credential material. */
    private function finalizeTypedOperation(#[\SensitiveParameter] array $result): array
    {
        if (isset($result['_recovery_delivery'])) {
            $delivery = $result['_recovery_delivery'];
            unset($result['_recovery_delivery']);
            $result['delivery'] = app(AccountRecovery::class)->deliver($delivery);
        }

        return $result;
    }

    public function configurationInbox(string $actor, string $business, string $operation): array
    {
        abort_unless(in_array($operation, ApprovalPolicySources::TYPED_SETTING_AND_RECOVERY_OPERATIONS, true), 404);
        $this->accessPolicyContext($business, $operation);
        abort_unless($this->configurationAllowed($actor, $business, $operation) || $this->accessPolicyReviewerAllowed($actor, $business, $operation), 403);
        $rows = [];
        foreach (DB::table('approval_policy_changes')->where(['business_id' => $business, 'operation' => $operation, 'status' => 'pending'])->orderBy('id')->get() as $row) {
            $eligible = $this->inboxReviewer($row, $actor);
            if ($row->requester_id !== $actor && ! $eligible) {
                continue;
            }
            $plan = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR)['plan'];
            if (($plan['business_id'] ?? null) !== $business || ($plan['operation'] ?? null) !== $operation) {
                continue;
            }
            $input = $plan['input'];
            $summary = match ($operation) {
                ApprovalPolicySources::RECOVER_ACCOUNT => ['User code' => $input['code'], 'Recovery' => $input['replace_authenticator'] ? 'Password and authenticator' : 'Password', 'Reason' => $input['reason']],
                ApprovalPolicySources::NOTIFICATION_CHANGE => BusinessNotifications::reviewSummary($business, $input),
                default => app(ModuleAvailability::class)->reviewSummary($input),
            };
            $rows[] = ['id' => $row->id, 'stage' => (int) $row->stage, 'expires_at' => $row->expires_at,
                'can_decide' => $this->inboxCanDecide($row, $actor, $eligible), 'summary' => $summary];
        }

        return $rows;
    }

    public function decideConfiguration(string $actor, string $business, string $operation, string $id, string $decision): array
    {
        abort_unless(in_array($operation, ApprovalPolicySources::TYPED_SETTING_AND_RECOVERY_OPERATIONS, true), 404);
        abort_unless(in_array($decision, ['approve', 'reject'], true), 422);
        $result = DB::transaction(function () use ($actor, $business, $operation, $id, $decision): array {
            $this->lockCatalogue();
            $this->accessPolicyContext($business, $operation);
            abort_unless($this->accessPolicyReviewerAllowed($actor, $business, $operation), 403);
            // All configuration writers serialize on the same governing business first.
            AuthorizationBoundary::lockStructuralBusiness($business);
            $request = DB::table('approval_policy_changes')->where(['id' => $id, 'business_id' => $business, 'operation' => $operation])->lockForUpdate()->first();
            abort_if($request === null, 404);

            return $this->decideLocked($request, $actor, $decision,
                function (array $payload) use ($request, $business, $operation): bool {
                    try {
                        $plan = $this->configurationPlan($request->requester_id, $business, $operation, $payload['plan']['input']);

                        return $plan === $payload['plan'] && $this->requestMatches($request, $plan['fingerprint']);
                    } catch (ValidationException) {
                        return false;
                    } catch (HttpExceptionInterface $exception) {
                        if (in_array($exception->getStatusCode(), [403, 404, 409, 422, 429], true)) {
                            return false;
                        }
                        throw $exception;
                    }
                }, fn (array $payload): array => $this->executeConfiguration($request->requester_id, $operation, $payload['plan'], $id));
        }, attempts: 3);

        return $this->finalizeTypedOperation($result);
    }

    public function submitLifecyclePolicy(string $actor, string $business, array $input): array
    {
        return DB::transaction(function () use ($actor, $business, $input): array {
            $this->lockCatalogue();
            $writer = app(BusinessClosureApproval::class);
            $plan = $writer->policyPlan($business, $actor, $input);
            $policy = ApprovalPolicySources::resolve($business, ApprovalPolicySources::POLICY_CHANGE, $actor);
            if ($policy['stages'] === []) {
                return $writer->executePolicy($actor, $plan, null);
            }
            $stages = ApprovalStages::freeze($policy['stages'], $actor, [],
                fn (string $reviewer): bool => $this->canReviewPolicyChanges($reviewer, $business), required: true);
            foreach (DB::table('approval_policy_changes')->where(['business_id' => $business, 'operation' => self::LIFECYCLE_POLICY_CHANGE,
                'status' => 'pending'])->lockForUpdate()->get() as $pending) {
                $stored = json_decode($pending->payload, true, flags: JSON_THROW_ON_ERROR)['plan'];
                if ($stored['input']['target_state'] !== $plan['input']['target_state']) {
                    continue;
                }
                if ($pending->expires_at !== null && now()->gte($pending->expires_at)) {
                    $this->finish($pending, $actor, 'expired');

                    continue;
                }
                if (! $this->lifecyclePolicyCurrent($pending, $stored)) {
                    $this->finish($pending, $actor, 'invalidated');

                    continue;
                }
                abort(409, 'A lifecycle policy change is already pending.');
            }
            $id = (string) Str::uuid7();
            $this->insertRequest(['id' => $id, 'business_id' => $business, 'operation' => self::LIFECYCLE_POLICY_CHANGE,
                'requester_id' => $actor, 'payload' => json_encode(['plan' => $plan, 'beneficiaries' => []], JSON_THROW_ON_ERROR),
                'fingerprint' => $plan['fingerprint'], 'stages' => json_encode($stages, JSON_THROW_ON_ERROR), 'votes' => '[]',
                'expires_at' => $policy['expiry_minutes'] === null ? null : now()->addMinutes($policy['expiry_minutes']),
                'created_at' => now(), 'updated_at' => now()]);
            $this->audit->audit('business.closure_policy_change_requested', $id, $actor,
                ['business_id' => $business, 'target_state' => $plan['input']['target_state'], 'reason' => $plan['input']['reason']]);

            return ['status' => 'pending', 'approval_id' => $id, 'version' => $plan['input']['expected_version']];
        }, attempts: 3);
    }

    private function lifecyclePolicyCurrent(object $request, array $plan): bool
    {
        try {
            return app(BusinessClosureApproval::class)->policyPlan($request->business_id, $request->requester_id, $plan['input']) === $plan
                && $this->requestMatches($request, $plan['fingerprint']);
        } catch (ValidationException) {
            return false;
        } catch (HttpExceptionInterface $exception) {
            if (in_array($exception->getStatusCode(), [403, 404, 409, 422], true)) {
                return false;
            }
            throw $exception;
        }
    }

    public function requireLifecyclePolicyExecution(string $actor, array $plan, ?string $approval): void
    {
        $this->lockCatalogue();
        abort_unless(app(BusinessClosureApproval::class)->policyPlan($plan['business_id'], $actor, $plan['input']) === $plan, 409);
        if ($approval === null) {
            abort_unless(ApprovalPolicySources::resolve($plan['business_id'], ApprovalPolicySources::POLICY_CHANGE, $actor)['stages'] === [], 422, 'Configured approval is required.');

            return;
        }
        $this->requireCompletedPlan($actor, self::LIFECYCLE_POLICY_CHANGE, $plan, $approval);
    }

    public function decideLifecyclePolicy(string $actor, string $business, string $id, string $decision): array
    {
        return DB::transaction(function () use ($actor, $business, $id, $decision): array {
            $this->lockCatalogue();
            abort_unless(in_array($decision, ['approve', 'reject', 'withdraw'], true), 422);
            $request = DB::table('approval_policy_changes')->where(['id' => $id, 'business_id' => $business,
                'operation' => self::LIFECYCLE_POLICY_CHANGE])->lockForUpdate()->first();
            abort_if($request === null, 404);
            abort_unless($request->status === 'pending', 409);
            if ($decision === 'withdraw') {
                abort_unless($request->requester_id === $actor && $this->access->allows($actor, BusinessClosureApproval::MANAGE), 403);

                return $this->finish($request, $actor, $request->expires_at !== null && now()->gte($request->expires_at) ? 'expired' : 'withdrawn');
            }
            abort_unless($this->canReviewPolicyChanges($actor, $business), 403);

            return $this->decideLocked($request, $actor, $decision,
                fn (array $payload): bool => $this->lifecyclePolicyCurrent($request, $payload['plan']),
                fn (array $payload): array => app(BusinessClosureApproval::class)->executePolicy($request->requester_id, $payload['plan'], $id),
                fn (string $reviewer): bool => $this->canReviewPolicyChanges($reviewer, $business), policyReview: true);
        }, attempts: 3);
    }

    /** Pending management requests expose only the requester or the currently eligible reviewer. */
    public function lifecyclePolicyInbox(string $actor, string $business, int $limit): array
    {
        $canReview = $this->canReviewPolicyChanges($actor, $business);
        $canManage = $this->access->allows($actor, BusinessClosureApproval::MANAGE);
        if (! $canReview && ! $canManage) {
            return [];
        }
        $rows = [];
        foreach (DB::table('approval_policy_changes')->where(['business_id' => $business, 'operation' => self::LIFECYCLE_POLICY_CHANGE,
            'status' => 'pending'])->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))->lazyById(100) as $request) {
            $eligible = $this->inboxReviewer($request, $actor, $canReview, policyReview: true);
            if (! ($canManage && $request->requester_id === $actor) && ! $eligible) {
                continue;
            }
            $plan = json_decode($request->payload, true, flags: JSON_THROW_ON_ERROR)['plan'];
            $stage = ApprovalStages::decode($request->stages)[(int) $request->stage] ?? null;
            $rows[] = ['id' => $request->id, 'reason' => $plan['input']['reason'], 'target_state' => $plan['input']['target_state'],
                'request_kind' => BusinessClosureApproval::POLICY_REQUEST, 'proposed_policy' => $plan['definition'],
                'proposed_stages' => app(BusinessClosureApproval::class)->presentStages($plan['definition']['stages']),
                'stage' => (int) $request->stage, 'risk_confirmed' => $plan['input']['risk_confirmed'],
                'cancel_pending' => $plan['input']['cancel_pending'], 'policy_version' => $plan['input']['expected_version'],
                'required_votes' => $stage['required'] ?? 0, 'frozen_reviewers' => $stage['reviewers'] ?? [],
                'can_decide' => $this->inboxCanDecide($request, $actor, $eligible), 'can_withdraw' => $canManage && $request->requester_id === $actor,
                'expires_at' => $request->expires_at];
            if (count($rows) >= $limit) {
                break;
            }
        }

        return $rows;
    }

    /** Writers share the same typed, completed, still-valid approval proof; a stage counter alone is not proof. */
    public function requireCompletedPlan(string $actor, string $operation, array $plan, string $approval, ?string $reason = null): void
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        abort_unless(in_array($operation, [...ApprovalPolicySources::ACCESS_POLICY_OPERATIONS, ...ApprovalPolicySources::TYPED_SETTING_AND_RECOVERY_OPERATIONS, self::LIFECYCLE_POLICY_CHANGE], true), 422);
        $request = DB::table('approval_policy_changes')->where(['id' => $approval, 'business_id' => $plan['business_id'],
            'operation' => $operation, 'requester_id' => $actor, 'status' => 'pending'])->lockForUpdate()->first();
        abort_if($request === null, 409);
        $stages = ApprovalStages::decode($request->stages);
        $payload = json_decode($request->payload, true, flags: JSON_THROW_ON_ERROR);
        abort_unless($stages !== [] && (int) $request->stage === count($stages)
            && ($payload['plan'] ?? null) === $plan && ($reason === null || ($payload['reason'] ?? null) === $reason)
            && ($request->expires_at === null || now()->lt($request->expires_at)), 409);
        $fingerprint = $operation === ApprovalPolicySources::PROVISION
            ? $this->provisioningFingerprint($actor, $plan) : $plan['fingerprint'];
        abort_unless($this->requestMatches($request, $fingerprint), 409);
        $beneficiaries = isset($plan['user_id']) ? [$plan['user_id']] : [];
        abort_unless(($payload['beneficiaries'] ?? []) === $beneficiaries, 409);
        $authorized = fn (string $reviewer): bool => $operation === self::LIFECYCLE_POLICY_CHANGE
            ? ApprovalStages::independent($reviewer, $actor, $beneficiaries) && $this->canReviewPolicyChanges($reviewer, $plan['business_id'])
            : $this->reviewer($reviewer, $actor, $beneficiaries, $plan['business_id'], $operation);
        $votes = json_decode($request->votes, true, flags: JSON_THROW_ON_ERROR);
        $byStage = [];
        foreach ($votes as $vote) {
            $byStage[$vote['stage']][] = $vote['actor'];
        }
        abort_unless(ApprovalStages::completedVotesCurrent($stages, $byStage, $authorized), 409);
    }

    /** Shared frozen-stage decision and execution for typed policy changes. Caller owns the transaction. */
    private function decideLocked(object $change, string $actor, string $decision, callable $current, callable $execute, ?callable $operationReviewer = null, bool $policyReview = false): array
    {
        $business = $change->business_id;
        $id = $change->id;
        abort_if($change === null, 404);
        abort_unless($change->status === 'pending', 409);
        $stages = ApprovalStages::decode($change->stages);
        $index = (int) $change->stage;
        $payload = json_decode($change->payload, true, flags: JSON_THROW_ON_ERROR);
        $beneficiaries = $payload['beneficiaries'] ?? [];
        $authorized = fn (string $reviewer): bool => ($policyReview
            ? ApprovalStages::independent($reviewer, $change->requester_id, $beneficiaries)
            : $this->reviewer($reviewer, $change->requester_id, $beneficiaries, $business, $change->operation))
            && ($policyReview ? $operationReviewer !== null && $operationReviewer($reviewer) : ($operationReviewer === null || $operationReviewer($reviewer)));
        abort_unless(in_array($actor, $stages[$index]['reviewers'] ?? [], true) && $authorized($actor), 403);
        if ($change->expires_at !== null && now()->gte($change->expires_at)) {
            return $this->finish($change, $actor, 'expired');
        }
        if (! $current($payload)) {
            return $this->finish($change, $actor, 'invalidated');
        }
        $votes = json_decode($change->votes, true, flags: JSON_THROW_ON_ERROR);
        $byStage = [];
        foreach ($votes as $vote) {
            $byStage[$vote['stage']][] = $vote['actor'];
        }
        if (! ApprovalStages::recordedVotesCurrent($stages, $byStage, $index, $authorized)) {
            return $this->finish($change, $actor, 'invalidated');
        }
        abort_if(in_array($actor, $byStage[$index] ?? [], true), 409);
        // Every remaining stage must still have a viable quorum; missing authority never approves.
        foreach ($stages as $stage) {
            if (count(array_filter($stage['reviewers'], $authorized)) < $stage['required']) {
                return $this->finish($change, $actor, 'invalidated');
            }
        }
        $this->audit->audit('approval_policy.change_vote', $id, $actor, ['business_id' => $business, 'stage' => $index, 'decision' => $decision]);
        if ($decision === 'reject') {
            return $this->finish($change, $actor, 'rejected');
        }
        $votes[] = ['actor' => $actor, 'stage' => $index];
        $byStage[$index][] = $actor;
        if (ApprovalStages::eligibleVoteCount($byStage[$index], $stages[$index]['reviewers'], $authorized) >= $stages[$index]['required']) {
            $index++;
        }
        DB::table('approval_policy_changes')->where('id', $id)->update(['stage' => $index, 'votes' => json_encode($votes, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
        if ($index < count($stages)) {
            return ['id' => $id, 'status' => 'pending', 'stage' => $index];
        }
        $result = $execute($payload);

        return [...$this->finish($change, $actor, 'approved'), ...$result, 'status' => 'approved'];
    }

    private function apply(string $actor, string $business, array $payload, ?object $before, ?string $changeId = null): array
    {
        abort_if(array_key_exists('permits_user_exemption', $payload) || array_key_exists('explicit_no_approval', $payload), 409);
        $version = (int) ($before->version ?? 0) + 1;
        if (isset($payload['source'])) {
            abort_unless($this->governingCurrent($business, $payload['operation'], $payload, $before), 409);
            $values = ['stages' => json_encode($payload['stages'], JSON_THROW_ON_ERROR), 'expiry_minutes' => $payload['expiry_minutes'], 'version' => $version];
            if ($payload['source'] === 'user') {
                $values['explicit_no_approval'] = $payload['stages'] === [];
            }
            if ($before === null) {
                DB::table('approval_policy_sources')->insert([
                    'id' => $payload['source_id'], 'business_id' => $business, 'operation' => $payload['operation'],
                    'source' => $payload['source'], 'governing_business_id' => $payload['governing_business_id'],
                    'user_id' => $payload['user_id'] ?? null, 'role_id' => $payload['role_id'] ?? null, ...$values,
                ]);
            } else {
                DB::table('approval_policy_sources')->where('id', $before->id)->update($values);
            }
            $this->audit->audit('approval_policy.governing_source_changed', $payload['source_id'], $actor, [
                'business_id' => $business, 'governing_business_id' => $payload['governing_business_id'], 'source' => $payload['source'],
                'operation' => $payload['operation'], 'user_id' => $payload['user_id'] ?? null, 'role_id' => $payload['role_id'] ?? null,
                'before' => $before, 'stages' => $payload['stages'], 'expiry_minutes' => $payload['expiry_minutes'],
                'version' => $version, 'reason' => $payload['reason'], 'change_id' => $changeId, 'risk_confirmed' => $payload['risk_confirmed'] ?? false,
                ...array_intersect_key($values, ['explicit_no_approval' => true]),
            ]);

            return ['source_id' => $payload['source_id'], 'source' => $payload['source'], 'stage_count' => count($payload['stages']), 'version' => $version, ...array_intersect_key($values, ['explicit_no_approval' => true])];
        }
        $binding = ['business_id' => $business, 'operation' => $payload['operation']];
        DB::table('role_approval_policies')->updateOrInsert($binding, [
            'stages' => json_encode($payload['stages'], JSON_THROW_ON_ERROR), 'expiry_minutes' => $payload['expiry_minutes'], 'version' => $version,
        ]);
        $cancelled = $payload['cancel_pending'] ? $this->cancelPendingRoleChanges($business, $payload['operation'], $actor) : null;
        $this->audit->audit('organization_role.approval_policy_changed', $business, $actor, [
            'business_id' => $business, 'operation' => $payload['operation'], 'before' => $before, 'stages' => $payload['stages'], 'expiry_minutes' => $payload['expiry_minutes'],
            'version' => $version, 'reason' => $payload['reason'], 'change_id' => $changeId, 'cancelled_requests' => $cancelled, 'risk_confirmed' => $payload['risk_confirmed'] ?? false,
        ]);

        return ['stage_count' => count($payload['stages']), 'version' => $version, ...($cancelled === null ? [] : ['cancelled_requests' => $cancelled])];
    }

    /** Explicit policy-change cancellation is restricted to the exact business and role operation. */
    private function cancelPendingRoleChanges(string $business, string $operation, string $actor): int
    {
        AuthorizationBoundary::lockStructuralBusiness($business);
        abort_unless(in_array($operation, ApprovalPolicySources::ROLE_OPERATIONS, true), 422);
        $requests = DB::table('entity_role_changes')->where('operation', $operation)->where('status', 'pending')
            ->where(fn ($live) => $live->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->whereIn('role_id', DB::table('organization_business_roles')->where('business_id', $business)->select('id'));
        $ids = $requests->orderBy('id')->lockForUpdate()->pluck('id');
        DB::table('entity_role_changes')->whereIn('id', $ids)->update(['status' => 'invalidated']);
        foreach ($ids as $id) {
            $this->audit->audit('entity_role.approval_finished', $id, $actor, [
                'status' => 'invalidated', 'reason' => 'policy_changed', 'business_id' => $business,
            ]);
        }

        return $ids->count();
    }

    private function finish(object $change, string $actor, string $status): array
    {
        DB::table('approval_policy_changes')->where('id', $change->id)->update(['status' => $status, 'updated_at' => now()]);
        $this->audit->audit('approval_policy.change_finished', $change->id, $actor, ['business_id' => $change->business_id, 'status' => $status]);

        return ['id' => $change->id, 'status' => $status];
    }
}
