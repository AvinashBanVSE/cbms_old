<?php

declare(strict_types=1);

namespace App\Authorization;

use App\Accounts\PortalOwnerAccount;
use App\Approval\ApprovalPolicySources;
use App\Approval\ApprovalStages;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** D1/D3: restriction changes follow the configured policy and share one writer. */
final class RestrictionChanges
{
    public function __construct(private readonly EntityRoleAccess $access, private readonly AuthorizationAudit $audit) {}

    private function lock(string $business): void
    {
        AuthorizationBoundary::lockStructuralBusiness($business);
    }

    private function deny(string $business, string $id): object
    {
        $deny = DB::table('entity_permission_denies')->where(['business_id' => $business, 'id' => $id])->lockForUpdate()->first();
        abort_if($deny === null, 404);

        return $deny;
    }

    private function authorized(string $actor, object $deny): bool
    {
        return $actor !== $deny->user_id && $this->access->manages($actor, $deny->business_id)
            && app(ScopeAdministration::class)->accountContextContains($deny->user_id, $deny->business_id)
            && ($this->access->portal($actor) || $deny->created_by === $actor);
    }

    private function canExpand(string $actor, object $deny): bool
    {
        return $this->authorized($actor, $deny)
            && $this->access->canRestoreRestrictedAction($actor, $deny->business_id, $deny->action);
    }

    private function reviewer(string $actor, object $deny, string $requester, string $operation): bool
    {
        $policy = ApprovalPolicySources::RESTRICTION_OPERATIONS[$operation] ?? null;

        return $policy !== null && ApprovalStages::independent($actor, $requester, [$deny->user_id])
            && $this->access->canReviewRestriction($actor, $deny->business_id, $policy, $deny->action);
    }

    private function fingerprint(object $deny, string $requester, string $operation): string
    {
        $business = $deny->business_id;

        return hash('sha256', json_encode(['restriction-operation-v1', $operation, $deny, PermissionCatalogue::revision(),
            AuthorizationVersion::businessEpochs([$business]),
            AuthorizationVersion::accountEpochs([$requester, $deny->user_id]),
            ApprovalPolicySources::fingerprint($business, $requester, ApprovalPolicySources::RESTRICTION_OPERATIONS[$operation]),
            DB::table('entity_deny_exceptions')->where('deny_id', $deny->id)->orderBy('id')->get()->all(),
            DB::table('entity_deny_exception_targets as target')->join('entity_deny_exceptions as exception', 'exception.id', '=', 'target.exception_id')
                ->where('exception.deny_id', $deny->id)->orderBy('target.exception_id')->orderBy('target.target_id')->get(['target.*'])->all(),
        ], JSON_THROW_ON_ERROR));
    }

    private function requestFingerprint(object $change, object $deny): string
    {
        return ApprovalStages::requestFingerprint(
            [$change->id, $change->business_id, $change->user_id, $change->deny_id, $change->operation, $change->requester_id],
            json_decode($change->payload, true, flags: JSON_THROW_ON_ERROR),
            ApprovalStages::decode($change->stages), $change->expires_at,
            $this->fingerprint($deny, $change->requester_id, $change->operation),
        );
    }

