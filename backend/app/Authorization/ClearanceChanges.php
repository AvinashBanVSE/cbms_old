<?php

declare(strict_types=1);

namespace App\Authorization;

use App\Approval\ApprovalPolicySources;
use App\Approval\ApprovalStages;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Configured approval of direct-user and governed-role Sensitive elevation. */
final class ClearanceChanges
{
    public function __construct(private readonly EntityRoleAccess $access, private readonly AuthorizationAudit $audit) {}

    private function lock(string $business): void
    {
        AuthorizationBoundary::lockStructuralBusiness($business);
    }

    private function manager(string $actor, string $business): bool
    {
        return $this->access->allows($actor, $business, ClearanceAdministration::MANAGE);
    }

    /** Discovery is a projection of the existing effective permission and exact entity binding. */
    public function businesses(string $actor, bool $role, string $search): mixed
    {
        $permissions = [ClearanceAdministration::MANAGE, EntityRoleAccess::CLEARANCE_REVIEW_PERMISSIONS[$this->operation($role)]];
        $page = DB::table('business_identities')->whereIn('id', EffectiveGrants::for($actor, null)
            ->whereIn('grant.action', $permissions)->select('grant.business_id'))
            ->when($search !== '', fn (Builder $query) => $query->whereRaw('LOWER(professional_name) LIKE ?', ['%'.mb_strtolower($search).'%']))
            ->orderBy('professional_name')->orderBy('id')->simplePaginate(25, ['id', 'kind', 'professional_name']);

        return $page->through(fn (object $row): array => [...(array) $row, 'can_execute' => $this->manager($actor, $row->id)]);
    }

    /** The same account, association and scope boundary used when applying a clearance. */
    private function eligibleUsers(string $business): Builder
    {
        return AuthorizationBoundary::apply(DB::table('users as principal')->crossJoin('business_identities as entity')
            ->where('entity.id', $business), 'entity', 'principal.id');
    }

    public function candidates(string $actor, string $business, bool $role, string $search): mixed
    {
        abort_unless($this->manager($actor, $business), 403);
        $eligible = $this->eligibleUsers($business)->select('principal.id');
        if ($role) {
            $query = $this->roleTargets($business)
                ->whereNotExists(fn (Builder $member) => $member->selectRaw('1')->from('organization_role_assignments as membership')
                    ->whereColumn('membership.role_id', 'target.id')
                    ->where(fn (Builder $invalid) => $invalid->where('membership.user_id', $actor)->orWhereNotIn('membership.user_id', $eligible)))
                ->whereNotExists(fn (Builder $grant) => $grant->selectRaw('1')->from('role_clearance_grants as clearance')
                    ->whereColumn('clearance.role_id', 'target.id')->where('clearance.classification', DataClassification::Sensitive->value));
            $label = 'target.name';
        } else {
            $query = DB::table('users as target')->whereIn('target.id', $eligible)->where('target.id', '!=', $actor)
                ->whereNotExists(fn (Builder $grant) => $grant->selectRaw('1')->from('user_clearance_grants as clearance')
                    ->whereColumn('clearance.user_id', 'target.id')->where('clearance.business_id', $business)->where('clearance.classification', DataClassification::Sensitive->value));
            $label = 'target.code';
        }

        return $query->when($search !== '', fn (Builder $query) => $query->whereRaw('LOWER('.$label.') LIKE ?', ['%'.mb_strtolower($search).'%']))
            ->orderBy($label)->orderBy('target.id')->simplePaginate(25, ['target.id', $label.' as label']);
    }

    private function operation(bool $role): string
    {
        return $role ? ApprovalPolicySources::ROLE_CLEARANCE : ApprovalPolicySources::USER_CLEARANCE;
    }

    private function reviewer(string $actor, string $business, array $beneficiaries, string $requester, bool $role): bool
    {
        return ApprovalStages::independent($actor, $requester, $beneficiaries)
            && $this->access->clearanceReviewAuthority($actor, $business, $this->operation($role));
    }

