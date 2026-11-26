<?php

declare(strict_types=1);

namespace App\Approval;

use Illuminate\Validation\ValidationException;

/** Composes applicable policy definitions; role selectors must be expanded before execution. */
final class ApprovalPolicyResolver
{
    /**
     * Each string is a persisted JSON stage list. Null means absent, [] means explicit exemption.
     * Role defaults compose in the supplied stable order, including independent quorums.
     *
     * @param  list<string>  $roles
     */
    public static function resolve(
        ?string $user = null,
        array $roles = [],
        ?string $business = null,
        ?string $inherited = null,
        bool $explicitUserNoApproval = false,
    ): array {
        // Validate all supplied applicable policies, even those overridden by precedence.
        $userStages = $user === null ? null : ApprovalStages::decodePolicy($user);
        $roleStages = [];
        foreach ($roles as $encoded) {
            array_push($roleStages, ...ApprovalStages::decodePolicy($encoded));
        }
        $businessStages = $business === null ? null : ApprovalStages::decodePolicy($business);
        $inheritedStages = $inherited === null ? null : ApprovalStages::decodePolicy($inherited);

        if ($userStages === [] && ! $explicitUserNoApproval) {
            throw ValidationException::withMessages(['approval' => 'The selected user policy has no explicit authorization for an exemption.']);
        }

        $defaults = $userStages ?? ($roles !== [] ? $roleStages : ($businessStages ?? $inheritedStages ?? []));

        // Never merge reviewer pools or reduce thresholds: every independent requirement must pass.
        return $defaults;
    }

    /** Existing business-default source, without inventing inheritance or new authority. */
    public static function businessDefault(?object $policy): array
    {
        return $policy === null ? [] : ApprovalStages::decode($policy->stages);
    }

}