    /**
     * A configured workflow freezes the proposal; otherwise an authorized write executes directly.
     * The ID identifies an approval request, not the restriction or exception.
     *
     * @return array{id: ?string, status: 'pending'|'executed'}
     */
    public function request(string $actor, string $business, string $id, string $operation, array $payload): array
    {
        return DB::transaction(function () use ($actor, $business, $id, $operation, $payload): array {
            $this->lock($business);
            $deny = $this->deny($business, $id);
            abort_unless($this->canExpand($actor, $deny), 403);
            abort_unless(isset(ApprovalPolicySources::RESTRICTION_OPERATIONS[$operation]), 422);
            abort_if(trim($payload['reason'] ?? '') === '', 422, 'A reason is required.');
            if ($operation === 'expiry') {
                abort_unless(isset($payload['expires_at']) && now()->lt($payload['expires_at']), 422, 'Select a future expiry.');
            }
            if ($operation === 'exception_save') {
                $payload = $this->exceptionPayload($deny, $payload);
            }
            $policy = ApprovalPolicySources::resolve($business, ApprovalPolicySources::RESTRICTION_OPERATIONS[$operation], $actor);
            $stages = $policy['stages'];
            $stages = ApprovalStages::freeze($stages, $actor, [$deny->user_id], fn (string $reviewer): bool => $this->reviewer($reviewer, $deny, $actor, $operation));
            $pending = DB::table('authorization_restriction_changes')->where(['deny_id' => $id, 'status' => 'pending'])->lockForUpdate()->get();
            foreach ($pending as $previous) {
                if ($previous->expires_at !== null && now()->gte($previous->expires_at)) {
                    $this->finish($previous, $actor, 'expired');
                } elseif (! isset(ApprovalPolicySources::RESTRICTION_OPERATIONS[$previous->operation])
                    || ! hash_equals($previous->fingerprint, $this->requestFingerprint($previous, $deny)) || ! $this->canExpand($previous->requester_id, $deny)) {
                    $this->finish($previous, $actor, 'invalidated');
                } else {
                    abort(409, 'A restriction change is already pending.');
                }
            }
            if ($stages === []) {
                $this->applyChange($deny, $actor, $operation, $payload);

                return ['id' => null, 'status' => 'executed'];
            }
            $change = (string) Str::uuid7();
            $row = [
                'id' => $change, 'business_id' => $business, 'user_id' => $deny->user_id, 'requester_id' => $actor,
                'deny_id' => $id, 'operation' => $operation, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'stages' => json_encode($stages, JSON_THROW_ON_ERROR), 'votes' => '[]',
                'expires_at' => $policy['expiry_minutes'] === null ? null : now()->addMinutes((int) $policy['expiry_minutes']),
                'created_at' => now(), 'updated_at' => now(),
            ];
            $row['fingerprint'] = $this->requestFingerprint((object) $row, $deny);
            DB::table('authorization_restriction_changes')->insert($row);
            $this->audit->audit('authorization.restriction_requested', $change, $actor, ['business_id' => $business, 'deny_id' => $id, 'operation' => $operation, 'before' => (array) $deny, 'proposed' => $payload]);

            return ['id' => $change, 'status' => 'pending'];
        }, attempts: 3);
    }

    public function decide(string $actor, string $business, string $id, string $decision): array
    {
        return DB::transaction(function () use ($actor, $business, $id, $decision): array {
            $this->lock($business);
            $change = DB::table('authorization_restriction_changes')->where(['id' => $id, 'business_id' => $business])->lockForUpdate()->first();
            abort_if($change === null, 404);
            abort_unless($change->status === 'pending', 409);
            $deny = DB::table('entity_permission_denies')->where(['business_id' => $business, 'id' => $change->deny_id])->lockForUpdate()->first();
            if ($deny === null) {
                abort_unless($this->access->manages($actor, $business), 403);

                return $this->finish($change, $actor, 'invalidated');
            }
            $stages = ApprovalStages::decode($change->stages);
            $votes = json_decode($change->votes, true, flags: JSON_THROW_ON_ERROR);
            $stage = (int) $change->stage;
            abort_unless(in_array($decision, ['approve', 'reject'], true), 422);
            abort_unless(in_array($actor, $stages[$stage]['reviewers'] ?? [], true) && $this->reviewer($actor, $deny, $change->requester_id, $change->operation), 403);
            $payload = json_decode($change->payload, true, flags: JSON_THROW_ON_ERROR);
            if ($change->expires_at !== null && now()->gte($change->expires_at)) {
                return $this->finish($change, $actor, 'expired');
            }
            if (! hash_equals($change->fingerprint, $this->requestFingerprint($change, $deny)) || ! $this->canExpand($change->requester_id, $deny)
                || $change->user_id !== $deny->user_id || ! isset(ApprovalPolicySources::RESTRICTION_OPERATIONS[$change->operation])
                || ($change->operation === 'expiry' && now()->gte($payload['expires_at']))
                || ($change->operation === 'exception_save' && ! $this->exceptionStillValid($deny, $change->requester_id, $payload))) {
                return $this->finish($change, $actor, 'invalidated');
            }
            if ($decision === 'reject') {
                return $this->finish($change, $actor, 'rejected');
            }
            abort_if(in_array($actor, $votes[$stage] ?? [], true), 409, 'Vote already recorded.');
            $votes[$stage][] = $actor;
            $authorized = fn (string $reviewer): bool => $this->reviewer($reviewer, $deny, $change->requester_id, $change->operation);
            if (! ApprovalStages::recordedVotesCurrent($stages, $votes, $stage, $authorized)) {
                return $this->finish($change, $actor, 'invalidated');
            }
            $next = ApprovalStages::eligibleVoteCount($votes[$stage], $stages[$stage]['reviewers'], $authorized) >= $stages[$stage]['required'] ? $stage + 1 : $stage;
            DB::table('authorization_restriction_changes')->where('id', $id)->update(['votes' => json_encode($votes, JSON_THROW_ON_ERROR), 'stage' => min($next, count($stages) - 1), 'updated_at' => now()]);
            $this->audit->audit('authorization.restriction_vote', $id, $actor, ['business_id' => $business, 'stage' => $stage]);
            if ($next < count($stages)) {
                return ['id' => $id, 'status' => 'pending', 'stage' => $next];
            }
            $this->applyChange($deny, $change->requester_id, $change->operation, $payload, $id);

            return $this->finish($change, $actor, 'approved');
        }, attempts: 3);
    }

