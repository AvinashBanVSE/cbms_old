<?php

declare(strict_types=1);

namespace App\Authorization;

use App\Approval\ApprovalPolicySources;
use App\Approval\ApprovalStages;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** D2/D3: explicit scope profiles; expansion is frozen and independently approved. */
final class ScopeAdministration
{
    private const MANAGE = 'authorization_scope.manage';

    private const APPROVE = EntityRoleAccess::SCOPE_REVIEW_PERMISSION;

    private const FUTURE = 'authorization_scope.future';

    public function __construct(private readonly AuthorizationAudit $audit) {}

    public function anchor(string $user): string
    {
        abort_unless(Str::isUuid($user) && DB::table('users')->where('id', $user)->exists(), 404);
        abort_unless(AuthorizationBoundary::hasUnambiguousAccount($user), 403, 'Ambiguous account context.');
        $customer = DB::table('customer_accounts as account')->join('customer_tenants as tenant', 'tenant.id', '=', 'account.tenant_id')
            ->where('account.user_id', $user)->value('tenant.organization_id');
        $provider = DB::table('provider_accounts')->where('user_id', $user)->value('provider_id');
        $anchor = $customer ?? $provider ?? DB::table('portal_installation')->where(['id' => 1, 'stage' => 'ready'])->value('portal_id');
        abort_if($anchor === null, 404);

        return (string) $anchor;
    }

    private function structuralTargets(string $anchor): Builder
    {
        return DB::table('business_identities as entity')->where(function (Builder $structure) use ($anchor): void {
            $structure->where('entity.id', $anchor)->orWhere(function (Builder $child) use ($anchor): void {
                $child->where('entity.parent_id', $anchor)->whereIn('entity.kind', ['Distributor', 'Shop'])
                    ->whereExists(fn (Builder $organization) => $organization->selectRaw('1')->from('business_identities as scope_anchor')
                        ->whereColumn('scope_anchor.id', 'entity.parent_id')->where('scope_anchor.kind', 'Organization'));
            });
        });
    }

    /** Administrative target jurisdiction, independent of current account state or assigned scope. */
    public function accountContextContains(string $user, string $business): bool
    {
        try {
            return $this->structuralTargets($this->anchor($user))->where('entity.id', $business)->exists();
        } catch (HttpExceptionInterface $exception) {
            if (! in_array($exception->getStatusCode(), [403, 404], true)) {
                throw $exception;
            }

            return false;
        }
    }

    private function eligibleTargets(string $user, string $anchor): Builder
    {
        return AuthorizationBoundary::membership($this->structuralTargets($anchor)->crossJoin('users as principal')
            ->where('principal.id', $user), 'entity', 'principal.id');
    }

    private function has(string $actor, string $anchor, string $permission): bool
    {
        if ($permission === self::APPROVE) {
            return app(EntityRoleAccess::class)->scopeReviewAuthority($actor, $anchor);
        }

        return app(MainPortalAccess::class)->allows($actor, $permission)
            || app(EntityRoleAccess::class)->allows($actor, $anchor, $permission);
    }

    private function state(string $user): array
    {
        $profile = DB::table('authorization_scope_profiles')->where('user_id', $user)->first();

        return [
            'selector' => $profile?->selector ?? 'selected',
            'version' => (int) ($profile?->version ?? 0),
            'anchor_id' => $profile?->anchor_id ?? $this->anchor($user),
            'targets' => AssignedScope::explicitTargets($user),
            'kinds' => DB::table('authorization_scope_kinds')->where('user_id', $user)->orderBy('entity_kind')->pluck('entity_kind')->all(),
            'exclusions' => DB::table('authorization_scope_exclusions')->where('user_id', $user)->orderBy('business_id')->pluck('business_id')->all(),
        ];
    }

