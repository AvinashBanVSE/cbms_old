<?php

declare(strict_types=1);

namespace App\Approval;

use App\Authorization\AuthorizationAudit;
use App\Authorization\AuthorizationVersion;
use App\Authorization\MainPortalAccess;
use App\Authorization\PermissionCatalogue;
use App\Domain\BusinessLifecycle;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class BusinessClosureApproval
{
    public function __construct(
        private readonly MainPortalAccess $access,
        private readonly BusinessLifecycle $lifecycle,
    ) {}

    public const TARGET_STATES = ['Pending Verification', 'Active', 'Suspended', 'Deactivated', 'Closed'];

    public const TRANSITION_REQUEST = 'transition';

    public const POLICY_REQUEST = 'policy_change';

    public const MANAGE = 'business_structure.closure_policy';

    public const EXECUTE = 'business_structure.lifecycle';

    public const REVIEW = 'business_structure.lifecycle_review';

    public function configuration(string $business, string $actor, string $state): array
    {
        abort_unless($this->access->allows($actor, self::MANAGE), 403);
        abort_unless(in_array($state, self::TARGET_STATES, true), 422);
        abort_unless(DB::table('business_identities')->where('id', $business)->whereIn('kind', BusinessLifecycle::KINDS)->exists(), 404);
        $policy = $this->policyQuery($business, $state)->first();
        $definition = $policy === null ? ['stages' => [], 'expiry' => null] : $this->definition($policy);

        return [
            'target_state' => $state, 'version' => (int) ($policy->version ?? 0),
            'stages' => $this->presentStages($definition['stages']), 'expiry_minutes' => $definition['expiry'],
        ];
    }

    public function configure(string $business, string $actor, array $input): array
    {
        return app(ApprovalPolicyChanges::class)->submitLifecyclePolicy($actor, $business, $input);
    }

    /** Normalize the exact proposal and bind it to current configuration and authority. */
    public function policyPlan(string $business, string $actor, array $input): array
    {
        app(ApprovalPolicyChanges::class)->lockCatalogue();
        abort_unless($this->access->allows($actor, self::MANAGE), 403);
        $this->business($business);
        $input = validator($input, [
            'target_state' => ['sometimes', 'required', Rule::in(self::TARGET_STATES)],
            'stages' => 'present|array|list|max:10',
            'stages.*' => 'required|array:reviewers,reviewer_roles,required',
            'stages.*.reviewers' => 'present|array|list|max:10',
            'stages.*.reviewers.*' => 'required|regex:/^[A-Z]{2}[0-9]{4}$/D',
            'stages.*.reviewer_roles' => 'sometimes|array|list|max:10',
            'stages.*.reviewer_roles.*' => 'required|uuid',
            'stages.*.required' => 'required|integer|min:1|max:10',
            'expiry_minutes' => 'nullable|integer|between:1,525600',
            'expected_version' => 'required|integer|min:0',
            'cancel_pending' => 'sometimes|boolean',
            'reason' => 'nullable|string|max:500',
            'risk_confirmed' => 'sometimes|boolean',
            'reviewers' => 'missing', 'independent_reviewers' => 'missing',
        ])->validate();
        $state = $input['target_state'] ?? 'Closed';
        abort_unless(in_array($state, self::TARGET_STATES, true), 422);
        $stages = [];
        $normalizedStages = [];
        foreach ($input['stages'] as $stage) {
            $codes = $stage['reviewers'];
            $reviewers = DB::table('users')->whereIn('code', $codes)->orderBy('id')->pluck('id')->all();
            if (count($reviewers) !== count($codes) || ! $this->reviewersCurrent($reviewers)) {
                throw ValidationException::withMessages(['stages' => 'Select distinct authorized Main Portal lifecycle reviewers.']);
            }
            $roles = $stage['reviewer_roles'] ?? [];
            sort($roles, SORT_STRING);
            sort($codes, SORT_STRING);
            $stages[] = ['reviewers' => $reviewers, 'reviewer_roles' => $roles, 'required' => (int) $stage['required']];
            $normalizedStages[] = ['reviewers' => $codes, 'reviewer_roles' => $roles, 'required' => (int) $stage['required']];
        }
        $definition = $this->definition((object) ['stages' => json_encode($stages, JSON_THROW_ON_ERROR),
            'expiry_minutes' => $input['expiry_minutes'] ?? null]);
        foreach ($this->resolveStages($definition) as $stage) {
            if (count(array_filter($stage['reviewers'], fn (string $user): bool => $this->access->allows($user, self::REVIEW))) < $stage['required']) {
                throw ValidationException::withMessages(['stages' => 'Every stage needs enough eligible lifecycle reviewers.']);
            }
        }
        $previous = $this->policyQuery($business, $state)->first();
        $version = (int) ($previous->version ?? 0);
        abort_if((int) $input['expected_version'] !== $version, 409, 'The policy version changed.');
        $old = $previous === null ? null : $this->definition($previous);
        $cancel = (bool) ($input['cancel_pending'] ?? false);
        $weakening = $old !== null && $old['stages'] !== []
            && ! ApprovalStages::unchangedOrShorter($old['stages'], $old['expiry'], $definition['stages'], $definition['expiry']);
        $risk = (bool) ($input['risk_confirmed'] ?? false);
        $reason = trim($input['reason'] ?? '');
        abort_if(($weakening || $cancel) && (! $risk || $reason === ''), 422,
            'Confirm the security impact, supply the current version and a reason.');
        $normalized = ['target_state' => $state, 'stages' => $normalizedStages, 'expiry_minutes' => $definition['expiry'],
            'expected_version' => $version, 'cancel_pending' => $cancel, 'risk_confirmed' => $risk, 'reason' => $reason];

        return ['business_id' => $business, 'input' => $normalized, 'definition' => $definition,
            'fingerprint' => hash('sha256', json_encode([$business, $state, $version, $old, RoleApprovers::fingerprint($definition['stages']), PermissionCatalogue::revision(),
                AuthorizationVersion::businessEpochs([$business]), AuthorizationVersion::accountEpochs([$actor]),
                ApprovalPolicySources::fingerprint($business, $actor, ApprovalPolicySources::POLICY_CHANGE)], JSON_THROW_ON_ERROR))];
    }

    /** The policy writer requires the independently configured management workflow, not transition votes. */
    public function executePolicy(string $actor, array $plan, ?string $approval): array
    {
        $business = $plan['business_id'];
        app(ApprovalPolicyChanges::class)->requireLifecyclePolicyExecution($actor, $plan, $approval);
        $input = $plan['input'];

        return $this->applyPolicy($business, $actor, $input['target_state'], $plan['definition'],
            $this->policyQuery($business, $input['target_state'])->first(), $input['cancel_pending'], $approval,
            $input['reason'], $input['risk_confirmed']);
    }

    /** Both authoring discovery and stage expansion use the installed portal's role jurisdiction. */
    private function reviewerRoleContext(): string
    {
        $portal = DB::table('portal_installation')->where(['id' => 1, 'stage' => 'ready'])->value('portal_id');
        abort_unless(is_string($portal), 409);

        return $portal;
    }

    private function resolveStages(array $definition): array
    {
        return RoleApprovers::expand($this->reviewerRoleContext(), self::TRANSITION_REQUEST, $definition['stages']);
    }

    public function reviewerRoles(string $business, string $actor, string $search): Paginator
    {
        abort_unless($this->access->allows($actor, self::MANAGE), 403);
        abort_unless(DB::table('business_identities')->where('id', $business)->whereIn('kind', BusinessLifecycle::KINDS)->exists(), 404);

        return RoleApprovers::candidates($this->reviewerRoleContext(), self::TRANSITION_REQUEST, $search,
            fn (string $user): bool => $this->access->allows($user, self::REVIEW));
    }

    /** Project user codes without changing persisted reviewer identities. */
    public function presentStages(array $stages): array
    {
        return array_map(fn (array $stage): array => [
            'reviewers' => DB::table('users')->whereIn('id', $stage['reviewers'])->orderBy('code')->pluck('code')->all(),
            'reviewer_roles' => $stage['reviewer_roles'] ?? [], 'required' => $stage['required'],
        ], $stages);
    }

    private function reviewersCurrent(array $reviewers): bool
    {
        foreach ($reviewers as $user) {
            if (! $this->access->allows($user, self::REVIEW)) {
                return false;
            }
        }

        return true;
    }

    /** Sole policy writer, called only after the configured management workflow is satisfied. */
    private function applyPolicy(string $business, string $actor, string $state, array $definition, ?object $previous, bool $cancel, ?string $approval, string $reason, bool $riskConfirmed): array
    {
        $query = $this->policyQuery($business, $state);
        $changed = $previous === null || $this->definition($previous) !== $definition;
        $version = $previous === null ? 1 : (int) $previous->version + (int) $changed;
        if ($changed) {
            $policy = ['stages' => json_encode($definition['stages'], JSON_THROW_ON_ERROR), 'expiry_minutes' => $definition['expiry'], 'version' => $version];
            if ($previous === null) {
                $query->insert(['business_id' => $business, 'target_state' => $state, ...$policy]);
            } else {
                $query->update($policy);
            }
        }
        $cancelled = 0;
        if ($cancel) {
            $pending = DB::table('business_closure_approvals')
                ->where(['business_id' => $business, 'status' => 'pending', 'command->state' => $state])
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()));
            foreach ($pending->lazyById(100) as $request) {
                $this->finish($request, $actor, 'cancelled', $state);
                $cancelled++;
            }
        }
        $this->record('business.closure_policy_changed', $business, $actor, [
            'business_id' => $business,
            'stages' => $definition['stages'], 'expiry_minutes' => $definition['expiry'],
            'cancelled_requests' => $cancelled, 'target_state' => $state, 'policy_version' => $version, 'reason' => $reason, 'risk_confirmed' => $riskConfirmed,
            ...($approval === null ? [] : ['approval_id' => $approval]),
        ]);

        return ['stage_count' => count($definition['stages']), ...($cancel ? ['cancelled_requests' => $cancelled] : [])];
    }

    private function finish(object $request, string $actor, string $status, string $state): void
    {
        DB::table('business_closure_approvals')->where('id', $request->id)->update(['status' => $status]);
        $this->record('business.closure_approval_finished', $request->id, $actor, [
            'business_id' => $request->business_id, 'status' => $status, 'requester_id' => $request->requester_id, 'target_state' => $state, 'request_kind' => self::TRANSITION_REQUEST,
            ...($status === 'cancelled' ? ['reason' => 'policy_changed'] : []),
        ]);
    }

    public function request(string $business, string $actor, array $command): array
    {
        return DB::transaction(function () use ($business, $actor, $command): array {
            app(ApprovalPolicyChanges::class)->lockCatalogue();
            abort_unless($this->access->allows($actor, self::EXECUTE), 403);
            abort_unless(trim($command['reason']) !== '', 422, 'A lifecycle change requires a reason.');
            $entity = $this->business($business);
            $operation = $command['operation_id'];
            abort_if(DB::table('approval_policy_changes')->where('id', $operation)->exists(), 409);
            $existing = DB::table('business_closure_approvals')->where('id', $operation)->first();
            if ($existing !== null) {
                abort_unless($existing->business_id === $business && $existing->requester_id === $actor
                    && json_decode($existing->command, true, flags: JSON_THROW_ON_ERROR) === $command, 409);
                if ($existing->status === 'approved') {
                    // An approval status is not proof of execution. Replay only a committed operation.
                    abort_unless(DB::table('business_lifecycle_operations')->where(['id' => $operation, 'business_id' => $business, 'actor_id' => $actor])->exists(), 409);

                    return $this->lifecycle->transition($business, $actor, $command);
                }
                abort_unless($existing->status === 'pending' && ($existing->expires_at === null || now()->lt($existing->expires_at))
                    && (int) $entity->lifecycle_version === $command['expected_version']
                    && $this->policyCurrent($business, $command['state'], $existing), 409);

                return ['status' => 'pending', 'approval_id' => $operation];
            }

            $state = $command['state'];
            // A completed operation is a replay, not a new transition requiring approval.
            if (DB::table('business_lifecycle_operations')->where('id', $operation)->exists()) {
                return $this->lifecycle->transition($business, $actor, $command);
            }
            $policy = $this->policyQuery($business, $state)->first();
            $definition = $policy === null ? null : $this->definition($policy);
            if ($definition === null || $definition['stages'] === []) {
                return $this->lifecycle->transition($business, $actor, $command);
            }

            abort_unless((int) $entity->lifecycle_version === $command['expected_version']
                && in_array($state, BusinessLifecycle::TRANSITIONS[$entity->operational_state] ?? [], true), 409);
            if ($state === 'Active' && $entity->operational_state === 'Pending Verification') {
                abort_unless((bool) ($command['verification_confirmed'] ?? false), 422, 'Confirm that business verification has been completed.');
            }
            $stages = ApprovalStages::freeze($this->resolveStages($definition), $actor, [], fn (string $user): bool => $this->access->allows($user, self::REVIEW), required: true);
            $expires = $definition['expiry'] === null ? null : now()->addMinutes($definition['expiry']);
            $this->insertRequest([
                'id' => $operation, 'business_id' => $business, 'requester_id' => $actor,
                'command' => json_encode($command, JSON_THROW_ON_ERROR),
                'stages' => json_encode($stages, JSON_THROW_ON_ERROR), 'stage' => 0, 'status' => 'pending', 'expires_at' => $expires, 'policy_version' => $policy->version,
            ], $policy);
            $this->record('business.closure_requested', $operation, $actor, [
                'business_id' => $business, 'expected_version' => $command['expected_version'], 'target_state' => $state, 'expires_at' => $expires?->toISOString(), 'policy_version' => $policy->version,
            ]);

            return ['status' => 'pending', 'approval_id' => $operation];
        }, attempts: 3);
    }

    /** The lifecycle writer must not depend on callers having used the request/decision API. */
    public function requireTransitionExecution(string $business, string $actor, array $command): void
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        abort_unless($this->access->allows($actor, self::EXECUTE), 403);
        $this->business($business);
        abort_if(DB::table('approval_policy_changes')->where('id', $command['operation_id'])->exists(), 409);
        $request = DB::table('business_closure_approvals')->where('id', $command['operation_id'])->lockForUpdate()->first();
        $policy = $this->policyQuery($business, $command['state'])->first();
        if ($request === null) {
            // Preserve the existing optional-policy behavior, but never bypass a configured quorum.
            abort_unless($policy === null || $this->definition($policy)['stages'] === [], 422, 'Independent lifecycle approval is required.');

            return;
        }
        abort_unless($request->business_id === $business
            && $request->requester_id === $actor && $request->status === 'pending'
            && json_decode($request->command, true, flags: JSON_THROW_ON_ERROR) === $command
            && ($request->expires_at === null || now()->lt($request->expires_at))
            && $this->policyCurrent($business, $command['state'], $request), 409);
        $stages = ApprovalStages::decode($request->stages);
        abort_unless((int) $request->stage === count($stages) && ApprovalStages::completedVotesCurrent(
            $stages, $this->votes($request->id), $this->authorizedReviewer($request->requester_id)), 409);
    }

    private function authorizedReviewer(string $requester): callable
    {
        return fn (string $user): bool => ApprovalStages::independent($user, $requester, []) && $this->access->allows($user, self::REVIEW);
    }

    private function votes(string $approval): array
    {
        $votes = [];
        foreach (DB::table('business_closure_votes')->where('approval_id', $approval)->orderBy('stage')->orderBy('reviewer_id')->get() as $row) {
            $votes[(int) $row->stage][] = $row->reviewer_id;
        }

        return $votes;
    }

    /** Shared inbox and target discovery visibility, limited to the current frozen stage. */
    public function visibleTransition(object $request, string $actor, bool $canReview, bool $canExecute): bool
    {
        if ($canExecute && $request->requester_id === $actor) {
            return true;
        }
        $stage = ApprovalStages::decode($request->stages)[(int) $request->stage] ?? null;

        return $canReview && $stage !== null && ($this->authorizedReviewer($request->requester_id))($actor)
            && in_array($actor, $stage['reviewers'], true);
    }

    /** Informational inbox state; the decision path still revalidates under transaction locks. */
    public function inboxCanDecide(object $request, string $actor, bool $canReview, int $lifecycleVersion): bool
    {
        if (! $this->visibleTransition($request, $actor, $canReview, false)
            || ($request->expires_at !== null && now()->gte($request->expires_at))) {
            return false;
        }
        $command = json_decode($request->command, true, flags: JSON_THROW_ON_ERROR);

        return $lifecycleVersion === $command['expected_version']
            && $this->policyCurrent($request->business_id, $command['state'], $request)
            && $this->access->allows($request->requester_id, self::EXECUTE)
            && ! DB::table('business_closure_votes')->where(['approval_id' => $request->id, 'stage' => $request->stage, 'reviewer_id' => $actor])->exists();
    }

    public function decide(string $business, string $approval, string $actor, string $decision): array
    {
        return DB::transaction(function () use ($business, $approval, $actor, $decision): array {
            abort_unless(in_array($decision, ['approve', 'reject', 'withdraw'], true), 422);
            // Keep the same lock ordering for shared policy changes and transitions.
            app(ApprovalPolicyChanges::class)->lockCatalogue();
            if (DB::table('approval_policy_changes')->where('id', $approval)->exists()) {
                return app(ApprovalPolicyChanges::class)->decideLifecyclePolicy($actor, $business, $approval, $decision);
            }
            $permission = $decision === 'withdraw' ? self::EXECUTE : self::REVIEW;
            abort_unless($this->access->allows($actor, $permission), 403);
            $entity = $this->business($business);
            $request = DB::table('business_closure_approvals')->where(['id' => $approval, 'business_id' => $business])->lockForUpdate()->first();
            abort_if($request === null, 404);
            abort_unless($request->status === 'pending', 409);
            $stages = ApprovalStages::decode($request->stages);
            $index = (int) $request->stage;
            abort_unless($decision === 'withdraw' ? $actor === $request->requester_id :
                $this->visibleTransition($request, $actor, true, false), 403);
            $command = json_decode($request->command, true, flags: JSON_THROW_ON_ERROR);
            $status = match (true) {
                $request->expires_at !== null && now()->gte($request->expires_at) => 'expired',
                (int) $entity->lifecycle_version !== $command['expected_version'] || ! $this->policyCurrent($business, $command['state'], $request) => 'stale',
                ! $this->access->allows($request->requester_id, self::EXECUTE) => 'stale',
                $decision === 'reject' => 'rejected',
                $decision === 'withdraw' => 'withdrawn',
                default => 'approved',
            };
            $result = [];
            if ($status === 'approved') {
                $authorized = $this->authorizedReviewer($request->requester_id);
                $votes = $this->votes($approval);
                if (! ApprovalStages::recordedVotesCurrent($stages, $votes, $index, $authorized)) {
                    $this->finish($request, $actor, 'stale', $command['state']);

                    return ['status' => 'stale'];
                }
                foreach ($stages as $stage) {
                    if (count(array_filter($stage['reviewers'], $authorized)) < $stage['required']) {
                        $this->finish($request, $actor, 'stale', $command['state']);

                        return ['status' => 'stale'];
                    }
                }
                abort_if(in_array($actor, $votes[$index] ?? [], true), 409);
                DB::table('business_closure_votes')->insert(['approval_id' => $approval, 'stage' => $index, 'reviewer_id' => $actor]);
                $this->record('business.closure_vote_recorded', $approval, $actor, ['business_id' => $business, 'stage' => $index]);
                $votes[$index][] = $actor;
                if (count($votes[$index]) < $stages[$index]['required']) {
                    return ['status' => 'pending'];
                }
                DB::table('business_closure_approvals')->where('id', $approval)->update(['stage' => $index + 1]);
                if ($index + 1 < count($stages)) {
                    return ['status' => 'pending'];
                }
                $result = $this->lifecycle->transition($business, $request->requester_id, $command);
            }
            $this->finish($request, $actor, $status, $command['state']);

            return ['status' => $status, ...$result];
        }, attempts: 3);
    }

    private function policyQuery(string $business, string $state): Builder
    {
        return DB::table('business_transition_policies')->where(['business_id' => $business, 'target_state' => $state]);
    }

    /** Empty stages explicitly disable approval; malformed definitions fail closed. */
    private function definition(object $policy): array
    {
        $stages = ApprovalStages::decodePolicy($policy->stages);
        $expiry = $policy->expiry_minutes === null ? null : (int) $policy->expiry_minutes;
        if (count($stages) > 10 || ($expiry !== null && ($expiry < 1 || $expiry > 525600))) {
            throw ValidationException::withMessages(['approval' => 'The stored lifecycle approval policy is invalid.']);
        }

        return ['stages' => $stages, 'expiry' => $expiry];
    }

    /** Use the same request envelope as the other approval workflows. */
    private function requestFingerprint(object $request, object $policy): string
    {
        $context = hash('sha256', json_encode([
            (int) $policy->version, $this->definition($policy), RoleApprovers::fingerprint($this->definition($policy)['stages']),
            PermissionCatalogue::revision(), AuthorizationVersion::businessEpochs([$request->business_id]),
            AuthorizationVersion::accountEpochs([$request->requester_id]),
        ], JSON_THROW_ON_ERROR));

        return ApprovalStages::requestFingerprint(
            [$request->id, $request->business_id, self::TRANSITION_REQUEST, $request->requester_id, (int) $request->policy_version],
            json_decode($request->command, true, flags: JSON_THROW_ON_ERROR),
            ApprovalStages::decode($request->stages),
            $request->expires_at, $context,
        );
    }

    private function insertRequest(array $row, object $policy): void
    {
        $row['fingerprint'] = $this->requestFingerprint((object) $row, $policy);
        DB::table('business_closure_approvals')->insert($row);
    }

    private function policyCurrent(string $business, string $state, object $request): bool
    {
        $policy = $this->policyQuery($business, $state)->first();
        if ($policy === null || (int) $policy->version !== (int) $request->policy_version) {
            return false;
        }

        return is_string($request->fingerprint)
            && hash_equals($request->fingerprint, $this->requestFingerprint($request, $policy));
    }

    private function business(string $business): object
    {
        $entity = DB::table('business_identities')->where('id', $business)
            ->whereIn('kind', BusinessLifecycle::KINDS)->lockForUpdate()->first();
        abort_if($entity === null, 404);

        return $entity;
    }

    private function record(string $action, string $subject, string $actor, array $details): void
    {
        app(AuthorizationAudit::class)->audit($action, $subject, $actor, $details);
    }
}
