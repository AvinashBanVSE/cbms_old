<?php

declare(strict_types=1);

namespace App\Authorization;

use Illuminate\Support\Str;

/**
 * A single authorization decision plus the evidence behind it (plan §6: an evaluator must
 * return a decision with a reason and the versions used, not just a role name).
 *
 * Action-level result used by enforcement. A target-specific check re-reads the shared resolver.
 */
final class AuthorizationDecision
{
    /**
     * @param  list<string>  $allowed
     * @param  list<string>  $denied
     * @param  array<string, string>  $denyReasons  action => reason
     * @param  array<string, array<string, string|null>>  $precedence  action => {tier, reason}
     */
    public function __construct(
        public readonly string $userId,
        public readonly string $businessId,
        public readonly string $kind,
        public readonly array $allowed,
        public readonly array $denied,
        public readonly array $denyReasons,
        public readonly array $precedence = [],
        public readonly string $source = 'central_evaluator',
        public readonly string $catalogueVersion = '',
        public readonly array $grantSources = [],
        public readonly ?string $authorityVersion = null,
    ) {}

    /**
     * Whether this decision authorises one action, optionally on a specific record.
     *
     * At action level the decision is complete and fail-closed: anything the eligibility gate or
     * an unknown input denied leaves no allowed action and no waiver. Only a decision that actually
     * evaluated policy can be waived, and only for a record-scoped deny exception on the exact
     * target — the action-level decision carries no target and must treat that waiver as inert. The
     * resolver still requires the underlying grant, catalogue bound and the carve-out for that one
     * target, so one record's waiver can never widen to the action at large.
     */
    public function allows(string $action, ?string $target = null): bool
    {
        if ($target === null) {
            return in_array($action, $this->allowed, true);
        }
        if (! Str::isUuid($target) || $this->source === 'ineligible_context' || $this->source === 'unknown_business') {
            return false;
        }
        if (! in_array($action, $this->allowed, true) && ! $this->isProhibited($action)) {
            return false;
        }

        // A record waiver cannot bypass a mandatory boundary that changed after this decision.
        // EffectiveGrants also verifies persisted record type and participant ownership.
        return EffectiveGrants::for($this->userId, $this->businessId, $target)
            ->where('grant.action', $action)->exists();
    }

    private function isProhibited(string $action): bool
    {
        return in_array($action, $this->denied, true)
            || (($this->precedence[$action]['tier'] ?? null) === 'prohibited');
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'business_id' => $this->businessId,
            'kind' => $this->kind,
            'allowed' => $this->allowed,
            'denied' => $this->denied,
            'deny_reasons' => $this->denyReasons,
            'precedence' => $this->precedence,
            'source' => $this->source,
            'catalogue_version' => $this->catalogueVersion,
            'grant_sources' => $this->grantSources,
            'authority_version' => $this->authorityVersion,
        ];
    }
}