    /** Existing profile plus every proposed target must be inside the administrator's jurisdiction. */
    private function permitted(string $actor, string $user, string $anchor, array $before, array $after, string $permission): bool
    {
        if (! $this->has($actor, $anchor, $permission)) {
            return false;
        }
        $future = $before['selector'] === 'future' || $after['selector'] === 'future';
        if ($future && ! $this->has($actor, $anchor, self::FUTURE)) {
            return false;
        }
        // Main Portal governance concerns administration, not unrestricted access to target data.
        if (app(MainPortalAccess::class)->allows($actor, $permission)
            && (! $future || app(MainPortalAccess::class)->allows($actor, self::FUTURE))) {
            return true;
        }
        $targets = [...$before['targets'], ...$after['targets'], ...$before['exclusions'], ...$after['exclusions']];
        // Dynamic scope must not silently cover a currently eligible entity outside the
        // assigner's live membership/scope. Future eligibility is still evaluated on access.
        foreach ([$before, $after] as $profile) {
            if ($profile['selector'] === 'future') {
                array_push($targets, ...$this->eligibleTargets($user, $anchor)
                    ->whereIn('entity.kind', $profile['kinds'])->whereNotIn('entity.id', $profile['exclusions'])->pluck('entity.id')->all());
            }
        }
        foreach (array_unique($targets) as $target) {
            if (! AuthorizationBoundary::allows($actor, $target)) {
                return false;
            }
        }
        if ($future) {
            $authority = $this->state($actor);
            if ($authority['selector'] !== 'future' || $authority['anchor_id'] !== $anchor
                || array_diff([...$before['kinds'], ...$after['kinds']], $authority['kinds']) !== []
                || array_diff($authority['exclusions'], $after['exclusions']) !== []) {
                return false;
            }
        }

        return true;
    }

    /** Exact account-anchor discovery for the existing scope administration and review paths. */
    public function anchors(string $actor, string $search): mixed
    {
        $global = app(MainPortalAccess::class)->allows($actor, self::MANAGE) || app(MainPortalAccess::class)->allows($actor, self::APPROVE);

        return DB::table('business_identities')->whereIn('kind', ['Main Portal', 'Sub-Portal', 'Organization'])
            ->when(! $global, fn (Builder $query) => $query->whereIn('id', EffectiveGrants::for($actor, null)
                ->whereIn('grant.action', [self::MANAGE, self::APPROVE])->select('grant.business_id')))
            ->when($search !== '', fn (Builder $query) => $query->whereRaw('LOWER(professional_name) LIKE ?', ['%'.mb_strtolower($search).'%']))
            ->orderBy('professional_name')->orderBy('id')->simplePaginate(25, ['id', 'kind', 'professional_name']);
    }

    public function show(string $actor, string $user): array
    {
        $anchor = $this->anchor($user);
        $state = $this->state($user);
        abort_unless($this->permitted($actor, $user, $anchor, $state, $state, self::MANAGE), 403);
        $targets = $this->eligibleTargets($user, $anchor)->orderBy('entity.professional_name')->orderBy('entity.id')
            ->get(['entity.id', 'entity.kind', 'entity.professional_name']);
        if (! app(MainPortalAccess::class)->allows($actor, self::MANAGE)) {
            $targets = $targets->filter(fn (object $entity): bool => AuthorizationBoundary::allows($actor, $entity->id))->values();
        }

        return ['profile' => $state, 'eligible_entities' => $targets, 'can_assign_future' => DB::table('business_identities')->where(['id' => $anchor, 'kind' => 'Organization'])->exists() && $this->has($actor, $anchor, self::FUTURE)];
    }

