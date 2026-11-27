<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Authorization\DataClassification;
use App\Authorization\EffectiveClearance;
use App\Authorization\EffectiveGrants;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class EffectiveClearanceTest extends TestCase
{
    use RefreshDatabase;

    private string $portal;

    private string $organization;

    private string $shop;

    private string $tenantId;

    private string $userId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->portal = (string) Str::uuid7();
        DB::table('business_identities')->insert(['id' => $this->portal, 'kind' => 'Main Portal', 'professional_name' => 'MP']);
        DB::table('portal_installation')->where('id', 1)->update(['portal_id' => $this->portal, 'stage' => 'ready']);

        $this->organization = (string) Str::uuid7();
        DB::table('business_identities')->insert(['id' => $this->organization, 'kind' => 'Organization', 'professional_name' => 'Org']);

        $this->shop = (string) Str::uuid7();
        DB::table('business_identities')->insert(['id' => $this->shop, 'kind' => 'Shop', 'professional_name' => 'Shop', 'parent_id' => $this->organization]);

        $this->tenantId = (string) Str::uuid7();
        DB::table('customer_tenants')->insert(['id' => $this->tenantId, 'organization_id' => $this->organization, 'provider_id' => $this->portal]);

        $this->userId = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $this->userId, 'code' => 'MB0001', 'email' => 'mb1@test.invalid', 'password' => 'unused']);
        DB::table('customer_accounts')->insert(['user_id' => $this->userId, 'tenant_id' => $this->tenantId, 'state' => 'Active']);
        DB::table('customer_business_associations')->insert(['user_id' => $this->userId, 'business_id' => $this->organization, 'active' => true]);
        DB::table('customer_business_scopes')->insert(['user_id' => $this->userId, 'business_id' => $this->organization]);

    }

    private function direct(string $business): void
    {
        DB::table('user_clearance_grants')->insert([
            'id' => (string) Str::uuid7(), 'user_id' => $this->userId, 'business_id' => $business,
            'classification' => 'sensitive', 'granted_by' => $this->userId,
            'reason' => 'Fixture only', 'granted_at' => now(),
        ]);
    }

    private function role(string $business): string
    {
        $id = (string) Str::uuid7();
        DB::table('organization_business_roles')->insert([
            'id' => $id, 'business_id' => $business, 'name' => $id,
        ]);
        DB::table('organization_role_assignments')->insert(['role_id' => $id, 'user_id' => $this->userId]);
        DB::table('role_clearance_grants')->insert([
            'id' => (string) Str::uuid7(), 'role_id' => $id, 'classification' => 'sensitive',
            'granted_by' => $this->userId, 'reason' => 'Fixture only', 'granted_at' => now(),
        ]);

        return $id;
    }

    public function test_default_normal_is_only_available_with_current_eligibility(): void
    {
        $this->assertSame(DataClassification::Normal, EffectiveClearance::resolve($this->userId, $this->organization));
        $this->assertNull(EffectiveClearance::resolve($this->userId, $this->shop));
        $this->assertNull(EffectiveClearance::resolve('invalid', $this->organization));
        $this->assertNull(EffectiveClearance::resolve($this->userId, (string) Str::uuid7()));
    }

    public function test_direct_clearance_is_entity_specific_and_does_not_create_action_grants(): void
    {
        $this->direct($this->organization);
        DB::table('customer_business_associations')->insert(['user_id' => $this->userId, 'business_id' => $this->shop, 'active' => true]);
        DB::table('customer_business_scopes')->insert(['user_id' => $this->userId, 'business_id' => $this->shop]);
        $this->assertSame(DataClassification::Sensitive, EffectiveClearance::resolve($this->userId, $this->organization));
        $this->assertSame(DataClassification::Normal, EffectiveClearance::resolve($this->userId, $this->shop));
        $this->assertFalse(EffectiveGrants::for($this->userId, $this->organization)->exists());
        DB::table('user_clearance_grants')->where('user_id', $this->userId)->delete();
        $this->assertSame(DataClassification::Normal, EffectiveClearance::resolve($this->userId, $this->organization));
    }

    public function test_role_clearance_is_independent_of_permissions_and_removed_by_archival_or_unassignment(): void
    {
        $role = $this->role($this->organization);
        $this->assertSame(DataClassification::Sensitive, EffectiveClearance::resolve($this->userId, $this->organization));
        $this->assertFalse(EffectiveGrants::for($this->userId, $this->organization)->exists());
        DB::table('organization_business_roles')->where('id', $role)->update(['archived' => true]);
        $this->assertSame(DataClassification::Normal, EffectiveClearance::resolve($this->userId, $this->organization));
        DB::table('organization_business_roles')->where('id', $role)->update(['archived' => false]);
        DB::table('organization_role_assignments')->where('role_id', $role)->delete();
        $this->assertSame(DataClassification::Normal, EffectiveClearance::resolve($this->userId, $this->organization));
    }

    public function test_union_of_clearance_sources_never_overrides_scope_or_account_state(): void
    {
        $this->direct($this->organization);
        $this->role($this->organization);
        DB::table('user_clearance_grants')->where('user_id', $this->userId)->update(['classification' => 'normal']);
        $this->assertSame(DataClassification::Sensitive, EffectiveClearance::resolve($this->userId, $this->organization));
        DB::table('customer_business_scopes')->where('user_id', $this->userId)->delete();
        $this->assertNull(EffectiveClearance::resolve($this->userId, $this->organization));
        DB::table('customer_business_scopes')->insert(['user_id' => $this->userId, 'business_id' => $this->organization]);
        DB::table('customer_accounts')->where('user_id', $this->userId)->update(['state' => 'Suspended']);
        $this->assertNull(EffectiveClearance::resolve($this->userId, $this->organization));
    }
    public function test_clearance_revocation_requires_dedicated_authority_and_records_audit(): void
    {
        $this->direct($this->organization);
        $grant = DB::table('user_clearance_grants')->where('user_id', $this->userId)->value('id');
        $service = app(\App\Authorization\ClearanceAdministration::class);
        try {
            $service->revoke($this->userId, $this->organization, 'user', $grant, 'Remove elevation');
            $this->fail('Missing dedicated authority must deny revocation.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame(DataClassification::Sensitive, EffectiveClearance::resolve($this->userId, $this->organization));
        DB::table('customer_permissions')->insert(['user_id' => $this->userId, 'business_id' => $this->organization, 'action' => 'data_clearance.manage']);
        $this->assertTrue($service->revoke($this->userId, $this->organization, 'user', $grant, 'Remove elevation'));
        $this->assertSame(DataClassification::Normal, EffectiveClearance::resolve($this->userId, $this->organization));
        $this->assertDatabaseHas('portal_events', ['action' => 'authorization.clearance_revoked', 'subject_id' => $grant, 'actor_id' => $this->userId]);
    }

    public function test_role_clearance_revocation_is_bound_to_the_role_business(): void
    {
        $role = $this->role($this->organization);
        $grant = DB::table('role_clearance_grants')->where('role_id', $role)->value('id');
        DB::table('customer_business_associations')->insert(['user_id' => $this->userId, 'business_id' => $this->shop, 'active' => true]);
        DB::table('customer_business_scopes')->insert(['user_id' => $this->userId, 'business_id' => $this->shop]);
        foreach ([$this->organization, $this->shop] as $business) {
            DB::table('customer_permissions')->insert(['user_id' => $this->userId, 'business_id' => $business, 'action' => 'data_clearance.manage']);
        }
        $service = app(\App\Authorization\ClearanceAdministration::class);
        try {
            $service->revoke($this->userId, $this->shop, 'role', $grant, 'Wrong entity');
            $this->fail('Foreign grant must not be revoked.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
        $this->assertSame(DataClassification::Sensitive, EffectiveClearance::resolve($this->userId, $this->organization));
        $this->assertTrue($service->revoke($this->userId, $this->organization, 'role', $grant, 'Remove role elevation'));
        $this->assertSame(DataClassification::Normal, EffectiveClearance::resolve($this->userId, $this->organization));
    }
    private function clearanceOperator(string $code, bool $reviewer = false): string
    {
        $id = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $id, 'code' => $code, 'email' => $code.'@test.invalid', 'password' => 'unused']);
        DB::table('customer_accounts')->insert(['user_id' => $id, 'tenant_id' => $this->tenantId, 'state' => 'Active']);
        DB::table('customer_business_associations')->insert(['user_id' => $id, 'business_id' => $this->organization, 'active' => true]);
        DB::table('customer_business_scopes')->insert(['user_id' => $id, 'business_id' => $this->organization]);
        foreach ($reviewer ? ['data_clearance.manage', ...array_values(\App\Authorization\EntityRoleAccess::CLEARANCE_REVIEW_PERMISSIONS), \App\Authorization\EntityRoleAccess::ROLE_REVIEW_PERMISSIONS[\App\Approval\ApprovalPolicySources::ASSIGN]] : ['data_clearance.manage'] as $action) {
            DB::table('customer_permissions')->insert(['user_id' => $id, 'business_id' => $this->organization, 'action' => $action]);
        }

        return $id;
    }

    private function clearancePolicy(array $reviewers, int $required = 1, string $operation = 'user_clearance'): void
    {
        DB::table('role_approval_policies')->insert(['business_id' => $this->organization, 'operation' => $operation,
            'stages' => json_encode([['reviewers' => $reviewers, 'required' => $required]], JSON_THROW_ON_ERROR)]);
    }

    public function test_clearance_management_and_review_discovery_are_exact_and_independent(): void
    {
        $manager = $this->clearanceOperator('CL0001');
        $reviewer = $this->clearanceOperator('CL0002', true);
        DB::table('customer_permissions')->where('user_id', $reviewer)->whereIn('action', ['data_clearance.manage', 'data_clearance.review_role'])->delete();
        $role = $this->ordinaryClearanceRole();
        $foreignRole = (string) Str::uuid7();
        DB::table('organization_business_roles')->insert(['id' => $foreignRole, 'business_id' => $this->shop, 'name' => 'Foreign role']);
        $service = app(\App\Authorization\ClearanceChanges::class);
        $admin = app(\App\Authorization\ClearanceAdministration::class);
        $this->assertSame([$this->organization], $service->businesses($manager, false, '')->getCollection()->pluck('id')->all());
        $this->assertTrue($service->businesses($manager, false, '')->getCollection()->first()['can_execute']);
        $this->assertFalse($service->businesses($reviewer, false, '')->getCollection()->first()['can_execute']);
        $this->assertCount(0, $service->businesses($reviewer, true, '')->items());
        $users = $service->candidates($manager, $this->organization, false, '')->getCollection()->pluck('id')->all();
        $this->assertContains($this->userId, $users);
        $this->assertNotContains($manager, $users);
        $this->assertSame([$role], $service->candidates($manager, $this->organization, true, '')->getCollection()->pluck('id')->all());
        foreach ([
            fn () => $service->candidates($reviewer, $this->organization, false, ''),
            fn () => $admin->grants($reviewer, $this->organization, false),
            fn () => $service->candidates($manager, $this->shop, true, ''),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('Discovery must not expose unauthorized management data.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
        $this->clearancePolicy([$reviewer]);
        $request = $service->request($manager, $this->organization, $this->userId, 'Sensitive administration');
        $this->assertSame('pending', $request['status']);
        $row = $service->pending($reviewer, $this->organization)[0];
        $this->assertSame('MB0001', $row['target_label']);
        $this->assertSame('CL0001', $row['requester_code']);
        $this->assertSame(['MB0001'], $row['beneficiary_codes']);
        $this->assertTrue($row['can_decide']);
        $this->assertSame('approved', $service->decide($reviewer, $this->organization, $request['id'], 'approve')['status']);
        $grants = $admin->grants($manager, $this->organization, false)->getCollection();
        $this->assertSame('MB0001', $grants->first()->label);
        $this->assertNotContains($this->userId, $service->candidates($manager, $this->organization, false, '')->getCollection()->pluck('id')->all());
        $this->assertTrue($admin->revoke($manager, $this->organization, 'user', $grants->first()->id, 'Remove elevation'));
        $this->assertCount(0, $admin->grants($manager, $this->organization, false)->items());
        DB::table('customer_business_scopes')->where(['user_id' => $this->userId, 'business_id' => $this->organization])->delete();
        $this->assertNotContains($this->userId, $service->candidates($manager, $this->organization, false, '')->getCollection()->pluck('id')->all());
        $this->assertCount(0, $service->candidates($manager, $this->organization, true, '')->items());
    }

    public function test_clearance_policy_and_review_permissions_are_independent_of_assignment_and_each_other(): void
    {
        $requester = $this->clearanceOperator('CL0001');
        $userReviewer = $this->clearanceOperator('CL0002', true);
        $roleReviewer = $this->clearanceOperator('CL0003', true);
        DB::table('customer_permissions')->where('user_id', $userReviewer)->whereIn('action', ['data_clearance.manage', 'data_clearance.review_role'])->delete();
        DB::table('customer_permissions')->where('user_id', $roleReviewer)->whereIn('action', ['data_clearance.manage', 'data_clearance.review_user'])->delete();
        $this->clearancePolicy([$requester], 1, 'assign');
        $this->clearancePolicy([$userReviewer]);
        $this->clearancePolicy([$roleReviewer], 1, 'role_clearance');
        $service = app(\App\Authorization\ClearanceChanges::class);
        $role = $this->ordinaryClearanceRole();
        $request = $service->request($requester, $this->organization, $this->userId, 'User elevation');
        $roleRequest = $service->requestRole($requester, $this->organization, $role, 'Role elevation');
        $this->assertSame('pending', $request['status']);
        $this->assertSame('pending', $roleRequest['status']);
        $this->assertTrue($service->pending($userReviewer, $this->organization)[0]['can_decide']);
        $this->assertFalse($service->pending($requester, $this->organization)[0]['can_decide']);
        $this->assertTrue($service->pending($roleReviewer, $this->organization, true)[0]['can_decide']);
        foreach ([
            fn () => $service->decide($roleReviewer, $this->organization, $request['id'], 'approve'),
            fn () => $service->decide($userReviewer, $this->organization, $roleRequest['id'], 'approve', true),
            fn () => $service->request($userReviewer, $this->organization, $this->userId, 'Unauthorized execution'),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('Review authority must not cross operations or grant execution authority.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
        $this->assertDatabaseCount('user_clearance_grants', 0);
        $this->assertDatabaseCount('role_clearance_grants', 0);
        // A committed grant changes the business epoch and invalidates the other frozen request.
        $this->assertSame('approved', $service->decide($userReviewer, $this->organization, $request['id'], 'approve')['status']);
        $this->assertSame('invalidated', $service->decide($roleReviewer, $this->organization, $roleRequest['id'], 'approve', true)['status']);
        $this->assertDatabaseCount('user_clearance_grants', 1);
        $this->assertDatabaseCount('role_clearance_grants', 0);
    }

    public function test_inactive_clearance_review_permission_blocks_frozen_reviewer(): void
    {
        $requester = $this->clearanceOperator('CL0001');
        $reviewer = $this->clearanceOperator('CL0002', true);
        DB::table('customer_permissions')->where(['user_id' => $reviewer, 'action' => 'data_clearance.manage'])->delete();
        $this->clearancePolicy([$reviewer]);
        $service = app(\App\Authorization\ClearanceChanges::class);
        $request = $service->request($requester, $this->organization, $this->userId, 'Independent review');
        DB::table('permission_definitions')->where('code', 'data_clearance.review_user')->update(['active' => false]);
        try {
            $service->decide($reviewer, $this->organization, $request['id'], 'approve');
            $this->fail('Inactive review permission must not authorize a decision.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertDatabaseCount('user_clearance_grants', 0);
    }

    public function test_assignment_policy_alone_does_not_govern_clearance(): void
    {
        $requester = $this->clearanceOperator('CL0001');
        $this->clearancePolicy([$requester], 1, 'assign');
        $service = app(\App\Authorization\ClearanceChanges::class);
        $this->assertSame('executed', $service->request($requester, $this->organization, $this->userId, 'No user-clearance policy')['status']);
        $this->assertDatabaseCount('authorization_clearance_changes', 0);
    }

    public function test_sensitive_direct_grant_waits_for_independent_quorum_and_cannot_be_replayed(): void
    {
        $requester = $this->clearanceOperator('CL0001');
        $first = $this->clearanceOperator('CL0002', true);
        $second = $this->clearanceOperator('CL0003', true);
        $this->clearancePolicy([$first, $second], 2);
        $service = app(\App\Authorization\ClearanceChanges::class);
        $request = $service->request($requester, $this->organization, $this->userId, 'Review required');
        $this->assertSame('pending', $request['status']);
        $this->assertSame(DataClassification::Normal, EffectiveClearance::resolve($this->userId, $this->organization));
        $this->assertSame('pending', $service->decide($first, $this->organization, $request['id'], 'approve')['status']);
        $this->assertSame(DataClassification::Normal, EffectiveClearance::resolve($this->userId, $this->organization));
        $this->assertSame('approved', $service->decide($second, $this->organization, $request['id'], 'approve')['status']);
        $this->assertSame(DataClassification::Sensitive, EffectiveClearance::resolve($this->userId, $this->organization));
        $this->assertDatabaseCount('user_clearance_grants', 1);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $service->decide($second, $this->organization, $request['id'], 'approve');
    }

    public function test_clearance_request_rejects_a_reduced_frozen_quorum(): void
    {
        $requester = $this->clearanceOperator('CL0001');
        $first = $this->clearanceOperator('CL0002', true);
        $second = $this->clearanceOperator('CL0003', true);
        $this->clearancePolicy([$first, $second], 2);
        $service = app(\App\Authorization\ClearanceChanges::class);
        $request = $service->request($requester, $this->organization, $this->userId, 'Two reviewers required');
        $row = DB::table('authorization_clearance_changes')->where('id', $request['id']);
        $stages = json_decode($row->value('stages'), true, flags: JSON_THROW_ON_ERROR);
        $stages[0]['required'] = 1;
        $row->update(['stages' => json_encode($stages, JSON_THROW_ON_ERROR)]);
        $this->assertSame('invalidated', $service->decide($first, $this->organization, $request['id'], 'approve')['status']);
        $this->assertDatabaseCount('user_clearance_grants', 0);
    }

    public function test_clearance_request_invalidates_after_beneficiary_session_epoch_changes(): void
    {
        $requester = $this->clearanceOperator('CL0001');
        $reviewer = $this->clearanceOperator('CL0002', true);
        $this->clearancePolicy([$reviewer]);
        $service = app(\App\Authorization\ClearanceChanges::class);
        $request = $service->request($requester, $this->organization, $this->userId, 'Review required');
        DB::table('customer_accounts')->where('user_id', $this->userId)->increment('session_version');
        $this->assertSame('invalidated', $service->decide($reviewer, $this->organization, $request['id'], 'approve')['status']);
        $this->assertDatabaseCount('user_clearance_grants', 0);
    }

    public function test_authorized_clearance_request_executes_without_configured_policy(): void
    {
        $requester = $this->clearanceOperator('CL0001');
        $result = app(\App\Authorization\ClearanceChanges::class)->request($requester, $this->organization, $this->userId, 'No policy');
        $this->assertSame(['status' => 'executed'], $result);
        $this->assertDatabaseCount('user_clearance_grants', 1);
        $this->assertDatabaseCount('authorization_clearance_changes', 0);
        $this->assertSame(DataClassification::Sensitive, EffectiveClearance::resolve($this->userId, $this->organization));
    }

    public function test_clearance_request_is_invalidated_when_beneficiary_loses_scope(): void
    {
        $requester = $this->clearanceOperator('CL0001');
        $reviewer = $this->clearanceOperator('CL0002', true);
        $this->clearancePolicy([$reviewer]);
        $service = app(\App\Authorization\ClearanceChanges::class);
        $request = $service->request($requester, $this->organization, $this->userId, 'Review required');
        DB::table('customer_business_scopes')->where('user_id', $this->userId)->delete();
        $this->assertSame('invalidated', $service->decide($reviewer, $this->organization, $request['id'], 'approve')['status']);
        $this->assertDatabaseCount('user_clearance_grants', 0);
    }

    public function test_clearance_request_cannot_be_self_approved_or_rejected_into_a_grant(): void
    {
        $requester = $this->clearanceOperator('CL0001', true);
        $reviewer = $this->clearanceOperator('CL0002', true);
        $this->clearancePolicy([$requester, $reviewer]);
        $service = app(\App\Authorization\ClearanceChanges::class);
        $request = $service->request($requester, $this->organization, $this->userId, 'Review required');
        try {
            $service->decide($requester, $this->organization, $request['id'], 'approve');
            $this->fail('Self approval must be denied.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame('rejected', $service->decide($reviewer, $this->organization, $request['id'], 'reject')['status']);
        $this->assertDatabaseCount('user_clearance_grants', 0);
    }

    private function sensitiveUnassignedRole(): string
    {
        $role = $this->role($this->organization);
        DB::table('organization_role_assignments')->where('role_id', $role)->delete();

        return $role;
    }

    public function test_sensitive_role_assignment_requires_clearance_authority_and_respects_configured_policy(): void
    {
        $role = $this->sensitiveUnassignedRole();
        $requester = $this->clearanceOperator('CL0001');
        $reviewer = $this->clearanceOperator('CL0002', true);
        DB::table('customer_permissions')->insert(['user_id' => $requester, 'business_id' => $this->organization, 'action' => 'entity_roles.manage']);
        $service = app(\App\Authorization\EntityRoles::class);
        DB::table('customer_permissions')->where(['user_id' => $requester, 'action' => 'data_clearance.manage'])->delete();
        try {
            $service->assign($requester, $this->organization, $role, $this->userId, 1);
            $this->fail('Role management alone must not confer Sensitive clearance.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        DB::table('customer_permissions')->insert(['user_id' => $requester, 'business_id' => $this->organization, 'action' => 'data_clearance.manage']);
        $this->clearancePolicy([$requester], 1, 'assign');
        try {
            $service->assign($requester, $this->organization, $role, $this->userId, 1);
            $this->fail('A caller-supplied reviewer cannot replace a configured Sensitive assignment policy.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('approval', $exception->errors());
        }
        $this->assertDatabaseCount('organization_role_assignments', 0);
        $this->assertDatabaseCount('entity_role_changes', 0);
        $this->assertSame(DataClassification::Normal, EffectiveClearance::resolve($this->userId, $this->organization));
    }

    public function test_sensitive_role_assignment_waits_for_independent_clearance_reviewers(): void
    {
        $role = $this->sensitiveUnassignedRole();
        $requester = $this->clearanceOperator('CL0001');
        $first = $this->clearanceOperator('CL0002', true);
        $second = $this->clearanceOperator('CL0003', true);
        DB::table('customer_permissions')->insert(['user_id' => $requester, 'business_id' => $this->organization, 'action' => 'entity_roles.manage']);
        $this->clearancePolicy([$first, $second], 2, 'assign');
        $service = app(\App\Authorization\EntityRoles::class);
        $change = $service->assign($requester, $this->organization, $role, $this->userId, 1);
        $this->assertSame('pending', $change['status']);
        $this->assertSame(DataClassification::Normal, EffectiveClearance::resolve($this->userId, $this->organization));
        $this->assertSame('pending', $service->decide($first, $this->organization, $change['id'], 'approve')['status']);
        $this->assertSame(DataClassification::Normal, EffectiveClearance::resolve($this->userId, $this->organization));
        $this->assertSame('approved', $service->decide($second, $this->organization, $change['id'], 'approve')['status']);
        $this->assertSame(DataClassification::Sensitive, EffectiveClearance::resolve($this->userId, $this->organization));
        $this->assertDatabaseCount('organization_role_assignments', 1);
    }

    public function test_sensitive_assignment_invalidates_when_clearance_changes_during_approval(): void
    {
        $role = $this->sensitiveUnassignedRole();
        $requester = $this->clearanceOperator('CL0001');
        $reviewer = $this->clearanceOperator('CL0002', true);
        DB::table('customer_permissions')->insert(['user_id' => $requester, 'business_id' => $this->organization, 'action' => 'entity_roles.manage']);
        $this->clearancePolicy([$reviewer], 1, 'assign');
        $service = app(\App\Authorization\EntityRoles::class);
        $change = $service->assign($requester, $this->organization, $role, $this->userId, 1);
        DB::table('role_clearance_grants')->where('role_id', $role)->update(['reason' => 'Different reviewed grant']);
        $this->assertSame('invalidated', $service->decide($reviewer, $this->organization, $change['id'], 'approve')['status']);
        $this->assertDatabaseCount('organization_role_assignments', 0);
    }

    public function test_role_assignment_without_clearance_authority_cannot_elevate_sensitive_access(): void
    {
        $actor = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $actor, 'code' => 'MB0002', 'email' => 'legacy-sensitive@test.invalid', 'password' => 'unused']);
        DB::table('portal_grants')->insert(['user_id' => $actor, 'business_id' => $this->portal, 'permission' => 'organization_users.manage']);
        DB::table('entity_user_scopes')->insert(['user_id' => $actor, 'business_id' => $this->portal]);
        DB::table('customer_business_associations')->insert(['user_id' => $this->userId, 'business_id' => $this->shop, 'active' => true]);
        DB::table('customer_business_scopes')->insert(['user_id' => $this->userId, 'business_id' => $this->shop]);
        $role = $this->role($this->shop);
        DB::table('organization_role_assignments')->where('role_id', $role)->delete();
        DB::table('organization_role_permissions')->insert(['role_id' => $role, 'action' => 'mapping.confirm']);
        $workflow = app(\App\Authorization\EntityRoles::class);
        try {
            $workflow->assign($actor, $this->shop, $role, $this->userId, 1);
            $this->fail('Role assignment must not elevate clearance without authority.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertDatabaseCount('entity_role_changes', 0);
        $this->assertDatabaseCount('organization_role_assignments', 0);
        $this->assertSame(DataClassification::Normal, EffectiveClearance::resolve($this->userId, $this->shop));
    }

    private function ordinaryClearanceRole(): string
    {
        $role = $this->role($this->organization);
        DB::table('role_clearance_grants')->where('role_id', $role)->delete();

        return $role;
    }

    public function test_role_clearance_grant_waits_for_quorum_and_does_not_create_direct_grants(): void
    {
        $role = $this->ordinaryClearanceRole();
        $requester = $this->clearanceOperator('CL0001');
        $first = $this->clearanceOperator('CL0002', true);
        $second = $this->clearanceOperator('CL0003', true);
        $this->clearancePolicy([$first, $second], 2, 'role_clearance');
        $service = app(\App\Authorization\ClearanceChanges::class);
        $request = $service->requestRole($requester, $this->organization, $role, 'Role elevation');
        $this->assertSame('pending', $request['status']);
        $this->assertSame([$this->userId], $service->pending($first, $this->organization, true)[0]['beneficiaries']);
        $this->assertSame('pending', $service->decide($first, $this->organization, $request['id'], 'approve', true)['status']);
        $this->assertSame(DataClassification::Normal, EffectiveClearance::resolve($this->userId, $this->organization));
        $this->assertSame('approved', $service->decide($second, $this->organization, $request['id'], 'approve', true)['status']);
        $this->assertSame(DataClassification::Sensitive, EffectiveClearance::resolve($this->userId, $this->organization));
        $this->assertDatabaseCount('role_clearance_grants', 1);
        $this->assertDatabaseCount('user_clearance_grants', 0);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $service->decide($second, $this->organization, $request['id'], 'approve', true);
    }

    public function test_role_clearance_grant_invalidates_when_membership_changes(): void
    {
        $role = $this->ordinaryClearanceRole();
        $requester = $this->clearanceOperator('CL0001');
        $reviewer = $this->clearanceOperator('CL0002', true);
        $member = $this->clearanceOperator('CL0003');
        $this->clearancePolicy([$reviewer], 1, 'role_clearance');
        $service = app(\App\Authorization\ClearanceChanges::class);
        $request = $service->requestRole($requester, $this->organization, $role, 'Role elevation');
        DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $member]);
        $this->assertSame('invalidated', $service->decide($reviewer, $this->organization, $request['id'], 'approve', true)['status']);
        $this->assertDatabaseCount('role_clearance_grants', 0);
    }

    public function test_role_clearance_grant_excludes_beneficiaries_and_rejects_cross_entity_and_archived_roles(): void
    {
        $role = $this->ordinaryClearanceRole();
        $requester = $this->clearanceOperator('CL0001', true);
        $reviewer = $this->clearanceOperator('CL0002', true);
        DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $requester]);
        $this->clearancePolicy([$requester, $reviewer], 1, 'role_clearance');
        $service = app(\App\Authorization\ClearanceChanges::class);
        foreach ([$this->organization, $this->shop] as $business) {
            try {
                $service->requestRole($requester, $business, $role, 'Self or foreign elevation');
                $this->fail('The request must be denied.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
        DB::table('organization_role_assignments')->where(['role_id' => $role, 'user_id' => $requester])->delete();
        DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $reviewer]);
        try {
            $service->requestRole($requester, $this->organization, $role, 'Beneficiary reviewer');
            $this->fail('A beneficiary cannot be the sole independent reviewer.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('approval', $exception->errors());
        }
        DB::table('organization_business_roles')->where('id', $role)->update(['archived' => true]);
        try {
            $service->requestRole($requester, $this->organization, $role, 'Archived elevation');
            $this->fail('Archived role cannot be elevated.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }
        $this->assertDatabaseCount('role_clearance_grants', 0);
        $this->assertDatabaseCount('authorization_role_clearance_changes', 0);
    }

    public function test_role_clearance_grant_invalidates_when_a_member_loses_scope(): void
    {
        $role = $this->ordinaryClearanceRole();
        $requester = $this->clearanceOperator('CL0001');
        $reviewer = $this->clearanceOperator('CL0002', true);
        $this->clearancePolicy([$reviewer], 1, 'role_clearance');
        $service = app(\App\Authorization\ClearanceChanges::class);
        $request = $service->requestRole($requester, $this->organization, $role, 'Role elevation');
        DB::table('customer_business_scopes')->where('user_id', $this->userId)->delete();
        $this->assertSame('invalidated', $service->decide($reviewer, $this->organization, $request['id'], 'approve', true)['status']);
        $this->assertDatabaseCount('role_clearance_grants', 0);
    }

    /** A pending clearance request past its own expires_at must be swept to expired when a new one is requested, not block it with 409. */
    public function test_a_new_clearance_request_sweeps_an_expired_pending_request_instead_of_conflicting(): void
    {
        $requester = $this->clearanceOperator('CL0001');
        $this->clearancePolicy([$this->clearanceOperator('CL0002', true)]);
        $service = app(\App\Authorization\ClearanceChanges::class);

        $stale = $service->request($requester, $this->organization, $this->userId, 'Stale elevation');
        $this->assertSame('pending', $stale['status']);
        DB::table('authorization_clearance_changes')->where('id', $stale['id'])->update(['expires_at' => now()->subMinute()]);

        $fresh = $service->request($requester, $this->organization, $this->userId, 'Fresh elevation');

        $this->assertSame('pending', $fresh['status'], 'a fresh clearance request must not be blocked by a stale expired one');
        $this->assertNotSame($stale['id'], $fresh['id']);
        $this->assertDatabaseHas('authorization_clearance_changes', ['id' => $stale['id'], 'status' => 'expired']);
        $this->assertDatabaseHas('authorization_clearance_changes', ['id' => $fresh['id'], 'status' => 'pending']);
    }
}
