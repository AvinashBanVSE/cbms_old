<?php

declare(strict_types=1);

namespace App\Authorization;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Authoritative action-level policy evaluator. Query access uses the same EffectiveGrants query. */
final class AuthorizationEvaluator
{
    /**
     * Re-read current authority on every decision. A per-entity version alone cannot establish
     * that a parent lifecycle, account, association, scope or time-bound restriction is unchanged.
     * Decision caching is intentionally not an enforcement feature until all invalidation
     * dependencies are proven (D2 and plan §8).
     */
    public function decide(string $user, string $businessId): AuthorizationDecision
    {
        return $this->compute($user, $businessId);
    }

    /**
     * The existing mapping catalogue is a distinct, read-only purpose. A common owner or an
     * active mapping is never a grant. Bind the actor, acting entity and exact persisted record
     * before exposing the governed catalogue; this cannot authorize executing a listed verb.
     *
     * @return array{mapping_type: string, mapping: array}|null
     */
    public function mappingCatalogue(string $user, string $business, string $mapping): ?array
    {
        if (! Str::isUuid($user) || ! Str::isUuid($business) || ! Str::isUuid($mapping)) {
            return null;
        }

        $type = TrustedMappingContext::activeType($mapping, $business);
        if ($type === null || ! $this->decide($user, $business)->allows('mapping.history.view', $mapping)
            || EffectiveClearance::resolve($user, $business) === null) {
            return null;
        }

        $policy = app(ContextualAuthorization::class)->mappingType($type);
        if ($policy === null) {
            return null;
        }

        return ['mapping_type' => $type, 'mapping' => $policy->catalogue()];
    }

    private function compute(string $user, string $businessId): AuthorizationDecision
    {
        $business = Str::isUuid($businessId)
            ? DB::table('business_identities')->where('id', $businessId)->first(['id', 'kind'])
            : null;

        // Unknown input denies (§6).
        if ($business === null) {
            return new AuthorizationDecision(
                userId: $user,
                businessId: $businessId,
                kind: 'Unknown',
                allowed: [],
                denied: [],
                denyReasons: [],
                source: 'unknown_business',
                catalogueVersion: PermissionCatalogue::revision(),
            );
        }

        $kind = (string) $business->kind;

        // The same qualified boundary predicate also gates every row in EffectiveGrants.
        // This explicit check preserves the reason for an ineligible context in the decision.
        $eligibility = app(EntityRoleAccess::class);
        if (! $eligibility->eligible($user, $businessId)) {
            return new AuthorizationDecision(
                userId: $user,
                businessId: $businessId,
                kind: $kind,
                allowed: [],
                denied: [],
                denyReasons: [],
                precedence: [],
                source: 'ineligible_context',
                catalogueVersion: PermissionCatalogue::revision(),
            );
        }

        $version = PermissionCatalogue::revision();

        // Resolve grants through the single effective-grants resolver: every legitimate source for
        // this entity (portal, provider, direct, entity role grants), bound to
        // the active catalogue and overlaid with explicit prohibitions. This is what makes the
        // evaluator authoritative across all entity kinds — it no longer reads only one slice of
        // the grant sources. Prohibitions and carve-outs are already applied inside the resolver,
        // so an action that survives here is both granted and not prohibited.
        $grants = EffectiveGrants::forPrincipals($user, $businessId, evidence: true)
            ->orderBy('grant.action')->orderBy('grant.source')->orderBy('grant.role_id')->get();
        $granted = $grants->filter(fn (object $row): bool => $row->blocked === null)
            ->pluck('action')->unique()->values()->all();
        $provenance = $grants->groupBy('action')->map(fn ($rows): array => $rows->map(
            fn (object $row): array => ['source' => $row->source, 'role_id' => $row->role_id, 'effective' => $row->blocked === null],
        )->values()->all())->all();

        // Applicable actions the resolver did NOT grant are the prohibitions/bounds. A denied action
        // was suppressed by an explicit deny (carve-outs already re-granted what they waive), so the
        // deny reason is surfaced for it; anything else is simply not granted (default denial).
        $denyReasons = DB::table('entity_permission_denies as deny')
            ->join('permission_definitions as definition', 'definition.code', '=', 'deny.action')
            ->joinSub(PermissionCatalogue::registeredApplicability(), 'applicability', 'applicability.permission_id', '=', 'definition.id')
            ->join('business_identities as business', 'business.id', '=', 'deny.business_id')
            ->where('deny.business_id', $businessId)->where('deny.user_id', $user)
            ->whereColumn('applicability.entity_kind', 'business.kind')
            ->where('definition.active', true)
            ->where(fn ($query) => $query->whereNull('deny.expires_at')->orWhere('deny.expires_at', '>', now()))
            ->whereNotIn('deny.action', $granted)
            ->pluck('deny.reason', 'deny.action')->all();

        $precedence = $this->precedence($kind, $granted, $denyReasons);

        return new AuthorizationDecision(
            userId: $user,
            businessId: $businessId,
            kind: $kind,
            allowed: $precedence['allowed'],
            denied: $precedence['denied'],
            denyReasons: $denyReasons,
            precedence: $precedence['tiers'],
            source: 'central_evaluator',
            catalogueVersion: $version,
            grantSources: $provenance,
            authorityVersion: $this->versionKey($businessId),
        );
    }

    /**
     * The §6 precedence chain, made visible per action (plan §89: effective-access explanation
     * and override-source display). Each applicable action resolves to exactly one tier and records
     * WHY: `allowed` (granted and not denied), `prohibited` (explicit deny with its reason), or
     * `bound` (applicable but not granted = default denial). A caller can display the effective
     * access and its override source instead of only an allow/deny bit.
     *
     * @param  list<string>  $granted
     * @param  array<string, string>  $denyReasons
     * @return array{allowed: list<string>, denied: list<string>, tiers: array<string, array<string, string|null>>}
     */
    private function precedence(string $kind, array $granted, array $denyReasons): array
    {
        $allowed = [];
        $denied = [];
        $tiers = [];
        foreach (PermissionCatalogue::actions($kind) as $action) {
            // A deny on a non-granted action is still surfaced as prohibited evidence (§6).
            $tier = in_array($action, $granted, true) ? 'allowed' : (isset($denyReasons[$action]) ? 'prohibited' : 'bound');
            $tiers[$action] = ['tier' => $tier, 'reason' => $denyReasons[$action] ?? null];
            if ($tier === 'allowed') {
                $allowed[] = $action;
            } elseif ($tier === 'prohibited') {
                $denied[] = $action;
            }
        }

        return ['allowed' => $allowed, 'denied' => $denied, 'tiers' => $tiers];
    }

    /** Version evidence for diagnostics, not a cached authorization decision or revocation guarantee. */
    public function versionKey(string $businessId): string
    {
        $catalogue = PermissionCatalogue::revision();
        $entity = (int) (DB::table('entity_authorization_versions')->where('business_id', $businessId)->value('version') ?? 0);

        return "catalogue={$catalogue};entity={$entity}";
    }
}