    private function normalize(string $user, string $anchor, array $data): array
    {
        $this->requireReason($data['reason'] ?? '');
        $selector = $data['selector'];
        abort_unless(in_array($selector, AssignedScope::SELECTORS, true), 422);
        $eligible = $this->eligibleTargets($user, $anchor)->orderBy('entity.id')->pluck('entity.id')->all();
        $structural = $this->structuralTargets($anchor)->pluck('entity.id')->all();
        $targets = array_values(array_unique($data['targets'] ?? []));
        $exclusions = array_values(array_unique($data['exclusions'] ?? []));
        $kinds = array_values(array_unique($data['kinds'] ?? []));
        abort_if(array_diff($exclusions, $structural) !== [], 422, 'Exclusions must belong to the account anchor.');
        if ($selector === 'self') {
            abort_if($targets !== [] || $kinds !== [], 422);
            $targets = [$anchor];
        } elseif ($selector === 'snapshot') {
            abort_if($targets !== [] || $kinds !== [], 422);
            $targets = $eligible; // Frozen now, never recomputed into a larger snapshot at approval.
        } elseif ($selector === 'future') {
            abort_if($targets !== [] || $kinds === [] || array_diff($kinds, AuthorizationBoundary::CUSTOMER_KINDS) !== [], 422);
            abort_unless(DB::table('business_identities')->where(['id' => $anchor, 'kind' => 'Organization'])->exists(), 422, 'Future scope requires the customer Organization anchor.');
        } else {
            abort_if($kinds !== [], 422);
        }
        abort_if(array_diff($targets, $eligible) !== [], 422, 'Select only currently eligible associated entities.');
        sort($targets);
        sort($exclusions);
        sort($kinds);

        return ['selector' => $selector, 'anchor_id' => $anchor, 'targets' => $targets, 'kinds' => $kinds,
            'exclusions' => $exclusions, 'version' => (int) $data['expected_version'], 'reason' => $data['reason']];
    }

    private function lock(string $anchor, string $user): void
    {
        AuthorizationBoundary::lockAuthorityInputs();
        // Scope can activate retained authority in any structural child, not only its anchor.
        // Use the same deterministic order as parent/child role and direct-grant writers.
        $locked = $this->structuralTargets($anchor)->orderBy('entity.id')->lockForUpdate()->pluck('entity.id');
        abort_unless($locked->contains($anchor), 404);
        abort_if(DB::table('users')->where('id', $user)->lockForUpdate()->first() === null, 404);
        foreach (['customer_accounts', 'provider_accounts'] as $table) {
            DB::table($table)->where('user_id', $user)->lockForUpdate()->first(['user_id']);
        }
        abort_unless($this->anchor($user) === $anchor, 409, 'Account context changed.');
    }

    private function requestFingerprint(object $request): string
    {
        return ApprovalStages::requestFingerprint(
            [$request->id, ApprovalPolicySources::SCOPE, $request->user_id, $request->anchor_id, $request->requester_id],
            json_decode($request->payload, true, flags: JSON_THROW_ON_ERROR),
            ApprovalStages::decode($request->stages), $request->expires_at,
            $this->fingerprint($request->user_id, $request->anchor_id, $request->requester_id),
        );
    }

    private function fingerprint(string $user, string $anchor, string $actor): string
    {
        $state = [
            $this->state($user), $this->state($actor), PermissionCatalogue::revision(),
            $this->eligibleTargets($user, $anchor)->orderBy('entity.id')->pluck('entity.id')->all(),
            $this->structuralTargets($anchor)
                ->leftJoin('entity_authorization_versions as authority_version', 'authority_version.business_id', '=', 'entity.id')
                ->orderBy('entity.id')->get(['entity.id', 'entity.lifecycle_version', 'authority_version.version'])->all(),
            AuthorizationVersion::accountEpochs([$user, $actor]),
            ApprovalPolicySources::fingerprint($anchor, $actor, ApprovalPolicySources::SCOPE)];

        return hash('sha256', json_encode($state, JSON_THROW_ON_ERROR));
    }

