<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Approval\ApprovalPolicySources;
use App\Authorization\AuthorizationEvaluator;
use App\Authorization\AuthorizationVersion;
use App\Authorization\DenyExceptions;
use App\Authorization\EntityRoleAccess;
use App\Authorization\RestrictionChanges;
use App\Authorization\ShadowComparison;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Tests\Support\CreatesMappingRecords;
use Tests\TestCase;

final class ShadowComparisonTest extends TestCase
{
    use CreatesMappingRecords, RefreshDatabase;

    private function approvedException(string $portal, string $manager, string $shop, string $user, array $data): void
    {
        $reviewer = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $reviewer, 'code' => 'SC0099', 'email' => 'reviewer@test.invalid', 'password' => 'x']);
        DB::table('portal_grants')->insert(['user_id' => $reviewer, 'business_id' => $portal, 'permission' => EntityRoleAccess::RESTRICTION_REVIEW_PERMISSIONS[ApprovalPolicySources::DENY_EXCEPTION]]);
        DB::table('entity_user_scopes')->insert(['user_id' => $reviewer, 'business_id' => $portal]);
        DB::table('role_approval_policies')->insert([
            'business_id' => $shop, 'operation' => ApprovalPolicySources::DENY_EXCEPTION,
            'stages' => json_encode([['reviewers' => [$reviewer], 'required' => 1]], JSON_THROW_ON_ERROR),
        ]);
        $request = (new DenyExceptions)->save($manager, $shop, $user, [...$data, 'expected_version' => 0]);
        $this->assertSame('pending', $request['status']);
        $this->assertSame('approved', app(RestrictionChanges::class)->decide($reviewer, $shop, $request['id'], 'approve')['status']);
    }

    public function test_comparison_reports_parity_and_logs_without_enforcing(): void
    {
        [$portal, $shop, $user] = $this->seedShop();

        // Both the evaluator and the effective query must resolve the same governed role grant.
        $role = (string) Str::uuid7();
        DB::table('organization_business_roles')->insert(['id' => $role, 'business_id' => $shop, 'name' => 'Worker']);
        DB::table('organization_role_permissions')->insert(['role_id' => $role, 'action' => 'mapping.initiate']);
        DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $user]);

        $result = app(ShadowComparison::class)->compare($user, $shop, ['mapping.initiate']);

        $this->assertSame(1, $result['matches']);
        $this->assertSame(0, $result['divergences']);
        $this->assertTrue($result['results']['mapping.initiate']['match']);
        $this->assertTrue($result['results']['mapping.initiate']['evaluator']);
        $this->assertTrue($result['results']['mapping.initiate']['query']);
    }

    public function test_comparison_reports_matching_default_denials(): void
    {
        [$portal, $shop, $user] = $this->seedShop();

        // No grant at all: both paths deny, so it matches.
        $result = app(ShadowComparison::class)->compare($user, $shop, ['mapping.initiate']);

        $this->assertSame(1, $result['matches']);
        $this->assertFalse($result['results']['mapping.initiate']['evaluator']);
        $this->assertFalse($result['results']['mapping.initiate']['query']);
    }

    public function test_live_decision_rechecks_scope_and_grants_without_version_bump(): void
    {
        [$portal, $shop, $user] = $this->seedShop();

        $evaluator = new AuthorizationEvaluator;
        $before = $evaluator->decide($user, $shop);
        $this->assertSame([], $before->allowed);

        // A new grant must be visible on the next live read.
        $role = (string) Str::uuid7();
        DB::table('organization_business_roles')->insert(['id' => $role, 'business_id' => $shop, 'name' => 'Worker']);
        DB::table('organization_role_permissions')->insert(['role_id' => $role, 'action' => 'mapping.initiate']);
        DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $user]);
        AuthorizationVersion::bump($shop);

        $after = $evaluator->decide($user, $shop);
        $this->assertContains('mapping.initiate', $after->allowed);

        DB::table('customer_business_scopes')->where(['user_id' => $user, 'business_id' => $shop])->delete();
        $this->assertSame([], $evaluator->decide($user, $shop)->allowed, 'scope removal is effective without a version bump');
        DB::table('customer_business_scopes')->insert(['user_id' => $user, 'business_id' => $shop]);
        $this->assertContains('mapping.initiate', $evaluator->decide($user, $shop)->allowed);
        DB::table('organization_role_assignments')->where('role_id', $role)->delete();
        $this->assertSame([], $evaluator->decide($user, $shop)->allowed, 'grant revocation is effective without a version bump');
    }

    /** Finding 5.3: a cached decision must not leak one business's permissions into another. */
    public function test_live_decision_is_isolated_per_business_entity(): void
    {
        [$portal, $shopA, $user] = $this->seedShop();

        // A second, unrelated Shop for the same user with NO grant. It is seeded to mirror the
        // eligibility shape but holds no permission, so a leaked Shop-A decision would wrongly
        // allow there.
        $shopB = (string) Str::uuid7();
        DB::table('business_identities')->insert(['id' => $shopB, 'kind' => 'Shop', 'professional_name' => 'B', 'parent_id' => DB::table('business_identities')->where('id', $shopA)->value('parent_id')]);
        DB::table('customer_business_associations')->insert(['user_id' => $user, 'business_id' => $shopB, 'active' => true]);
        DB::table('customer_business_scopes')->insert(['user_id' => $user, 'business_id' => $shopB]);

        // Shop A has the permission; reading it must not influence a later Shop B decision.
        $evaluator = new AuthorizationEvaluator;
        DB::table('customer_permissions')->insert(['user_id' => $user, 'business_id' => $shopA, 'action' => 'mapping.initiate']);
        $this->assertContains('mapping.initiate', $evaluator->decide($user, $shopA)->allowed);

        // Both entities hold the same authorization version (0) and the catalogue revision is
        // shared, so versionKey() is identical for both. A key derived from that alone would
        // collide and replay Shop A's allow into Shop B.
        $this->assertSame($evaluator->versionKey($shopA), $evaluator->versionKey($shopB));

        // Shop B must deny on its own merits — never inherit Shop A's cached allow.
        $this->assertSame([], $evaluator->decide($user, $shopB)->allowed);
    }

    public function test_evaluator_must_honor_governed_deny_exceptions_like_legacy(): void
    {
        [$portal, $shop, $user] = $this->seedShop();
        $manager = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $manager, 'code' => 'SC0005', 'email' => 'mgr@example.test', 'password' => 'x']);
        // A Main Portal administrative grant is the established exception-authority path.
        DB::table('portal_grants')->insert(['user_id' => $manager, 'business_id' => $portal, 'permission' => 'organization_users.manage']);
        DB::table('entity_user_scopes')->insertOrIgnore(['user_id' => $manager, 'business_id' => $portal]);
        // A role grant (the legacy positive path), a governed deny, then a governed exception.
        $role = (string) Str::uuid7();
        DB::table('organization_business_roles')->insert(['id' => $role, 'business_id' => $shop, 'name' => 'Worker']);
        DB::table('organization_role_permissions')->insert(['role_id' => $role, 'action' => 'mapping.history.view']);
        DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $user]);
        DB::table('customer_permissions')->insert(['user_id' => $user, 'business_id' => $shop, 'action' => 'mapping.history.view']);
        DB::table('entity_permission_denies')->insert([
            'id' => (string) Str::uuid7(), 'business_id' => $shop, 'user_id' => $user,
            'action' => 'mapping.history.view', 'reason' => 'compliance hold', 'created_by' => $manager,
        ]);
        $this->approvedException($portal, $manager, $shop, $user, [
            'action' => 'mapping.history.view', 'scope' => DenyExceptions::RECORD,
            'target_id' => $this->mappingRecord($shop), 'reason' => 'approved record carve-out',
        ]);
        AuthorizationVersion::bump($shop);

        // The evaluator is action-level: a record-scoped carve-out narrows a waiver to one record,
        // so at action level the deny still holds and the evaluator must NOT report an allow.
        $this->assertFalse(
            in_array('mapping.history.view', (new AuthorizationEvaluator)->decide($user, $shop)->allowed, true),
            'evaluator must not report an action-level allow from a record-scoped exception'
        );
    }

    /** A standing deny suppresses the role grant at action level; a record carve-out cannot widen it. */
    public function test_evaluator_action_level_deny_holds_despite_a_record_carve_out(): void
    {
        [$portal, $shop, $user] = $this->seedShop();
        $manager = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $manager, 'code' => 'SC0006', 'email' => 'mgr@example.test', 'password' => 'x']);
        DB::table('portal_grants')->insert(['user_id' => $manager, 'business_id' => $portal, 'permission' => 'organization_users.manage']);
        DB::table('entity_user_scopes')->insertOrIgnore(['user_id' => $manager, 'business_id' => $portal]);
        $role = (string) Str::uuid7();
        DB::table('organization_business_roles')->insert(['id' => $role, 'business_id' => $shop, 'name' => 'Worker']);
        DB::table('organization_role_permissions')->insert(['role_id' => $role, 'action' => 'mapping.history.view']);
        DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $user]);
        $denyId = (string) Str::uuid7();
        DB::table('entity_permission_denies')->insert([
            'id' => $denyId, 'business_id' => $shop, 'user_id' => $user,
            'action' => 'mapping.history.view', 'reason' => 'compliance hold', 'created_by' => $manager,
        ]);
        // With a standing deny and no carve-out, the role grant is suppressed at action level.
        $this->assertFalse(
            in_array('mapping.history.view', (new AuthorizationEvaluator)->decide($user, $shop)->allowed, true),
            'a standing deny suppresses the role grant'
        );

        // A record-scoped carve-out narrows a waiver to one record. The evaluator reports
        // action-level results, so the deny still holds — the carve-out cannot widen to the action.
        $this->approvedException($portal, $manager, $shop, $user, [
            'action' => 'mapping.history.view', 'scope' => DenyExceptions::RECORD,
            'target_id' => $this->mappingRecord($shop), 'reason' => 'narrow record waiver',
        ]);
        AuthorizationVersion::bump($shop);
        $this->assertFalse(
            in_array('mapping.history.view', (new AuthorizationEvaluator)->decide($user, $shop)->allowed, true),
            'a record carve-out must not widen to an action-level allow'
        );
    }

    public function test_provenance_preserves_all_sources_and_reports_denied_candidates(): void
    {
        [$portal, $shop, $user] = $this->seedShop();
        $role = (string) Str::uuid7();
        DB::table('organization_business_roles')->insert(['id' => $role, 'business_id' => $shop, 'name' => 'Worker']);
        DB::table('organization_role_permissions')->insert(['role_id' => $role, 'action' => 'mapping.initiate']);
        DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $user]);
        DB::table('customer_permissions')->insert(['user_id' => $user, 'business_id' => $shop, 'action' => 'mapping.initiate']);
        $evaluator = new AuthorizationEvaluator;
        $decision = $evaluator->decide($user, $shop);
        $this->assertSame(['mapping.initiate'], $decision->allowed);
        $this->assertSame([
            ['source' => 'customer_direct', 'role_id' => null, 'effective' => true],
            ['source' => 'governed_role', 'role_id' => $role, 'effective' => true],
        ], $decision->grantSources['mapping.initiate']);
        DB::table('entity_permission_denies')->insert([
            'id' => (string) Str::uuid7(), 'business_id' => $shop, 'user_id' => $user,
            'action' => 'mapping.initiate', 'reason' => 'Review hold', 'created_by' => $user,
        ]);
        $decision = $evaluator->decide($user, $shop);
        $this->assertFalse($decision->allows('mapping.initiate'));
        $this->assertSame('Review hold', $decision->denyReasons['mapping.initiate']);
        $this->assertSame([false, false], array_column($decision->grantSources['mapping.initiate'], 'effective'));
    }

    public function test_live_decision_rechecks_deny_and_exception_expiry(): void
    {
        [$portal, $shop, $user] = $this->seedShop();
        $role = (string) Str::uuid7();
        DB::table('organization_business_roles')->insert(['id' => $role, 'business_id' => $shop, 'name' => 'Worker']);
        DB::table('organization_role_permissions')->insert(['role_id' => $role, 'action' => 'mapping.history.view']);
        DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $user]);
        AuthorizationVersion::bump($shop);

        $evaluator = new AuthorizationEvaluator;
        $this->assertContains('mapping.history.view', $evaluator->decide($user, $shop)->allowed);

        // A time-bound deny must be applied while live.
        DB::table('entity_permission_denies')->insert([
            'id' => (string) Str::uuid7(), 'business_id' => $shop, 'user_id' => $user,
            'action' => 'mapping.history.view', 'reason' => 'temporary', 'created_by' => $user,
            'expires_at' => now()->addMinutes(5),
        ]);
        AuthorizationVersion::bump($shop);
        $this->assertNotContains('mapping.history.view', $evaluator->decide($user, $shop)->allowed, 'deny applies while live');

        // A record exception grants only its exact target until expiry. No version bump is
        // required when time alone changes the result.
        $manager = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $manager, 'code' => 'SC0004', 'email' => 'mgr2@test.invalid', 'password' => 'x']);
        DB::table('portal_grants')->insert(['user_id' => $manager, 'business_id' => $portal, 'permission' => 'organization_users.manage']);
        DB::table('entity_user_scopes')->insert(['user_id' => $manager, 'business_id' => $portal]);
        $target = $this->mappingRecord($shop);
        $this->approvedException($portal, $manager, $shop, $user, [
            'action' => 'mapping.history.view', 'scope' => DenyExceptions::RECORD,
            'target_id' => $target, 'reason' => 'short record waiver',
            'expires_at' => now()->addMinutes(2),
        ]);
        $this->assertTrue($evaluator->decide($user, $shop)->allows('mapping.history.view', $target));
        $this->travel(3)->minutes();
        $this->assertFalse($evaluator->decide($user, $shop)->allows('mapping.history.view', $target));
        $this->travel(3)->minutes();
        $this->assertTrue($evaluator->decide($user, $shop)->allows('mapping.history.view'));
    }

    public function test_lapsed_carve_out_stops_waiving_the_deny(): void
    {
        // A record-scoped carve-out whose expires_at is already in the PAST must not keep waiving
        // the standing deny FOR ITS OWN TARGET. (Seeded lapsed directly rather than via travel(),
        // whose mocked now() and the stored UTC instant can disagree by the app offset and mask the
        // real comparison.) A live record carve-out does waive for its target, so this isolates the
        // expiry boundary at record level.
        [$portal, $shop, $user] = $this->seedShop();
        $manager = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $manager, 'code' => 'SC0007', 'email' => 'mgr3@test.invalid', 'password' => 'x']);
        DB::table('portal_grants')->insert(['user_id' => $manager, 'business_id' => $portal, 'permission' => 'organization_users.manage']);
        DB::table('entity_user_scopes')->insertOrIgnore(['user_id' => $manager, 'business_id' => $portal]);
        $role = (string) Str::uuid7();
        DB::table('organization_business_roles')->insert(['id' => $role, 'business_id' => $shop, 'name' => 'Worker']);
        DB::table('organization_role_permissions')->insert(['role_id' => $role, 'action' => 'mapping.history.view']);
        DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $user]);
        DB::table('customer_permissions')->insert(['user_id' => $user, 'business_id' => $shop, 'action' => 'mapping.history.view']);
        $denyId = (string) Str::uuid7();
        DB::table('entity_permission_denies')->insert([
            'id' => $denyId, 'business_id' => $shop, 'user_id' => $user,
            'action' => 'mapping.history.view', 'reason' => 'hold', 'created_by' => $manager,
        ]);
        $target = $this->mappingRecord($shop);
        DB::table('entity_deny_exceptions')->insert([
            'id' => (string) Str::uuid7(), 'deny_id' => $denyId, 'business_id' => $shop, 'user_id' => $user,
            'action' => 'mapping.history.view', 'scope' => DenyExceptions::RECORD, 'target_id' => $target,
            'reason' => 'lapsed waiver', 'granted_by' => $manager, 'active' => true, 'version' => 1,
            'expires_at' => now()->subMinutes(5),
        ]);
        AuthorizationVersion::bump($shop);

        $access = new EntityRoleAccess;
        // Lapsed: even its own target is denied again.
        $this->assertFalse($access->allows($user, $shop, 'mapping.history.view', $target),
            'a carve-out that has lapsed must stop waiving the standing deny for its own target');
        // A live record carve-out on the same deny still waives for its own target (expiry is the
        // only difference), proving the assertion above is about expiry, not about record scope.
        DB::table('entity_deny_exceptions')->insert([
            'id' => (string) Str::uuid7(), 'deny_id' => $denyId, 'business_id' => $shop, 'user_id' => $user,
            'action' => 'mapping.history.view', 'scope' => DenyExceptions::RECORD, 'target_id' => $this->mappingRecord($shop),
            'reason' => 'live waiver', 'granted_by' => $manager, 'active' => true, 'version' => 1,
            'expires_at' => now()->addMinutes(5),
        ]);
        $this->assertFalse($access->allows($user, $shop, 'mapping.history.view', $target),
            'a live carve-out on a DIFFERENT target does not waive this target');
        $live = (string) DB::table('entity_deny_exceptions')->where('reason', 'live waiver')->value('target_id');
        $this->assertTrue($access->allows($user, $shop, 'mapping.history.view', $live),
            'a live record carve-out waives the deny for its own target');
    }

    public function test_shadow_log_contains_only_aggregate_comparison_counts(): void
    {
        [, $shop, $user] = $this->seedShop();
        $logger = \Mockery::mock(LoggerInterface::class);
        Log::shouldReceive('channel')->once()->with('shadow')->andReturn($logger);
        $logger->shouldReceive('info')->once()->with('authorization.shadow_comparison', [
            'comparison' => 'action_vs_effective_query',
            'matches' => 1,
            'divergences' => 0,
        ]);

        $result = (new ShadowComparison)->compare($user, $shop, ['unregistered-action']);
        $this->assertSame($user, $result['user_id']);
        $this->assertSame($shop, $result['business_id']);
        $this->assertTrue($result['results']['unregistered-action']['match']);
    }

    public function test_shadow_comparison_reflects_the_same_decision_the_gate_serves(): void
    {
        // The diagnostic comparison and live enforcement must reflect the current authority.
        [$portal, $shop, $user] = $this->seedShop();
        $role = (string) Str::uuid7();
        DB::table('organization_business_roles')->insert(['id' => $role, 'business_id' => $shop, 'name' => 'Worker']);
        DB::table('organization_role_permissions')->insert(['role_id' => $role, 'action' => 'mapping.initiate']);
        DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $user]);
        AuthorizationVersion::bump($shop);

        $comparison = new ShadowComparison;
        // While both agree, the parity result reports a match.
        $result = $comparison->compare($user, $shop, ['mapping.initiate']);
        $this->assertTrue($result['results']['mapping.initiate']['match']);

        // Revocation must be visible to both calls, independently of a cache or version bump.
        DB::table('organization_role_assignments')->where('role_id', $role)->delete();
        AuthorizationVersion::bump($shop);

        $result = $comparison->compare($user, $shop, ['mapping.initiate']);
        $this->assertFalse($result['results']['mapping.initiate']['evaluator'], 'evaluator must see the revoke, not a stale cache');
        $this->assertFalse($result['results']['mapping.initiate']['query']);
        $this->assertTrue($result['results']['mapping.initiate']['match']);
    }

    /**
     * @return array{0: string, 1: string, 2: string} portal, shop, user
     */
    public function test_future_scope_does_not_create_membership_and_exclusion_subtracts(): void
    {
        [, $shop, $user] = $this->seedShop();
        $organization = DB::table('business_identities')->where('id', $shop)->value('parent_id');
        DB::table('customer_permissions')->insert(['user_id' => $user, 'business_id' => $shop, 'action' => 'mapping.initiate']);
        DB::table('customer_business_scopes')->where('user_id', $user)->delete();
        DB::table('authorization_scope_profiles')->insert(['user_id' => $user, 'anchor_id' => $organization, 'selector' => 'future', 'version' => 1, 'assigned_by' => $user]);
        DB::table('authorization_scope_kinds')->insert(['user_id' => $user, 'entity_kind' => 'Shop']);
        $evaluator = new AuthorizationEvaluator;
        $this->assertTrue($evaluator->decide($user, $shop)->allows('mapping.initiate'));
        DB::table('authorization_scope_exclusions')->insert(['user_id' => $user, 'business_id' => $shop]);
        $this->assertFalse($evaluator->decide($user, $shop)->allows('mapping.initiate'));
        DB::table('authorization_scope_exclusions')->where('user_id', $user)->delete();
        DB::table('customer_business_associations')->where('user_id', $user)->update(['active' => false]);
        $this->assertFalse($evaluator->decide($user, $shop)->allows('mapping.initiate'));
    }

    private function seedShop(): array
    {
        $portal = (string) Str::uuid7();
        DB::table('business_identities')->insert(['id' => $portal, 'kind' => 'Main Portal', 'professional_name' => 'MP']);
        DB::table('portal_installation')->where('id', 1)->update(['portal_id' => $portal, 'stage' => 'ready']);
        $organization = (string) Str::uuid7();
        DB::table('business_identities')->insert(['id' => $organization, 'kind' => 'Organization', 'professional_name' => 'Org']);
        $shop = (string) Str::uuid7();
        DB::table('business_identities')->insert(['id' => $shop, 'kind' => 'Shop', 'professional_name' => 'Shop', 'parent_id' => $organization]);
        $tenant = (string) Str::uuid7();
        DB::table('customer_tenants')->insert(['id' => $tenant, 'organization_id' => $organization, 'provider_id' => $portal]);
        $user = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $user, 'code' => 'SC0001', 'email' => 'sc@test.invalid', 'password' => 'unused']);
        DB::table('customer_accounts')->insert(['user_id' => $user, 'tenant_id' => $tenant, 'state' => 'Active']);
        DB::table('customer_business_associations')->insert(['user_id' => $user, 'business_id' => $shop, 'active' => true]);
        DB::table('customer_business_scopes')->insert(['user_id' => $user, 'business_id' => $shop]);

        return [$portal, $shop, $user];
    }
}
