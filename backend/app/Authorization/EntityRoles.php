<?php

declare(strict_types=1);

namespace App\Authorization;

use App\Approval\ApprovalPolicySources;
use App\Approval\ApprovalStages;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class EntityRoles
{
    public function __construct(private readonly EntityRoleAccess $access, private readonly AuthorizationAudit $audit) {}

    public function requireManager(string $actor, string $business): object
    {
        $entity = DB::table('business_identities')->where('id', $business)->first();
        abort_if($entity === null, 404);
        abort_unless($this->access->manages($actor, $business), 403);

        return $entity;
    }

    public function role(string $business, string $role): object
    {
        $row = DB::table('organization_business_roles')->where(['id' => $role, 'business_id' => $business])->first();
        abort_if($row === null, 404);

        return $row;
    }

    public function contents(string $role): array
    {
        return [
            'actions' => DB::table('organization_role_permissions')->where('role_id', $role)->orderBy('action')->pluck('action')->all(),
            'grant_actions' => DB::table('entity_role_grant_limits')->where('role_id', $role)->orderBy('action')->pluck('action')->all(),
        ];
    }

    public function save(string $actor, string $business, array $data, ?string $role = null): array
    {
        return DB::transaction(function () use ($actor, $business, $data, $role): array {
            $this->lock($business);
            $entity = $this->requireManager($actor, $business);
            $previous = ['actions' => [], 'grant_actions' => []];
            if ($role !== null) {
                $current = $this->role($business, $role);
                $previous = $this->contents($role);
                abort_unless(! $current->archived && (int) $current->version === (int) $data['expected_version'], 409, 'Reload the role before editing.');
                abort_if(DB::table('organization_role_assignments')->where('role_id', $role)->exists(), 409, 'Revoke existing assignments before changing this role.');
                $this->validateContents($actor, $business, $entity->kind, $data, $previous);
                $version = (int) $current->version + 1;
                DB::table('organization_business_roles')->where('id', $role)->update(['name' => $data['name'], 'version' => $version]);
            } else {
                $this->validateContents($actor, $business, $entity->kind, $data, $previous);
                $role = (string) Str::uuid7();
                $version = 1;
                DB::table('organization_business_roles')->insert(['id' => $role, 'business_id' => $business, 'name' => $data['name']]);
            }
            $this->writeContents($role, $previous, $data);
            $this->changed($business, $actor, $role, 'saved', ['version' => $version, ...$data]);

            return ['id' => $role, 'version' => $version];
        }, attempts: 3);
    }

    public function copy(string $actor, string $business, string $sourceBusiness, string $sourceRole, string $name, int $version): array
    {
        return DB::transaction(function () use ($actor, $business, $sourceBusiness, $sourceRole, $name, $version): array {
            $locks = array_unique([$business, $sourceBusiness]);
            sort($locks);
            foreach ($locks as $id) {
                $this->lock($id);
            }
            $this->requireManager($actor, $sourceBusiness);
            $source = $this->role($sourceBusiness, $sourceRole);
            abort_unless(! $source->archived && (int) $source->version === $version, 409);
            $result = $this->save($actor, $business, ['name' => $name, 'actions' => $this->contents($sourceRole)['actions'], 'grant_actions' => []]);
            DB::table('organization_business_roles')->where('id', $result['id'])->update(['template_id' => $sourceRole, 'template_version' => $version]);
            $this->audit->audit('entity_role.copied', $result['id'], $actor, ['business_id' => $business, 'source_role' => $sourceRole, 'source_version' => $version]);

            return $result;
        }, attempts: 3);
    }

    public function assign(string $actor, string $business, string $role, string $user, int $version): array
    {
        return DB::transaction(function () use ($actor, $business, $role, $user, $version): array {
            $this->lock($business);
            $entity = $this->requireManager($actor, $business);
            $row = $this->role($business, $role);
            abort_unless(! $row->archived && (int) $row->version === $version, 409);
            $contents = $this->contents($role);
            $this->requireActiveRoleMutation($role);
            $this->validateContents($actor, $business, $entity->kind, $contents);
            abort_unless($this->access->eligible($user, $business), 422, 'The user requires a valid association and explicit scope for this entity.');
            $binding = ['role_id' => $role, 'user_id' => $user];
            if (DB::table('organization_role_assignments')->where($binding)->exists()) {
                return ['assigned' => true];
            }
            $sensitive = $this->requiresSensitiveReview($role);
            abort_unless($this->sensitiveRequesterAllowed($actor, $business, [$user], $sensitive), 403);
            // A retry must not create a second pending request; obsolete requests can be replaced.
            $pending = DB::table('entity_role_changes')->where($binding)->where('status', 'pending')->first();
            if ($pending !== null) {
                if ($pending->operation === ApprovalPolicySources::ASSIGN && hash_equals($pending->fingerprint, $this->requestFingerprint($business, $pending))
                    && ($pending->expires_at === null || now()->lt($pending->expires_at))) {
                    abort_unless($pending->requester_id === $actor, 409);

                    return ['status' => 'pending', 'id' => $pending->id];
                }
                DB::table('entity_role_changes')->where('id', $pending->id)->update(['status' => 'invalidated']);
                $this->audit->audit('entity_role.approval_invalidated', $pending->id, $actor, ['business_id' => $business]);
            }
            $policy = ApprovalPolicySources::resolve($business, ApprovalPolicySources::ASSIGN, $actor);
            $stages = $policy['stages'];
            $actions = $this->authorityActions($contents);
            $stages = ApprovalStages::freeze($stages, $actor, [$user], fn (string $id): bool => $this->assignmentReviewer($id, $business, $actions, $sensitive, ApprovalPolicySources::ASSIGN));
            if ($stages === []) {
                $this->apply($business, $role, $user, $actor);

                return ['assigned' => true];
            }
            $id = (string) Str::uuid7();
            $row = [
                'id' => $id, ...$binding, 'requester_id' => $actor, 'role_version' => $version, 'operation' => ApprovalPolicySources::ASSIGN, 'edit_payload' => null, 'reason' => null,
                'stages' => json_encode($stages, JSON_THROW_ON_ERROR), 'status' => 'pending',
                'expires_at' => $policy['expiry_minutes'] === null ? null : now()->addMinutes($policy['expiry_minutes']),
            ];
            $this->storeRequest($business, $row, $stages);
            $this->audit->audit('entity_role.approval_requested', $id, $actor, ['business_id' => $business, ...$binding, 'operation' => ApprovalPolicySources::ASSIGN, 'role_version' => $version]);

            return ['status' => 'pending', 'id' => $id];
        }, attempts: 3);
    }

    /**
     * Assigned-role edits evaluate affected assignments and execute directly only when the
     * configured policy has no stages. Otherwise the exact proposed contents remain frozen.
     */
    public function requestEdit(string $actor, string $business, string $role, array $data): array
    {
        return DB::transaction(function () use ($actor, $business, $role, $data): array {
            $this->lock($business);
            $entity = $this->requireManager($actor, $business);
            $current = $this->role($business, $role);
            abort_unless(! $current->archived && (int) $current->version === (int) $data['expected_version'], 409, 'Reload the role before editing.');
            $previous = $this->contents($role);
            $this->validateContents($actor, $business, $entity->kind, $data, $previous);
            // The reason this goes through approval at all: the role is already held by someone.
            abort_if(DB::table('organization_role_assignments')->where('role_id', $role)->doesntExist(), 409, 'Edit unassigned roles directly.');

            $binding = ['role_id' => $role, 'user_id' => null];
            // Any prior pending role change on this role is superseded.
            DB::table('entity_role_changes')->where('role_id', $role)->where('status', 'pending')->update(['status' => 'invalidated']);

            $policy = ApprovalPolicySources::resolve($business, ApprovalPolicySources::EDIT, $actor);
            $stages = $policy['stages'];
            $actions = $this->authorityActions($data, $previous);
            $beneficiaries = DB::table('organization_role_assignments')->where('role_id', $role)->pluck('user_id')->all();
            $sensitive = $this->requiresSensitiveReview($role, $data);
            abort_unless($this->sensitiveRequesterAllowed($actor, $business, $beneficiaries, $sensitive), 403);
            $stages = ApprovalStages::freeze($stages, $actor, $beneficiaries, fn (string $id): bool => $this->assignmentReviewer($id, $business, $actions, $sensitive, ApprovalPolicySources::EDIT));
            if ($stages === []) {
                $this->applyEdit($business, $role, $actor, $data);

                return ['id' => $role, 'version' => (int) $current->version + 1];
            }

            $id = (string) Str::uuid7();
            $proposal = ['name' => $data['name'], 'actions' => $data['actions'], 'grant_actions' => $data['grant_actions']];
            $row = [
                'id' => $id, ...$binding, 'requester_id' => $actor, 'role_version' => (int) $current->version,
                'operation' => ApprovalPolicySources::EDIT, 'edit_payload' => json_encode($proposal, JSON_THROW_ON_ERROR), 'reason' => null,
                'stages' => json_encode($stages, JSON_THROW_ON_ERROR), 'status' => 'pending',
                'expires_at' => $policy['expiry_minutes'] === null ? null : now()->addMinutes($policy['expiry_minutes']),
            ];
            $this->storeRequest($business, $row, $stages);
            $this->audit->audit('entity_role.edit_requested', $id, $actor, ['business_id' => $business, 'role_id' => $role, 'operation' => ApprovalPolicySources::EDIT, 'role_version' => (int) $current->version]);

            return ['status' => 'pending', 'id' => $id];
        }, attempts: 3);
    }

    public function decide(string $actor, string $business, string $id, string $decision): array
    {
        return DB::transaction(function () use ($actor, $business, $id, $decision): array {
            abort_unless(in_array($decision, ['approve', 'reject'], true), 422);
            $this->lock($business);
            $request = DB::table('entity_role_changes')->where('id', $id)->lockForUpdate()->first();
            abort_if($request === null, 404);
            $role = $this->role($business, $request->role_id);
            abort_unless($request->status === 'pending', 409);
            // An EDIT request carries frozen proposed contents; assignment and revocation
            // evaluate the role's current contents (D3). The actions used for approver authority come from that set.
            $isEdit = $request->operation === ApprovalPolicySources::EDIT;
            $isRevoke = $request->operation === ApprovalPolicySources::REVOKE;
            $contents = $isEdit
                ? $this->editPayload($request->edit_payload)
                : $this->contents($role->id);
            $sensitive = ! $isRevoke && $this->requiresSensitiveReview($role->id, $isEdit ? $contents : null);
            if (! $isEdit) {
                $this->requireActiveRoleMutation($role->id);
            }
            $previous = $this->contents($role->id);
            // Serialize catalogue status with changed and retained role permissions.
            PermissionCatalogue::requireActiveGrantMutation([], array_unique([...$contents['actions'], ...$contents['grant_actions'], ...$previous['actions'], ...$previous['grant_actions']]));
            $actions = $this->authorityActions($contents, $isEdit ? $previous : null, $isRevoke);
            $stages = ApprovalStages::decode($request->stages);
            $stage = $stages[$request->stage] ?? null;
            abort_if($stage === null, 409);
            // Every current assignee is a beneficiary of an assigned-role edit.
            $beneficiaries = $isEdit ? DB::table('organization_role_assignments')->where('role_id', $role->id)->pluck('user_id')->all() : [$request->user_id];
            abort_unless($this->eligibleDecisionReviewer($actor, $business, $request, $stages, $contents, $beneficiaries, $sensitive), 403);
            $status = null;
            if ($request->expires_at !== null && now()->gte($request->expires_at)) {
                $status = 'expired';
            } elseif ((! $isRevoke && $role->archived) || $role->version !== $request->role_version
                || ! hash_equals($request->fingerprint, $this->requestFingerprint($business, $request))
                || ! $this->access->manages($request->requester_id, $business)
                || ($isRevoke
                    ? (! $this->access->canRevokeRole($request->requester_id, $business, $actions['existing'])
                        || DB::table('organization_role_assignments')->where(['role_id' => $role->id, 'user_id' => $request->user_id])->doesntExist())
                    : (! $this->canChangeContents($request->requester_id, $business, $actions)
                        || ! $this->grantLimitWriterAllowed($request->requester_id, $business, $contents, $isEdit ? $previous : null)
                        || ! $this->sensitiveRequesterAllowed($request->requester_id, $business, $beneficiaries, $sensitive)
                        || ($request->user_id !== null && ! $this->access->eligible($request->user_id, $business))))) {
                $status = 'invalidated';
            } elseif ($decision === 'reject') {
                abort_if(DB::table('entity_role_votes')->where(['change_id' => $id, 'stage' => $request->stage, 'user_id' => $actor])->exists(), 409);
                $this->audit->audit('entity_role.approval_decided', $id, $actor, ['stage' => $request->stage, 'decision' => $decision]);
                $status = 'rejected';
            }
            if ($status !== null) {
                DB::table('entity_role_changes')->where('id', $id)->update(['status' => $status]);
                $this->audit->audit('entity_role.approval_finished', $id, $actor, ['status' => $status]);

                return ['status' => $status];
            }
            // All operations have revalidated the frozen contents and current grant-limit authority above.
            $vote = ['change_id' => $id, 'stage' => $request->stage, 'user_id' => $actor];
            abort_if(DB::table('entity_role_votes')->where($vote)->exists(), 409);
            $authorized = fn (string $user): bool => ApprovalStages::independent($user, $request->requester_id, $beneficiaries)
                && $this->assignmentReviewer($user, $business, $actions, $sensitive, $request->operation);
            $votes = [];
            foreach (DB::table('entity_role_votes')->where('change_id', $id)->get(['stage', 'user_id']) as $recorded) {
                $votes[(int) $recorded->stage][] = $recorded->user_id;
            }
            $index = (int) $request->stage;
            if (! ApprovalStages::recordedVotesCurrent($stages, $votes, $index, $authorized)) {
                DB::table('entity_role_changes')->where('id', $id)->update(['status' => 'invalidated']);
                $this->audit->audit('entity_role.approval_invalidated', $id, $actor, ['reason' => 'recorded_reviewer_authority_changed']);

                return ['status' => 'invalidated'];
            }
            DB::table('entity_role_votes')->insert($vote);
            $this->audit->audit('entity_role.approval_decided', $id, $actor, ['stage' => $request->stage, 'decision' => $decision]);
            $votes[$index][] = $actor;
            if (ApprovalStages::eligibleVoteCount($votes[$index], $stage['reviewers'], $authorized) < $stage['required']) {
                return ['status' => 'pending', 'stage' => $index];
            }
            if (isset($stages[$request->stage + 1])) {
                DB::table('entity_role_changes')->where('id', $id)->increment('stage');

                return ['status' => 'pending', 'stage' => $request->stage + 1];
            }
            abort_unless(ApprovalStages::completedVotesCurrent($stages, $votes, $authorized), 409);
            if ($isEdit) {
                $this->applyEdit($business, $role->id, $request->requester_id, $contents);
            } elseif ($isRevoke) {
                $this->applyRevocation($business, $role->id, $request->user_id, $request->requester_id, $request->reason, false);
            } else {
                $this->apply($business, $role->id, $request->user_id, $request->requester_id);
            }
            DB::table('entity_role_changes')->where('id', $id)->update(['status' => 'approved']);
            $this->audit->audit('entity_role.approval_finished', $id, $actor, ['status' => 'approved']);

            return ['status' => 'approved'];
        }, attempts: 3);
    }

    /**
     * D3: the governed entry point for editing a role. An unassigned role is edited directly; an
     * assigned role's permission edit goes through approval so it is evaluated against every
     * affected assignment rather than requiring assignments to be revoked first.
     */
    public function update(string $actor, string $business, string $role, array $data): array
    {
        return DB::transaction(function () use ($actor, $business, $role, $data): array {
            $this->lock($business);
            $this->role($business, $role);
            $assigned = DB::table('organization_role_assignments')->where('role_id', $role)->exists();

            return $assigned ? $this->requestEdit($actor, $business, $role, $data) : $this->save($actor, $business, $data, $role);
        }, attempts: 3);
    }

    /** Ordinary revocation follows its configured policy; emergency restriction is explicit and audited. */
    public function revoke(string $actor, string $business, string $role, string $user, string $reason, bool $emergency = false): array
    {
        $this->requireRestrictionReason($reason);

        return DB::transaction(function () use ($actor, $business, $role, $user, $reason, $emergency): array {
            $this->lock($business);
            $this->requireManager($actor, $business);
            $current = $this->role($business, $role);
            $this->requireActiveRoleMutation($role);
            $binding = ['role_id' => $role, 'user_id' => $user];
            $actions = $this->authorityActions($this->contents($role), revoke: true);
            if (! $emergency) {
                abort_unless($this->access->canRevokeRole($actor, $business, $actions['existing']), 403);
            }
            $assigned = DB::table('organization_role_assignments')->where($binding)->exists();
            if (! $assigned && ! $emergency) {
                return ['assigned' => false];
            }
            $pending = DB::table('entity_role_changes')->where($binding)->where('status', 'pending')->first();
            if ($pending !== null) {
                if (! $emergency && $pending->operation === ApprovalPolicySources::REVOKE
                    && hash_equals($pending->fingerprint, $this->requestFingerprint($business, $pending))
                    && ($pending->expires_at === null || now()->lt($pending->expires_at))) {
                    abort_unless($pending->requester_id === $actor && $pending->reason === $reason, 409);

                    return ['status' => 'pending', 'id' => $pending->id];
                }
                DB::table('entity_role_changes')->where('id', $pending->id)->update(['status' => 'invalidated']);
                $this->audit->audit('entity_role.approval_invalidated', $pending->id, $actor, ['business_id' => $business]);
            }
            if (! $assigned) {
                if ($pending !== null) {
                    $this->changed($business, $actor, $role, 'assignment_blocked', ['user_id' => $user, 'reason' => $reason, 'emergency' => true]);
                }

                return ['assigned' => false];
            }
            $policy = $emergency ? ['stages' => [], 'expiry_minutes' => null]
                : ApprovalPolicySources::resolve($business, ApprovalPolicySources::REVOKE, $actor);
            $stages = ApprovalStages::freeze($policy['stages'], $actor, [$user], fn (string $id): bool => $this->assignmentReviewer($id, $business, $actions, false, ApprovalPolicySources::REVOKE));
            if ($stages === []) {
                $this->applyRevocation($business, $role, $user, $actor, $reason, $emergency);

                return ['assigned' => false];
            }
            $id = (string) Str::uuid7();
            $row = [
                'id' => $id, ...$binding, 'requester_id' => $actor, 'role_version' => (int) $current->version,
                'operation' => ApprovalPolicySources::REVOKE, 'edit_payload' => null, 'reason' => $reason,
                'stages' => json_encode($stages, JSON_THROW_ON_ERROR), 'status' => 'pending',
                'expires_at' => $policy['expiry_minutes'] === null ? null : now()->addMinutes($policy['expiry_minutes']),
            ];
            $this->storeRequest($business, $row, $stages);
            $this->audit->audit('entity_role.approval_requested', $id, $actor, ['business_id' => $business, ...$binding, 'operation' => ApprovalPolicySources::REVOKE, 'reason' => $reason]);

            return ['status' => 'pending', 'id' => $id];
        }, attempts: 3);
    }

    private function applyRevocation(string $business, string $role, string $user, string $actor, string $reason, bool $emergency): void
    {
        $this->requireRestrictionReason($reason);
        $this->requireActiveRoleMutation($role);
        $preserveAdministration = $this->hasAdministrativeOrRecoveryPathBeforeChange($business);
        DB::table('organization_role_assignments')->where(['role_id' => $role, 'user_id' => $user])->delete();
        $this->preserveAdministrativePath($preserveAdministration);
        $this->changed($business, $actor, $role, 'revoked', ['user_id' => $user, 'reason' => $reason, 'emergency' => $emergency]);
    }

    public function deny(string $actor, string $business, string $user, string $action, string $reason, ?string $expiresAt): array
    {
        $this->requireRestrictionReason($reason);
        abort_if($expiresAt !== null, 422, 'Schedule expiry through an independent restriction approval.');

        return DB::transaction(function () use ($actor, $business, $user, $action, $reason, $expiresAt): array {
            $this->lock($business);
            $entity = $this->requireManager($actor, $business);
            // Assignability controls new grants, not restrictions on retained effective grants.
            abort_if(! in_array($action, PermissionCatalogue::actions($entity->kind), true), 422, 'Select an active permission applicable to this entity.');
            abort_if($actor === $user, 422, 'An administrator cannot create a restriction for their own account.');
            abort_unless(app(ScopeAdministration::class)->accountContextContains($user, $business), 403, 'The restriction target belongs to another account context.');
            $preserveAdministration = $this->hasAdministrativeOrRecoveryPathBeforeChange($business);
            $existing = DB::table('entity_permission_denies')->where(['business_id' => $business, 'user_id' => $user, 'action' => $action])->lockForUpdate()->first();
            $id = $existing?->id ?? (string) Str::uuid7();
            if ($existing !== null) {
                abort_unless($this->access->portal($actor) || $existing->created_by === $actor, 403);
                DB::table('entity_deny_exceptions')->where('deny_id', $id)->update(['active' => false, 'updated_at' => now()]);
            }
            DB::table('entity_permission_denies')->updateOrInsert(
                ['business_id' => $business, 'user_id' => $user, 'action' => $action],
                ['id' => $id, 'reason' => $reason, 'created_by' => $actor, 'expires_at' => $expiresAt, 'expiry_audited_at' => null, 'updated_at' => now(), 'created_at' => $existing?->created_at ?? now()]
            );
            $this->preserveAdministrativePath($preserveAdministration);
            $this->changed($business, $actor, $id, 'denied', ['user_id' => $user, 'action' => $action, 'reason' => $reason, 'expires_at' => $expiresAt]);

            return ['id' => $id, 'denied' => true];
        }, attempts: 3);
    }

    public function removeDeny(string $actor, string $business, string $id, string $reason): array
    {
        return app(RestrictionChanges::class)->request($actor, $business, $id, 'remove', ['reason' => $reason]);
    }

    /**
     * Eligible Direct Deny targets discovered under restriction authority, mirroring the same
     * account-context rule deny() enforces. Deliberately not the clearance-management candidate
     * source: an entity_roles.manage administrator must not need data_clearance.manage.
     */
    public function denyCandidates(string $actor, string $business, string $search): mixed
    {
        $this->requireManager($actor, $business);

        return AuthorizationBoundary::apply(DB::table('users as principal')
            ->crossJoin('business_identities as entity')
            ->where('entity.id', $business), 'entity', 'principal.id')
            ->where('principal.id', '!=', $actor)
            ->when($search !== '', fn (Builder $query) => $query->whereRaw('LOWER(principal.code) LIKE ?', ['%'.mb_strtolower($search).'%']))
            ->orderBy('principal.code')->orderBy('principal.id')
            ->simplePaginate(25, ['principal.id', 'principal.code as label']);
    }

    /** Validate mutations per field so moving a frozen permission into grant limits is also blocked. */
    private function lockContentsMutation(array $previous, array $proposed): void
    {
        $changed = [];
        $retained = [];
        foreach (['actions', 'grant_actions'] as $field) {
            array_push($changed, ...array_diff($previous[$field], $proposed[$field]), ...array_diff($proposed[$field], $previous[$field]));
            array_push($retained, ...array_intersect($previous[$field], $proposed[$field]));
        }
        PermissionCatalogue::requireActiveGrantMutation($changed, $retained);
    }

    /** Classify per field: moving an action between permission and grant-limit rows is a mutation. */
    private function authorityActions(array $proposed, ?array $previous = null, bool $revoke = false): array
    {
        $additions = [];
        $existing = [];
        foreach (['actions', 'grant_actions'] as $field) {
            if ($revoke) {
                array_push($existing, ...$proposed[$field]);

                continue;
            }
            $before = $previous[$field] ?? [];
            array_push($additions, ...array_diff($proposed[$field], $before));
            $retained = array_intersect($before, $proposed[$field]);
            // Only unchanged inactive rows are exempt from edit authority; removals are not.
            array_push($existing, ...array_diff($before, $proposed[$field]),
                ...array_diff($retained, PermissionCatalogue::inactiveCodes($retained)));
        }

        return ['additions' => array_values(array_unique($additions)), 'existing' => array_values(array_unique($existing))];
    }

    private function canChangeContents(string $actor, string $business, array $actions): bool
    {
        return $this->access->canGrant($actor, $business, $actions['additions'])
            && $this->access->canRevokeRole($actor, $business, $actions['existing']);
    }

    private function validateContents(string $actor, string $business, string $kind, array $data, ?array $previous = null): void
    {
        $this->lockContentsMutation($previous ?? ['actions' => [], 'grant_actions' => []], $data);
        $actions = $this->authorityActions($data, $previous);
        abort_if(array_diff($actions['additions'], PermissionCatalogue::actions($kind, assignable: true)) !== []
            || array_diff($actions['existing'], PermissionCatalogue::actions($kind)) !== [], 422,
            'Select applicable active permissions; new grants must also be assignable.');
        abort_unless($this->canChangeContents($actor, $business, $actions), 403, 'The role exceeds your grant authority.');
        abort_unless($this->grantLimitWriterAllowed($actor, $business, $data, $previous), 403);
    }

    /** Only mutate changed rows. Existing frozen permission records remain untouched. */
    private function writeContents(string $role, array $previous, array $proposed): void
    {
        foreach (['actions' => 'organization_role_permissions', 'grant_actions' => 'entity_role_grant_limits'] as $field => $table) {
            $removed = array_diff($previous[$field], $proposed[$field]);
            if ($removed !== []) {
                DB::table($table)->where('role_id', $role)->whereIn('action', $removed)->delete();
            }
            foreach (array_diff($proposed[$field], $previous[$field]) as $action) {
                DB::table($table)->insert(['role_id' => $role, 'action' => $action]);
            }
        }
    }

    private function grantLimitWriterAllowed(string $actor, string $business, array $contents, ?array $previous = null): bool
    {
        // A child manager cannot remove, replace or assign governing grant ceilings.
        return (array_diff($contents['grant_actions'], $previous['grant_actions'] ?? []) === []
                && array_diff($previous['grant_actions'] ?? [], $contents['grant_actions']) === [])
            || $this->access->canSetGrantLimits($actor, $business);
    }

    /** Assignment or a permission expansion of an already Sensitive role needs clearance authority. */
    private function requiresSensitiveReview(string $role, ?array $proposed = null): bool
    {
        if (! ClearanceAdministration::sensitiveRole($role)) {
            return false;
        }
        if ($proposed === null) {
            return true;
        }
        $current = $this->contents($role);

        return array_diff($proposed['actions'], $current['actions']) !== []
            || array_diff($proposed['grant_actions'], $current['grant_actions']) !== [];
    }

    private function sensitiveRequesterAllowed(string $actor, string $business, array $beneficiaries, bool $sensitive): bool
    {
        return ! $sensitive || (! in_array($actor, $beneficiaries, true)
            && $this->access->allows($actor, $business, ClearanceAdministration::MANAGE));
    }

    /** Informational inbox eligibility; decision still revalidates all frozen and current state. */
    public function canDecide(string $actor, string $business, object $request): bool
    {
        $stages = ApprovalStages::decode($request->stages);
        $isEdit = $request->operation === ApprovalPolicySources::EDIT;
        $isRevoke = $request->operation === ApprovalPolicySources::REVOKE;
        $contents = $isEdit ? $this->editPayload($request->edit_payload) : $this->contents($request->role_id);
        $beneficiaries = $isEdit ? DB::table('organization_role_assignments')->where('role_id', $request->role_id)->pluck('user_id')->all() : [$request->user_id];

        return $this->eligibleDecisionReviewer($actor, $business, $request, $stages, $contents, $beneficiaries,
            ! $isRevoke && $this->requiresSensitiveReview($request->role_id, $isEdit ? $contents : null))
            && ! DB::table('entity_role_votes')->where(['change_id' => $request->id, 'stage' => $request->stage, 'user_id' => $actor])->exists();
    }

    private function eligibleDecisionReviewer(string $actor, string $business, object $request, array $stages, array $contents, array $beneficiaries, bool $sensitive): bool
    {
        return ApprovalStages::independent($actor, $request->requester_id, $beneficiaries)
            && in_array($actor, $stages[(int) $request->stage]['reviewers'] ?? [], true)
            && $this->assignmentReviewer($actor, $business, $this->authorityActions($contents, $request->edit_payload === null ? null : $this->contents($request->role_id), $request->operation === ApprovalPolicySources::REVOKE), $sensitive, $request->operation);
    }

    private function assignmentReviewer(string $actor, string $business, array $actions, bool $sensitive, string $operation): bool
    {
        return $this->access->canReviewRole($actor, $business, $operation, $actions['additions'], $actions['existing'])
            && (! $sensitive || ($this->access->allows($actor, $business, ClearanceAdministration::MANAGE)
                && $this->access->allows($actor, $business, EntityRoleAccess::ROLE_REVIEW_PERMISSIONS[$operation])));
    }

    /** One persisted envelope and reviewer membership writer for all governed role changes. */
    private function storeRequest(string $business, array $row, array $stages): void
    {
        $row['fingerprint'] = $this->requestFingerprint($business, (object) $row);
        DB::table('entity_role_changes')->insert($row);
        foreach ($stages as $index => $stage) {
            foreach (array_unique($stage['reviewers']) as $reviewer) {
                DB::table('entity_role_reviewers')->insert(['change_id' => $row['id'], 'stage' => $index, 'user_id' => $reviewer]);
            }
        }
    }

    private function requestFingerprint(string $business, object $request): string
    {
        $proposal = $request->edit_payload === null ? null : $this->editPayload($request->edit_payload);

        return ApprovalStages::requestFingerprint(
            [$request->id, $business, $request->role_id, $request->requester_id, $request->user_id, (int) $request->role_version, $request->operation],
            $proposal ?? ['reason' => $request->reason], ApprovalStages::decode($request->stages), $request->expires_at,
            $this->fingerprint($business, $request->role_id, $request->requester_id, $request->user_id, $request->operation),
        );
    }

    private function fingerprint(string $business, string $role, string $actor, ?string $user, string $operation): string
    {
        $state = [
            AuthorizationVersion::businessEpochs([$business]),
            AuthorizationVersion::accountEpochs(array_values(array_filter([$actor, $user]))),
            $this->contents($role),
            DB::table('role_clearance_grants')->where('role_id', $role)->first(),
            PermissionCatalogue::revision(),
            ApprovalPolicySources::fingerprint($business, $actor, $operation),
        ];
        $assignees = DB::table('organization_role_assignments')->where('role_id', $role)->orderBy('user_id')->pluck('user_id')->all();
        $state[] = $assignees;
        foreach (array_unique(array_filter([$actor, $user, ...$assignees])) as $id) {
            foreach (['portal_grants', 'portal_user_accounts', 'provider_accounts', 'provider_account_permissions', 'customer_accounts', 'customer_business_associations', 'customer_business_scopes', 'entity_user_scopes', 'authorization_scope_profiles', 'authorization_scope_kinds', 'authorization_scope_exclusions', 'organization_role_assignments'] as $table) {
                $state[] = DB::table($table)->where('user_id', $id)->get()
                    ->map(fn (object $row): string => json_encode($row, JSON_THROW_ON_ERROR))->sort()->values()->all();
            }
        }

        return hash('sha256', json_encode($state, JSON_THROW_ON_ERROR));
    }

    private function requireActiveRoleMutation(string $role): void
    {
        $contents = $this->contents($role);
        PermissionCatalogue::requireActiveGrantMutation([...$contents['actions'], ...$contents['grant_actions']]);
    }

    private function apply(string $business, string $role, string $user, string $actor): void
    {
        $this->requireActiveRoleMutation($role);
        DB::table('organization_role_assignments')->insertOrIgnore(['role_id' => $role, 'user_id' => $user]);
        $this->changed($business, $actor, $role, 'assigned', ['user_id' => $user]);
    }

    /** @return array{name: string, actions: list<string>, grant_actions: list<string>} */
    private function editPayload(string $payload): array
    {
        $decoded = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);

        return [
            'name' => (string) $decoded['name'],
            'actions' => array_values(array_map(strval(...), $decoded['actions'])),
            'grant_actions' => array_values(array_map(strval(...), $decoded['grant_actions'])),
        ];
    }

    /**
     * Apply an approved edit to an assigned role. Because the role is held by assignees, this bumps
     * the role version (invalidating the assignments' cached evaluation) while preserving the
     * assignment rows — the governed consequence D3 requires for editing an assigned role.
     *
     * @param  array{name: string, actions: list<string>, grant_actions: list<string>}  $contents
     */
    private function applyEdit(string $business, string $role, string $actor, array $contents): void
    {
        $previous = $this->contents($role);
        $this->lockContentsMutation($previous, $contents);
        $preserveAdministration = $this->hasAdministrativeOrRecoveryPathBeforeChange($business);
        $version = (int) DB::table('organization_business_roles')->where('id', $role)->lockForUpdate()->value('version') + 1;
        DB::table('organization_business_roles')->where('id', $role)->update(['name' => $contents['name'], 'version' => $version]);
        $this->writeContents($role, $previous, $contents);
        $this->preserveAdministrativePath($preserveAdministration);
        $this->changed($business, $actor, $role, 'edited', ['version' => $version, ...$contents]);
    }

    private function requireRestrictionReason(string $reason): void
    {
        abort_if(trim($reason) === '' || mb_strlen($reason) > 1000, 422, 'A restriction reason is required.');
    }

    /** Protect an existing installed portal administration or console-recovery path; never manufacture authority. */
    private function hasAdministrativeOrRecoveryPathBeforeChange(string $business): bool
    {
        return DB::table('portal_installation')->where(['id' => 1, 'stage' => 'ready', 'portal_id' => $business])->exists()
            && app(MainPortalAccess::class)->hasAdministrativeOrRecoveryPath();
    }

    private function preserveAdministrativePath(bool $preserve): void
    {
        if ($preserve) {
            app(MainPortalAccess::class)->requireAdministrativePath();
        }
    }

    private function lock(string $business): void
    {
        AuthorizationBoundary::lockStructuralBusiness($business);
    }

    private function changed(string $business, string $actor, string $role, string $event, array $details): void
    {
        AuthorizationVersion::bump($business);
        $this->audit->audit('entity_role.'.$event, $role, $actor, ['business_id' => $business, ...$details]);
    }
}