    public function request(string $actor, string $user, array $data): array
    {
        $anchor = $this->anchor($user);

        return DB::transaction(function () use ($actor, $user, $anchor, $data): array {
            $this->lock($anchor, $user);
            $before = $this->state($user);
            $payload = $this->normalize($user, $anchor, $data);
            abort_unless($before['version'] === $payload['version'], 409, 'Reload the scope profile.');
            abort_unless($this->permitted($actor, $user, $anchor, $before, $payload, self::MANAGE), 403);
            $this->protectFinalAdministrator($user, $anchor, $payload);
            $policy = ApprovalPolicySources::resolve($anchor, ApprovalPolicySources::SCOPE, $actor);
            $stages = $policy['stages'];
            $stages = ApprovalStages::freeze($stages, $actor, [$user], fn (string $reviewer): bool => $this->permitted($reviewer, $user, $anchor, $before, $payload, self::APPROVE));
            if ($stages === []) {
                $this->apply($actor, $user, $anchor, $before, $payload);

                return ['status' => 'executed'];
            }
            $id = (string) Str::uuid7();
            $row = [
                'id' => $id, 'user_id' => $user, 'anchor_id' => $anchor, 'requester_id' => $actor,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'stages' => json_encode($stages, JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'expires_at' => $policy['expiry_minutes'] === null ? null : now()->addMinutes((int) $policy['expiry_minutes']),
            ];
            $row['fingerprint'] = $this->requestFingerprint((object) $row);
            DB::table('authorization_scope_changes')->insert($row);
            foreach ($stages as $index => $stage) {
                foreach (array_unique($stage['reviewers']) as $reviewer) {
                    DB::table('authorization_scope_reviewers')->insert(['change_id' => $id, 'user_id' => $reviewer, 'stage' => $index]);
                }
            }
            $this->audit->audit('authorization_scope.requested', $id, $actor, ['user_id' => $user, 'anchor_id' => $anchor, 'before' => $before, 'proposed' => $payload]);

            return ['id' => $id, 'status' => 'pending'];
        }, attempts: 3);
    }

    public function pending(string $actor, string $anchor): mixed
    {
        abort_unless($this->has($actor, $anchor, self::MANAGE) || $this->has($actor, $anchor, self::APPROVE), 403);
        $page = DB::table('authorization_scope_changes as change')->join('users as beneficiary', 'beneficiary.id', '=', 'change.user_id')
            ->join('users as requester', 'requester.id', '=', 'change.requester_id')
            ->where(['change.anchor_id' => $anchor, 'change.status' => 'pending'])
            ->where(function (Builder $visibility) use ($actor): void {
                $visibility->where('change.requester_id', $actor)->orWhereExists(fn (Builder $reviewer) => $reviewer->selectRaw('1')->from('authorization_scope_reviewers as reviewer')->whereColumn('reviewer.change_id', 'change.id')->whereColumn('reviewer.stage', 'change.stage')->where('reviewer.user_id', $actor));
            })->orderBy('change.id')
            ->simplePaginate(30, ['change.id', 'change.user_id', 'change.requester_id', 'change.payload', 'change.stage', 'change.stages', 'change.expires_at', 'beneficiary.code as user_code', 'requester.code as requester_code']);
        $page->setCollection($page->getCollection()->filter(fn (object $row): bool => $row->requester_id === $actor
            || $this->permitted($actor, $row->user_id, $anchor, $this->state($row->user_id), json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR), self::APPROVE))->values());

        return $page->through(function (object $row) use ($actor, $anchor): array {
            $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            $stages = ApprovalStages::decode($row->stages);
            $canDecide = ApprovalStages::independent($actor, $row->requester_id, [$row->user_id])
                && in_array($actor, $stages[$row->stage]['reviewers'] ?? [], true)
                && $this->permitted($actor, $row->user_id, $anchor, $this->state($row->user_id), $payload, self::APPROVE)
                && ($row->expires_at === null || now()->lt($row->expires_at))
                && ! DB::table('authorization_scope_votes')->where(['change_id' => $row->id, 'stage' => $row->stage, 'user_id' => $actor])->exists();

            return ['id' => $row->id, 'user_code' => $row->user_code, 'requester_code' => $row->requester_code,
                'payload' => $payload, 'stage' => (int) $row->stage, 'stage_count' => count($stages), 'can_decide' => $canDecide, 'expires_at' => $row->expires_at];
        });
    }

