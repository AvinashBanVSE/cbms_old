<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Approval\ApprovalStages;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ApprovalStagesTest extends TestCase
{
    public function test_request_fingerprint_binds_identity_proposal_stages_expiry_and_context(): void
    {
        $identity = ['request', 'business', 'assign', 'requester'];
        $proposal = ['target' => 'beneficiary'];
        $stages = [['reviewers' => ['first', 'second'], 'required' => 2]];
        $expiry = '2026-11-26T08:00:00+05:30';
        $hash = ApprovalStages::requestFingerprint($identity, $proposal, $stages, $expiry, 'context');
        $this->assertSame($hash, ApprovalStages::requestFingerprint($identity, $proposal, $stages, '2026-11-26T02:30:00Z', 'context'));
        $this->assertNotSame($hash, ApprovalStages::requestFingerprint(['different', ...array_slice($identity, 1)], $proposal, $stages, $expiry, 'context'));
        $this->assertNotSame($hash, ApprovalStages::requestFingerprint($identity, ['target' => 'different'], $stages, $expiry, 'context'));
        $stages[0]['required'] = 1;
        $this->assertNotSame($hash, ApprovalStages::requestFingerprint($identity, $proposal, $stages, $expiry, 'context'));
        $stages[0]['required'] = 2;
        $this->assertNotSame($hash, ApprovalStages::requestFingerprint($identity, $proposal, $stages, null, 'context'));
        $this->assertNotSame($hash, ApprovalStages::requestFingerprint($identity, $proposal, $stages, $expiry, 'different context'));
    }

    public function test_only_identical_requirements_and_equal_or_shorter_expiry_are_safe_immediate(): void
    {
        $stage = [['reviewers' => ['01900000-0000-7000-8000-000000000001'], 'required' => 1]];
        $this->assertTrue(ApprovalStages::unchangedOrShorter($stage, null, $stage, null));
        $this->assertTrue(ApprovalStages::unchangedOrShorter($stage, null, $stage, 5));
        $this->assertTrue(ApprovalStages::unchangedOrShorter($stage, 10, $stage, 10));
        $this->assertTrue(ApprovalStages::unchangedOrShorter($stage, 10, $stage, 5));
        $this->assertFalse(ApprovalStages::unchangedOrShorter($stage, 5, $stage, 10));
        $this->assertFalse(ApprovalStages::unchangedOrShorter($stage, 5, $stage, null));
        $this->assertFalse(ApprovalStages::unchangedOrShorter($stage, 5, [], 5));
        $this->assertFalse(ApprovalStages::unchangedOrShorter($stage, 5, [['reviewers' => ['01900000-0000-7000-8000-000000000002'], 'required' => 1]], 5));
    }

    public function test_valid_empty_and_independent_stages_are_preserved(): void
    {
        $this->assertSame([], ApprovalStages::decode('[]'));
        $stages = [['reviewers' => ['01900000-0000-7000-8000-000000000001', '01900000-0000-7000-8000-000000000002'], 'required' => 2]];
        $this->assertSame($stages, ApprovalStages::decode(json_encode($stages, JSON_THROW_ON_ERROR)));
    }

    public function test_role_selectors_are_policy_definitions_not_frozen_execution_stages(): void
    {
        $stages = [['reviewers' => [], 'reviewer_roles' => ['01900000-0000-7000-8000-000000000001'], 'required' => 2]];
        $encoded = json_encode($stages, JSON_THROW_ON_ERROR);
        $this->assertSame($stages, ApprovalStages::decodePolicy($encoded));
        $this->expectException(ValidationException::class);
        ApprovalStages::decode($encoded);
    }

    public function test_duplicate_role_ids_are_rejected_in_policy_definitions(): void
    {
        $role = '01900000-0000-7000-8000-000000000001';
        $this->expectException(ValidationException::class);
        ApprovalStages::decodePolicy(json_encode([['reviewers' => [], 'reviewer_roles' => [$role, $role], 'required' => 1]], JSON_THROW_ON_ERROR));
    }

    public function test_freeze_excludes_requester_beneficiaries_and_unauthorized_users_without_changing_stage_order(): void
    {
        $ids = array_map(fn (int $id): string => sprintf('01900000-0000-7000-8000-%012d', $id), range(1, 5));
        [$requester, $beneficiary, $unauthorized, $first, $second] = $ids;
        $stages = [
            ['reviewers' => $ids, 'required' => 2],
            ['reviewers' => [$second, $requester, $first], 'required' => 1],
        ];
        $this->assertSame([
            ['reviewers' => [$first, $second], 'required' => 2],
            ['reviewers' => [$second, $first], 'required' => 1],
        ], ApprovalStages::freeze($stages, $requester, [$beneficiary], fn (string $id): bool => $id !== $unauthorized, required: true));
    }

    public function test_freeze_never_lowers_a_quorum_or_discards_an_unsatisfied_stage(): void
    {
        $requester = '01900000-0000-7000-8000-000000000001';
        $eligible = '01900000-0000-7000-8000-000000000002';
        $this->expectException(ValidationException::class);
        ApprovalStages::freeze([
            ['reviewers' => [$eligible], 'required' => 1],
            ['reviewers' => [$requester, $eligible], 'required' => 2],
        ], $requester, [], fn (): bool => true, required: true);
    }

    public function test_freeze_preserves_optional_empty_policy_but_refuses_empty_required_policy(): void
    {
        $requester = '01900000-0000-7000-8000-000000000001';
        $this->assertSame([], ApprovalStages::freeze([], $requester, [], fn (): bool => true));
        $this->expectException(ValidationException::class);
        ApprovalStages::freeze([], $requester, [], fn (): bool => true, required: true);
    }

    public function test_freeze_rejects_unexpanded_role_selectors(): void
    {
        $id = '01900000-0000-7000-8000-000000000001';
        $this->expectException(ValidationException::class);
        ApprovalStages::freeze([['reviewers' => [], 'reviewer_roles' => [$id], 'required' => 1]], $id, [], fn (): bool => true);
    }

    public function test_freeze_rejects_duplicate_users_instead_of_counting_them_twice(): void
    {
        $requester = '01900000-0000-7000-8000-000000000001';
        $reviewer = '01900000-0000-7000-8000-000000000002';
        $this->expectException(ValidationException::class);
        ApprovalStages::freeze([['reviewers' => [$reviewer, $reviewer], 'required' => 2]], $requester, [], fn (): bool => true);
    }

    public function test_freeze_enforces_shared_storage_stage_limit(): void
    {
        $requester = '01900000-0000-7000-8000-000000000001';
        $reviewer = '01900000-0000-7000-8000-000000000002';
        $this->expectException(ValidationException::class);
        ApprovalStages::freeze(array_fill(0, ApprovalStages::MAX_STAGES + 1, ['reviewers' => [$reviewer], 'required' => 1]), $requester, [], fn (): bool => true);
    }

    public function test_only_distinct_frozen_and_currently_authorized_votes_count(): void
    {
        $ids = array_map(fn (int $id): string => sprintf('01900000-0000-7000-8000-%012d', $id), range(1, 4));
        [$first, $second, $revoked, $outsider] = $ids;
        $votes = [$first, $first, $second, $revoked, $outsider];
        $this->assertSame(2, ApprovalStages::eligibleVoteCount($votes, [$first, $second, $revoked], fn (string $id): bool => $id !== $revoked));
    }

    public function test_recorded_votes_require_all_completed_stage_quorums(): void
    {
        [$first, $second] = ['01900000-0000-7000-8000-000000000001', '01900000-0000-7000-8000-000000000002'];
        $stages = [['reviewers' => [$first, $second], 'required' => 2], ['reviewers' => [$first], 'required' => 1]];
        $authorized = fn (): bool => true;
        $this->assertTrue(ApprovalStages::recordedVotesCurrent($stages, [[$first, $second]], 1, $authorized));
        $this->assertFalse(ApprovalStages::recordedVotesCurrent($stages, [[$first]], 1, $authorized));
        $this->assertFalse(ApprovalStages::recordedVotesCurrent($stages, [], 1, $authorized));
        $this->assertFalse(ApprovalStages::recordedVotesCurrent($stages, [[$first, $first]], 1, $authorized));
        $this->assertFalse(ApprovalStages::recordedVotesCurrent($stages, [[$first, $second]], 1, fn (string $id): bool => $id !== $second));
    }

    public function test_recorded_votes_reject_outside_stage_or_future_votes(): void
    {
        [$first, $second] = ['01900000-0000-7000-8000-000000000001', '01900000-0000-7000-8000-000000000002'];
        $stages = [['reviewers' => [$first], 'required' => 1], ['reviewers' => [$second], 'required' => 1]];
        $authorized = fn (): bool => true;
        $this->assertFalse(ApprovalStages::recordedVotesCurrent($stages, [[$second]], 0, $authorized));
        $this->assertFalse(ApprovalStages::recordedVotesCurrent($stages, [[$first], [$second]], 0, $authorized));
        $this->assertFalse(ApprovalStages::recordedVotesCurrent($stages, [], 2, $authorized));
        $this->assertTrue(ApprovalStages::recordedVotesCurrent($stages, [[$first], [$second]], 1, $authorized));
    }

    public function test_completed_votes_require_every_quorum_including_final_stage(): void
    {
        $stages = [['reviewers' => ['a', 'b'], 'required' => 2], ['reviewers' => ['c'], 'required' => 1]];
        $authorized = fn (): bool => true;
        $this->assertTrue(ApprovalStages::completedVotesCurrent($stages, [['a', 'b'], ['c']], $authorized));
        $this->assertFalse(ApprovalStages::completedVotesCurrent($stages, [['a', 'b']], $authorized));
        $this->assertFalse(ApprovalStages::completedVotesCurrent($stages, [['a', 'a'], ['c']], $authorized));
        $this->assertFalse(ApprovalStages::completedVotesCurrent($stages, [['a', 'b'], ['c']], fn (string $id): bool => $id !== 'c'));
        $this->assertFalse(ApprovalStages::completedVotesCurrent([], [], $authorized));
    }

    #[DataProvider('invalidPolicies')]
    public function test_invalid_policy_never_becomes_an_exemption(string $encoded): void
    {
        $this->expectException(ValidationException::class);
        ApprovalStages::decode($encoded);
    }

    public static function invalidPolicies(): array
    {
        $id = '01900000-0000-7000-8000-000000000001';

        return [
            ['{}'], ['null'], ['false'], ['broken'], ['[{}]'],
            ['[{"reviewers":[],"required":0}]'],
            [json_encode([['reviewers' => [$id], 'required' => '1']])],
            [json_encode([['reviewers' => [$id], 'required' => 2]])],
            [json_encode([['reviewers' => [$id, $id], 'required' => 2]])],
            [json_encode([['reviewers' => ['not-a-user-id'], 'required' => 1]])],
        ];
    }
}