    private function table(bool $role): string
    {
        return $role ? 'authorization_role_clearance_changes' : 'authorization_clearance_changes';
    }

    private function targetColumn(bool $role): string
    {
        return $role ? 'role_id' : 'user_id';
    }

    private function roleTargets(string $business): Builder
    {
        return DB::table('organization_business_roles as target')->where(['target.business_id' => $business, 'target.archived' => false]);
    }

    private function roleRow(string $business, string $target): ?object
    {
        return $this->roleTargets($business)->where('target.id', $target)->first();
    }

    private function beneficiaries(string $business, string $target, bool $role): ?array
    {
        if ($role && $this->roleRow($business, $target) === null) {
            return null;
        }
        $members = $role ? DB::table('organization_role_assignments')->where('role_id', $target)->orderBy('user_id')->pluck('user_id')->all() : [$target];
        foreach ($members as $member) {
            if (! $this->access->eligible($member, $business)) {
                return null;
            }
        }

        return $members;
    }

    private function grant(string $business, string $target, bool $role): ?object
    {
        return $role
            ? DB::table('role_clearance_grants')->where('role_id', $target)->first()
            : DB::table('user_clearance_grants')->where(['business_id' => $business, 'user_id' => $target])->first();
    }

    private function fingerprint(string $business, string $target, bool $role, string $requester): string
    {
        $members = $this->beneficiaries($business, $target, $role);

        return hash('sha256', json_encode([
            PermissionCatalogue::revision(), ApprovalPolicySources::fingerprint($business, $requester, $this->operation($role)), $this->grant($business, $target, $role),
            ...($role ? [$members, $this->roleRow($business, $target)] : []),
            AuthorizationVersion::accountEpochs([$requester, ...($members ?? [])]),
            AuthorizationVersion::businessEpochs([$business]),
        ], JSON_THROW_ON_ERROR));
    }

    private function requestFingerprint(object $change, bool $role): string
    {
        $target = $change->{$this->targetColumn($role)};

        return ApprovalStages::requestFingerprint(
            [$this->operation($role), $change->id, $change->business_id, $target, $change->requester_id],
            ['reason' => $change->reason, 'beneficiaries' => $role ? json_decode($change->beneficiaries, true, flags: JSON_THROW_ON_ERROR) : [$target]],
            ApprovalStages::decode($change->stages), $change->expires_at,
            $this->fingerprint($change->business_id, $target, $role, $change->requester_id),
        );
    }

    public function request(string $actor, string $business, string $user, string $reason): array
    {
        return $this->submit($actor, $business, $user, $reason, false);
    }

    public function requestRole(string $actor, string $business, string $role, string $reason): array
    {
        return $this->submit($actor, $business, $role, $reason, true);
    }