    public function decide(string $actor, string $anchor, string $id, string $decision): array
    {
        $initial = DB::table('authorization_scope_changes')->where(['id' => $id, 'anchor_id' => $anchor])->first();
        abort_if($initial === null, 404);

        return DB::transaction(function () use ($actor, $anchor, $id, $decision, $initial): array {
            $this->lock($anchor, $initial->user_id);
            $request = DB::table('authorization_scope_changes')->where(['id' => $id, 'anchor_id' => $anchor])->lockForUpdate()->first();
            abort_unless($request !== null && $request->status === 'pending', 409);
            $payload = json_decode($request->payload, true, flags: JSON_THROW_ON_ERROR);
            $stages = ApprovalStages::decode($request->stages);
            $before = $this->state($request->user_id);
            $eligibleReviewer = fn (string $reviewer): bool => ApprovalStages::independent($reviewer, $request->requester_id, [$request->user_id])
                && $this->permitted($reviewer, $request->user_id, $anchor, $before, $payload, self::APPROVE);
            abort_unless(in_array($actor, $stages[$request->stage]['reviewers'] ?? [], true) && $eligibleReviewer($actor), 403);
            if ($request->expires_at !== null && now()->gte($request->expires_at)) {
                return $this->finish($id, $actor, 'expired');
            }
            if (! hash_equals($request->fingerprint, $this->requestFingerprint($request))
                || ! $this->permitted($request->requester_id, $request->user_id, $anchor, $before, $payload, self::MANAGE)) {
                return $this->finish($id, $actor, 'invalidated');
            }
            if ($decision === 'reject') {
                return $this->finish($id, $actor, 'rejected');
            }
            abort_unless($decision === 'approve', 422);
            $vote = ['change_id' => $id, 'stage' => $request->stage, 'user_id' => $actor];
            abort_if(DB::table('authorization_scope_votes')->where($vote)->exists(), 409);
            DB::table('authorization_scope_votes')->insert($vote);
            $this->audit->audit('authorization_scope.voted', $id, $actor, ['stage' => $request->stage]);
            $votes = [];
            foreach (DB::table('authorization_scope_votes')->where('change_id', $id)->get(['stage', 'user_id']) as $recorded) {
                $votes[(int) $recorded->stage][] = $recorded->user_id;
            }
            $index = (int) $request->stage;
            if (! ApprovalStages::recordedVotesCurrent($stages, $votes, $index, $eligibleReviewer)) {
                return $this->finish($id, $actor, 'invalidated');
            }
            if (ApprovalStages::eligibleVoteCount($votes[$index], $stages[$index]['reviewers'], $eligibleReviewer) < $stages[$index]['required']) {
                return ['status' => 'pending', 'stage' => $index];
            }
            if (isset($stages[$request->stage + 1])) {
                DB::table('authorization_scope_changes')->where('id', $id)->increment('stage');

                return ['status' => 'pending', 'stage' => $request->stage + 1];
            }
            $this->protectFinalAdministrator($request->user_id, $anchor, $payload);
            $this->apply($request->requester_id, $request->user_id, $anchor, $before, $payload);

            return $this->finish($id, $actor, 'approved');
        }, attempts: 3);
    }

    private function finish(string $id, string $actor, string $status): array
    {
        DB::table('authorization_scope_changes')->where('id', $id)->update(['status' => $status]);
        $this->audit->audit('authorization_scope.finished', $id, $actor, ['status' => $status]);

        return ['status' => $status];
    }

