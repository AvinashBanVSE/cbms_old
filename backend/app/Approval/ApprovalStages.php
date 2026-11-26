<?php

declare(strict_types=1);

namespace App\Approval;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Policy definitions may select roles; frozen execution stages must contain only user IDs. */
final class ApprovalStages
{
    // Workflow stage counters have a shared storage limit.
    public const MAX_STAGES = 255;

    /** Bind immutable request identity, proposal, frozen stages and stored expiry to live state. */
    public static function requestFingerprint(array $identity, array $proposal, array $stages, mixed $expiry, string $context): string
    {
        return hash('sha256', json_encode([
            ...$identity, $proposal, $stages,
            $expiry === null ? null : Carbon::parse($expiry)->utc()->format('Y-m-d H:i:s'),
            $context,
        ], JSON_THROW_ON_ERROR));
    }

    public static function independent(string $reviewer, string $requester, array $beneficiaries): bool
    {
        return $reviewer !== $requester && ! in_array($reviewer, $beneficiaries, true);
    }

    /**
     * Freeze already resolved user stages without lowering any configured quorum.
     * The operation's live authority predicate remains owned by its authorization service.
     */
    public static function freeze(array $stages, string $requester, array $beneficiaries, callable $authorized, bool $required = false): array
    {
        $stages = self::decode(json_encode($stages, JSON_THROW_ON_ERROR));
        if ($required && $stages === []) {
            throw ValidationException::withMessages(['approval' => 'An independent approval policy is required.']);
        }
        if (count($stages) > self::MAX_STAGES) {
            throw ValidationException::withMessages(['approval' => 'Too many approval stages.']);
        }
        foreach ($stages as &$stage) {
            $stage['reviewers'] = array_values(array_filter($stage['reviewers'], fn (string $id): bool => self::independent($id, $requester, $beneficiaries) && $authorized($id)));
            if (count($stage['reviewers']) < $stage['required']) {
                throw ValidationException::withMessages(['approval' => 'The approval policy needs enough eligible independent reviewers.']);
            }
        }
        unset($stage);

        return $stages;
    }

    /** Count distinct recorded users who still belong to the frozen stage and have live authority. */
    public static function eligibleVoteCount(iterable $votes, array $reviewers, callable $authorized): int
    {
        $eligible = [];
        foreach ($votes as $user) {
            if (is_string($user) && ! isset($eligible[$user]) && in_array($user, $reviewers, true) && $authorized($user)) {
                $eligible[$user] = true;
            }
        }

        return count($eligible);
    }

    /** JSON-backed workflows must retain every completed quorum and every recorded vote. */
    public static function recordedVotesCurrent(array $stages, array $votes, int $current, callable $authorized): bool
    {
        if (! isset($stages[$current])) {
            return false;
        }
        foreach ($votes as $index => $users) {
            if (! is_int($index) || $index < 0 || $index > $current || ! is_array($users) || ! array_is_list($users)
                || self::eligibleVoteCount($users, $stages[$index]['reviewers'], $authorized) !== count($users)) {
                return false;
            }
        }
        for ($index = 0; $index < $current; $index++) {
            if (count($votes[$index] ?? []) < $stages[$index]['required']) {
                return false;
            }
        }

        return true;
    }

    /** A completed plan requires valid recorded votes in every frozen stage. */
    public static function completedVotesCurrent(array $stages, array $votes, callable $authorized): bool
    {
        $last = count($stages) - 1;

        return $last >= 0 && self::recordedVotesCurrent($stages, $votes, $last, $authorized)
            && self::eligibleVoteCount($votes[$last] ?? [], $stages[$last]['reviewers'], $authorized) >= $stages[$last]['required'];
    }

    /** Same requirements with an equal or shorter validity window cannot weaken approval. */
    public static function unchangedOrShorter(array $before, ?int $oldExpiry, array $after, ?int $newExpiry): bool
    {
        return $before === $after && ($oldExpiry === null || ($newExpiry !== null && $newExpiry <= $oldExpiry));
    }

    public static function decode(string $encoded): array
    {
        return self::parse($encoded, false);
    }

    public static function decodePolicy(string $encoded): array
    {
        return self::parse($encoded, true);
    }

    private static function parse(string $encoded, bool $allowRoles): array
    {
        $stages = json_decode($encoded, true);
        $shape = json_decode($encoded);
        if (! is_array($shape) || ! is_array($stages) || ! array_is_list($stages)) {
            self::invalid();
        }
        foreach ($stages as $index => $stage) {
            if (! is_object($shape[$index]) || ! is_array($stage) || ! is_int($stage['required'] ?? null) || $stage['required'] < 1
                || ! is_array($shape[$index]->reviewers ?? null) || ! is_array($stage['reviewers'] ?? null) || ! array_is_list($stage['reviewers'])
                || array_diff(array_keys($stage), $allowRoles ? ['reviewers', 'reviewer_roles', 'required'] : ['reviewers', 'required']) !== []) {
                self::invalid();
            }
            self::validateIds($stage['reviewers']);
            $roles = [];
            if (array_key_exists('reviewer_roles', $stage)) {
                if (! $allowRoles || ! is_array($shape[$index]->reviewer_roles ?? null) || ! is_array($stage['reviewer_roles']) || ! array_is_list($stage['reviewer_roles'])) {
                    self::invalid();
                }
                $roles = $stage['reviewer_roles'];
                self::validateIds($roles);
            }
            // A role can resolve to more than one reviewer; check the live quorum after expansion.
            if ($roles === [] && count($stage['reviewers']) < $stage['required']) {
                self::invalid();
            }
        }

        return $stages;
    }

    private static function validateIds(array $ids): void
    {
        foreach ($ids as $id) {
            if (! is_string($id) || ! Str::isUuid($id) || $id !== strtolower($id)) {
                self::invalid();
            }
        }
        if (count(array_unique($ids)) !== count($ids)) {
            self::invalid();
        }
    }

    private static function invalid(): never
    {
        throw ValidationException::withMessages(['approval' => 'The stored approval policy is invalid.']);
    }
}