    /** Existing Owner console recovery only; use the ordinary restriction mutation and audit. */
    public function removeOwnerRecoveryDenies(string $portal, string $owner): array
    {
        abort_unless(app()->runningInConsole() && DB::transactionLevel() > 0, 403);
        abort_unless(PortalOwnerAccount::binding()->where([
            'stage' => 'ready', 'portal_id' => $portal, 'owner_user_id' => $owner,
        ])->lockForUpdate()->first() !== null, 403);
        $denies = DB::table('entity_permission_denies')->where([
            'user_id' => $owner, 'business_id' => $portal, 'action' => MainPortalAccess::ADMINISTRATION_PERMISSION,
        ])->lockForUpdate()->get();
        foreach ($denies as $deny) {
            $this->applyChange($deny, null, 'remove', ['reason' => 'Existing Owner console recovery', 'source' => 'console']);
            DB::table('authorization_restriction_changes')->where(['deny_id' => $deny->id, 'status' => 'pending'])
                ->update(['status' => 'invalidated', 'updated_at' => now()]);
        }

        return $denies->pluck('id')->all();
    }

    /** Called only under the business lock after the direct or frozen approval checks. */
    private function applyChange(object $deny, ?string $actor, string $operation, array $payload, ?string $approval = null): void
    {
        if ($operation === 'remove') {
            DB::table('entity_deny_exceptions')->where('deny_id', $deny->id)->delete();
            DB::table('entity_permission_denies')->where('id', $deny->id)->delete();
        } elseif ($operation === 'exception_save') {
            abort_unless($actor !== null, 403);
            $this->applyException($deny, $actor, $payload);
        } else {
            DB::table('entity_permission_denies')->where('id', $deny->id)->update(['expires_at' => Carbon::parse($payload['expires_at'])->utc(), 'expiry_audited_at' => null, 'updated_at' => now()]);
        }
        AuthorizationVersion::bump($deny->business_id);
        $this->audit->audit('authorization.restriction_changed', $deny->id, $actor, [
            'business_id' => $deny->business_id, 'operation' => $operation, 'before' => (array) $deny,
            'proposed' => $payload, 'approval_id' => $approval,
        ]);
    }

    private function exceptionRow(object $deny, array $payload): ?object
    {
        $query = DB::table('entity_deny_exceptions')->where([
            'deny_id' => $deny->id, 'business_id' => $deny->business_id, 'user_id' => $deny->user_id,
            'action' => $deny->action, 'scope' => $payload['scope'],
        ]);
        if ($payload['scope'] === DenyExceptions::RECORD) {
            $query->where('target_id', $payload['target_id'])->whereNull('selector');
        } else {
            $query->where('selector', 'selected')->whereNull('target_id');
        }

        return $query->lockForUpdate()->first();
    }