    private function protectFinalAdministrator(string $user, string $anchor, array $payload): void
    {
        if (! DB::table('business_identities')->where(['id' => $anchor, 'kind' => 'Main Portal'])->exists()
            || ! app(MainPortalAccess::class)->allows($user, MainPortalAccess::ADMINISTRATION_PERMISSION)
            || (in_array($anchor, $payload['targets'], true) && ! in_array($anchor, $payload['exclusions'], true))) {
            return;
        }
        app(MainPortalAccess::class)->requireAdministrativePath($user);
    }

    private function apply(string $actor, string $user, string $anchor, array $before, array $payload): void
    {
        // The caller holds the anchor row lock, shared with role and deny writers.
        $portal = app(MainPortalAccess::class);
        $preserveAdministration = DB::table('portal_installation')->where(['id' => 1, 'stage' => 'ready', 'portal_id' => $anchor])->exists()
            && $portal->hasAdministrativeOrRecoveryPath();
        $scopeTable = DB::table('customer_accounts')->where('user_id', $user)->exists() ? 'customer_business_scopes' : 'entity_user_scopes';
        DB::table('customer_business_scopes')->where('user_id', $user)->delete();
        DB::table('entity_user_scopes')->where('user_id', $user)->delete();
        $binding = ['user_id' => $user];
        DB::table('authorization_scope_profiles')->upsert([[
            ...$binding, 'anchor_id' => $anchor, 'selector' => $payload['selector'], 'version' => $before['version'] + 1,
            'assigned_by' => $actor, 'created_at' => now(), 'updated_at' => now(),
        ]], ['user_id'], ['anchor_id', 'selector', 'version', 'assigned_by', 'updated_at']);
        DB::table('authorization_scope_kinds')->where($binding)->delete();
        DB::table('authorization_scope_exclusions')->where($binding)->delete();
        foreach ($payload['targets'] as $target) {
            DB::table($scopeTable)->insert([...$binding, 'business_id' => $target]);
        }
        foreach ($payload['kinds'] as $kind) {
            DB::table('authorization_scope_kinds')->insert([...$binding, 'entity_kind' => $kind]);
        }
        foreach ($payload['exclusions'] as $excluded) {
            DB::table('authorization_scope_exclusions')->insert([...$binding, 'business_id' => $excluded]);
        }
        // Validate the actual resulting administrative or console-recovery path, not only proposed target IDs.
        if ($preserveAdministration) {
            $portal->requireAdministrativePath();
        }
        $affected = array_unique([$anchor, ...$before['targets'], ...$payload['targets'], ...$before['exclusions'], ...$payload['exclusions'], ...$this->structuralTargets($anchor)->pluck('entity.id')->all()]);
        sort($affected);
        foreach ($affected as $business) {
            AuthorizationVersion::bump($business);
        }
        $this->audit->audit('authorization_scope.changed', $user, $actor, ['anchor_id' => $anchor, 'before' => $before, 'after' => $payload]);
    }

    private function requireReason(string $reason): void
    {
        abort_if(trim($reason) === '' || mb_strlen($reason) > 1000, 422, 'A reason is required.');
    }

    /** An explicit restriction may take effect immediately; restoring it uses the approval path. */
    public function exclude(string $actor, string $user, string $business, int $version, string $reason): array
    {
        $this->requireReason($reason);
        $anchor = $this->anchor($user);

        return DB::transaction(function () use ($actor, $user, $business, $version, $reason, $anchor): array {
            $this->lock($anchor, $user);
            $before = $this->state($user);
            abort_unless($before['version'] === $version, 409);
            abort_unless($this->structuralTargets($anchor)->where('entity.id', $business)->exists(), 422);
            $after = [...$before, 'exclusions' => array_values(array_unique([...$before['exclusions'], $business])), 'reason' => $reason];
            abort_unless($this->permitted($actor, $user, $anchor, $before, $after, self::MANAGE), 403);
            $this->protectFinalAdministrator($user, $anchor, $after);
            $this->apply($actor, $user, $anchor, $before, $after);

            return ['version' => $version + 1, 'excluded' => true];
        }, attempts: 3);
    }
}