    private function submit(string $actor, string $business, string $target, string $reason, bool $role): array
    {
        abort_unless(Str::isUuid($business) && Str::isUuid($target), 422);
        abort_if(trim($reason) === '' || mb_strlen($reason) > 1000, 422);

        return DB::transaction(function () use ($actor, $business, $target, $reason, $role): array {
            $this->lock($business);
            abort_unless($this->manager($actor, $business), 403);
            $members = $this->beneficiaries($business, $target, $role);
            abort_if($members === null, 422, 'The target and all beneficiaries must be eligible.');
            abort_if(in_array($actor, $members, true), 403);
            abort_if($this->grant($business, $target, $role)?->classification === 'sensitive', 409);
            // Each clearance operation has its own configured stages.
            $policy = ApprovalPolicySources::resolve($business, $this->operation($role), $actor);
            $stages = $policy['stages'];
            $stages = ApprovalStages::freeze($stages, $actor, $members, fn (string $id): bool => $this->reviewer($id, $business, $members, $actor, $role));
            foreach (DB::table($this->table($role))->where(['business_id' => $business, $this->targetColumn($role) => $target, 'status' => 'pending'])->lockForUpdate()->get() as $previous) {
                if ($previous->expires_at !== null && now()->gte($previous->expires_at)) {
                    $this->finish($previous, $actor, 'expired', $role);
                } elseif (! hash_equals($previous->fingerprint, $this->requestFingerprint($previous, $role)) || ! $this->manager($previous->requester_id, $business)) {
                    $this->finish($previous, $actor, 'invalidated', $role);
                } else {
                    abort(409, 'A clearance request is already pending.');
                }
            }
            if ($stages === []) {
                $this->applyGrant($business, $target, $role, $actor, $members, $reason);

                return ['status' => 'executed'];
            }
            $id = (string) Str::uuid7();
            $row = [
                'id' => $id, 'business_id' => $business, $this->targetColumn($role) => $target, 'requester_id' => $actor,
                ...($role ? ['beneficiaries' => json_encode($members, JSON_THROW_ON_ERROR)] : []),
                'reason' => $reason, 'stages' => json_encode($stages, JSON_THROW_ON_ERROR), 'votes' => '[]',
                'expires_at' => $policy['expiry_minutes'] === null ? null : now()->addMinutes((int) $policy['expiry_minutes']),
                'created_at' => now(), 'updated_at' => now(),
            ];
            $row['fingerprint'] = $this->requestFingerprint((object) $row, $role);
            DB::table($this->table($role))->insert($row);
            $this->audit->audit('authorization.clearance_requested', $id, $actor, ['business_id' => $business, $this->targetColumn($role) => $target, 'beneficiaries' => $members, 'reason' => $reason]);

            return ['id' => $id, 'status' => 'pending'];
        }, attempts: 3);
    }