    private function targetsValid(object $deny, array $payload): bool
    {
        if (($payload['scope'] ?? null) === DenyExceptions::RECORD) {
            $targets = [$payload['target_id'] ?? ''];
        } elseif (($payload['scope'] ?? null) === DenyExceptions::SELECTOR && ($payload['selector'] ?? null) === 'selected') {
            $targets = $payload['target_ids'] ?? [];
        } else {
            return false;
        }
        if (! is_array($targets) || $targets === [] || count($targets) > 100) {
            return false;
        }
        foreach ($targets as $target) {
            if (! is_string($target) || ! RecordTargets::exists($deny->business_id, $deny->action, $target)) {
                return false;
            }
        }

        return true;
    }

    private function exceptionPayload(object $deny, array $payload): array
    {
        $data = validator($payload, DenyExceptions::rules())->validate();
        abort_unless($data['action'] === $deny->action, 422, 'The exception must match the restriction action.');
        abort_if($deny->expires_at !== null && now()->gte($deny->expires_at), 422, 'The restriction has expired.');
        abort_unless($this->targetsValid($deny, $data), 422, 'All targets must be supported records in this business.');
        if ($data['scope'] === DenyExceptions::SELECTOR) {
            $data['target_ids'] = array_map('strtolower', $data['target_ids']);
            sort($data['target_ids']);
        }
        $existing = $this->exceptionRow($deny, $data);
        abort_unless((int) ($existing->version ?? 0) === (int) $data['expected_version'], 409, 'The exception changed. Reload and retry.');
        $data['exception_id'] = $existing->id ?? (string) Str::uuid7();

        return $data;
    }

    private function exceptionStillValid(object $deny, string $requester, array $payload): bool
    {
        if (! $this->targetsValid($deny, $payload)
            || ! $this->canExpand($requester, $deny)
            || ($deny->expires_at !== null && now()->gte($deny->expires_at))
            || (isset($payload['expires_at']) && now()->gte($payload['expires_at']))) {
            return false;
        }
        $existing = $this->exceptionRow($deny, $payload);

        return (int) ($existing->version ?? 0) === (int) $payload['expected_version']
            && ($existing === null || $existing->id === $payload['exception_id']);
    }

    /** Private execution path after applicable authorization and configured approval. */
    private function applyException(object $deny, string $requester, array $payload): void
    {
        $existing = $this->exceptionRow($deny, $payload);
        $version = (int) $payload['expected_version'] + 1;
        DB::table('entity_deny_exceptions')->updateOrInsert(['id' => $payload['exception_id']], [
            'deny_id' => $deny->id, 'business_id' => $deny->business_id, 'user_id' => $deny->user_id,
            'action' => $deny->action, 'scope' => $payload['scope'], 'target_id' => $payload['target_id'] ?? null,
            'selector' => $payload['selector'] ?? null, 'reason' => $payload['reason'], 'granted_by' => $requester,
            'expires_at' => isset($payload['expires_at']) ? Carbon::parse($payload['expires_at'])->utc() : null,
            'active' => true, 'version' => $version,
            'created_at' => $existing->created_at ?? now(), 'updated_at' => now(),
        ]);
        DB::table('entity_deny_exception_targets')->where('exception_id', $payload['exception_id'])->delete();
        foreach ($payload['target_ids'] ?? [] as $target) {
            DB::table('entity_deny_exception_targets')->insert(['exception_id' => $payload['exception_id'], 'target_id' => $target]);
        }
        $this->audit->audit('authorization.deny_exception', $payload['exception_id'], $requester, [
            'business_id' => $deny->business_id, 'deny_id' => $deny->id, 'before' => $existing,
            'proposed' => $payload, 'version' => $version,
        ]);
    }

    /** Revocation narrows access immediately; no expansion is permitted by this operation. */
    public function revokeException(string $actor, string $business, string $id, string $reason): void
    {
        abort_if(trim($reason) === '' || mb_strlen($reason) > 1000, 422, 'A reason is required.');
        DB::transaction(function () use ($actor, $business, $id, $reason): void {
            $this->lock($business);
            abort_unless($this->access->manages($actor, $business), 403);
            $exception = DB::table('entity_deny_exceptions')->where(['id' => $id, 'business_id' => $business])->lockForUpdate()->first();
            abort_if($exception === null, 404);
            $deny = $this->deny($business, $exception->deny_id);
            abort_unless($this->authorized($actor, $deny), 403);
            if (! $exception->active) {
                return;
            }
            DB::table('entity_deny_exceptions')->where('id', $id)->update([
                'active' => false, 'version' => (int) $exception->version + 1, 'updated_at' => now(),
            ]);
            AuthorizationVersion::bump($business);
            $this->audit->audit('authorization.deny_exception_removed', $id, $actor, [
                'business_id' => $business, 'deny_id' => $deny->id, 'reason' => $reason, 'before' => $exception,
            ]);
        }, attempts: 3);
    }

    private function finish(object $change, string $actor, string $status): array
    {
        DB::table('authorization_restriction_changes')->where('id', $change->id)->update(['status' => $status, 'updated_at' => now()]);
        $this->audit->audit('authorization.restriction_finished', $change->id, $actor, ['business_id' => $change->business_id, 'deny_id' => $change->deny_id, 'status' => $status]);

        return ['id' => $change->id, 'status' => $status];
    }

    /** Pending requests are visible only to their authorized requester or eligible stage reviewers. */
    public function pending(string $actor, string $business): array
    {
        $manager = $this->access->manages($actor, $business);
        $reviewAuthority = false;
        foreach (ApprovalPolicySources::RESTRICTION_OPERATIONS as $operation) {
            $reviewAuthority = $reviewAuthority || $this->access->restrictionReviewAuthority($actor, $business, $operation);
        }
        abort_unless($manager || $reviewAuthority, 403);
        $rows = DB::table('authorization_restriction_changes as change')
            ->join('entity_permission_denies as deny', 'deny.id', '=', 'change.deny_id')
            ->join('users as beneficiary', 'beneficiary.id', '=', 'change.user_id')
            ->join('users as requester', 'requester.id', '=', 'change.requester_id')
            ->where('change.business_id', $business)->whereColumn('deny.business_id', 'change.business_id')
            ->whereColumn('deny.user_id', 'change.user_id')
            ->where('change.status', 'pending')->orderBy('change.id')->get([
                'change.*', 'deny.action', 'beneficiary.code as user_code', 'requester.code as requester_code',
            ]);
        $kind = DB::table('business_identities')->where('id', $business)->value('kind');
        $labels = is_string($kind) ? PermissionCatalogue::labelsForKind($kind) : [];
        $result = [];
        foreach ($rows as $row) {
            $stages = ApprovalStages::decode($row->stages);
            $eligible = in_array($actor, $stages[(int) $row->stage]['reviewers'] ?? [], true)
                && $this->reviewer($actor, $row, $row->requester_id, $row->operation);
            if ($row->requester_id !== $actor && ! $eligible) {
                continue;
            }
            $votes = json_decode($row->votes, true, flags: JSON_THROW_ON_ERROR);
            $canDecide = $eligible && ($row->expires_at === null || now()->lt($row->expires_at))
                && ! in_array($actor, $votes[(int) $row->stage] ?? [], true);
            $result[] = [...(array) $row, 'stages' => $stages,
                'permission_labels' => (object) array_intersect_key($labels, [$row->action => true]),
                'payload' => json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR),
                'votes' => $votes, 'can_decide' => $canDecide];
        }

        return $result;
    }

    public function auditExpired(): void
    {
        DB::table('entity_permission_denies')->whereNotNull('expires_at')->where('expires_at', '<=', now())
            ->whereNull('expiry_audited_at')->orderBy('id')->chunkById(100, function ($rows): void {
                foreach ($rows as $row) {
                    DB::transaction(function () use ($row): void {
                        $this->lock($row->business_id);
                        $deny = DB::table('entity_permission_denies')->where('id', $row->id)->lockForUpdate()->first();
                        if ($deny === null || $deny->expiry_audited_at !== null || $deny->expires_at === null || now()->lt($deny->expires_at)) {
                            return;
                        }
                        DB::table('entity_permission_denies')->where('id', $deny->id)->update(['expiry_audited_at' => now()]);
                        AuthorizationVersion::bump($deny->business_id);
                        $this->audit->audit('authorization.deny_expired', $deny->id, $deny->created_by, ['business_id' => $deny->business_id, 'scheduled_expiry' => $deny->expires_at, 'system_event' => true]);
                    }, attempts: 3);
                }
            });
    }
}