    public function decide(string $actor, string $business, string $id, string $decision, bool $role = false): array
    {
        abort_unless(in_array($decision, ['approve', 'reject'], true), 422);

        return DB::transaction(function () use ($actor, $business, $id, $decision, $role): array {
            $this->lock($business);
            $change = DB::table($this->table($role))->where(['id' => $id, 'business_id' => $business])->lockForUpdate()->first();
            abort_if($change === null, 404);
            abort_unless($change->status === 'pending', 409);
            $stages = ApprovalStages::decode($change->stages);
            $votes = json_decode($change->votes, true, flags: JSON_THROW_ON_ERROR);
            $stage = (int) $change->stage;
            $target = $change->{$this->targetColumn($role)};
            $members = $this->beneficiaries($business, $target, $role);
            $frozen = $role ? json_decode($change->beneficiaries, true, flags: JSON_THROW_ON_ERROR) : [$target];
            $excluded = array_unique([...$frozen, ...($members ?? [])]);
            // Only a frozen independent reviewer with current authority can act, even to invalidate.
            abort_unless(in_array($actor, $stages[$stage]['reviewers'] ?? [], true) && $this->reviewer($actor, $business, $excluded, $change->requester_id, $role), 403);
            if ($change->expires_at !== null && now()->gte($change->expires_at)) {
                return $this->finish($change, $actor, 'expired', $role);
            }
            if (! hash_equals($change->fingerprint, $this->requestFingerprint($change, $role))
                || ! $this->manager($change->requester_id, $business) || $members === null || $members !== $frozen || in_array($change->requester_id, $members, true)) {
                return $this->finish($change, $actor, 'invalidated', $role);
            }
            $authorized = fn (string $reviewer): bool => $this->reviewer($reviewer, $business, $members, $change->requester_id, $role);
            $byStage = [];
            foreach ($votes as $previous) {
                $byStage[$previous['stage']][] = $previous['actor'];
            }
            if (! ApprovalStages::recordedVotesCurrent($stages, $byStage, $stage, $authorized)) {
                return $this->finish($change, $actor, 'invalidated', $role);
            }
            abort_if(in_array($actor, $byStage[$stage] ?? [], true), 409);
            if ($decision === 'reject') {
                return $this->finish($change, $actor, 'rejected', $role);
            }
            $votes[] = ['actor' => $actor, 'stage' => $stage];
            $this->audit->audit('authorization.clearance_vote', $id, $actor, ['business_id' => $business, 'stage' => $stage]);
            $byStage[$stage][] = $actor;
            $count = ApprovalStages::eligibleVoteCount($byStage[$stage], $stages[$stage]['reviewers'], $authorized);
            if ($count >= $stages[$stage]['required']) {
                $stage++;
            }
            DB::table($this->table($role))->where('id', $id)->update(['stage' => $stage, 'votes' => json_encode($votes, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            if ($stage < count($stages)) {
                return ['id' => $id, 'status' => 'pending', 'stage' => $stage];
            }
            $this->applyGrant($business, $target, $role, $change->requester_id, $members, $change->reason, $id);

            return $this->finish($change, $actor, 'approved', $role);
        }, attempts: 3);
    }

    private function applyGrant(string $business, string $target, bool $role, string $requester, array $members, string $reason, ?string $approval = null): void
    {
        $before = $this->grant($business, $target, $role);
        $grantId = $before->id ?? (string) Str::uuid7();
        DB::table($role ? 'role_clearance_grants' : 'user_clearance_grants')->updateOrInsert(['id' => $grantId], [
            ...($role ? ['role_id' => $target] : ['business_id' => $business, 'user_id' => $target]), 'classification' => 'sensitive',
            'granted_by' => $requester, 'reason' => $reason, 'granted_at' => now(),
        ]);
        AuthorizationVersion::bump($business);
        $this->audit->audit('authorization.clearance_granted', $grantId, $requester, ['business_id' => $business, 'change_id' => $approval, 'before' => $before, $this->targetColumn($role) => $target, 'beneficiaries' => $members, 'reason' => $reason]);
    }

    public function pending(string $actor, string $business, bool $role = false): array
    {
        $manager = $this->manager($actor, $business);
        abort_unless($manager || $this->access->clearanceReviewAuthority($actor, $business, $this->operation($role)), 403);
        $result = [];
        foreach (DB::table($this->table($role))->where(['business_id' => $business, 'status' => 'pending'])->orderBy('id')->get() as $row) {
            $stages = ApprovalStages::decode($row->stages);
            $target = $row->{$this->targetColumn($role)};
            $members = $this->beneficiaries($business, $target, $role);
            $frozen = $role ? json_decode($row->beneficiaries, true, flags: JSON_THROW_ON_ERROR) : [$target];
            $eligible = in_array($actor, $stages[(int) $row->stage]['reviewers'] ?? [], true)
                && $this->reviewer($actor, $business, array_unique([...$frozen, ...($members ?? [])]), $row->requester_id, $role);
            if ($row->requester_id !== $actor && ! $eligible) {
                continue;
            }
            $votes = json_decode($row->votes, true, flags: JSON_THROW_ON_ERROR);
            $voted = array_filter($votes, fn (array $vote): bool => $vote['actor'] === $actor && $vote['stage'] === (int) $row->stage);
            $result[] = [...(array) $row, ...($role ? ['beneficiaries' => $frozen] : []), 'stages' => $stages, 'votes' => $votes,
                'stage_count' => count($stages),
                'requester_code' => DB::table('users')->where('id', $row->requester_id)->value('code'),
                'target_label' => $role ? DB::table('organization_business_roles')->where(['id' => $target, 'business_id' => $business])->value('name') : DB::table('users')->where('id', $target)->value('code'),
                'beneficiary_codes' => DB::table('users')->whereIn('id', $frozen)->orderBy('code')->pluck('code')->all(),
                'can_decide' => $eligible && $voted === [] && ($row->expires_at === null || now()->lt($row->expires_at))];
        }

        return $result;
    }

    private function finish(object $change, string $actor, string $status, bool $role): array
    {
        DB::table($this->table($role))->where('id', $change->id)->update(['status' => $status, 'updated_at' => now()]);
        $this->audit->audit('authorization.clearance_finished', $change->id, $actor, ['business_id' => $change->business_id, 'status' => $status]);

        return ['id' => $change->id, 'status' => $status];
    }
}
