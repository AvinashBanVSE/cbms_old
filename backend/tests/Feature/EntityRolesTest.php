<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Approval\ApprovalPolicyChanges;
use App\Approval\ApprovalPolicySources;
use App\Authorization\CustomerBusinessAccess;
use App\Authorization\EntityRoleAccess;
use App\Authorization\EntityRoles;
use App\Authorization\MainPortalAccess;
use App\Authorization\OrganizationOnboardingAccess;
use App\Authorization\ProviderAccess;
use App\Authorization\RestrictionChanges;
use App\Authorization\ScopeAdministration;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class EntityRolesTest extends TestCase
{
    use RefreshDatabase;

    private string $portal;

    private User $owner;

    private User $reviewer;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->portal = $this->entity('Main Portal');
        DB::table('portal_installation')->where('id', 1)->update(['portal_id' => $this->portal, 'stage' => 'ready']);
        $this->owner = $this->user();
        $this->reviewer = $this->user();
        foreach ([$this->owner, $this->reviewer] as $user) {
            DB::table('portal_grants')->insert(['user_id' => $user->id, 'business_id' => $this->portal, 'permission' => 'organization_users.manage']);
            DB::table('entity_user_scopes')->insert(['user_id' => $user->id, 'business_id' => $this->portal]);
        }
        foreach ([ApprovalPolicyChanges::REVIEW_POLICY, ApprovalPolicyChanges::REVIEW_CATALOGUE, ...array_values(EntityRoleAccess::ROLE_REVIEW_PERMISSIONS), ...array_values(EntityRoleAccess::RESTRICTION_REVIEW_PERMISSIONS)] as $permission) {
            DB::table('portal_grants')->insert(['user_id' => $this->reviewer->id, 'business_id' => $this->portal, 'permission' => $permission]);
        }
        foreach (ApprovalPolicyChanges::ACTION_REVIEW_PERMISSIONS as $operation => $permission) {
            if ($operation !== ApprovalPolicySources::PROVISION) {
                DB::table('portal_grants')->insert(['user_id' => $this->reviewer->id, 'business_id' => $this->portal, 'permission' => $permission]);
            }
        }
        $this->actingAs($this->owner);
    }

    public function test_role_assignment_and_edit_require_distinct_review_capabilities(): void
    {
        [$business, $beneficiary] = $this->context('Shop');
        $role = $this->createRole($business, ['mapping.initiate']);
        $reviewer = $this->user();
        $grant = ['user_id' => $reviewer->id, 'business_id' => $this->portal];
        $assign = EntityRoleAccess::ROLE_REVIEW_PERMISSIONS[ApprovalPolicySources::ASSIGN];
        $edit = EntityRoleAccess::ROLE_REVIEW_PERMISSIONS[ApprovalPolicySources::EDIT];
        DB::table('entity_user_scopes')->insert($grant);
        DB::table('portal_grants')->insert([...$grant, 'permission' => 'organization_users.manage']);
        $this->configureApproval($business, ApprovalPolicySources::ASSIGN, [$reviewer->id]);
        $this->assign($business, $role, $beneficiary)->assertUnprocessable();
        DB::table('portal_grants')->where($grant)->delete();
        DB::table('portal_grants')->insert([...$grant, 'permission' => $assign]);
        DB::table('permission_definitions')->where('code', $assign)->update(['active' => false]);
        $this->assign($business, $role, $beneficiary)->assertUnprocessable();
        $this->assertDatabaseHas('portal_grants', [...$grant, 'permission' => $assign]);
        DB::table('permission_definitions')->where('code', $assign)->update(['active' => true]);
        $id = $this->assign($business, $role, $beneficiary)->assertAccepted()->json('id');
        $inbox = $this->url($business).'/approvals';
        $this->actingAs($reviewer)->getJson($inbox)->assertOk()->assertJsonPath('data.0.can_decide', true);
        $this->assign($business, $role, $beneficiary)->assertForbidden();
        $this->actingAs($this->owner)->postJson($inbox.'/'.$id.'/decision', ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($reviewer)->postJson($inbox.'/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->actingAs($this->owner);
        $this->configureApproval($business, ApprovalPolicySources::EDIT, [$reviewer->id]);
        $body = ['name' => 'Edited', 'actions' => ['mapping.confirm'], 'grant_actions' => [], 'expected_version' => 1];
        $path = $this->url($business).'/'.$role;
        $this->putJson($path, $body)->assertUnprocessable();
        DB::table('portal_grants')->insert([...$grant, 'permission' => $edit]);
        $change = $this->putJson($path, $body)->assertAccepted()->json('id');
        DB::table('portal_grants')->where([...$grant, 'permission' => $edit])->delete();
        $this->actingAs($reviewer)->getJson($inbox)->assertOk()->assertJsonCount(0, 'data');
        $this->postJson($inbox.'/'.$change.'/decision', ['decision' => 'approve'])->assertForbidden();
        $this->assertDatabaseHas('organization_role_permissions', ['role_id' => $role, 'action' => 'mapping.initiate']);
        DB::table('portal_grants')->insert([...$grant, 'permission' => $edit]);
        $this->postJson($inbox.'/'.$change.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('organization_role_permissions', ['role_id' => $role, 'action' => 'mapping.confirm']);
        $this->assertDatabaseHas('organization_role_assignments', ['role_id' => $role, 'user_id' => $beneficiary->id]);
    }

    public function test_governed_revocation_is_independent_and_freezes_the_exact_request(): void
    {
        [$business, $user] = $this->context('Shop');
        $role = $this->createRole($business, ['mapping.initiate']);
        $this->assign($business, $role, $user)->assertOk();
        $this->grantPolicyManagement();
        $reviewer = $this->user();
        $grant = ['user_id' => $reviewer->id, 'business_id' => $this->portal];
        DB::table('entity_user_scopes')->insert($grant);
        $assignPermission = EntityRoleAccess::ROLE_REVIEW_PERMISSIONS[ApprovalPolicySources::ASSIGN];
        $revokePermission = EntityRoleAccess::ROLE_REVIEW_PERMISSIONS[ApprovalPolicySources::REVOKE];
        DB::table('portal_grants')->insert([...$grant, 'permission' => $assignPermission]);
        $policy = '/api/v1/authorization/operation-policies/'.$business.'/revoke';
        $proposal = ['expected_version' => 0, 'stages' => [['reviewers' => [$reviewer->id], 'required' => 1]],
            'reason' => 'Independent removal review', 'expiry_minutes' => 10];
        $this->putJson($policy, $proposal)->assertUnprocessable();
        DB::table('portal_grants')->insert([...$grant, 'permission' => $revokePermission]);
        $this->getJson($policy.'/reviewers?search='.$reviewer->code)->assertOk()->assertJsonPath('data.0.id', $reviewer->id);
        $this->putJson($policy, $proposal)->assertOk();
        $path = $this->url($business).'/'.$role.'/revoke';
        $body = ['code' => $user->code, 'reason' => 'Ordinary removal'];
        $id = $this->postJson($path, $body)->assertAccepted()->json('id');
        $this->postJson($path, $body)->assertAccepted()->assertJsonPath('id', $id);
        $this->postJson($path, [...$body, 'reason' => 'Different reason'])->assertConflict();
        $this->assertDatabaseHas('organization_role_assignments', ['role_id' => $role, 'user_id' => $user->id]);
        $this->assertDatabaseHas('entity_role_changes', ['id' => $id, 'operation' => 'revoke', 'reason' => $body['reason']]);
        $inbox = $this->url($business).'/approvals';
        DB::table('portal_grants')->where([...$grant, 'permission' => $revokePermission])->delete();
        $this->actingAs($reviewer)->getJson($inbox)->assertOk()->assertJsonCount(0, 'data');
        $this->postJson($inbox.'/'.$id.'/decision', ['decision' => 'approve'])->assertForbidden();
        DB::table('portal_grants')->insert([...$grant, 'permission' => $revokePermission]);
        $this->getJson($inbox)->assertOk()->assertJsonPath('data.0.operation', 'revoke')->assertJsonPath('data.0.can_decide', true);
        $this->postJson($path, $body)->assertForbidden();
        $this->postJson($inbox.'/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseMissing('organization_role_assignments', ['role_id' => $role, 'user_id' => $user->id]);
        $this->postJson($inbox.'/'.$id.'/decision', ['decision' => 'approve'])->assertConflict();
        $this->actingAs($this->owner);
        $this->assign($business, $role, $user)->assertOk();
        $stale = $this->postJson($path, $body)->assertAccepted()->json('id');
        DB::table('entity_role_changes')->where('id', $stale)->update(['reason' => 'Tampered reason']);
        $this->actingAs($reviewer)->postJson($inbox.'/'.$stale.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseHas('organization_role_assignments', ['role_id' => $role, 'user_id' => $user->id]);
        $this->actingAs($this->owner);
        $pending = $this->postJson($path, $body)->assertAccepted()->json('id');
        $this->postJson($path, [...$body, 'emergency' => true])->assertOk()->assertJsonPath('assigned', false);
        $this->assertDatabaseHas('entity_role_changes', ['id' => $pending, 'status' => 'invalidated']);
        $this->assertDatabaseMissing('organization_role_assignments', ['role_id' => $role, 'user_id' => $user->id]);
    }

    public function test_structural_parent_reviewer_requires_exact_review_permission_and_child_scope(): void
    {
        [$business, $beneficiary, $tenant] = $this->context('Shop');
        $parent = DB::table('business_identities')->where('id', $business)->value('parent_id');
        $sibling = $this->entity('Distributor', $parent);
        $reviewer = $this->user();
        DB::table('customer_accounts')->insert(['user_id' => $reviewer->id, 'tenant_id' => $tenant, 'state' => 'Active']);
        foreach ([$parent, $business, $sibling] as $entity) {
            DB::table('customer_business_associations')->insert(['user_id' => $reviewer->id, 'business_id' => $entity, 'active' => true]);
        }
        foreach ([$parent, $business] as $entity) {
            DB::table('customer_business_scopes')->insert(['user_id' => $reviewer->id, 'business_id' => $entity]);
        }
        $permission = EntityRoleAccess::ROLE_REVIEW_PERMISSIONS[ApprovalPolicySources::REVOKE];
        DB::table('customer_permissions')->insert(['user_id' => $reviewer->id, 'business_id' => $parent, 'action' => $permission]);
        $access = app(EntityRoleAccess::class);
        $this->assertTrue($access->roleReviewAuthority($reviewer->id, $business, ApprovalPolicySources::REVOKE));
        $this->assertFalse($access->roleReviewAuthority($reviewer->id, $business, ApprovalPolicySources::ASSIGN));
        $this->assertFalse($access->roleReviewAuthority($reviewer->id, $sibling, ApprovalPolicySources::REVOKE));
        $this->assertFalse($access->manages($reviewer->id, $business));
        $role = $this->createRole($business, ['mapping.initiate']);
        $this->assign($business, $role, $beneficiary)->assertOk();
        $this->grantPolicyManagement();
        $reviewerRole = $this->approverRole($parent, [$reviewer->id]);
        $policy = '/api/v1/authorization/operation-policies/'.$business.'/revoke';
        $this->getJson($policy.'/reviewer-roles')->assertOk()->assertJsonFragment(['id' => $reviewerRole]);
        $this->putJson($policy, ['expected_version' => 0, 'stages' => [['reviewers' => [], 'reviewer_roles' => [$reviewerRole], 'required' => 1]],
            'reason' => 'Parent review', 'expiry_minutes' => null])->assertOk();
        $id = $this->postJson($this->url($business).'/'.$role.'/revoke', ['code' => $beneficiary->code, 'reason' => 'Remove assignment'])->assertAccepted()->json('id');
        $inbox = $this->url($business).'/approvals';
        $this->actingAs($reviewer)->getJson($inbox)->assertOk()->assertJsonPath('data.0.can_decide', true);
        DB::table('customer_business_scopes')->where(['user_id' => $reviewer->id, 'business_id' => $business])->delete();
        $this->postJson($inbox.'/'.$id.'/decision', ['decision' => 'approve'])->assertForbidden();
        $this->assertDatabaseHas('organization_role_assignments', ['role_id' => $role, 'user_id' => $beneficiary->id]);
        DB::table('customer_business_scopes')->insert(['user_id' => $reviewer->id, 'business_id' => $business]);
        $this->postJson($inbox.'/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseMissing('organization_role_assignments', ['role_id' => $role, 'user_id' => $beneficiary->id]);
    }

    public function test_inactive_permission_freezes_role_membership_and_contents(): void
    {
        [$business, $user] = $this->context('Shop');
        $role = $this->createRole($business, ['mapping.initiate', 'mapping.confirm']);
        $this->assign($business, $role, $user)->assertOk();
        $other = $this->user();
        DB::table('permission_definitions')->where('code', 'mapping.initiate')->update(['active' => false]);
        $this->postJson($this->url($business).'/'.$role.'/revoke', ['code' => $user->code, 'reason' => 'Restriction'])->assertUnprocessable();
        $this->assign($business, $role, $other)->assertUnprocessable();
        $this->putJson($this->url($business).'/'.$role, ['name' => 'Manager', 'actions' => ['mapping.confirm'], 'grant_actions' => [], 'expected_version' => 1])->assertUnprocessable();
        $this->assertDatabaseHas('organization_role_assignments', ['role_id' => $role, 'user_id' => $user->id]);
        $this->assertDatabaseHas('organization_role_permissions', ['role_id' => $role, 'action' => 'mapping.initiate']);
        $this->assertFalse(app(EntityRoleAccess::class)->allows($user->id, $business, 'mapping.initiate'));
        $this->assertTrue(app(EntityRoleAccess::class)->allows($user->id, $business, 'mapping.confirm'));
    }

    public function test_unassigned_role_edit_retains_inactive_rows_without_freezing_other_permissions(): void
    {
        [$business] = $this->context('Shop');
        $role = $this->createRole($business, ['mapping.initiate', 'mapping.confirm']);
        DB::table('permission_definitions')->where('code', 'mapping.initiate')->update(['active' => false]);
        $path = $this->url($business).'/'.$role;
        $this->getJson($this->url($business).'/catalogue')->assertOk()->assertJsonFragment(['inactive' => ['mapping.initiate']]);
        $this->putJson($path, ['name' => 'Changed', 'actions' => ['mapping.initiate'], 'grant_actions' => [], 'expected_version' => 1])
            ->assertOk()->assertJsonPath('version', 2);
        $this->assertDatabaseHas('organization_role_permissions', ['role_id' => $role, 'action' => 'mapping.initiate']);
        $this->assertDatabaseMissing('organization_role_permissions', ['role_id' => $role, 'action' => 'mapping.confirm']);
        $this->putJson($path, ['name' => 'Changed', 'actions' => [], 'grant_actions' => ['mapping.initiate'], 'expected_version' => 2])->assertUnprocessable();
        $this->putJson($path, ['name' => 'Changed', 'actions' => ['mapping.initiate'], 'grant_actions' => ['mapping.initiate'], 'expected_version' => 2])->assertUnprocessable();
        $this->assertDatabaseHas('organization_role_permissions', ['role_id' => $role, 'action' => 'mapping.initiate']);
        $this->assertDatabaseMissing('entity_role_grant_limits', ['role_id' => $role, 'action' => 'mapping.initiate']);
    }

    public function test_assigned_role_edit_uses_configured_review_while_retaining_inactive_permission(): void
    {
        [$business, $user] = $this->context('Shop');
        $role = $this->createRole($business, ['mapping.initiate', 'mapping.confirm']);
        $this->assign($business, $role, $user)->assertOk();
        DB::table('permission_definitions')->where('code', 'mapping.initiate')->update(['active' => false]);
        DB::table('role_approval_policies')->insert(['business_id' => $business, 'operation' => 'edit', 'stages' => json_encode([['reviewers' => [$this->reviewer->id], 'required' => 1]], JSON_THROW_ON_ERROR)]);
        $change = $this->putJson($this->url($business).'/'.$role, ['name' => 'Changed', 'actions' => ['mapping.initiate', 'mapping.end'], 'grant_actions' => [], 'expected_version' => 1])
            ->assertAccepted()->json('id');
        $this->assertDatabaseMissing('organization_role_permissions', ['role_id' => $role, 'action' => 'mapping.end']);
        $labels = $this->actingAs($this->reviewer)->getJson($this->url($business).'/approvals')->assertOk()->json('data.0.permission_labels');
        $this->assertSame('Start Business Mapping', $labels['mapping.initiate']);
        $this->assertSame(DB::table('permission_definitions')->where('code', 'mapping.end')->value('name'), $labels['mapping.end']);
        $this->assertCount(2, $labels);
        $this->actingAs($this->reviewer)->postJson($this->url($business).'/approvals/'.$change.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('organization_role_permissions', ['role_id' => $role, 'action' => 'mapping.initiate']);
        $this->assertDatabaseHas('organization_role_permissions', ['role_id' => $role, 'action' => 'mapping.end']);
        $this->assertDatabaseMissing('organization_role_permissions', ['role_id' => $role, 'action' => 'mapping.confirm']);
        $this->assertDatabaseHas('organization_role_assignments', ['role_id' => $role, 'user_id' => $user->id]);
        $this->assertFalse(app(EntityRoleAccess::class)->allows($user->id, $business, 'mapping.initiate'));
    }

    public function test_active_nonassignable_role_contents_can_be_retained_or_removed_but_not_added(): void
    {
        [$business, $user] = $this->context('Shop');
        $role = $this->createRole($business, ['mapping.initiate', 'mapping.confirm']);
        $this->assign($business, $role, $user)->assertOk();
        DB::table('permission_definitions')->where('code', 'mapping.initiate')->update(['assignable' => false]);
        $path = $this->url($business).'/'.$role;
        $catalogue = $this->getJson($this->url($business).'/catalogue')->assertOk()->json();
        $this->assertNotContains('mapping.initiate', $catalogue['data']);
        $this->assertContains('mapping.initiate', $catalogue['removable']);
        $this->assertTrue(app(EntityRoleAccess::class)->allows($user->id, $business, 'mapping.initiate'));
        $this->configureApproval($business, ApprovalPolicySources::EDIT);
        $change = $this->putJson($path, ['name' => 'Retained', 'actions' => ['mapping.initiate'], 'grant_actions' => [], 'expected_version' => 1])
            ->assertAccepted()->json('id');
        $this->actingAs($this->reviewer)->postJson($this->url($business).'/approvals/'.$change.'/decision', ['decision' => 'approve'])
            ->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('organization_role_permissions', ['role_id' => $role, 'action' => 'mapping.initiate']);
        $this->assertDatabaseMissing('organization_role_permissions', ['role_id' => $role, 'action' => 'mapping.confirm']);
        $change = $this->actingAs($this->owner)->putJson($path, ['name' => 'Removed', 'actions' => [], 'grant_actions' => [], 'expected_version' => 2])
            ->assertAccepted()->json('id');
        $this->actingAs($this->reviewer)->postJson($this->url($business).'/approvals/'.$change.'/decision', ['decision' => 'approve'])
            ->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseMissing('organization_role_permissions', ['role_id' => $role, 'action' => 'mapping.initiate']);
        $this->actingAs($this->owner)->putJson($path, ['name' => 'Regrant', 'actions' => ['mapping.initiate'], 'grant_actions' => [], 'expected_version' => 3])
            ->assertUnprocessable();
    }

    public function test_role_edit_requires_removal_ceiling_for_requester_and_reviewer(): void
    {
        [$business, $manager, $tenant] = $this->context('Shop');
        $localReviewer = $this->user();
        $beneficiary = $this->user();
        foreach ([$localReviewer, $beneficiary] as $user) {
            DB::table('customer_accounts')->insert(['user_id' => $user->id, 'tenant_id' => $tenant, 'state' => 'Active']);
            DB::table('customer_business_associations')->insert(['user_id' => $user->id, 'business_id' => $business, 'active' => true]);
            DB::table('customer_business_scopes')->insert(['user_id' => $user->id, 'business_id' => $business]);
        }
        $managerRole = $this->postJson($this->url($business), ['name' => 'Local manager', 'actions' => ['entity_roles.manage'], 'grant_actions' => ['mapping.initiate']])->assertCreated()->json('id');
        $reviewerRole = $this->postJson($this->url($business), ['name' => 'Local reviewer', 'actions' => [EntityRoleAccess::ROLE_REVIEW_PERMISSIONS[ApprovalPolicySources::EDIT]], 'grant_actions' => ['mapping.initiate']])->assertCreated()->json('id');
        $role = $this->createRole($business, ['mapping.initiate', 'mapping.confirm']);
        $this->assign($business, $managerRole, $manager)->assertOk();
        $this->assign($business, $reviewerRole, $localReviewer)->assertOk();
        $this->assign($business, $role, $beneficiary)->assertOk();
        $path = $this->url($business).'/'.$role;
        $body = ['name' => 'Restricted', 'actions' => ['mapping.initiate'], 'grant_actions' => [], 'expected_version' => 1];
        $this->actingAs($manager)->putJson($path, $body)->assertForbidden();
        $this->assertDatabaseHas('organization_role_permissions', ['role_id' => $role, 'action' => 'mapping.confirm']);
        $this->configureApproval($business, ApprovalPolicySources::EDIT, [$localReviewer->id]);
        $this->actingAs($this->owner)->putJson($path, $body)->assertUnprocessable();
        DB::table('entity_role_grant_limits')->insert(['role_id' => $reviewerRole, 'action' => 'mapping.confirm']);
        $id = $this->putJson($path, $body)->assertAccepted()->json('id');
        DB::table('entity_role_grant_limits')->where(['role_id' => $reviewerRole, 'action' => 'mapping.confirm'])->delete();
        $this->actingAs($localReviewer)->postJson($this->url($business).'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertForbidden();
        $this->assertDatabaseHas('organization_role_permissions', ['role_id' => $role, 'action' => 'mapping.confirm']);
    }

    public function test_unassigned_role_edit_cannot_remove_active_permission_outside_local_ceiling(): void
    {
        [$business, $manager] = $this->context('Shop');
        $admin = $this->postJson($this->url($business), ['name' => 'Local manager', 'actions' => ['entity_roles.manage'], 'grant_actions' => ['mapping.initiate']])->assertCreated()->json('id');
        $role = $this->createRole($business, ['mapping.confirm']);
        $this->assign($business, $admin, $manager)->assertOk();
        $this->actingAs($manager)->putJson($this->url($business).'/'.$role, ['name' => 'Cannot remove', 'actions' => [], 'grant_actions' => [], 'expected_version' => 1])->assertForbidden();
        $this->assertDatabaseHas('organization_role_permissions', ['role_id' => $role, 'action' => 'mapping.confirm']);
    }

    public function test_entity_roles_work_in_all_five_contexts_without_implicit_scope(): void
    {
        foreach (['Main Portal', 'Sub-Portal', 'Organization', 'Shop', 'Distributor'] as $kind) {
            [$business, $user, $tenant] = $this->context($kind);
            $action = match ($kind) {
                'Main Portal' => 'audit_trail.view', 'Sub-Portal' => 'provider.organizations.view',
                'Organization' => 'organization_users.provision', default => 'mapping.initiate',
            };
            $role = $this->createRole($business, [$action]);
            if (! in_array($kind, ['Shop', 'Distributor'], true)) {
                $this->configureApproval($business, ApprovalPolicySources::ASSIGN);
            }
            $response = $this->assign($business, $role, $user);
            if (in_array($kind, ['Shop', 'Distributor'], true)) {
                $response->assertOk()->assertJsonPath('assigned', true);
            } else {
                $response->assertAccepted()->assertJsonPath('status', 'pending');
                $this->assertFalse(app(EntityRoleAccess::class)->allows($user->id, $business, $action));
                $this->actingAs($this->reviewer)->postJson($this->url($business).'/approvals/'.$response->json('id').'/decision', ['decision' => 'approve'])
                    ->assertOk()->assertJsonPath('status', 'approved');
            }
            $this->assertTrue(app(EntityRoleAccess::class)->allows($user->id, $business, $action));
            if ($kind === 'Main Portal') {
                $this->assertTrue(app(MainPortalAccess::class)->allows($user->id, $action));
            } elseif ($kind === 'Sub-Portal') {
                $this->assertNotNull(app(ProviderAccess::class)->directoryFor($user->id));
            } elseif ($kind === 'Organization') {
                $this->assertNotNull(app(OrganizationOnboardingAccess::class)->contextFor($user->id));
            } else {
                $this->actingAs($user);
                $this->assertNotEmpty(app(CustomerBusinessAccess::class)->mappingContexts());
                DB::table('customer_business_scopes')->where(['user_id' => $user->id, 'business_id' => $business])->delete();
                $this->assertEmpty(app(CustomerBusinessAccess::class)->mappingContexts());
            }
            $this->actingAs($this->owner);
            $this->postJson($this->url($business).'/'.$role.'/revoke', ['code' => $user->code, 'reason' => 'Security restriction'])->assertOk();
            $this->assertFalse(app(EntityRoleAccess::class)->allows($user->id, $business, $action));
        }
    }

    public function test_local_manager_can_grant_only_explicit_grant_limits_in_own_entity(): void
    {
        [$business, $manager, $tenant] = $this->context('Shop');
        $admin = $this->createRole($business, ['entity_roles.manage'], ['mapping.initiate']);
        $this->configureApproval($business, ApprovalPolicySources::ASSIGN);
        $pending = $this->assign($business, $admin, $manager)->assertAccepted()->json('id');
        $this->actingAs($this->reviewer)->postJson($this->url($business).'/approvals/'.$pending.'/decision', ['decision' => 'approve'])->assertJsonPath('status', 'approved');
        $this->actingAs($manager)->getJson($this->url($business))->assertOk();
        $this->postJson($this->url($business), ['name' => 'Allowed', 'actions' => ['mapping.initiate'], 'grant_actions' => []])->assertCreated();
        $this->postJson($this->url($business), ['name' => 'Escalation', 'actions' => ['mapping.confirm'], 'grant_actions' => []])->assertForbidden();
        $this->postJson($this->url($business), ['name' => 'Delegate grant power', 'actions' => [], 'grant_actions' => ['mapping.initiate']])->assertForbidden();
        $other = $this->entity('Shop', DB::table('customer_tenants')->where('id', $tenant)->value('organization_id'));
        $this->getJson($this->url($other))->assertForbidden();
        $this->getJson($this->url($this->portal))->assertForbidden();
        DB::table('customer_business_associations')->where('user_id', $manager->id)->update(['active' => false]);
        $this->getJson($this->url($business))->assertForbidden();
    }

    public function test_use_permission_alone_never_confers_grant_power(): void
    {
        [$business, $manager] = $this->context('Shop');
        $admin = $this->createRole($business, ['entity_roles.manage', 'mapping.confirm']);
        $this->configureApproval($business, ApprovalPolicySources::ASSIGN);
        $pending = $this->assign($business, $admin, $manager)->assertAccepted()->json('id');
        $this->actingAs($this->reviewer)->postJson($this->url($business).'/approvals/'.$pending.'/decision', ['decision' => 'approve'])->assertJsonPath('status', 'approved');
        $this->actingAs($manager)->postJson($this->url($business), ['name' => 'Copy power', 'actions' => ['mapping.confirm'], 'grant_actions' => []])->assertForbidden();
    }

    public function test_roles_are_independent_and_legacy_endpoint_cannot_bypass_approval(): void
    {
        [$s1, $user, $tenant] = $this->context('Shop');
        [$s2] = $this->context('Shop');
        $role = $this->createRole($s1, ['entity_roles.manage']);
        $this->createRole($s2, ['mapping.initiate']);
        $this->configureApproval($s1, ApprovalPolicySources::ASSIGN, [$this->owner->id]);
        $this->assign($s1, $role, $user)->assertUnprocessable();
        $this->postJson($this->url($s1).'/'.$role.'/assign', ['code' => $user->code, 'expected_version' => 1, 'reviewers' => [$this->owner->code]])->assertUnprocessable()->assertJsonValidationErrors('reviewers');
        $this->postJson("/api/v1/tenants/{$tenant}/businesses/{$s1}/roles/{$role}/assign", ['code' => $user->code])->assertNotFound();
        $this->assign($s2, $role, $user)->assertNotFound();
        $this->postJson($this->url($s1), ['name' => 'Manager', 'actions' => [], 'grant_actions' => []])->assertConflict();
        $this->assertDatabaseCount('organization_role_assignments', 0);
    }

    public function test_tenant_and_scope_boundaries_remain_mandatory(): void
    {
        [$shop, $user] = $this->context('Shop');
        [$other, $outsider] = $this->context('Shop');
        $role = $this->createRole($shop, ['mapping.initiate']);
        $this->assign($shop, $role, $outsider)->assertUnprocessable();
        DB::table('customer_business_associations')->insert(['user_id' => $outsider->id, 'business_id' => $shop, 'active' => true]);
        DB::table('customer_business_scopes')->insert(['user_id' => $outsider->id, 'business_id' => $shop]);
        $this->assign($shop, $role, $outsider)->assertUnprocessable();
        DB::table('customer_business_scopes')->where('user_id', $user->id)->delete();
        $this->assign($shop, $role, $user)->assertUnprocessable();
        $this->assertDatabaseCount('organization_role_assignments', 0);
    }

    public function test_versioned_edits_invalidate_pending_and_assigned_roles_cannot_change(): void
    {
        [$shop, $user] = $this->context('Shop');
        $role = $this->createRole($shop, ['entity_roles.manage']);
        $this->configureApproval($shop, ApprovalPolicySources::ASSIGN);
        $id = $this->assign($shop, $role, $user)->assertAccepted()->json('id');
        $this->assign($shop, $role, $user)->assertJsonPath('id', $id);
        $body = ['name' => 'Changed', 'actions' => ['mapping.initiate'], 'grant_actions' => [], 'expected_version' => 2];
        $this->putJson($this->url($shop).'/'.$role, $body)->assertConflict();
        $body['expected_version'] = 1;
        $this->putJson($this->url($shop).'/'.$role, $body)->assertOk()->assertJsonPath('version', 2);
        $this->actingAs($this->reviewer)->postJson($this->url($shop).'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertJsonPath('status', 'invalidated');
        $this->actingAs($this->owner);
        $this->assign($shop, $role, $user)->assertConflict();
        DB::table('role_approval_policies')->where(['business_id' => $shop, 'operation' => ApprovalPolicySources::ASSIGN])->delete();
        $this->postJson($this->url($shop).'/'.$role.'/assign', ['code' => $user->code, 'expected_version' => 2])->assertOk();
        // Now that the role is assigned, an edit no longer changes it directly (409); it enters the
        // governed approval workflow instead (D3: evaluated against every affected assignment).
        $body['expected_version'] = 2;
        DB::table('role_approval_policies')->insert(['business_id' => $shop, 'operation' => 'edit', 'stages' => json_encode([['reviewers' => [$this->reviewer->id], 'required' => 1]])]);
        $editId = $this->putJson($this->url($shop).'/'.$role, $body)->assertAccepted()->json('id');
        $this->assertDatabaseHas('entity_role_changes', ['id' => $editId, 'status' => 'pending']);
        $this->actingAs($this->reviewer)->postJson($this->url($shop).'/approvals/'.$editId.'/decision', ['decision' => 'approve'])
            ->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('organization_role_permissions', ['role_id' => $role, 'action' => 'mapping.initiate']);
        $this->assertSame(3, (int) DB::table('organization_business_roles')->where('id', $role)->value('version'));
        $this->assertDatabaseCount('organization_role_assignments', 1);
        // The approved edit cannot be replayed.
        $this->actingAs($this->reviewer)->postJson($this->url($shop).'/approvals/'.$editId.'/decision', ['decision' => 'approve'])
            ->assertConflict();
    }

    public function test_assigned_role_edit_cannot_use_assignment_policy_or_reduce_edit_quorum(): void
    {
        [$business, $beneficiary] = $this->context('Shop');
        $role = $this->createRole($business, ['mapping.initiate']);
        $this->assign($business, $role, $beneficiary)->assertOk();
        $this->source($business, $this->portal, 'inherited', $this->reviewer->id);
        $body = ['name' => 'Changed', 'actions' => ['mapping.confirm'], 'grant_actions' => [], 'expected_version' => 1];
        $this->putJson($this->url($business).'/'.$role, $body)->assertOk();
        $body = ['name' => 'Changed again', 'actions' => ['mapping.initiate'], 'grant_actions' => [], 'expected_version' => 2];
        // The requester has the exact edit-review grant but remains ineligible for their own request.
        DB::table('portal_grants')->insert(['user_id' => $this->owner->id, 'business_id' => $this->portal,
            'permission' => EntityRoleAccess::ROLE_REVIEW_PERMISSIONS[ApprovalPolicySources::EDIT]]);
        $edit = $this->source($business, $this->portal, 'inherited', $this->reviewer->id, [
            'operation' => ApprovalPolicySources::EDIT,
            'stages' => json_encode([['reviewers' => [$this->owner->id, $this->reviewer->id], 'required' => 2]], JSON_THROW_ON_ERROR),
        ]);
        $this->putJson($this->url($business).'/'.$role, $body)->assertUnprocessable();
        $this->assertDatabaseMissing('entity_role_changes', ['role_id' => $role, 'status' => 'pending']);
        $this->assertDatabaseHas('organization_role_permissions', ['role_id' => $role, 'action' => 'mapping.confirm']);
        DB::table('approval_policy_sources')->where('id', $edit)->update([
            'version' => 2, 'stages' => json_encode([['reviewers' => [$this->reviewer->id], 'required' => 1]], JSON_THROW_ON_ERROR),
        ]);
        $id = $this->putJson($this->url($business).'/'.$role, $body)->assertAccepted()->json('id');
        $this->actingAs($this->reviewer)->postJson($this->url($business).'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('organization_role_permissions', ['role_id' => $role, 'action' => 'mapping.initiate']);
    }

    public function test_sensitive_assigned_role_expansion_requires_current_clearance_authority(): void
    {
        [$business, $beneficiary] = $this->context('Main Portal');
        $role = $this->createRole($business, ['service_catalogue.view']);
        DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $beneficiary->id]);
        DB::table('role_clearance_grants')->insert([
            'id' => (string) Str::uuid7(), 'role_id' => $role, 'classification' => 'sensitive',
            'granted_by' => $this->owner->id, 'reason' => 'Existing clearance', 'granted_at' => now(),
        ]);
        DB::table('role_approval_policies')->insert(['business_id' => $business, 'operation' => ApprovalPolicySources::EDIT,
            'stages' => json_encode([['reviewers' => [$this->reviewer->id], 'required' => 1]], JSON_THROW_ON_ERROR)]);
        $body = ['name' => 'Expanded', 'actions' => ['service_catalogue.view', 'service_catalogue.create'], 'grant_actions' => [], 'expected_version' => 1];
        $url = $this->url($business).'/'.$role;
        $this->putJson($url, $body)->assertForbidden();
        DB::table('portal_grants')->insert(['user_id' => $this->owner->id, 'business_id' => $business, 'permission' => 'data_clearance.manage']);
        $this->putJson($url, $body)->assertUnprocessable();
        DB::table('portal_grants')->insert(['user_id' => $this->reviewer->id, 'business_id' => $business, 'permission' => 'data_clearance.manage']);
        $id = $this->putJson($url, $body)->assertAccepted()->json('id');
        $inbox = $this->url($business).'/approvals';
        $this->actingAs($this->reviewer)->getJson($inbox)->assertOk()->assertJsonPath('data.0.can_decide', true);
        DB::table('portal_grants')->where(['user_id' => $this->reviewer->id, 'permission' => 'data_clearance.manage'])->delete();
        $this->getJson($inbox)->assertOk()->assertJsonCount(0, 'data');
        $this->postJson($inbox.'/'.$id.'/decision', ['decision' => 'approve'])->assertForbidden();
        $this->assertDatabaseMissing('organization_role_permissions', ['role_id' => $role, 'action' => 'service_catalogue.create']);
        DB::table('portal_grants')->insert(['user_id' => $this->reviewer->id, 'business_id' => $business, 'permission' => 'data_clearance.manage']);
        DB::table('portal_grants')->where(['user_id' => $this->owner->id, 'permission' => 'data_clearance.manage'])->delete();
        $this->postJson($inbox.'/'.$id.'/decision', ['decision' => 'approve'])->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseMissing('organization_role_permissions', ['role_id' => $role, 'action' => 'service_catalogue.create']);
        DB::table('portal_grants')->insert(['user_id' => $this->owner->id, 'business_id' => $business, 'permission' => 'data_clearance.manage']);
        $fresh = $this->actingAs($this->owner)->putJson($url, $body)->assertAccepted()->json('id');
        $this->actingAs($this->reviewer)->postJson($inbox.'/'.$fresh.'/decision', ['decision' => 'approve'])->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('organization_role_permissions', ['role_id' => $role, 'action' => 'service_catalogue.create']);
    }

    public function test_assigned_role_grant_limit_edit_invalidates_without_current_portal_authority(): void
    {
        [$business, $beneficiary] = $this->context('Main Portal');
        $role = $this->createRole($business, ['service_catalogue.view']);
        DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $beneficiary->id]);
        $localRole = $this->approverRole($business, [$this->owner->id]);
        DB::table('organization_role_permissions')->insert(['role_id' => $localRole, 'action' => 'entity_roles.manage']);
        DB::table('entity_role_grant_limits')->insert(['role_id' => $localRole, 'action' => 'service_catalogue.view']);
        DB::table('role_approval_policies')->insert(['business_id' => $business, 'operation' => ApprovalPolicySources::EDIT,
            'stages' => json_encode([['reviewers' => [$this->reviewer->id], 'required' => 1]], JSON_THROW_ON_ERROR)]);
        $id = $this->putJson($this->url($business).'/'.$role, ['name' => 'Grant limit', 'actions' => ['service_catalogue.view'],
            'grant_actions' => ['service_catalogue.view'], 'expected_version' => 1])->assertAccepted()->json('id');
        // Fixture-only deny without a version bump demonstrates that current authority, not just a fingerprint, is required.
        DB::table('entity_permission_denies')->insert([
            'id' => (string) Str::uuid7(), 'business_id' => $business, 'user_id' => $this->owner->id,
            'action' => MainPortalAccess::ADMINISTRATION_PERMISSION, 'reason' => 'Restrict portal authority',
            'created_by' => $this->reviewer->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $access = app(EntityRoleAccess::class);
        $this->assertFalse($access->portal($this->owner->id));
        $this->assertTrue($access->manages($this->owner->id, $business));
        $this->assertTrue($access->canGrant($this->owner->id, $business, ['service_catalogue.view']));
        $this->actingAs($this->reviewer)->postJson($this->url($business).'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseMissing('entity_role_grant_limits', ['role_id' => $role, 'action' => 'service_catalogue.view']);
    }

    public function test_assigned_role_approval_rejects_changed_frozen_proposal(): void
    {
        [$business, $beneficiary] = $this->context('Main Portal');
        $role = $this->createRole($business, ['service_catalogue.view']);
        DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $beneficiary->id]);
        DB::table('role_approval_policies')->insert(['business_id' => $business, 'operation' => ApprovalPolicySources::EDIT,
            'stages' => json_encode([['reviewers' => [$this->reviewer->id], 'required' => 1]], JSON_THROW_ON_ERROR)]);
        $body = ['name' => 'Proposed', 'actions' => ['service_catalogue.view'], 'grant_actions' => [], 'expected_version' => 1];
        $id = $this->putJson($this->url($business).'/'.$role, $body)->assertAccepted()->json('id');
        $payload = json_decode(DB::table('entity_role_changes')->where('id', $id)->value('edit_payload'), true, flags: JSON_THROW_ON_ERROR);
        $payload['actions'][] = 'service_catalogue.create';
        DB::table('entity_role_changes')->where('id', $id)->update(['edit_payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);
        $this->actingAs($this->reviewer)->postJson($this->url($business).'/approvals/'.$id.'/decision', ['decision' => 'approve'])
            ->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseMissing('organization_role_permissions', ['role_id' => $role, 'action' => 'service_catalogue.create']);
    }

    public function test_role_assignment_approval_rejects_changed_frozen_stages(): void
    {
        [$business, $beneficiary] = $this->context('Shop');
        $second = $this->user();
        DB::table('portal_grants')->insert(['user_id' => $second->id, 'business_id' => $this->portal, 'permission' => 'organization_users.manage']);
        DB::table('portal_grants')->insert(['user_id' => $second->id, 'business_id' => $this->portal, 'permission' => EntityRoleAccess::ROLE_REVIEW_PERMISSIONS[ApprovalPolicySources::ASSIGN]]);
        DB::table('entity_user_scopes')->insert(['user_id' => $second->id, 'business_id' => $this->portal]);
        DB::table('role_approval_policies')->insert(['business_id' => $business, 'operation' => ApprovalPolicySources::ASSIGN,
            'stages' => json_encode([['reviewers' => [$this->reviewer->id, $second->id], 'required' => 2]], JSON_THROW_ON_ERROR)]);
        $role = $this->createRole($business, ['entity_roles.manage']);
        $id = $this->assign($business, $role, $beneficiary)->assertAccepted()->json('id');
        $stages = json_decode(DB::table('entity_role_changes')->where('id', $id)->value('stages'), true, flags: JSON_THROW_ON_ERROR);
        $stages[0]['required'] = 1;
        DB::table('entity_role_changes')->where('id', $id)->update(['stages' => json_encode($stages, JSON_THROW_ON_ERROR)]);
        $this->actingAs($this->reviewer)->postJson($this->url($business).'/approvals/'.$id.'/decision', ['decision' => 'approve'])
            ->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseMissing('organization_role_assignments', ['role_id' => $role, 'user_id' => $beneficiary->id]);
    }

    public function test_role_assignment_invalidates_after_parent_lifecycle_epoch_changes(): void
    {
        [$business, $beneficiary] = $this->context('Shop');
        $role = $this->createRole($business, ['entity_roles.manage']);
        $this->configureApproval($business, ApprovalPolicySources::ASSIGN);
        $id = $this->assign($business, $role, $beneficiary)->assertAccepted()->json('id');
        $parent = DB::table('business_identities')->where('id', $business)->value('parent_id');
        DB::table('business_identities')->where('id', $parent)->increment('lifecycle_version');
        $this->actingAs($this->reviewer)->postJson($this->url($business).'/approvals/'.$id.'/decision', ['decision' => 'approve'])
            ->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseMissing('organization_role_assignments', ['role_id' => $role, 'user_id' => $beneficiary->id]);
    }

    public function test_restriction_removal_invalidates_after_beneficiary_session_epoch_changes(): void
    {
        [$business, $user] = $this->context('Shop');
        $deny = $this->postJson($this->url($business).'/denies', [
            'user_id' => $user->id, 'action' => 'mapping.initiate', 'reason' => 'Security restriction',
        ])->assertCreated()->json('id');
        $this->configureApproval($business, ApprovalPolicySources::DENY_REMOVE);
        $change = $this->deleteJson($this->url($business).'/denies/'.$deny, [
            'reason' => 'Review complete',
        ])->assertAccepted()->json('id');
        DB::table('customer_accounts')->where('user_id', $user->id)->increment('session_version');
        $this->actingAs($this->reviewer)->postJson($this->url($business).'/restrictions/approvals/'.$change.'/decision', ['decision' => 'approve'])
            ->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseHas('entity_permission_denies', ['id' => $deny]);
    }

    public function test_scope_api_accepts_only_configured_reviewers_and_discovers_supported_anchors(): void
    {
        [$business, $user] = $this->context('Organization');
        $shop = $this->entity('Shop', $business);
        DB::table('portal_grants')->insert([
            ['user_id' => $this->owner->id, 'business_id' => $this->portal, 'permission' => 'authorization_scope.manage'],
            ['user_id' => $this->reviewer->id, 'business_id' => $this->portal, 'permission' => 'authorization_scope.approve'],
        ]);
        $this->configureApproval($business, ApprovalPolicySources::SCOPE);
        $anchors = $this->getJson('/api/v1/authorization/scopes/anchors')->assertOk()->json('data');
        $this->assertContains($business, array_column($anchors, 'id'));
        $this->assertNotContains($shop, array_column($anchors, 'id'));
        $path = '/api/v1/authorization/scopes/users/'.$user->code.'/changes';
        $proposal = ['selector' => 'self', 'targets' => [], 'exclusions' => [], 'kinds' => [], 'expected_version' => 0, 'reason' => 'Review scope'];
        $this->postJson($path, [...$proposal, 'reviewers' => [$this->reviewer->code]])->assertUnprocessable();
        $id = $this->postJson($path, $proposal)->assertAccepted()->json('id');
        $inbox = '/api/v1/authorization/scopes/entities/'.$business.'/approvals';
        $this->getJson($inbox)->assertOk()->assertJsonPath('data.0.can_decide', false);
        $this->actingAs($this->reviewer)->getJson($inbox)->assertOk()->assertJsonPath('data.0.can_decide', true);
        $this->postJson($inbox.'/'.$id, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
    }

    public function test_scope_approval_rejects_changed_frozen_payload(): void
    {
        [$business, $user] = $this->context('Organization');
        DB::table('portal_grants')->insert(['user_id' => $this->owner->id, 'business_id' => $this->portal, 'permission' => 'authorization_scope.manage']);
        DB::table('portal_grants')->insert(['user_id' => $this->reviewer->id, 'business_id' => $this->portal, 'permission' => 'authorization_scope.approve']);
        $this->configureApproval($business, ApprovalPolicySources::SCOPE);
        $service = app(ScopeAdministration::class);
        $request = $service->request($this->owner->id, $user->id, [
            'selector' => 'self', 'expected_version' => 0, 'reason' => 'Explicit scope profile',
        ]);
        $payload = json_decode(DB::table('authorization_scope_changes')->where('id', $request['id'])->value('payload'), true, flags: JSON_THROW_ON_ERROR);
        $payload['exclusions'] = [$business];
        DB::table('authorization_scope_changes')->where('id', $request['id'])->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);
        $this->assertSame('invalidated', $service->decide($this->reviewer->id, $business, $request['id'], 'approve')['status']);
        $this->assertDatabaseMissing('authorization_scope_profiles', ['user_id' => $user->id]);
        $request = $service->request($this->owner->id, $user->id, [
            'selector' => 'self', 'expected_version' => 0, 'reason' => 'Explicit scope profile',
        ]);
        DB::table('authorization_scope_changes')->where('id', $request['id'])->update(['expires_at' => now()->addHour()]);
        $this->assertSame('invalidated', $service->decide($this->reviewer->id, $business, $request['id'], 'approve')['status']);
        $this->assertDatabaseMissing('authorization_scope_profiles', ['user_id' => $user->id]);
    }

    public function test_scope_approval_is_invalidated_by_new_retained_child_role_assignment(): void
    {
        [$organization, $user, $tenant] = $this->context('Organization');
        $shop = $this->entity('Shop', $organization);
        DB::table('customer_business_associations')->insert(['user_id' => $user->id, 'business_id' => $shop, 'active' => true]);
        DB::table('portal_grants')->insert([
            ['user_id' => $this->owner->id, 'business_id' => $this->portal, 'permission' => 'authorization_scope.manage'],
            ['user_id' => $this->reviewer->id, 'business_id' => $this->portal, 'permission' => 'authorization_scope.approve'],
        ]);
        $extra = $this->entity('Distributor', $organization);
        DB::table('customer_business_associations')->insert(['user_id' => $user->id, 'business_id' => $extra, 'active' => true]);
        DB::table('customer_business_scopes')->insert(['user_id' => $user->id, 'business_id' => $shop]);
        $path = $this->url($shop);
        $role = $this->postJson($path, ['name' => 'Retained child role', 'actions' => ['mapping.initiate'], 'grant_actions' => []])->assertCreated()->json('id');
        $this->configureApproval($organization, ApprovalPolicySources::SCOPE);
        $service = app(ScopeAdministration::class);
        $data = ['selector' => 'selected', 'targets' => [$organization, $shop, $extra], 'expected_version' => 0, 'reason' => 'Add child scope'];
        $request = $service->request($this->owner->id, $user->id, $data);
        $this->postJson("{$path}/{$role}/assign", ['code' => $user->code, 'expected_version' => 1])->assertOk();
        $this->assertTrue(app(EntityRoleAccess::class)->allows($user->id, $shop, 'mapping.initiate'));
        $this->assertFalse(app(EntityRoleAccess::class)->eligible($user->id, $extra));
        $this->assertSame('invalidated', $service->decide($this->reviewer->id, $organization, $request['id'], 'approve')['status']);
        $this->assertDatabaseMissing('authorization_scope_profiles', ['user_id' => $user->id]);
        $request = $service->request($this->owner->id, $user->id, $data);
        DB::table('customer_accounts')->where('user_id', $user->id)->increment('session_version');
        $this->assertSame('invalidated', $service->decide($this->reviewer->id, $organization, $request['id'], 'approve')['status']);
        $request = $service->request($this->owner->id, $user->id, $data);
        DB::table('business_identities')->where('id', $shop)->increment('lifecycle_version');
        $this->assertSame('invalidated', $service->decide($this->reviewer->id, $organization, $request['id'], 'approve')['status']);
        $request = $service->request($this->owner->id, $user->id, $data);
        $this->assertSame('approved', $service->decide($this->reviewer->id, $organization, $request['id'], 'approve')['status']);
        $this->assertTrue(app(EntityRoleAccess::class)->allows($user->id, $shop, 'mapping.initiate'));
    }

    public function test_approval_requires_current_independent_authority_and_is_not_replayable(): void
    {
        [$shop, $user] = $this->context('Shop');
        $role = $this->createRole($shop, ['entity_roles.manage']);
        $this->configureApproval($shop, ApprovalPolicySources::ASSIGN);
        $id = $this->assign($shop, $role, $user)->assertAccepted()->json('id');
        $url = $this->url($shop).'/approvals/'.$id.'/decision';
        $this->postJson($url, ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($user)->postJson($url, ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($this->owner)->getJson($this->url($shop).'/approvals')->assertOk()->assertJsonCount(1, 'data');
        DB::table('portal_grants')->where('user_id', $this->owner->id)->delete();
        $this->actingAs($this->reviewer)->postJson($url, ['decision' => 'approve'])->assertJsonPath('status', 'invalidated');
        $this->postJson($url, ['decision' => 'approve'])->assertConflict();
        $this->assertDatabaseCount('organization_role_assignments', 0);
    }

    public function test_copy_is_a_versioned_snapshot_without_assignments_or_grant_authority(): void
    {
        [$source, $user] = $this->context('Shop');
        [$target] = $this->context('Shop');
        $role = $this->createRole($source, ['mapping.initiate'], ['mapping.confirm']);
        $data = ['source_business' => $source, 'source_role' => $role, 'name' => 'Independent', 'expected_version' => 1];
        $copy = $this->postJson($this->url($target).'/copy', $data)->assertCreated()->json('id');
        $this->assertDatabaseHas('organization_business_roles', ['id' => $copy, 'business_id' => $target, 'template_id' => $role, 'template_version' => 1]);
        $this->assertDatabaseMissing('entity_role_grant_limits', ['role_id' => $copy]);
        $this->assertDatabaseCount('organization_role_assignments', 0);
        $this->postJson($this->url($target).'/copy', $data)->assertConflict();
        $this->putJson($this->url($source).'/'.$role, ['name' => 'Changed', 'actions' => ['mapping.confirm'], 'grant_actions' => [], 'expected_version' => 1])->assertOk();
        $this->assertDatabaseHas('organization_role_permissions', ['role_id' => $copy, 'action' => 'mapping.initiate']);
        $data['name'] = 'Obsolete';
        $this->postJson($this->url($target).'/copy', $data)->assertConflict();
        $data['expected_version'] = 2;
        $this->postJson($this->url($this->portal).'/copy', $data)->assertUnprocessable();
    }

    public function test_approval_policy_stages_distinct_votes_expiry_and_rejection(): void
    {
        [$business, $user] = $this->context('Shop');
        $second = $this->user();
        DB::table('portal_grants')->insert(['user_id' => $second->id, 'business_id' => $this->portal, 'permission' => 'organization_users.manage']);
        DB::table('portal_grants')->insert(['user_id' => $second->id, 'business_id' => $this->portal, 'permission' => EntityRoleAccess::ROLE_REVIEW_PERMISSIONS[ApprovalPolicySources::ASSIGN]]);
        DB::table('entity_user_scopes')->insert(['user_id' => $second->id, 'business_id' => $this->portal]);
        $role = $this->createRole($business, ['mapping.initiate']);
        DB::table('role_approval_policies')->insert([
            'business_id' => $business, 'operation' => 'assign', 'expiry_minutes' => 5,
            'stages' => json_encode([
                ['reviewers' => [$this->reviewer->id, $second->id], 'required' => 2],
                ['reviewers' => [$second->id], 'required' => 1],
            ]),
        ]);
        $id = $this->assign($business, $role, $user)->assertAccepted()->json('id');
        $url = $this->url($business).'/approvals/'.$id.'/decision';
        $this->actingAs($this->reviewer)->postJson($url, ['decision' => 'approve'])->assertJsonPath('stage', 0);
        $this->postJson($url, ['decision' => 'approve'])->assertConflict();
        $this->actingAs($second)->postJson($url, ['decision' => 'approve'])->assertJsonPath('stage', 1);
        $this->assertDatabaseCount('organization_role_assignments', 0);
        $this->postJson($url, ['decision' => 'approve'])->assertJsonPath('status', 'approved');
        $this->postJson($url, ['decision' => 'approve'])->assertConflict();
        $this->actingAs($this->owner);
        $this->assign($business, $role, $user)->assertOk()->assertJsonPath('assigned', true);
        $this->postJson($this->url($business).'/'.$role.'/revoke', ['code' => $user->code, 'reason' => 'Recheck'])->assertOk();
        $id = $this->assign($business, $role, $user)->assertAccepted()->json('id');
        $url = $this->url($business).'/approvals/'.$id.'/decision';
        $this->travel(6)->minutes();
        $this->actingAs($this->reviewer)->postJson($url, ['decision' => 'approve'])->assertJsonPath('status', 'expired');
        $this->actingAs($this->owner);
        $id = $this->assign($business, $role, $user)->assertAccepted()->json('id');
        $this->actingAs($this->reviewer)->postJson($this->url($business).'/approvals/'.$id.'/decision', ['decision' => 'reject'])->assertJsonPath('status', 'rejected');
        $this->assertDatabaseCount('organization_role_assignments', 0);
    }

    public function test_revoked_recorded_reviewer_invalidates_role_request_even_with_replacement_quorum(): void
    {
        [$business, $user] = $this->context('Shop');
        $second = $this->user();
        $third = $this->user();
        foreach ([$second, $third] as $reviewer) {
            DB::table('portal_grants')->insert(['user_id' => $reviewer->id, 'business_id' => $this->portal, 'permission' => 'organization_users.manage']);
            DB::table('portal_grants')->insert(['user_id' => $reviewer->id, 'business_id' => $this->portal, 'permission' => EntityRoleAccess::ROLE_REVIEW_PERMISSIONS[ApprovalPolicySources::ASSIGN]]);
            DB::table('entity_user_scopes')->insert(['user_id' => $reviewer->id, 'business_id' => $this->portal]);
        }
        $role = $this->createRole($business, ['mapping.initiate']);
        DB::table('role_approval_policies')->insert([
            'business_id' => $business, 'operation' => 'assign',
            'stages' => json_encode([['reviewers' => [$this->reviewer->id, $second->id, $third->id], 'required' => 2]], JSON_THROW_ON_ERROR),
        ]);
        $id = $this->assign($business, $role, $user)->assertAccepted()->json('id');
        $url = $this->url($business).'/approvals/'.$id.'/decision';
        $this->actingAs($this->reviewer)->postJson($url, ['decision' => 'approve'])->assertJsonPath('stage', 0);
        DB::table('portal_grants')->where('user_id', $this->reviewer->id)->delete();
        $this->actingAs($second)->postJson($url, ['decision' => 'approve'])->assertJsonPath('status', 'invalidated');
        $this->actingAs($third)->postJson($url, ['decision' => 'approve'])->assertConflict();
        $this->assertDatabaseCount('organization_role_assignments', 0);
    }

    public function test_scope_request_invalidates_when_a_recorded_reviewer_loses_authority(): void
    {
        [$business, $user] = $this->context('Organization');
        $second = $this->user();
        DB::table('portal_grants')->insert(['user_id' => $this->owner->id, 'business_id' => $this->portal, 'permission' => 'authorization_scope.manage']);
        foreach ([$this->reviewer, $second] as $reviewer) {
            DB::table('portal_grants')->insert(['user_id' => $reviewer->id, 'business_id' => $this->portal, 'permission' => 'authorization_scope.approve']);
            DB::table('entity_user_scopes')->insertOrIgnore(['user_id' => $reviewer->id, 'business_id' => $this->portal]);
        }
        DB::table('role_approval_policies')->insert([
            'business_id' => $business, 'operation' => ApprovalPolicySources::SCOPE,
            'stages' => json_encode([['reviewers' => [$this->reviewer->id, $second->id], 'required' => 2]], JSON_THROW_ON_ERROR),
        ]);
        $service = app(ScopeAdministration::class);
        $request = $service->request($this->owner->id, $user->id, [
            'selector' => 'self', 'expected_version' => 0, 'reason' => 'Explicit scope profile',
        ]);
        $this->assertSame('pending', $service->decide($this->reviewer->id, $business, $request['id'], 'approve')['status']);
        DB::table('portal_grants')->where(['user_id' => $this->reviewer->id, 'permission' => 'authorization_scope.approve'])->delete();
        $this->assertSame('invalidated', $service->decide($second->id, $business, $request['id'], 'approve')['status']);
        $this->assertDatabaseMissing('authorization_scope_profiles', ['user_id' => $user->id]);
    }

    public function test_account_state_and_scope_changes_remove_role_access_immediately(): void
    {
        [$business, $user] = $this->context('Sub-Portal');
        $role = $this->createRole($business, ['provider.organizations.view']);
        $this->configureApproval($business, ApprovalPolicySources::ASSIGN);
        $id = $this->assign($business, $role, $user)->assertAccepted()->json('id');
        $this->actingAs($this->reviewer)->postJson($this->url($business).'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertJsonPath('status', 'approved');
        $this->assertNotNull(app(ProviderAccess::class)->directoryFor($user->id));
        DB::table('provider_accounts')->where('user_id', $user->id)->update(['state' => 'Suspended']);
        $this->assertNull(app(ProviderAccess::class)->directoryFor($user->id));
        DB::table('provider_accounts')->where('user_id', $user->id)->update(['state' => 'Active']);
        DB::table('entity_user_scopes')->where('user_id', $user->id)->delete();
        $this->assertNull(app(ProviderAccess::class)->directoryFor($user->id));
        $this->assertFalse(app(EntityRoleAccess::class)->eligible($user->id, (string) Str::uuid7()));
        DB::table('business_identities')->where('id', $business)->update(['operational_state' => 'Suspended']);
        $this->assertFalse(app(EntityRoleAccess::class)->eligible($user->id, $business));
    }

    public function test_obsolete_pending_request_is_replaced_and_policy_changes_cannot_loosen_it(): void
    {
        [$business, $user] = $this->context('Shop');
        $role = $this->createRole($business, ['entity_roles.manage']);
        $this->configureApproval($business, ApprovalPolicySources::ASSIGN);
        $first = $this->assign($business, $role, $user)->assertAccepted()->json('id');
        $this->putJson($this->url($business).'/'.$role, ['name' => 'Version 2', 'actions' => ['entity_roles.manage'], 'grant_actions' => [], 'expected_version' => 1])->assertOk();
        $second = $this->postJson($this->url($business).'/'.$role.'/assign', ['code' => $user->code, 'expected_version' => 2])->assertAccepted()->json('id');
        $this->assertNotSame($first, $second);
        $this->assertDatabaseHas('entity_role_changes', ['id' => $first, 'status' => 'invalidated']);
        DB::table('role_approval_policies')->where(['business_id' => $business, 'operation' => ApprovalPolicySources::ASSIGN])->update(['stages' => '[]', 'version' => 2]);
        $this->actingAs($this->reviewer)->postJson($this->url($business).'/approvals/'.$second.'/decision', ['decision' => 'approve'])->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseCount('organization_role_assignments', 0);
    }

    public function test_existing_roles_and_assignments_survive_the_schema_upgrade(): void
    {
        $default = DB::getDefaultConnection();
        config(['database.connections.migration_review' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
        DB::setDefaultConnection('migration_review');
        try {
            $upgrade = database_path('migrations/2026_11_24_000053_generalize_entity_roles.php');
            $paths = glob(database_path('migrations/*.php'));
            sort($paths);
            foreach ($paths as $path) {
                // Reproduce the actual pre-upgrade schema, not an impossible schema
                // containing later migrations whose prerequisites were skipped.
                if ($path === $upgrade) {
                    break;
                }
                (require $path)->up();
            }
            $portal = $this->entity('Main Portal');
            $organization = $this->entity('Organization');
            $shop = $this->entity('Shop', $organization);
            $user = $this->user();
            $tenant = (string) Str::uuid7();
            DB::table('customer_tenants')->insert(['id' => $tenant, 'organization_id' => $organization, 'provider_id' => $portal]);
            DB::table('customer_accounts')->insert(['user_id' => $user->id, 'tenant_id' => $tenant, 'state' => 'Active']);
            $role = (string) Str::uuid7();
            DB::table('organization_business_roles')->insert(['id' => $role, 'business_id' => $shop, 'name' => 'Legacy']);
            DB::table('organization_role_permissions')->insert(['role_id' => $role, 'action' => 'mapping.initiate']);
            DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $user->id]);
            $tables = ['organization_role_assignments', 'organization_role_permissions', 'portal_grants', 'customer_permissions', 'customer_business_scopes'];
            $before = [];
            foreach ($tables as $table) {
                $before[$table] = DB::table($table)->get()->toJson();
            }
            (require $upgrade)->up();
            foreach ($before as $table => $rows) {
                $this->assertSame($rows, DB::table($table)->get()->toJson());
            }
            $this->assertFalse(Schema::hasColumn('organization_business_roles', 'governed'));
            $this->assertSame(1, (int) DB::table('organization_business_roles')->where('id', $role)->value('version'));
            // Verify the rest of the chronological chain against the populated upgrade.
            foreach ($paths as $path) {
                if (strcmp($path, $upgrade) > 0) {
                    (require $path)->up();
                }
            }
            foreach ($before as $table => $rows) {
                $this->assertSame($rows, DB::table($table)->get()->toJson());
            }
        } finally {
            DB::setDefaultConnection($default);
            DB::purge('migration_review');
        }
    }

    public function test_reviewer_without_role_management_sees_only_assigned_requests(): void
    {
        [$business, $localReviewer, $tenant] = $this->context('Shop');
        $reviewRole = $this->createRole($business, [EntityRoleAccess::ROLE_REVIEW_PERMISSIONS[ApprovalPolicySources::ASSIGN]], ['mapping.initiate']);
        $this->configureApproval($business, ApprovalPolicySources::ASSIGN);
        $id = $this->assign($business, $reviewRole, $localReviewer)->assertAccepted()->json('id');
        $this->actingAs($this->reviewer)->postJson($this->url($business).'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertJsonPath('status', 'approved');
        $recipient = $this->user();
        DB::table('customer_accounts')->insert(['user_id' => $recipient->id, 'tenant_id' => $tenant, 'state' => 'Active']);
        DB::table('customer_business_associations')->insert(['user_id' => $recipient->id, 'business_id' => $business, 'active' => true]);
        DB::table('customer_business_scopes')->insert(['user_id' => $recipient->id, 'business_id' => $business]);
        $this->actingAs($this->owner);
        $role = $this->postJson($this->url($business), ['name' => 'Worker', 'actions' => ['mapping.initiate'], 'grant_actions' => []])->assertCreated()->json('id');
        DB::table('role_approval_policies')->where(['business_id' => $business, 'operation' => ApprovalPolicySources::ASSIGN])->update([
            'version' => 2, 'stages' => json_encode([['reviewers' => [$localReviewer->id], 'required' => 1]], JSON_THROW_ON_ERROR),
        ]);
        $id = $this->assign($business, $role, $recipient)->assertAccepted()->json('id');
        $this->actingAs($localReviewer)->getJson($this->url($business))->assertForbidden();
        $this->getJson($this->url($business).'/approvals')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson($this->url($business).'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertJsonPath('status', 'approved');
        $this->getJson($this->url($business).'/approvals')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_client_administration_accepts_scoped_roles_and_loses_access_on_scope_revocation(): void
    {
        [$organization, $user, $tenant] = $this->context('Organization');
        $role = $this->createRole($organization, ['clients.activate']);
        $this->configureApproval($organization, ApprovalPolicySources::ASSIGN);
        $id = $this->assign($organization, $role, $user)->assertAccepted()->json('id');
        $this->actingAs($this->reviewer)->postJson($this->url($organization).'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertJsonPath('status', 'approved');
        $this->actingAs($user)->getJson('/api/v1/tenants/'.$tenant.'/clients')->assertOk();
        DB::table('customer_business_scopes')->where('user_id', $user->id)->delete();
        $this->getJson('/api/v1/tenants/'.$tenant.'/clients')->assertForbidden();
    }

    public function test_portal_role_revoke_and_deny_cannot_destroy_the_last_administrative_path(): void
    {
        $manager = $this->user();
        DB::table('entity_user_scopes')->insert(['user_id' => $manager->id, 'business_id' => $this->portal]);
        DB::table('portal_grants')->insert(['user_id' => $manager->id, 'business_id' => $this->portal, 'permission' => 'entity_roles.manage']);
        $role = $this->createRole($this->portal, [MainPortalAccess::ADMINISTRATION_PERMISSION]);
        $this->configureApproval($this->portal, ApprovalPolicySources::ASSIGN);
        $pending = $this->assign($this->portal, $role, $this->owner)->assertAccepted()->json('id');
        // The independent reviewer is neither the requester nor the beneficiary.
        $this->actingAs($this->reviewer)->postJson($this->url($this->portal).'/approvals/'.$pending.'/decision', ['decision' => 'approve'])->assertJsonPath('status', 'approved');
        DB::table('portal_grants')->where('business_id', $this->portal)->where('permission', MainPortalAccess::ADMINISTRATION_PERMISSION)->delete();
        $this->assertTrue(app(MainPortalAccess::class)->hasAdministrativePath());
        $this->actingAs($manager)->postJson($this->url($this->portal).'/'.$role.'/revoke', ['code' => $this->owner->code, 'reason' => 'Restriction', 'emergency' => true])->assertConflict();
        $this->postJson($this->url($this->portal).'/denies', ['user_id' => $this->owner->id, 'action' => MainPortalAccess::ADMINISTRATION_PERMISSION, 'reason' => 'Restriction'])->assertConflict();
        $this->assertDatabaseHas('organization_role_assignments', ['role_id' => $role, 'user_id' => $this->owner->id]);
        $this->assertDatabaseMissing('entity_permission_denies', ['business_id' => $this->portal, 'user_id' => $this->owner->id, 'action' => MainPortalAccess::ADMINISTRATION_PERMISSION]);
        $this->assertTrue(app(MainPortalAccess::class)->hasAdministrativePath());
    }

    public function test_scope_restriction_preserves_the_last_effective_administrative_path(): void
    {
        $manager = $this->user();
        DB::table('entity_user_scopes')->insert(['user_id' => $manager->id, 'business_id' => $this->portal]);
        DB::table('portal_grants')->insert(['user_id' => $manager->id, 'business_id' => $this->portal, 'permission' => 'authorization_scope.manage']);
        $scope = app(ScopeAdministration::class);
        $scope->exclude($manager->id, $this->reviewer->id, $this->portal, 0, 'Restrict reviewer');
        $this->assertFalse(app(MainPortalAccess::class)->allows($this->reviewer->id, MainPortalAccess::ADMINISTRATION_PERMISSION));
        $this->actingAs($manager)->postJson('/api/v1/authorization/scopes/users/'.$this->owner->code.'/exclude', [
            'business_id' => $this->portal, 'expected_version' => 0, 'reason' => 'Restrict final administrator',
        ])->assertConflict();
        $this->assertDatabaseHas('entity_user_scopes', ['user_id' => $this->owner->id, 'business_id' => $this->portal]);
        $this->assertDatabaseMissing('authorization_scope_exclusions', ['user_id' => $this->owner->id, 'business_id' => $this->portal]);
        $this->assertTrue(app(MainPortalAccess::class)->hasAdministrativePath());
    }

    public function test_scope_writer_rejects_missing_or_blank_reason_without_mutation(): void
    {
        $manager = $this->user();
        DB::table('entity_user_scopes')->insert(['user_id' => $manager->id, 'business_id' => $this->portal]);
        DB::table('portal_grants')->insert(['user_id' => $manager->id, 'business_id' => $this->portal, 'permission' => 'authorization_scope.manage']);
        $scope = app(ScopeAdministration::class);
        $proposal = ['selector' => 'selected', 'targets' => [$this->portal], 'expected_version' => 0];
        foreach ([
            fn () => $scope->request($manager->id, $this->owner->id, $proposal),
            fn () => $scope->request($manager->id, $this->owner->id, [...$proposal, 'reason' => '   ']),
            fn () => $scope->exclude($manager->id, $this->owner->id, $this->portal, 0, '   '),
        ] as $operation) {
            try {
                $operation();
                $this->fail('A scope change without a reason was accepted.');
            } catch (HttpExceptionInterface $exception) {
                $this->assertSame(422, $exception->getStatusCode());
            }
        }
        $this->assertDatabaseMissing('authorization_scope_changes', ['user_id' => $this->owner->id]);
        $this->assertDatabaseMissing('authorization_scope_profiles', ['user_id' => $this->owner->id]);
        $this->assertDatabaseHas('entity_user_scopes', ['user_id' => $this->owner->id, 'business_id' => $this->portal]);
    }

    public function test_restrictive_role_service_requires_reason_and_records_deny_reason(): void
    {
        [$business, $user] = $this->context('Shop');
        $role = $this->createRole($business, ['mapping.initiate']);
        $this->assign($business, $role, $user)->assertOk();
        $roles = app(EntityRoles::class);
        foreach ([
            fn () => $roles->revoke($this->owner->id, $business, $role, $user->id, '   '),
            fn () => $roles->deny($this->owner->id, $business, $user->id, 'mapping.initiate', '   ', null),
        ] as $operation) {
            try {
                $operation();
                $this->fail('A restriction without a reason was accepted.');
            } catch (HttpExceptionInterface $exception) {
                $this->assertSame(422, $exception->getStatusCode());
            }
        }
        $this->assertDatabaseHas('organization_role_assignments', ['role_id' => $role, 'user_id' => $user->id]);
        $this->assertDatabaseMissing('entity_permission_denies', ['business_id' => $business, 'user_id' => $user->id]);
        $deny = $roles->deny($this->owner->id, $business, $user->id, 'mapping.initiate', 'Security restriction', null);
        $details = DB::table('portal_events')->where(['action' => 'entity_role.denied', 'subject_id' => $deny['id']])->value('details');
        $this->assertSame('Security restriction', json_decode($details, true, flags: JSON_THROW_ON_ERROR)['reason']);
    }

    public function test_retained_nonassignable_permission_can_still_be_explicitly_denied(): void
    {
        [$business, $user] = $this->context('Shop');
        $role = $this->createRole($business, ['mapping.initiate']);
        $this->assign($business, $role, $user)->assertOk();
        DB::table('permission_definitions')->where('code', 'mapping.initiate')->update(['assignable' => false]);
        $access = app(EntityRoleAccess::class);
        $this->assertTrue($access->allows($user->id, $business, 'mapping.initiate'));
        $this->postJson($this->url($business).'/denies', [
            'user_id' => $user->id, 'action' => 'mapping.initiate', 'reason' => 'Restrict retained permission',
        ])->assertCreated();
        $this->assertFalse($access->allows($user->id, $business, 'mapping.initiate'));
        $this->assertDatabaseHas('organization_role_assignments', ['role_id' => $role, 'user_id' => $user->id]);
        $this->assertDatabaseHas('permission_definitions', ['code' => 'mapping.initiate', 'assignable' => false]);
    }

    public function test_business_scoped_direct_deny_removal_requires_independent_approval(): void
    {
        [$business, $user] = $this->context('Shop');
        $role = $this->createRole($business, ['mapping.initiate']);
        $this->assign($business, $role, $user)->assertOk();
        $access = app(EntityRoleAccess::class);
        $this->assertTrue($access->allows($user->id, $business, 'mapping.initiate'));

        $body = ['user_id' => $user->id, 'action' => 'mapping.initiate', 'reason' => 'Security review'];
        $this->actingAs($this->owner)->postJson($this->url($business).'/denies', [
            ...$body, 'expires_at' => now()->addMinutes(5)->toIso8601String(),
        ])->assertUnprocessable();
        $deny = $this->postJson($this->url($business).'/denies', $body)->assertCreated()->json('id');
        $this->assertFalse($access->allows($user->id, $business, 'mapping.initiate'));
        $this->getJson($this->url($business).'/denies')->assertOk()->assertJsonCount(1, 'data');
        DB::table('role_approval_policies')->insert(['business_id' => $business, 'operation' => ApprovalPolicySources::DENY_REMOVE,
            'stages' => json_encode([['reviewers' => [$this->reviewer->id], 'required' => 1]], JSON_THROW_ON_ERROR)]);
        $this->deleteJson($this->url($business).'/denies/'.$deny, ['reason' => 'Review finished', 'reviewers' => [$this->owner->id]])->assertUnprocessable()->assertJsonValidationErrors('reviewers');
        $change = $this->deleteJson($this->url($business).'/denies/'.$deny, ['reason' => 'Review finished'])->assertAccepted()->json('id');
        $endpoint = $this->url($business).'/restrictions/approvals';
        $this->assertFalse($access->allows($user->id, $business, 'mapping.initiate'));
        $this->postJson($endpoint.'/'.$change.'/decision', ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($this->reviewer)->getJson($endpoint)->assertOk()->assertJsonPath('data.0.can_decide', true);
        $this->postJson($endpoint.'/'.$change.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertTrue($access->allows($user->id, $business, 'mapping.initiate'));
        $this->postJson($endpoint.'/'.$change.'/decision', ['decision' => 'approve'])->assertConflict();
    }

    public function test_deny_removal_without_configured_policy_does_not_require_reviewer_input(): void
    {
        [$business, $user] = $this->context('Shop');
        $role = $this->createRole($business, ['mapping.initiate']);
        $this->assign($business, $role, $user)->assertOk();
        $deny = $this->postJson($this->url($business).'/denies', [
            'user_id' => $user->id, 'action' => 'mapping.initiate', 'reason' => 'Security review',
        ])->assertCreated()->json('id');
        $this->deleteJson($this->url($business).'/denies/'.$deny, ['reason' => 'Review complete'])
            ->assertOk()->assertJsonPath('status', 'executed')->assertJsonPath('id', null);
        $this->assertDatabaseMissing('authorization_restriction_changes', ['deny_id' => $deny]);
        $this->assertTrue(app(EntityRoleAccess::class)->allows($user->id, $business, 'mapping.initiate'));
    }

    public function test_deny_expiry_only_takes_effect_after_approval_and_is_audited_once(): void
    {
        [$business, $user] = $this->context('Shop');
        $role = $this->createRole($business, ['mapping.initiate']);
        $this->assign($business, $role, $user)->assertOk();
        $deny = $this->postJson($this->url($business).'/denies', [
            'user_id' => $user->id, 'action' => 'mapping.initiate', 'reason' => 'Security review',
        ])->assertCreated()->json('id');
        DB::table('role_approval_policies')->insert(['business_id' => $business, 'operation' => ApprovalPolicySources::DENY_EXPIRY,
            'stages' => json_encode([['reviewers' => [$this->reviewer->id], 'required' => 1]], JSON_THROW_ON_ERROR)]);
        $expires = now()->addMinutes(5)->setTimezone('Asia/Kolkata')->toIso8601String();
        $change = $this->postJson($this->url($business).'/denies/'.$deny.'/expiry', [
            'reason' => 'Scheduled review end', 'expires_at' => $expires,
        ])->assertAccepted()->json('id');
        $this->assertNull(DB::table('entity_permission_denies')->where('id', $deny)->value('expires_at'));
        $labels = $this->actingAs($this->reviewer)->getJson($this->url($business).'/restrictions/approvals')->assertOk()->json('data.0.permission_labels');
        $this->assertSame(['mapping.initiate' => 'Start Business Mapping'], $labels);
        $this->actingAs($this->reviewer)->postJson($this->url($business).'/restrictions/approvals/'.$change.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertSame(Carbon::parse($expires)->utc()->toDateTimeString(), Carbon::parse(DB::table('entity_permission_denies')->where('id', $deny)->value('expires_at'))->toDateTimeString());
        $this->assertFalse(app(EntityRoleAccess::class)->allows($user->id, $business, 'mapping.initiate'));
        $this->travel(6)->minutes();
        $this->assertTrue(app(EntityRoleAccess::class)->allows($user->id, $business, 'mapping.initiate'));
        $service = app(RestrictionChanges::class);
        $service->auditExpired();
        $service->auditExpired();
        $this->assertNotNull(DB::table('entity_permission_denies')->where('id', $deny)->value('expiry_audited_at'));
        $this->assertSame(1, DB::table('portal_events')->where('action', 'authorization.deny_expired')->where('subject_id', $deny)->count());
        $this->travelBack();
    }

    public function test_stale_restriction_request_can_be_replaced_after_restriction_changes(): void
    {
        [$business, $user] = $this->context('Shop');
        $body = ['user_id' => $user->id, 'action' => 'mapping.initiate', 'reason' => 'Initial restriction'];
        $deny = $this->postJson($this->url($business).'/denies', $body)->assertCreated()->json('id');
        $payload = ['reason' => 'Review finished'];
        $this->configureApproval($business, ApprovalPolicySources::DENY_REMOVE);
        $first = $this->deleteJson($this->url($business).'/denies/'.$deny, $payload)->assertAccepted()->json('id');
        $this->postJson($this->url($business).'/denies', [...$body, 'reason' => 'New security review'])->assertCreated();
        $second = $this->deleteJson($this->url($business).'/denies/'.$deny, $payload)->assertAccepted()->json('id');
        $this->assertNotSame($first, $second);
        $this->assertDatabaseHas('authorization_restriction_changes', ['id' => $first, 'status' => 'invalidated']);
        $this->assertDatabaseHas('entity_permission_denies', ['id' => $deny]);
    }

    public function test_inherited_defaults_use_nearest_governor_and_exact_business(): void
    {
        [$business, $user] = $this->context('Shop');
        $parent = DB::table('business_identities')->where('id', $business)->value('parent_id');
        $other = $this->entity('Shop', $parent);
        $this->source($business, $this->portal, 'inherited', $this->owner->id, ['expiry_minutes' => 5]);
        $nearest = $this->source($business, $parent, 'inherited', $this->reviewer->id, ['expiry_minutes' => 20]);
        $this->source($other, $this->portal, 'inherited', $this->owner->id);
        $resolved = ApprovalPolicySources::resolve($business, 'assign', $user->id);
        $this->assertCount(1, $resolved['stages']);
        $this->assertSame([$this->reviewer->id], $resolved['stages'][0]['reviewers']);
        $this->assertSame(20, $resolved['expiry_minutes']);
        $this->assertSame([], ApprovalPolicySources::resolve($business, 'edit', $user->id)['stages']);
        $this->assertSame([$this->owner->id], ApprovalPolicySources::resolve($other, 'assign', $user->id)['stages'][0]['reviewers']);
        DB::table('approval_policy_sources')->where('id', $nearest)->delete();
        $resolved = ApprovalPolicySources::resolve($business, 'assign', $user->id);
        $this->assertSame([$this->owner->id], $resolved['stages'][0]['reviewers']);
        $this->assertSame(5, $resolved['expiry_minutes']);
        DB::table('role_approval_policies')->insert(['business_id' => $business, 'operation' => 'assign', 'stages' => '[]']);
        $this->assertSame([], ApprovalPolicySources::resolve($business, 'assign', $user->id)['stages']);
    }

    public function test_persisted_user_and_current_role_defaults_follow_precedence_without_granting_scope(): void
    {
        [$business, $user] = $this->context('Shop');
        $role = $this->createRole($business, ['mapping.initiate']);
        $otherRole = (string) Str::uuid7();
        DB::table('organization_business_roles')->insert(['id' => $otherRole, 'business_id' => $business, 'name' => 'Second']);
        DB::table('organization_role_assignments')->insert([
            ['role_id' => $role, 'user_id' => $user->id],
            ['role_id' => $otherRole, 'user_id' => $user->id],
        ]);
        $this->source($business, $business, 'role', $this->reviewer->id, ['role_id' => $role]);
        $this->source($business, $business, 'role', $this->owner->id, ['role_id' => $otherRole]);
        $this->assertCount(2, ApprovalPolicySources::resolve($business, 'assign', $user->id)['stages']);
        $this->assertSame([], ApprovalPolicySources::resolve($business, 'assign', $this->owner->id)['stages']);
        $userPolicy = $this->source($business, $business, 'user', $this->reviewer->id, ['user_id' => $user->id]);
        $this->assertCount(1, ApprovalPolicySources::resolve($business, 'assign', $user->id)['stages']);
        DB::table('approval_policy_sources')->where('id', $userPolicy)->delete();
        DB::table('customer_business_scopes')->where(['user_id' => $user->id, 'business_id' => $business])->delete();
        $this->assertSame([], ApprovalPolicySources::resolve($business, 'assign', $user->id)['stages']);
        $this->assertFalse(app(EntityRoleAccess::class)->eligible($user->id, $business));
    }

    public function test_empty_user_override_requires_its_own_explicit_authorization(): void
    {
        [$business, $user] = $this->context('Shop');
        $this->source($business, $business, 'user', $this->reviewer->id, ['user_id' => $user->id, 'stages' => '[]']);
        $this->source($business, $this->portal, 'inherited', $this->reviewer->id, ['stages' => '[]']);
        $this->expectException(ValidationException::class);
        ApprovalPolicySources::resolve($business, 'assign', $user->id);
    }

    public function test_inherited_source_cannot_confer_explicit_user_exemption(): void
    {
        [$business, $user] = $this->context('Shop');
        $this->source($business, $this->portal, 'inherited', $this->reviewer->id, ['stages' => '[]', 'explicit_no_approval' => true]);
        $this->source($business, $business, 'user', $this->reviewer->id, ['user_id' => $user->id, 'stages' => '[]']);
        $this->expectException(ValidationException::class);
        ApprovalPolicySources::resolve($business, 'assign', $user->id);
    }

    public function test_inherited_source_from_unrelated_business_fails_closed(): void
    {
        [$business, $user] = $this->context('Shop');
        $unrelated = $this->entity('Organization');
        $this->source($business, $unrelated, 'inherited', $this->reviewer->id);
        $this->expectException(ValidationException::class);
        ApprovalPolicySources::resolve($business, 'assign', $user->id);
    }

    public function test_inherited_sources_gate_governed_assignment_and_version_changes_invalidate(): void
    {
        [$business, $user] = $this->context('Shop');
        $role = $this->createRole($business, ['mapping.initiate']);
        $policy = $this->source($business, $this->portal, 'inherited', $this->reviewer->id);
        $id = $this->assign($business, $role, $user)->assertAccepted()->json('id');
        $this->assertDatabaseCount('organization_role_assignments', 0);
        DB::table('approval_policy_sources')->where('id', $policy)->update(['version' => 2]);
        $this->actingAs($this->reviewer)->postJson($this->url($business).'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseCount('organization_role_assignments', 0);
        $this->actingAs($this->owner);
        $replacement = $this->assign($business, $role, $user)->assertAccepted()->json('id');
        $this->actingAs($this->reviewer)->postJson($this->url($business).'/approvals/'.$replacement.'/decision', ['decision' => 'approve'])->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('organization_role_assignments', ['role_id' => $role, 'user_id' => $user->id]);
    }

    public function test_policy_weakening_requires_configured_quorum_and_overrides_inherited_default(): void
    {
        [$business, $user, $tenant] = $this->context('Shop');
        $this->grantPolicyManagement();
        $url = "/api/v1/authorization/operation-policies/{$business}/assign";
        $policy = ['expiry_minutes' => null, 'expected_version' => 0, 'reason' => 'Initial policy',
            'stages' => [['reviewers' => [$this->reviewer->id], 'required' => 1]]];
        $this->putJson($url, $policy)->assertOk()->assertJsonPath('version', 1);
        $this->source($business, $this->portal, 'inherited', $this->reviewer->id);
        $this->putJson($url, $policy)->assertConflict();
        $this->configurePolicyReview($business, 2);
        $change = $this->putJson($url, [...$policy, 'expected_version' => 1, 'stages' => [], 'reason' => 'Reduce local requirements', 'risk_confirmed' => true])
            ->assertAccepted()->json('id');
        $this->getJson($url)->assertOk()->assertJsonPath('version', 1);
        $this->assertCount(1, ApprovalPolicySources::resolve($business, 'assign', $user->id)['stages']);
        $decision = $url.'/approvals/'.$change.'/decision';
        $this->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($this->reviewer)->getJson($url.'/approvals')->assertOk()->assertJsonPath('0.can_decide', true);
        $this->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'pending');
        $this->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved')->assertJsonPath('version', 2);
        $this->postJson($decision, ['decision' => 'approve'])->assertConflict();
        $this->assertCount(0, ApprovalPolicySources::resolve($business, 'assign', $user->id)['stages']);
        $this->assertDatabaseHas('portal_events', ['action' => 'approval_policy.change_finished', 'subject_id' => $change]);
    }

    public function test_first_local_default_cannot_bypass_inherited_policy_and_stale_changes_do_not_execute(): void
    {
        [$business, $user, $tenant] = $this->context('Shop');
        $this->grantPolicyManagement();
        $this->configurePolicyReview($business, 1);
        $inherited = $this->source($business, $this->portal, 'inherited', $this->reviewer->id);
        $url = "/api/v1/authorization/operation-policies/{$business}/assign";
        $payload = ['expiry_minutes' => null, 'expected_version' => 0, 'reason' => 'Override inherited default', 'risk_confirmed' => true, 'stages' => []];
        $change = $this->putJson($url, $payload)->assertAccepted()->json('id');
        $this->assertDatabaseMissing('role_approval_policies', ['business_id' => $business, 'operation' => 'assign']);
        $this->putJson($url, $payload)->assertConflict();
        DB::table('approval_policy_sources')->where('id', $inherited)->increment('version');
        $this->actingAs($this->reviewer)->postJson($url.'/approvals/'.$change.'/decision', ['decision' => 'approve'])
            ->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseMissing('role_approval_policies', ['business_id' => $business, 'operation' => 'assign']);
        $this->assertCount(1, ApprovalPolicySources::resolve($business, 'assign', $user->id)['stages']);
    }

    public function test_policy_change_isolated_to_target_business_and_current_requester_authority(): void
    {
        [$business, , $tenant] = $this->context('Shop');
        [$other, , $otherTenant] = $this->context('Shop');
        $this->grantPolicyManagement();
        $url = "/api/v1/authorization/operation-policies/{$business}/assign";
        $otherUrl = "/api/v1/authorization/operation-policies/{$other}/assign";
        $policy = ['expiry_minutes' => null, 'expected_version' => 0, 'reason' => 'Initial policy',
            'stages' => [['reviewers' => [$this->reviewer->id], 'required' => 1]]];
        $this->putJson($url, $policy)->assertOk();
        $this->configurePolicyReview($business, 1);
        $change = $this->putJson($url, [...$policy, 'expected_version' => 1, 'stages' => [], 'risk_confirmed' => true])->assertAccepted()->json('id');
        $this->actingAs($this->reviewer)->postJson($otherUrl.'/approvals/'.$change.'/decision', ['decision' => 'approve'])->assertNotFound();
        DB::table('portal_grants')->where(['business_id' => $this->portal, 'user_id' => $this->owner->id, 'permission' => 'organization_roles.approval_policy'])->delete();
        $this->postJson($url.'/approvals/'.$change.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseHas('role_approval_policies', ['business_id' => $business, 'version' => 1]);
    }

    public function test_policy_change_rejection_and_expiry_never_apply_proposal(): void
    {
        [$business, , $tenant] = $this->context('Shop');
        $this->grantPolicyManagement();
        $url = "/api/v1/authorization/operation-policies/{$business}/assign";
        $policy = ['expected_version' => 0, 'reason' => 'Initial policy', 'expiry_minutes' => 1,
            'stages' => [['reviewers' => [$this->reviewer->id], 'required' => 1]]];
        $this->putJson($url, $policy)->assertOk();
        $this->configurePolicyReview($business, 1, 1);
        $payload = [...$policy, 'expected_version' => 1, 'expiry_minutes' => 10, 'risk_confirmed' => true];
        $change = $this->putJson($url, $payload)->assertAccepted()->json('id');
        $this->actingAs($this->reviewer)->postJson($url.'/approvals/'.$change.'/decision', ['decision' => 'reject'])->assertOk()->assertJsonPath('status', 'rejected');
        $this->actingAs($this->owner);
        $change = $this->putJson($url, $payload)->assertAccepted()->json('id');
        $this->travel(2)->minutes();
        $this->actingAs($this->reviewer)->postJson($url.'/approvals/'.$change.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'expired');
        $this->assertDatabaseHas('role_approval_policies', ['business_id' => $business, 'version' => 1, 'expiry_minutes' => 1]);
    }

    public function test_compulsory_source_is_not_an_authoring_option(): void
    {
        [$business, , $tenant] = $this->context('Shop');
        $url = "/api/v1/authorization/operation-policies/{$business}/assign";
        $payload = ['source' => 'mandatory', 'expiry_minutes' => null, 'expected_version' => 0, 'reason' => 'Unsupported source',
            'stages' => [['reviewers' => [$this->reviewer->id], 'required' => 1]]];
        $this->putJson($url.'/sources', $payload)->assertForbidden();
        $this->grantPolicyManagement();
        $this->putJson($url.'/sources', $payload)->assertUnprocessable();
        $this->putJson($url.'/sources', [...$payload, 'stages' => []])->assertUnprocessable();
        $this->putJson($url.'/sources', [...$payload, 'source_id' => (string) Str::uuid7()])->assertUnprocessable();
        $this->assertDatabaseMissing('approval_policy_sources', ['business_id' => $business]);
        $this->assertDatabaseMissing('approval_policy_changes', ['business_id' => $business]);
    }

    public function test_main_portal_cannot_inherit_its_own_default(): void
    {
        $this->grantPolicyManagement();
        $path = '/api/v1/authorization/operation-policies/'.$this->portal.'/'.ApprovalPolicySources::POLICY_CHANGE;
        $this->getJson($path)->assertOk()->assertJsonPath('governing_editable', false);
        $this->putJson($path.'/sources', ['source' => 'inherited', 'expected_version' => 0,
            'reason' => 'Invalid self inheritance', 'expiry_minutes' => null, 'stages' => [], 'risk_confirmed' => true])->assertUnprocessable();
        $this->assertDatabaseMissing('approval_policy_sources', ['business_id' => $this->portal, 'source' => 'inherited']);
    }

    public function test_compulsory_source_cannot_be_persisted(): void
    {
        [$business] = $this->context('Shop');
        $this->expectException(QueryException::class);
        $this->source($business, $this->portal, 'mandatory', $this->reviewer->id);
    }

    public function test_shadowed_inherited_default_does_not_shorten_local_policy_expiry(): void
    {
        [$business, $user] = $this->context('Shop');
        $inherited = $this->source($business, $this->portal, 'inherited', $this->reviewer->id, ['expiry_minutes' => 5]);
        $details = ApprovalPolicySources::details($business, 'assign', $user->id);
        $this->assertSame(5, $details['expiry_minutes']);
        $this->assertCount(1, $details['stages']);
        DB::table('role_approval_policies')->insert([
            'business_id' => $business, 'operation' => 'assign', 'expiry_minutes' => 30,
            'stages' => json_encode([['reviewers' => [$this->reviewer->id], 'required' => 1]], JSON_THROW_ON_ERROR),
        ]);
        $details = ApprovalPolicySources::details($business, 'assign', $user->id);
        $this->assertTrue($details['configured']);
        $this->assertSame('business', $details['default_source']);
        $this->assertSame(30, $details['expiry_minutes']);
        $this->assertCount(1, $details['stages']);
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $inherited, 'expiry_minutes' => 5]);
    }

    public function test_inherited_typed_policy_change_requires_confirmation_and_preserves_local_default(): void
    {
        [$business] = $this->context('Organization');
        $this->grantPolicyManagement();
        $operation = ApprovalPolicySources::RESTORE_ACCOUNT;
        $source = $this->source($business, $this->portal, 'inherited', $this->reviewer->id, ['operation' => $operation, 'expiry_minutes' => 5]);
        DB::table('role_approval_policies')->insert([
            'business_id' => $business, 'operation' => $operation, 'expiry_minutes' => 30,
            'stages' => json_encode([['reviewers' => [$this->reviewer->id], 'required' => 1]], JSON_THROW_ON_ERROR),
        ]);
        $path = '/api/v1/authorization/operation-policies/'.$business.'/'.$operation.'/sources';
        $proposal = ['source' => 'inherited', 'source_id' => $source, 'expected_version' => 1,
            'reason' => 'Clear inherited restoration default', 'expiry_minutes' => null, 'stages' => []];
        $this->putJson($path, $proposal)->assertUnprocessable();
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $source, 'version' => 1, 'expiry_minutes' => 5]);
        $this->putJson($path, [...$proposal, 'risk_confirmed' => true])->assertOk()->assertJsonPath('version', 2);
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $source, 'version' => 2, 'expiry_minutes' => null]);
        // The stages column is json, which some drivers cannot compare to a literal;
        // assert the decoded payload so the check holds on every database.
        $this->assertSame([], json_decode((string) DB::table('approval_policy_sources')->where('id', $source)->value('stages'), true));
        $resolved = ApprovalPolicySources::resolve($business, $operation, $this->owner->id);
        $this->assertCount(1, $resolved['stages']);
        $this->assertSame(30, $resolved['expiry_minutes']);
        $this->assertDatabaseHas('portal_events', ['action' => 'approval_policy.governing_source_changed', 'subject_id' => $source]);
    }

    public function test_shadowed_inherited_policy_change_requires_configured_management_approval(): void
    {
        [$business, $user, $tenant] = $this->context('Shop');
        $this->grantPolicyManagement();
        $this->configurePolicyReview($business, 2);
        $url = "/api/v1/authorization/operation-policies/{$business}/assign";
        $inherited = $this->source($business, $this->portal, 'inherited', $this->reviewer->id);
        DB::table('role_approval_policies')->insert(['business_id' => $business, 'operation' => 'assign', 'stages' => '[]']);
        $payload = ['source' => 'inherited', 'source_id' => $inherited, 'expiry_minutes' => null, 'expected_version' => 1,
            'reason' => 'Weaken shadowed default', 'risk_confirmed' => true, 'stages' => []];
        $id = $this->putJson($url.'/sources', $payload)->assertAccepted()->json('id');
        $decision = $url.'/approvals/'.$id.'/decision';
        $this->actingAs($this->reviewer)->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'pending');
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $inherited, 'version' => 1]);
        $this->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $inherited, 'version' => 2]);
        $this->assertCount(0, ApprovalPolicySources::resolve($business, 'assign', $user->id)['stages']);
    }

    public function test_governing_policy_binding_cannot_be_retargeted_or_edit_parent_source(): void
    {
        [$business, , $tenant] = $this->context('Shop');
        [$other, , $otherTenant] = $this->context('Distributor');
        $this->grantPolicyManagement();
        $url = "/api/v1/authorization/operation-policies/{$business}/assign";
        $otherUrl = "/api/v1/authorization/operation-policies/{$other}/assign";
        $parent = DB::table('business_identities')->where('id', $business)->value('parent_id');
        $parentSource = $this->source($business, $parent, 'inherited', $this->reviewer->id);
        $source = $this->source($business, $this->portal, 'inherited', $this->reviewer->id);
        $payload = ['source' => 'inherited', 'source_id' => $source, 'expiry_minutes' => null, 'expected_version' => 1,
            'reason' => 'Change inherited default', 'stages' => []];
        $this->putJson($otherUrl.'/sources', $payload)->assertNotFound();
        $this->putJson($url.'/sources', [...$payload, 'source_id' => $parentSource])->assertNotFound();
        $this->putJson($url.'/sources', [...$payload, 'source' => 'mandatory'])->assertUnprocessable();
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $source, 'source' => 'inherited', 'version' => 1]);
        $this->putJson($url.'/sources', [...$payload, 'permits_user_exemption' => true])->assertUnprocessable();
        unset($payload['source_id']);
        $this->putJson($url.'/sources', [...$payload, 'expected_version' => 0])->assertConflict();
        $this->getJson($url.'/sources')->assertOk()->assertJsonCount(1);
    }

    public function test_governing_policy_change_invalidates_when_old_source_or_requester_authority_changes(): void
    {
        [$business, , $tenant] = $this->context('Shop');
        $this->grantPolicyManagement();
        $this->configurePolicyReview($business, 1);
        $url = "/api/v1/authorization/operation-policies/{$business}/assign";
        $source = $this->source($business, $this->portal, 'inherited', $this->reviewer->id);
        $payload = ['source' => 'inherited', 'source_id' => $source, 'expiry_minutes' => null, 'expected_version' => 1,
            'reason' => 'Change inherited default', 'risk_confirmed' => true, 'stages' => []];
        $id = $this->putJson($url.'/sources', $payload)->assertAccepted()->json('id');
        DB::table('approval_policy_sources')->where('id', $source)->increment('version');
        $this->actingAs($this->reviewer)->postJson($url.'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $id = $this->actingAs($this->owner)->putJson($url.'/sources', [...$payload, 'expected_version' => 2])->assertAccepted()->json('id');
        DB::table('portal_grants')->where(['business_id' => $this->portal, 'user_id' => $this->owner->id, 'permission' => 'organization_roles.approval_policy'])->delete();
        $this->actingAs($this->reviewer)->postJson($url.'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertNotEmpty(ApprovalPolicySources::resolve($business, 'assign', $this->owner->id)['stages']);
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $source, 'version' => 2]);
    }

    public function test_inherited_creation_remains_pending_until_approval_and_rejection_never_writes(): void
    {
        [$business, $user, $tenant] = $this->context('Distributor');
        $this->grantPolicyManagement();
        $this->configurePolicyReview($business, 1, 1);
        $url = "/api/v1/authorization/operation-policies/{$business}/assign";
        $payload = ['source' => 'inherited', 'expected_version' => 0, 'reason' => 'Inherited default',
            'stages' => [['reviewers' => [$this->reviewer->id], 'required' => 1]], 'expiry_minutes' => 1];
        $request = $this->putJson($url.'/sources', $payload)->assertAccepted();
        $this->assertSame([], ApprovalPolicySources::resolve($business, 'assign', $user->id)['stages']);
        $this->actingAs($this->reviewer)->postJson($url.'/approvals/'.$request->json('id').'/decision', ['decision' => 'reject'])->assertOk()->assertJsonPath('status', 'rejected');
        $this->assertDatabaseMissing('approval_policy_sources', ['id' => $request->json('source_id')]);
        $request = $this->actingAs($this->owner)->putJson($url.'/sources', $payload)->assertAccepted();
        $this->actingAs($this->reviewer)->postJson($url.'/approvals/'.$request->json('id').'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $source = $request->json('source_id');
        $this->assertCount(1, ApprovalPolicySources::resolve($business, 'assign', $user->id)['stages']);
        $request = $this->actingAs($this->owner)->putJson($url.'/sources', [...$payload, 'source_id' => $source, 'expected_version' => 1, 'stages' => [], 'risk_confirmed' => true])->assertAccepted();
        $this->travel(2)->minutes();
        $this->actingAs($this->reviewer)->postJson($url.'/approvals/'.$request->json('id').'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'expired');
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $source, 'version' => 1]);
        $this->assertCount(1, ApprovalPolicySources::resolve($business, 'assign', $user->id)['stages']);
    }

    public function test_subject_policy_creation_requires_management_and_independent_approval(): void
    {
        [$business, $user, $tenant] = $this->context('Shop');
        $url = "/api/v1/authorization/operation-policies/{$business}/assign";
        $payload = ['source' => 'user', 'user_id' => $user->id, 'expiry_minutes' => null, 'expected_version' => 0,
            'reason' => 'User default', 'stages' => [['reviewers' => [$this->reviewer->id], 'required' => 1]]];
        $this->putJson($url.'/sources', $payload)->assertForbidden();
        $this->grantPolicyManagement();
        $this->configurePolicyReview($business, 1);
        $request = $this->putJson($url.'/sources', $payload)->assertAccepted();
        $source = $request->json('source_id');
        $decision = $url.'/approvals/'.$request->json('id').'/decision';
        $this->assertDatabaseMissing('approval_policy_sources', ['id' => $source]);
        $this->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($this->reviewer)->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('version', 1);
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $source, 'user_id' => $user->id, 'governing_business_id' => $business, 'version' => 1]);
        $this->assertCount(1, ApprovalPolicySources::resolve($business, 'assign', $user->id)['stages']);
        $this->actingAs($this->owner)->getJson($url.'/sources')->assertOk()->assertJsonPath('0.id', $source);
        $this->putJson($url.'/sources', $payload)->assertConflict();
        $this->putJson($url.'/sources', [...$payload, 'source_id' => $source])->assertConflict();
    }

    public function test_user_exemption_requires_risk_confirmation_and_configured_policy_change_approval(): void
    {
        [$business, $user, $tenant] = $this->context('Distributor');
        $this->grantPolicyManagement();
        $this->configurePolicyReview($business, 2);
        $url = "/api/v1/authorization/operation-policies/{$business}/assign";
        $this->source($business, $this->portal, 'inherited', $this->reviewer->id);
        $source = $this->source($business, $business, 'user', $this->reviewer->id, ['user_id' => $user->id]);
        $payload = ['source' => 'user', 'source_id' => $source, 'user_id' => $user->id, 'expiry_minutes' => null,
            'expected_version' => 1, 'reason' => 'Exemption', 'stages' => []];
        $this->putJson($url.'/sources', $payload)->assertUnprocessable();
        $this->putJson($url.'/sources', [...$payload, 'permits_user_exemption' => true])->assertUnprocessable();
        $id = $this->putJson($url.'/sources', [...$payload, 'risk_confirmed' => true])->assertAccepted()->json('id');
        $decision = $url.'/approvals/'.$id.'/decision';
        $this->actingAs($this->reviewer)->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'pending');
        $this->assertCount(1, ApprovalPolicySources::resolve($business, 'assign', $user->id)['stages']);
        $this->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('version', 2);
        $this->assertCount(0, ApprovalPolicySources::resolve($business, 'assign', $user->id)['stages']);
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $source, 'version' => 2]);
    }

    public function test_subject_policies_cannot_be_retargeted_or_created_for_foreign_subjects(): void
    {
        [$business, $user, $tenant] = $this->context('Shop');
        [$other, $foreign] = $this->context('Distributor');
        $this->grantPolicyManagement();
        $role = $this->createRole($other, ['mapping.initiate']);
        $source = $this->source($business, $business, 'user', $this->reviewer->id, ['user_id' => $user->id]);
        $url = "/api/v1/authorization/operation-policies/{$business}/assign";
        $payload = ['source' => 'user', 'user_id' => $foreign->id, 'expiry_minutes' => null, 'expected_version' => 0,
            'reason' => 'Wrong subject', 'stages' => [['reviewers' => [$this->reviewer->id], 'required' => 1]]];
        $this->putJson($url.'/sources', $payload)->assertNotFound();
        $this->putJson($url.'/sources', [...$payload, 'source_id' => $source, 'expected_version' => 1])->assertNotFound();
        unset($payload['user_id']);
        $this->putJson($url.'/sources', [...$payload, 'source' => 'role', 'role_id' => $role])->assertNotFound();
        $this->putJson($url.'/sources', [...$payload, 'source' => 'mandatory', 'role_id' => $role])->assertUnprocessable();
    }

    public function test_role_policy_change_freezes_members_and_invalidates_on_membership_change(): void
    {
        [$business, $user, $tenant] = $this->context('Shop');
        $this->grantPolicyManagement();
        $this->configurePolicyReview($business, 1);
        $role = $this->createRole($business, ['mapping.initiate']);
        $url = "/api/v1/authorization/operation-policies/{$business}/assign";
        $payload = ['source' => 'role', 'role_id' => $role, 'expiry_minutes' => null, 'expected_version' => 0,
            'reason' => 'Role policy', 'stages' => [['reviewers' => [$this->reviewer->id], 'required' => 1]]];
        $request = $this->putJson($url.'/sources', $payload)->assertAccepted();
        DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $user->id]);
        $this->actingAs($this->reviewer)->postJson($url.'/approvals/'.$request->json('id').'/decision', ['decision' => 'approve'])
            ->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseMissing('approval_policy_sources', ['id' => $request->json('source_id')]);
        $request = $this->actingAs($this->owner)->putJson($url.'/sources', $payload)->assertAccepted();
        $this->actingAs($this->reviewer)->postJson($url.'/approvals/'.$request->json('id').'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('version', 1);
        $this->assertCount(1, ApprovalPolicySources::resolve($business, 'assign', $user->id)['stages']);
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $request->json('source_id'), 'role_id' => $role, 'version' => 1]);
    }

    public function test_role_exemption_preserves_other_role_requirements_and_excludes_affected_reviewers(): void
    {
        [$business, $user, $tenant] = $this->context('Shop');
        $this->grantPolicyManagement();
        $this->configurePolicyReview($business, 1);
        $role = $this->createRole($business, ['mapping.initiate']);
        $otherRole = (string) Str::uuid7();
        DB::table('organization_business_roles')->insert(['id' => $otherRole, 'business_id' => $business, 'name' => 'Other']);
        DB::table('organization_role_assignments')->insert([['role_id' => $role, 'user_id' => $user->id], ['role_id' => $otherRole, 'user_id' => $user->id]]);
        $source = $this->source($business, $business, 'role', $this->reviewer->id, ['role_id' => $role]);
        $this->source($business, $business, 'role', $this->reviewer->id, ['role_id' => $otherRole]);
        $url = "/api/v1/authorization/operation-policies/{$business}/assign";
        $payload = ['source' => 'role', 'source_id' => $source, 'role_id' => $role, 'expiry_minutes' => null, 'expected_version' => 1,
            'reason' => 'Role exemption', 'risk_confirmed' => true, 'stages' => []];
        // Even an incorrectly provisioned portal reviewer in the affected membership cannot approve.
        DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $this->reviewer->id]);
        $this->putJson($url.'/sources', $payload)->assertUnprocessable();
        DB::table('organization_role_assignments')->where(['role_id' => $role, 'user_id' => $this->reviewer->id])->delete();
        $id = $this->putJson($url.'/sources', $payload)->assertAccepted()->json('id');
        $this->actingAs($this->reviewer)->postJson($url.'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('version', 2);
        $this->assertCount(1, ApprovalPolicySources::resolve($business, 'assign', $user->id)['stages']);
    }

    public function test_user_policy_change_invalidates_when_target_scope_is_revoked(): void
    {
        [$business, $user, $tenant] = $this->context('Shop');
        $this->grantPolicyManagement();
        $this->configurePolicyReview($business, 1);
        $url = "/api/v1/authorization/operation-policies/{$business}/assign";
        $request = $this->putJson($url.'/sources', ['source' => 'user', 'user_id' => $user->id, 'expiry_minutes' => null, 'expected_version' => 0,
            'reason' => 'User rule', 'stages' => [['reviewers' => [$this->reviewer->id], 'required' => 1]]])->assertAccepted();
        DB::table('customer_business_scopes')->where(['user_id' => $user->id, 'business_id' => $business])->delete();
        $this->actingAs($this->reviewer)->postJson($url.'/approvals/'.$request->json('id').'/decision', ['decision' => 'approve'])
            ->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseMissing('approval_policy_sources', ['id' => $request->json('source_id')]);
    }

    public function test_explicit_user_exemption_is_versioned_and_independently_approved(): void
    {
        [$business, $user, $tenant] = $this->context('Shop');
        $source = $this->source($business, $business, 'user', $this->reviewer->id, ['user_id' => $user->id, 'expiry_minutes' => 15]);
        $url = "/api/v1/authorization/operation-policies/{$business}/assign";
        $payload = ['expiry_minutes' => 15, 'source' => 'user', 'source_id' => $source, 'user_id' => $user->id,
            'expected_version' => 1, 'reason' => 'Explicit user exemption', 'stages' => [], 'risk_confirmed' => true];
        $this->putJson($url.'/sources', $payload)->assertForbidden();
        $this->grantPolicyManagement();
        $this->configurePolicyReview($business, 1, 15);
        $this->putJson($url.'/sources', [...$payload, 'expected_version' => 2])->assertConflict();
        $this->putJson($url.'/sources', [...$payload, 'explicit_no_approval' => true])->assertUnprocessable();
        $id = $this->putJson($url.'/sources', $payload)->assertAccepted()->json('id');
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $source, 'explicit_no_approval' => false, 'version' => 1]);
        $decision = $url.'/approvals/'.$id.'/decision';
        $this->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($this->reviewer)->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('version', 2);
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $source, 'explicit_no_approval' => true, 'version' => 2, 'expiry_minutes' => 15]);
        $this->assertSame([], ApprovalPolicySources::resolve($business, 'assign', $user->id)['stages']);
        $this->postJson($decision, ['decision' => 'approve'])->assertConflict();
    }

    public function test_default_and_subject_policy_changes_share_one_operation_queue(): void
    {
        [$business, $user, $tenant] = $this->context('Shop');
        $this->grantPolicyManagement();
        $this->configurePolicyReview($business);
        $url = "/api/v1/authorization/operation-policies/{$business}/assign";
        $retired = "/api/v1/tenants/{$tenant}/businesses/{$business}/role-approvals";
        $default = ['expected_version' => 0, 'expiry_minutes' => null, 'reason' => 'Configure assignment',
            'stages' => [['reviewers' => [$this->reviewer->id], 'required' => 1]], 'risk_confirmed' => true];
        $subject = [...$default, 'source' => 'user', 'user_id' => $user->id];
        $this->postJson($retired.'/policy', $default)->assertNotFound();
        $this->getJson($url)->assertOk()->assertJsonPath('cancel_pending_editable', true);
        $this->putJson($url.'/sources', [...$subject, 'cancel_pending' => true])->assertUnprocessable();
        $id = $this->putJson($url, $default)->assertAccepted()->json('id');
        $this->putJson($url.'/sources', $subject)->assertConflict();
        $this->assertDatabaseCount('approval_policy_changes', 1);
        $this->assertDatabaseHas('approval_policy_changes', ['id' => $id, 'business_id' => $business,
            'operation' => ApprovalPolicyChanges::accessPolicyRequestType(ApprovalPolicySources::ASSIGN), 'status' => 'pending']);
        $this->actingAs($this->reviewer)->postJson($retired.'/policy-changes/'.$id.'/decision', ['decision' => 'approve'])->assertNotFound();
        $this->postJson($url.'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('version', 1);
        $second = $this->actingAs($this->owner)->putJson($url.'/sources', $subject)->assertAccepted()->json('id');
        $this->putJson($url, [...$default, 'expected_version' => 1])->assertConflict();
        $this->actingAs($this->reviewer)->postJson($url.'/approvals/'.$second.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('version', 1);
        $this->assertDatabaseHas('approval_policy_sources', ['business_id' => $business, 'source' => 'user', 'user_id' => $user->id, 'version' => 1]);
    }

    public function test_retired_governing_exemption_routes_and_injected_flags_are_rejected(): void
    {
        [$business, $user, $tenant] = $this->context('Shop');
        $this->grantPolicyManagement();
        $source = $this->source($business, $this->portal, 'inherited', $this->reviewer->id);
        $url = "/api/v1/tenants/{$tenant}/businesses/{$business}/role-approvals";
        $path = '/api/v1/authorization/operation-policies/'.$business.'/assign';
        $this->postJson($url.'/governing-policies/'.$source.'/exemption', ['permits_user_exemption' => true])->assertNotFound();
        $this->postJson($path.'/sources/'.$source.'/exemption', ['permits_user_exemption' => true])->assertNotFound();
        $proposal = ['source' => 'user', 'user_id' => $user->id, 'expected_version' => 0, 'reason' => 'Override', 'expiry_minutes' => null, 'stages' => [], 'risk_confirmed' => true];
        foreach (['permits_user_exemption', 'explicit_no_approval'] as $key) {
            $this->postJson($url.'/policy', [...$proposal, 'operation' => 'assign', $key => true])->assertNotFound();
            $this->putJson($path.'/sources', [...$proposal, $key => true])->assertUnprocessable();
        }
        $this->assertDatabaseCount('approval_policy_changes', 0);
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $source, 'version' => 1, 'explicit_no_approval' => false]);
    }

    public function test_unapproved_empty_user_policy_fails_closed_and_allows_governed_repair(): void
    {
        [$business, $user, $tenant] = $this->context('Distributor');
        $this->grantPolicyManagement();
        $this->configurePolicyReview($business, 1);
        $this->source($business, $this->portal, 'inherited', $this->reviewer->id);
        $subject = $this->source($business, $business, 'user', $this->reviewer->id, ['user_id' => $user->id, 'stages' => '[]']);
        try {
            ApprovalPolicySources::resolve($business, 'assign', $user->id);
            $this->fail('An unapproved user exemption must fail closed.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('approval', $exception->errors());
        }
        $url = "/api/v1/authorization/operation-policies/{$business}/assign";
        $repair = $this->putJson($url.'/sources', ['source' => 'user', 'source_id' => $subject, 'user_id' => $user->id, 'expiry_minutes' => null,
            'expected_version' => 1, 'reason' => 'Replace invalid exemption', 'stages' => [['reviewers' => [$this->reviewer->id], 'required' => 1]]])->assertAccepted()->json('id');
        $this->actingAs($this->reviewer)->postJson($url.'/approvals/'.$repair.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('version', 2);
        $this->assertCount(1, ApprovalPolicySources::resolve($business, 'assign', $user->id)['stages']);
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $subject, 'explicit_no_approval' => false]);
    }

    public function test_inherited_policy_changes_preserve_explicit_user_exemption(): void
    {
        [$business, $user, $tenant] = $this->context('Shop');
        $this->grantPolicyManagement();
        $this->configurePolicyReview($business, 2);
        $source = $this->source($business, $this->portal, 'inherited', $this->reviewer->id);
        $subject = $this->source($business, $business, 'user', $this->reviewer->id, ['user_id' => $user->id, 'stages' => '[]', 'explicit_no_approval' => true]);
        $url = "/api/v1/authorization/operation-policies/{$business}/assign";
        $id = $this->putJson($url.'/sources', ['expiry_minutes' => null, 'source' => 'inherited', 'source_id' => $source, 'expected_version' => 1,
            'reason' => 'Update inherited default', 'stages' => [], 'risk_confirmed' => true])->assertAccepted()->json('id');
        $decision = $url.'/approvals/'.$id.'/decision';
        $this->actingAs($this->reviewer)->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'pending');
        $this->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('version', 2);
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $subject, 'explicit_no_approval' => true, 'version' => 1]);
        $this->assertSame([], ApprovalPolicySources::resolve($business, 'assign', $user->id)['stages']);
    }

    public function test_exemption_permission_changes_reject_expire_and_invalidate_without_writing(): void
    {
        [$business, $user, $tenant] = $this->context('Shop');
        $this->grantPolicyManagement();
        $this->configurePolicyReview($business, 1, 1);
        $source = $this->source($business, $business, 'user', $this->reviewer->id, ['user_id' => $user->id, 'expiry_minutes' => 1]);
        $url = "/api/v1/authorization/operation-policies/{$business}/assign";
        $endpoint = $url.'/sources';
        $payload = ['expiry_minutes' => 1, 'expected_version' => 1, 'reason' => 'Permit explicit exemption', 'source' => 'user', 'source_id' => $source, 'user_id' => $user->id, 'stages' => [], 'risk_confirmed' => true];
        $id = $this->putJson($endpoint, $payload)->assertAccepted()->json('id');
        $this->actingAs($this->reviewer)->postJson($url.'/approvals/'.$id.'/decision', ['decision' => 'reject'])->assertOk()->assertJsonPath('status', 'rejected');
        $id = $this->actingAs($this->owner)->putJson($endpoint, $payload)->assertAccepted()->json('id');
        $this->travel(2)->minutes();
        $this->actingAs($this->reviewer)->postJson($url.'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'expired');
        $id = $this->actingAs($this->owner)->putJson($endpoint, $payload)->assertAccepted()->json('id');
        DB::table('approval_policy_sources')->where('id', $source)->increment('version');
        $this->actingAs($this->reviewer)->postJson($url.'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $id = $this->actingAs($this->owner)->putJson($endpoint, [...$payload, 'expected_version' => 2])->assertAccepted()->json('id');
        DB::table('portal_grants')->where(['business_id' => $this->portal, 'user_id' => $this->owner->id, 'permission' => 'organization_roles.approval_policy'])->delete();
        $this->actingAs($this->reviewer)->postJson($url.'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $source, 'version' => 2, 'explicit_no_approval' => false]);
    }

    public function test_role_based_policy_authoring_freezes_distinct_reviewers_and_requires_independent_approval(): void
    {
        [$business, $beneficiary, $tenant] = $this->context('Shop');
        $this->grantPolicyManagement();
        $this->configurePolicyReview($business, 1);
        $second = $this->user();
        DB::table('portal_grants')->insert(['user_id' => $second->id, 'business_id' => $this->portal, 'permission' => 'organization_users.manage']);
        DB::table('portal_grants')->insert(['user_id' => $second->id, 'business_id' => $this->portal, 'permission' => EntityRoleAccess::ROLE_REVIEW_PERMISSIONS[ApprovalPolicySources::ASSIGN]]);
        DB::table('entity_user_scopes')->insert(['user_id' => $second->id, 'business_id' => $this->portal]);
        $firstRole = $this->approverRole($this->portal, [$this->reviewer->id, $second->id]);
        $secondRole = $this->approverRole($this->portal, [$this->reviewer->id]);
        $role = $this->createRole($business, ['mapping.initiate']);
        $url = "/api/v1/authorization/operation-policies/{$business}/assign";
        $policy = ['expiry_minutes' => null, 'expected_version' => 0, 'reason' => 'Configure role reviewers',
            'stages' => [['reviewers' => [$this->reviewer->id], 'reviewer_roles' => [$firstRole, $secondRole], 'required' => 2]]];
        $this->putJson($url, [...$policy, 'independent_reviewers' => [$this->reviewer->id]])->assertUnprocessable()->assertJsonValidationErrors('independent_reviewers');
        $change = $this->putJson($url, $policy)->assertAccepted()->json('id');
        $this->assertDatabaseMissing('role_approval_policies', ['business_id' => $business, 'operation' => 'assign']);
        $this->actingAs($this->reviewer)->postJson($url.'/approvals/'.$change.'/decision', ['decision' => 'approve'])->assertJsonPath('status', 'approved');
        $policies = $this->actingAs($this->owner)->getJson($url)->assertOk()->json();
        $assignment = $policies;
        $this->assertCount(2, $assignment['stages'][0]['reviewer_roles']);
        $id = $this->assign($business, $role, $beneficiary)->assertAccepted()->json('id');
        $frozen = json_decode(DB::table('entity_role_changes')->where('id', $id)->value('stages'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertEqualsCanonicalizing([$this->reviewer->id, $second->id], $frozen[0]['reviewers']);
        $this->assertArrayNotHasKey('reviewer_roles', $frozen[0]);
        $decision = $this->url($business).'/approvals/'.$id.'/decision';
        $this->actingAs($this->reviewer)->postJson($decision, ['decision' => 'approve'])->assertJsonPath('status', 'pending');
        $this->postJson($decision, ['decision' => 'approve'])->assertConflict();
        $this->actingAs($second)->postJson($decision, ['decision' => 'approve'])->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('organization_role_assignments', ['role_id' => $role, 'user_id' => $beneficiary->id]);
    }

    public function test_role_based_policy_rejects_duplicate_person_quorum_and_foreign_roles(): void
    {
        [$business, , $tenant] = $this->context('Shop');
        [$other] = $this->context('Shop');
        $this->grantPolicyManagement();
        $first = $this->approverRole($this->portal, [$this->reviewer->id]);
        $second = $this->approverRole($this->portal, [$this->reviewer->id]);
        $foreign = $this->approverRole($other, [$this->reviewer->id]);
        $url = "/api/v1/authorization/operation-policies/{$business}/assign";
        $payload = ['expiry_minutes' => null, 'expected_version' => 0, 'reason' => 'Test quorum'];
        $this->putJson($url, [...$payload, 'stages' => [['reviewers' => [$this->reviewer->id], 'reviewer_roles' => [$first, $second], 'required' => 2]]])->assertUnprocessable();
        $this->putJson($url, [...$payload, 'stages' => [['reviewers' => [$this->reviewer->id], 'reviewer_roles' => [$foreign], 'required' => 1]]])->assertUnprocessable();
        DB::table('organization_business_roles')->where('id', $first)->update(['archived' => true]);
        $this->putJson($url, [...$payload, 'stages' => [['reviewers' => [$this->reviewer->id], 'reviewer_roles' => [$first], 'required' => 1]]])->assertUnprocessable();
        $this->assertDatabaseMissing('role_approval_policies', ['business_id' => $business]);
        $this->assertDatabaseMissing('approval_policy_changes', ['business_id' => $business]);
    }

    public function test_role_based_request_is_invalidated_by_reviewer_membership_change(): void
    {
        [$business, $beneficiary] = $this->context('Shop');
        $second = $this->user();
        DB::table('portal_grants')->insert(['user_id' => $second->id, 'business_id' => $this->portal, 'permission' => 'organization_users.manage']);
        DB::table('portal_grants')->insert(['user_id' => $second->id, 'business_id' => $this->portal, 'permission' => EntityRoleAccess::ROLE_REVIEW_PERMISSIONS[ApprovalPolicySources::ASSIGN]]);
        DB::table('entity_user_scopes')->insert(['user_id' => $second->id, 'business_id' => $this->portal]);
        $approvers = $this->approverRole($this->portal, [$this->reviewer->id, $second->id]);
        $role = $this->createRole($business, ['mapping.initiate']);
        $this->source($business, $this->portal, 'inherited', $this->reviewer->id, [
            'stages' => json_encode([['reviewers' => [], 'reviewer_roles' => [$approvers], 'required' => 1]], JSON_THROW_ON_ERROR),
        ]);
        $id = $this->assign($business, $role, $beneficiary)->assertAccepted()->json('id');
        DB::table('organization_role_assignments')->where(['role_id' => $approvers, 'user_id' => $this->reviewer->id])->delete();
        $this->actingAs($second)->postJson($this->url($business).'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseMissing('organization_role_assignments', ['role_id' => $role, 'user_id' => $beneficiary->id]);
        $this->actingAs($this->owner);
        $replacement = $this->assign($business, $role, $beneficiary)->assertAccepted()->json('id');
        $decision = $this->url($business).'/approvals/'.$replacement.'/decision';
        $this->actingAs($this->reviewer)->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($second)->postJson($decision, ['decision' => 'approve'])->assertJsonPath('status', 'approved');
    }

    public function test_proposed_role_policy_invalidates_when_proposed_membership_changes(): void
    {
        [$business, , $tenant] = $this->context('Shop');
        $this->grantPolicyManagement();
        $this->configurePolicyReview($business, 1);
        $approvers = $this->approverRole($this->portal, [$this->reviewer->id]);
        $url = "/api/v1/authorization/operation-policies/{$business}/assign";
        $payload = ['expiry_minutes' => null, 'expected_version' => 0, 'reason' => 'New approver role', 'stages' => [['reviewers' => [], 'reviewer_roles' => [$approvers], 'required' => 1]]];
        $id = $this->putJson($url, $payload)->assertAccepted()->json('id');
        DB::table('organization_role_assignments')->insert(['role_id' => $approvers, 'user_id' => $this->owner->id]);
        $this->actingAs($this->reviewer)->postJson($url.'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseMissing('role_approval_policies', ['business_id' => $business, 'operation' => 'assign']);
    }

    public function test_role_selection_never_grants_action_authority_and_lost_scope_blocks_quorum(): void
    {
        [$business, $localReviewer, $tenant] = $this->context('Shop');
        $role = $this->createRole($business, ['mapping.initiate']);
        $recipient = $this->user();
        DB::table('customer_accounts')->insert(['user_id' => $recipient->id, 'tenant_id' => $tenant, 'state' => 'Active']);
        DB::table('customer_business_associations')->insert(['user_id' => $recipient->id, 'business_id' => $business, 'active' => true]);
        DB::table('customer_business_scopes')->insert(['user_id' => $recipient->id, 'business_id' => $business]);
        $approvers = $this->approverRole($business, [$localReviewer->id]);
        $this->source($business, $this->portal, 'inherited', $this->reviewer->id, [
            'stages' => json_encode([['reviewers' => [], 'reviewer_roles' => [$approvers], 'required' => 1]], JSON_THROW_ON_ERROR),
        ]);
        $this->assertSame([$localReviewer->id], ApprovalPolicySources::resolve($business, 'assign', $this->owner->id)['stages'][0]['reviewers']);
        $this->assign($business, $role, $recipient)->assertUnprocessable();
        DB::table('organization_role_permissions')->insert(['role_id' => $approvers, 'action' => EntityRoleAccess::ROLE_REVIEW_PERMISSIONS[ApprovalPolicySources::ASSIGN]]);
        DB::table('entity_role_grant_limits')->insert(['role_id' => $approvers, 'action' => 'mapping.initiate']);
        $id = $this->assign($business, $role, $recipient)->assertAccepted()->json('id');
        DB::table('customer_business_scopes')->where(['business_id' => $business, 'user_id' => $localReviewer->id])->delete();
        $this->actingAs($localReviewer)->postJson($this->url($business).'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($this->owner);
        $this->assign($business, $role, $recipient)->assertUnprocessable();
        $this->assertDatabaseMissing('organization_role_assignments', ['role_id' => $role, 'user_id' => $recipient->id]);
    }

    public function test_scope_and_clearance_policy_editor_uses_exact_reviewer_authority(): void
    {
        [$organization, $local] = $this->context('Organization');
        [$shop] = $this->context('Shop');
        $this->grantPolicyManagement();
        DB::table('portal_grants')->insert(['user_id' => $this->reviewer->id, 'business_id' => $this->portal, 'permission' => EntityRoleAccess::SCOPE_REVIEW_PERMISSION]);
        foreach (EntityRoleAccess::CLEARANCE_REVIEW_PERMISSIONS as $permission) {
            DB::table('customer_permissions')->insert(['user_id' => $local->id, 'business_id' => $organization, 'action' => $permission]);
        }
        foreach ([ApprovalPolicySources::SCOPE => $this->reviewer->id, ApprovalPolicySources::USER_CLEARANCE => $local->id, ApprovalPolicySources::ROLE_CLEARANCE => $local->id] as $operation => $reviewer) {
            $path = '/api/v1/authorization/operation-policies/'.$organization.'/'.$operation;
            $this->getJson($path)->assertOk()->assertJsonPath('version', 0);
            $proposal = ['expected_version' => 0, 'reason' => 'Independent operation policy', 'expiry_minutes' => 30,
                'stages' => [['reviewers' => [$reviewer], 'required' => 1]]];
            $this->putJson($path, $proposal)->assertOk()->assertJsonPath('version', 1);
            $this->assertSame([['reviewers' => [$reviewer], 'required' => 1]], ApprovalPolicySources::resolve($organization, $operation, $this->owner->id)['stages']);
        }
        $this->getJson('/api/v1/authorization/operation-policies/'.$shop.'/scope')->assertNotFound();
        $policies = app(ApprovalPolicyChanges::class);
        $this->assertFalse($policies->accessPolicyReviewerAllowed($this->reviewer->id, $organization, ApprovalPolicySources::USER_CLEARANCE));
        $this->assertFalse($policies->accessPolicyReviewerAllowed($local->id, $organization, ApprovalPolicySources::SCOPE));
    }

    public function test_access_operation_defaults_are_versioned_and_independently_approved(): void
    {
        [$shop] = $this->context('Shop');
        [$organization] = $this->context('Organization');
        [$provider] = $this->context('Sub-Portal');
        DB::table('portal_grants')->insert(['user_id' => $this->reviewer->id, 'business_id' => $this->portal, 'permission' => ApprovalPolicyChanges::ACTION_REVIEW_PERMISSIONS[ApprovalPolicySources::PROVISION]]);
        $cases = [[$shop, ApprovalPolicySources::DIRECT_ACCESS], [$shop, ApprovalPolicySources::DELEGATE_ACCESS],
            [$shop, ApprovalPolicySources::PROVISION], [$organization, ApprovalPolicySources::PROVISION],
            [$organization, ApprovalPolicySources::RESTORE_ACCOUNT], [$provider, ApprovalPolicySources::PROVISION],
            [$shop, ApprovalPolicySources::DENY_REMOVE], [$shop, ApprovalPolicySources::DENY_EXPIRY], [$shop, ApprovalPolicySources::DENY_EXCEPTION]];
        $proposal = ['expected_version' => 0, 'reason' => 'Configure independent operational approval', 'expiry_minutes' => 30,
            'stages' => [['reviewers' => [$this->reviewer->id], 'required' => 1]]];
        $path = '/api/v1/authorization/operation-policies/'.$shop.'/'.ApprovalPolicySources::DIRECT_ACCESS;
        $this->getJson($path)->assertForbidden();
        $this->putJson($path, $proposal)->assertForbidden();
        $this->grantPolicyManagement();
        foreach ([$shop, $organization, $provider] as $business) {
            $this->configureApproval($business, ApprovalPolicySources::POLICY_CHANGE);
        }
        foreach ($cases as [$business, $operation]) {
            $path = '/api/v1/authorization/operation-policies/'.$business.'/'.$operation;
            $this->actingAs($this->owner)->getJson($path)->assertOk()->assertJsonPath('version', 0);
            $this->putJson($path, [...$proposal, 'tenant_id' => null])->assertUnprocessable();
            $id = $this->putJson($path, $proposal)->assertAccepted()->json('id');
            $this->assertDatabaseMissing('role_approval_policies', ['business_id' => $business, 'operation' => $operation]);
            $this->getJson($path.'/approvals')->assertOk()->assertJsonPath('0.id', $id)->assertJsonPath('0.can_decide', false);
            $decision = $path.'/approvals/'.$id.'/decision';
            $this->postJson($decision, ['decision' => 'approve'])->assertForbidden();
            $this->actingAs($this->reviewer)->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
            $this->postJson($decision, ['decision' => 'approve'])->assertConflict();
            $this->actingAs($this->owner)->getJson($path)->assertOk()->assertJsonPath('version', 1);
            $this->putJson($path, $proposal)->assertConflict();
            $this->assertSame([['reviewers' => [$this->reviewer->id], 'required' => 1]], ApprovalPolicySources::resolve($business, $operation, $this->owner->id)['stages']);
        }
        $this->getJson('/api/v1/authorization/operation-policies/'.$shop.'/'.ApprovalPolicySources::RESTORE_ACCOUNT)->assertNotFound();
        $this->getJson('/api/v1/authorization/operation-policies/'.$provider.'/'.ApprovalPolicySources::DIRECT_ACCESS)->assertNotFound();
    }

    public function test_access_policy_change_uses_old_quorum_and_cannot_execute_as_an_access_request(): void
    {
        [$shop, $target, $tenant] = $this->context('Shop');
        $this->grantPolicyManagement();
        $other = $this->user();
        DB::table('portal_grants')->insert(['user_id' => $other->id, 'business_id' => $this->portal, 'permission' => ApprovalPolicyChanges::REVIEW_POLICY]);
        DB::table('entity_user_scopes')->insert(['user_id' => $other->id, 'business_id' => $this->portal]);
        $binding = ['business_id' => $shop, 'operation' => ApprovalPolicySources::DIRECT_ACCESS];
        DB::table('role_approval_policies')->insert([...$binding, 'version' => 1,
            'stages' => json_encode([['reviewers' => [$this->reviewer->id, $other->id], 'required' => 2]], JSON_THROW_ON_ERROR)]);
        DB::table('role_approval_policies')->insert(['business_id' => $shop, 'operation' => ApprovalPolicySources::POLICY_CHANGE,
            'stages' => json_encode([['reviewers' => [$this->reviewer->id, $other->id], 'required' => 2]], JSON_THROW_ON_ERROR)]);
        $path = '/api/v1/authorization/operation-policies/'.$shop.'/'.ApprovalPolicySources::DIRECT_ACCESS;
        $id = $this->putJson($path, ['expected_version' => 1, 'reason' => 'Change default', 'expiry_minutes' => null,
            'stages' => [], 'risk_confirmed' => true])->assertAccepted()->json('id');
        $decision = $path.'/approvals/'.$id.'/decision';
        $this->actingAs($this->reviewer)->postJson('/api/v1/tenants/'.$tenant.'/organization-users/'.$target->code.'/business-access/'.$shop.'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertNotFound();
        $this->postJson('/api/v1/authorization/operation-policies/'.$shop.'/'.ApprovalPolicySources::DELEGATE_ACCESS.'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertNotFound();
        $this->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'pending');
        $this->assertDatabaseHas('role_approval_policies', [...$binding, 'version' => 1]);
        $this->actingAs($other)->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('role_approval_policies', [...$binding, 'version' => 2]);
    }

    public function test_access_policy_target_discovery_uses_existing_operation_jurisdiction(): void
    {
        [$shop] = $this->context('Shop');
        [$organization] = $this->context('Organization');
        [$provider] = $this->context('Sub-Portal');
        $orphan = $this->entity('Shop');
        $path = '/api/v1/authorization/operation-policy-targets/';
        $this->getJson($path.ApprovalPolicySources::DIRECT_ACCESS)->assertForbidden();
        $this->grantPolicyManagement();
        $this->getJson($path.ApprovalPolicySources::DIRECT_ACCESS)->assertOk()
            ->assertJsonFragment(['id' => $shop])->assertJsonFragment(['id' => $organization])
            ->assertJsonMissing(['id' => $provider])->assertJsonMissing(['id' => $orphan]);
        $this->getJson($path.ApprovalPolicySources::RESTORE_ACCOUNT)->assertOk()
            ->assertJsonFragment(['id' => $organization])->assertJsonMissing(['id' => $shop]);
        $this->getJson($path.ApprovalPolicySources::PROVISION)->assertOk()
            ->assertJsonFragment(['id' => $provider])->assertJsonFragment(['id' => $shop]);
        $this->getJson($path.ApprovalPolicySources::CATALOGUE_EXPANSION)->assertNotFound();
        $outsider = $this->user();
        $this->actingAs($outsider)->getJson($path.ApprovalPolicySources::DIRECT_ACCESS)->assertForbidden();
    }

    public function test_action_discovery_requires_operation_authority_and_exact_tenant(): void
    {
        [$shop, $target, $tenant] = $this->context('Shop');
        [$other, $outsider] = $this->context('Shop');
        [$provider] = $this->context('Sub-Portal');
        $path = '/api/v1/authorization/access-action-targets/';
        $this->getJson($path.ApprovalPolicySources::DIRECT_ACCESS)->assertOk()
            ->assertJsonFragment(['id' => $shop, 'tenant_id' => $tenant]);
        $this->getJson($path.ApprovalPolicySources::PROVISION)->assertOk()->assertJsonMissing(['id' => $provider]);
        $users = $path.ApprovalPolicySources::DIRECT_ACCESS.'/'.$shop.'/users';
        $this->getJson($users)->assertOk()->assertJsonFragment(['code' => $target->code])->assertJsonMissing(['code' => $outsider->code]);
        $delegation = $path.ApprovalPolicySources::DELEGATE_ACCESS.'/'.$shop.'/users';
        $this->getJson($delegation)->assertOk()->assertJsonFragment(['code' => $target->code]);
        DB::table('customer_business_scopes')->where('user_id', $target->id)->delete();
        $this->getJson($delegation)->assertOk()->assertJsonMissing(['code' => $target->code]);
        $this->getJson($users)->assertOk()->assertJsonFragment(['code' => $target->code]);
        $this->getJson($path.ApprovalPolicySources::RESTORE_ACCOUNT.'/'.$other.'/users')->assertNotFound();
        DB::table('portal_grants')->where(['user_id' => $this->owner->id, 'permission' => MainPortalAccess::ADMINISTRATION_PERMISSION])->delete();
        $this->grantPolicyManagement();
        $this->getJson($users)->assertForbidden();
        $this->getJson($path.ApprovalPolicySources::DIRECT_ACCESS)->assertForbidden();
        DB::table('portal_grants')->insert(['user_id' => $this->owner->id, 'business_id' => $this->portal, 'permission' => 'provider_users.manage']);
        $this->getJson($path.ApprovalPolicySources::PROVISION)->assertOk()->assertJsonFragment(['id' => $provider])->assertJsonMissing(['id' => $shop]);
    }

    public function test_action_permission_choices_use_authorized_context_and_catalogue_labels(): void
    {
        [$shop] = $this->context('Shop');
        [$organization] = $this->context('Organization');
        [$provider] = $this->context('Sub-Portal');
        $path = '/api/v1/authorization/access-action-targets/';
        $direct = $path.ApprovalPolicySources::DIRECT_ACCESS.'/'.$shop.'/permissions';
        $this->getJson($direct)->assertOk()->assertJsonFragment(['mapping.initiate' => 'Start Business Mapping'])
            ->assertJsonPath('inactive', []);
        DB::table('permission_definitions')->where('code', 'mapping.initiate')->update(['active' => false]);
        $response = $this->getJson($direct)->assertOk()->assertJsonPath('inactive', ['mapping.initiate']);
        $this->assertNotContains('mapping.initiate', $response->json('data'));
        $this->assertContains('mapping.confirm', $response->json('data'));
        $this->getJson($path.ApprovalPolicySources::DIRECT_ACCESS.'/'.$organization.'/permissions')->assertOk()
            ->assertJsonPath('scope_editable', false)->assertJsonPath('data', [])
            ->assertJsonPath('removable', ['organization_users.provision', 'organization_users.recover']);
        $this->getJson($path.ApprovalPolicySources::PROVISION.'/'.$provider.'/permissions')->assertForbidden();
        DB::table('portal_grants')->where(['user_id' => $this->owner->id, 'permission' => MainPortalAccess::ADMINISTRATION_PERMISSION])->delete();
        $this->grantPolicyManagement();
        $this->getJson($direct)->assertForbidden();
    }

    public function test_action_reviewer_discovery_excludes_requester_and_requires_exact_review_authority(): void
    {
        [$shop, $target] = $this->context('Shop');
        [$other, $outsider] = $this->context('Shop');
        [$provider] = $this->context('Sub-Portal');
        $path = '/api/v1/authorization/access-action-targets/';
        $direct = $path.ApprovalPolicySources::DIRECT_ACCESS.'/'.$shop.'/reviewers';
        $this->getJson($direct)->assertUnprocessable();
        $this->getJson($direct.'?code='.$outsider->code)->assertNotFound();
        $this->getJson($direct.'?code='.$target->code)->assertOk()->assertJsonFragment(['id' => $this->reviewer->id])->assertJsonMissing(['id' => $this->owner->id]);
        $provision = $path.ApprovalPolicySources::PROVISION.'/'.$provider.'/reviewers';
        $grant = ['business_id' => $this->portal, 'permission' => 'provider_users.manage'];
        $this->getJson($provision)->assertForbidden();
        DB::table('portal_grants')->insert([...$grant, 'user_id' => $this->owner->id]);
        $this->getJson($provision)->assertOk()->assertJsonCount(0, 'data');
        DB::table('portal_grants')->insert([...$grant, 'user_id' => $this->reviewer->id]);
        $this->getJson($provision)->assertOk()->assertJsonCount(0, 'data');
        $reviewGrant = ['user_id' => $this->reviewer->id, 'business_id' => $this->portal,
            'permission' => ApprovalPolicyChanges::ACTION_REVIEW_PERMISSIONS[ApprovalPolicySources::PROVISION]];
        DB::table('portal_grants')->insert($reviewGrant);
        $this->getJson($provision)->assertOk()->assertJsonFragment(['id' => $this->reviewer->id]);
        DB::table('portal_grants')->where($reviewGrant)->delete();
        $this->getJson($provision)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_access_policy_reviewer_discovery_checks_exact_operation_authority(): void
    {
        [$provider] = $this->context('Sub-Portal');
        [$shop] = $this->context('Shop');
        $path = '/api/v1/authorization/operation-policies/'.$provider.'/'.ApprovalPolicySources::PROVISION.'/reviewers';
        $this->getJson($path)->assertForbidden();
        $this->grantPolicyManagement();
        $this->getJson($path)->assertOk()->assertJsonCount(0, 'data');
        $grant = ['user_id' => $this->reviewer->id, 'business_id' => $this->portal, 'permission' => ApprovalPolicyChanges::ACTION_REVIEW_PERMISSIONS[ApprovalPolicySources::PROVISION]];
        DB::table('portal_grants')->insert($grant);
        $this->getJson($path.'?search='.$this->reviewer->code)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->reviewer->id);
        $this->getJson($path.'?search='.$this->owner->code)->assertOk()->assertJsonCount(0, 'data');
        DB::table('portal_grants')->where($grant)->delete();
        $this->getJson($path)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/authorization/operation-policies/'.$shop.'/'.ApprovalPolicySources::DIRECT_ACCESS.'/reviewers')->assertOk()->assertJsonPath('data.0.id', $this->reviewer->id);
        $this->getJson('/api/v1/authorization/operation-policies/'.$shop.'/'.ApprovalPolicySources::RESTORE_ACCOUNT.'/reviewers')->assertNotFound();
    }

    public function test_reviewer_role_discovery_uses_current_member_and_operation_authority(): void
    {
        [$provider] = $this->context('Sub-Portal');
        $role = $this->createRole($this->portal, ['service_catalogue.view']);
        DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $this->reviewer->id]);
        $catalogue = '/api/v1/authorization/permissions/policy/reviewer-roles';
        $provision = '/api/v1/authorization/operation-policies/'.$provider.'/'.ApprovalPolicySources::PROVISION.'/reviewer-roles';
        $this->getJson($catalogue)->assertForbidden();
        $this->grantPolicyManagement();
        $this->getJson($catalogue.'?search=Manager')->assertOk()->assertJsonPath('data.0.id', $role);
        $this->getJson($provision)->assertOk()->assertJsonCount(0, 'data');
        $grant = ['user_id' => $this->reviewer->id, 'business_id' => $this->portal, 'permission' => ApprovalPolicyChanges::ACTION_REVIEW_PERMISSIONS[ApprovalPolicySources::PROVISION]];
        DB::table('portal_grants')->insert($grant);
        $this->getJson($provision)->assertOk()->assertJsonPath('data.0.id', $role);
        DB::table('organization_business_roles')->where('id', $role)->update(['archived' => true]);
        $this->getJson($provision)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($catalogue)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_provider_provisioning_policy_needs_current_exact_review_authority(): void
    {
        [$provider] = $this->context('Sub-Portal');
        $this->grantPolicyManagement();
        $path = '/api/v1/authorization/operation-policies/'.$provider.'/'.ApprovalPolicySources::PROVISION;
        $data = ['expected_version' => 0, 'reason' => 'Configure provider approvals', 'expiry_minutes' => null,
            'stages' => [['reviewers' => [$this->reviewer->id], 'required' => 1]]];
        $this->putJson($path, $data)->assertUnprocessable();
        $grant = ['user_id' => $this->reviewer->id, 'business_id' => $this->portal, 'permission' => ApprovalPolicyChanges::ACTION_REVIEW_PERMISSIONS[ApprovalPolicySources::PROVISION]];
        DB::table('portal_grants')->insert($grant);
        $this->configurePolicyReview($provider);
        $id = $this->putJson($path, $data)->assertAccepted()->json('id');
        DB::table('portal_grants')->where($grant)->delete();
        $this->actingAs($this->reviewer)->postJson($path.'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseMissing('role_approval_policies', ['business_id' => $provider, 'operation' => ApprovalPolicySources::PROVISION]);
    }

    public function test_access_policy_overrides_inherited_source_and_invalidates_on_catalogue_change(): void
    {
        [$organization] = $this->context('Organization');
        $this->grantPolicyManagement();
        $this->configurePolicyReview($organization, 1);
        $operation = ApprovalPolicySources::RESTORE_ACCOUNT;
        $source = $this->source($organization, $this->portal, 'inherited', $this->reviewer->id, ['operation' => $operation]);
        $path = '/api/v1/authorization/operation-policies/'.$organization.'/'.$operation;
        $data = ['expected_version' => 0, 'reason' => 'Configure optional restoration default', 'risk_confirmed' => true, 'expiry_minutes' => null, 'stages' => []];
        $id = $this->putJson($path, $data)->assertAccepted()->json('id');
        $code = DB::table('permission_definitions')->value('code');
        DB::table('permission_definitions')->where('code', $code)->increment('version');
        $this->actingAs($this->reviewer)->postJson($path.'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseMissing('role_approval_policies', ['business_id' => $organization, 'operation' => $operation]);
        $id = $this->actingAs($this->owner)->putJson($path, $data)->assertAccepted()->json('id');
        $this->actingAs($this->reviewer)->postJson($path.'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $source, 'version' => 1]);
        $this->assertCount(0, ApprovalPolicySources::resolve($organization, $operation, $this->owner->id)['stages']);
    }

    public function test_access_policy_subject_discovery_requires_exact_jurisdiction_and_current_scope(): void
    {
        [$shop, $user] = $this->context('Shop');
        [$foreign, $outsider] = $this->context('Shop');
        $role = $this->createRole($shop, ['mapping.initiate']);
        $foreignRole = $this->createRole($foreign, ['mapping.initiate']);
        $path = '/api/v1/authorization/operation-policies/'.$shop.'/'.ApprovalPolicySources::DIRECT_ACCESS.'/subjects';
        $this->getJson($path.'?source=user')->assertForbidden();
        $this->grantPolicyManagement();
        $this->getJson($path.'?source=user')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $user->id)->assertJsonPath('data.0.label', $user->code);
        $this->getJson($path.'?source=user&search='.$outsider->code)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($path.'?source=role')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $role)
            ->assertJsonMissing(['id' => $foreignRole]);
        DB::table('customer_business_scopes')->where('user_id', $user->id)->delete();
        $this->getJson($path.'?source=user')->assertOk()->assertJsonCount(0, 'data');
        DB::table('organization_business_roles')->where('id', $role)->update(['archived' => true]);
        $this->getJson($path.'?source=role')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($path.'?source=mandatory')->assertUnprocessable();
        $this->getJson('/api/v1/authorization/operation-policies/'.$shop.'/'.ApprovalPolicySources::RESTORE_ACCOUNT.'/subjects?source=user')->assertNotFound();
    }

    public function test_access_governing_sources_share_old_policy_approval_and_exact_binding(): void
    {
        [$shop] = $this->context('Shop');
        [$foreign] = $this->context('Shop');
        $path = '/api/v1/authorization/operation-policies/'.$shop.'/'.ApprovalPolicySources::DIRECT_ACCESS;
        $data = ['source' => 'inherited', 'expected_version' => 0, 'reason' => 'Require independent review', 'expiry_minutes' => 30,
            'stages' => [['reviewers' => [$this->reviewer->id], 'required' => 1]], 'risk_confirmed' => true];
        $this->putJson($path.'/sources', $data)->assertForbidden();
        $this->grantPolicyManagement();
        $this->putJson($path, $data)->assertUnprocessable();
        $this->putJson($path.'/sources', [...$data, 'governing_business_id' => $foreign])->assertUnprocessable();
        $this->putJson($path.'/sources', [...$data, 'stages' => [['reviewers' => [$this->reviewer->id], 'required' => 2]]])->assertUnprocessable();
        $this->configureApproval($shop, ApprovalPolicySources::POLICY_CHANGE);
        $request = $this->putJson($path.'/sources', $data)->assertAccepted();
        $source = $request->json('source_id');
        $id = $request->json('id');
        $this->assertDatabaseMissing('approval_policy_sources', ['id' => $source]);
        $this->postJson($path.'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($this->reviewer)->postJson($path.'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $source, 'business_id' => $shop, 'governing_business_id' => $this->portal, 'version' => 1]);
        $this->actingAs($this->owner)->getJson($path.'/sources')->assertOk()->assertJsonPath('0.id', $source);
        $this->putJson($path.'/sources', [...$data, 'source_id' => $source])->assertConflict();
        $this->putJson('/api/v1/authorization/operation-policies/'.$foreign.'/'.ApprovalPolicySources::DIRECT_ACCESS.'/sources', [...$data, 'source_id' => $source, 'expected_version' => 1])->assertNotFound();
        $this->assertCount(1, ApprovalPolicySources::resolve($shop, ApprovalPolicySources::DIRECT_ACCESS, $this->owner->id)['stages']);
    }

    public function test_access_subject_exemption_overrides_inherited_default_after_review(): void
    {
        [$shop, $subject] = $this->context('Shop');
        $this->grantPolicyManagement();
        $this->configurePolicyReview($shop, 1);
        $operation = ApprovalPolicySources::DIRECT_ACCESS;
        $path = '/api/v1/authorization/operation-policies/'.$shop.'/'.$operation;
        $source = $this->source($shop, $this->portal, 'inherited', $this->reviewer->id, ['operation' => $operation]);
        $data = ['source' => 'user', 'user_id' => $subject->id, 'expected_version' => 0, 'reason' => 'Subject exception', 'expiry_minutes' => null, 'stages' => []];
        $this->putJson($path.'/sources', $data)->assertUnprocessable();
        $this->putJson($path.'/sources', [...$data, 'permits_user_exemption' => true])->assertUnprocessable();
        $id = $this->actingAs($this->owner)->putJson($path.'/sources', [...$data, 'risk_confirmed' => true])->assertAccepted()->json('id');
        $this->actingAs($this->reviewer)->postJson($path.'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $policy = ApprovalPolicySources::details($shop, $operation, $subject->id);
        $this->assertSame('user', $policy['default_source']);
        $this->assertCount(0, $policy['stages']);
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $source, 'explicit_no_approval' => false, 'version' => 1]);
    }

    public function test_access_role_source_membership_change_invalidates_pending_write(): void
    {
        [$shop, $subject] = $this->context('Shop');
        $this->grantPolicyManagement();
        $this->configurePolicyReview($shop, 1);
        $role = $this->approverRole($shop, [$subject->id]);
        $path = '/api/v1/authorization/operation-policies/'.$shop.'/'.ApprovalPolicySources::DELEGATE_ACCESS;
        $data = ['source' => 'role', 'role_id' => $role, 'expected_version' => 0, 'reason' => 'Role approval', 'expiry_minutes' => null,
            'stages' => [['reviewers' => [$this->reviewer->id], 'required' => 1]]];
        $request = $this->putJson($path.'/sources', $data)->assertAccepted();
        DB::table('organization_role_assignments')->where(['role_id' => $role, 'user_id' => $subject->id])->delete();
        $this->actingAs($this->reviewer)->postJson($path.'/approvals/'.$request->json('id').'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseMissing('approval_policy_sources', ['id' => $request->json('source_id')]);
    }

    public function test_provider_inherited_source_is_not_counted_twice_when_parent_is_portal(): void
    {
        [$provider] = $this->context('Sub-Portal');
        $this->grantPolicyManagement();
        $this->configurePolicyReview($provider, 1);
        DB::table('portal_grants')->insert(['user_id' => $this->reviewer->id, 'business_id' => $this->portal, 'permission' => ApprovalPolicyChanges::ACTION_REVIEW_PERMISSIONS[ApprovalPolicySources::PROVISION]]);
        $operation = ApprovalPolicySources::PROVISION;
        $source = $this->source($provider, $this->portal, 'inherited', $this->reviewer->id, ['operation' => $operation]);
        $path = '/api/v1/authorization/operation-policies/'.$provider.'/'.$operation;
        $id = $this->putJson($path.'/sources', ['source' => 'inherited', 'source_id' => $source, 'expected_version' => 1,
            'reason' => 'Edit inherited provider policy', 'risk_confirmed' => true, 'expiry_minutes' => 20, 'stages' => [['reviewers' => [$this->reviewer->id], 'required' => 1]]])->assertAccepted()->json('id');
        $this->actingAs($this->reviewer)->postJson($path.'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $source, 'version' => 2]);
    }

    private function approverRole(string $business, array $members): string
    {
        $id = (string) Str::uuid7();
        DB::table('organization_business_roles')->insert(['id' => $id, 'business_id' => $business, 'name' => 'Approvers '.$id]);
        foreach ($members as $member) {
            DB::table('organization_role_assignments')->insert(['role_id' => $id, 'user_id' => $member]);
        }

        return $id;
    }

    public function test_action_policy_never_supplies_fallback_review_for_configuration_change(): void
    {
        [$business] = $this->context('Shop');
        $this->grantPolicyManagement();
        $this->configureApproval($business, ApprovalPolicySources::DIRECT_ACCESS);
        $path = '/api/v1/authorization/operation-policies/'.$business.'/'.ApprovalPolicySources::DIRECT_ACCESS;
        $proposal = ['expected_version' => 1, 'stages' => [], 'reason' => 'Disable action approval', 'expiry_minutes' => null];
        $this->putJson($path, $proposal)->assertUnprocessable();
        $this->assertCount(1, ApprovalPolicySources::resolve($business, ApprovalPolicySources::DIRECT_ACCESS, $this->owner->id)['stages']);
        $this->putJson($path, [...$proposal, 'risk_confirmed' => true])->assertOk()->assertJsonPath('version', 2);
        $this->assertDatabaseMissing('approval_policy_changes', ['business_id' => $business]);
        $this->assertSame([], ApprovalPolicySources::resolve($business, ApprovalPolicySources::DIRECT_ACCESS, $this->owner->id)['stages']);
        $this->assertDatabaseHas('portal_events', ['action' => 'organization_role.approval_policy_changed', 'subject_id' => $business]);
    }

    public function test_main_portal_policy_review_discovery_and_decision_require_exact_permission(): void
    {
        [$business] = $this->context('Shop');
        $this->grantPolicyManagement();
        $reviewer = $this->user();
        $scope = ['user_id' => $reviewer->id, 'business_id' => $this->portal];
        DB::table('entity_user_scopes')->insert($scope);
        DB::table('portal_grants')->insert([...$scope, 'permission' => MainPortalAccess::ADMINISTRATION_PERMISSION]);
        $base = '/api/v1/authorization/operation-policies/'.$business.'/';
        $management = $base.ApprovalPolicySources::POLICY_CHANGE;
        $action = $base.ApprovalPolicySources::DIRECT_ACCESS;
        $proposal = ['expected_version' => 0, 'expiry_minutes' => null, 'reason' => 'Configure independent review', 'risk_confirmed' => true,
            'stages' => [['reviewers' => [$reviewer->id], 'required' => 1]]];
        $this->getJson($management.'/reviewers?search='.$reviewer->code)->assertOk()->assertJsonCount(0, 'data');
        $this->putJson($management, $proposal)->assertUnprocessable();
        DB::table('portal_grants')->where($scope)->delete();
        $grant = [...$scope, 'permission' => ApprovalPolicyChanges::REVIEW_POLICY];
        DB::table('portal_grants')->insert($grant);
        $this->getJson($management.'/reviewers?search='.$reviewer->code)->assertOk()->assertJsonPath('data.0.id', $reviewer->id);
        $this->putJson($management, $proposal)->assertOk();
        $change = $this->putJson($action, [...$proposal, 'stages' => []])->assertAccepted()->json('id');
        $this->actingAs($reviewer)->getJson('/api/v1/authorization/operation-policy-targets/direct_access')->assertOk()->assertJsonFragment(['id' => $business]);
        $this->getJson($action.'/approvals')->assertOk()->assertJsonPath('0.can_decide', true);
        $this->putJson($action, [...$proposal, 'stages' => []])->assertForbidden();
        $decision = $action.'/approvals/'.$change.'/decision';
        DB::table('portal_grants')->where($grant)->delete();
        $this->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        DB::table('portal_grants')->insert($grant);
        $this->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
    }

    public function test_policy_change_configuration_is_independent_and_rechecked_before_execution(): void
    {
        [$business, $user] = $this->context('Shop');
        [$other] = $this->context('Distributor');
        $this->grantPolicyManagement();
        $base = "/api/v1/authorization/operation-policies/{$business}";
        $management = $base.'/'.ApprovalPolicySources::POLICY_CHANGE;
        $action = $base.'/'.ApprovalPolicySources::DIRECT_ACCESS;
        $stage = [['reviewers' => [$this->reviewer->id], 'required' => 1]];
        $this->putJson($management, ['expected_version' => 0, 'expiry_minutes' => null, 'stages' => $stage, 'reason' => 'Configure policy review'])->assertUnprocessable();
        $this->putJson($management, ['expected_version' => 0, 'expiry_minutes' => null, 'stages' => $stage, 'reason' => 'Configure policy review', 'risk_confirmed' => true])->assertOk();
        $this->assertSame([], ApprovalPolicySources::resolve($business, ApprovalPolicySources::DIRECT_ACCESS, $this->owner->id)['stages']);
        $this->assertSame([], ApprovalPolicySources::resolve($other, ApprovalPolicySources::POLICY_CHANGE, $this->owner->id)['stages']);
        $pending = $this->putJson($action, ['expected_version' => 0, 'expiry_minutes' => null, 'stages' => [], 'reason' => 'Configure direct access', 'risk_confirmed' => true])->assertAccepted()->json('id');
        $this->assertDatabaseMissing('role_approval_policies', ['business_id' => $business, 'operation' => ApprovalPolicySources::DIRECT_ACCESS]);
        $this->postJson($action.'/approvals/'.$pending.'/decision', ['decision' => 'approve'])->assertForbidden();
        // The old management policy authorizes its own replacement, not the proposed empty policy.
        $disable = $this->putJson($management, ['expected_version' => 1, 'expiry_minutes' => null, 'stages' => [], 'reason' => 'Disable policy review', 'risk_confirmed' => true])->assertAccepted()->json('id');
        $this->actingAs($this->reviewer)->postJson($management.'/approvals/'.$disable.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->postJson($action.'/approvals/'.$pending.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $this->actingAs($this->owner)->putJson($action, ['expected_version' => 0, 'expiry_minutes' => null, 'stages' => $stage, 'reason' => 'Configure action review', 'risk_confirmed' => true])->assertOk();
        $this->assertCount(1, ApprovalPolicySources::resolve($business, ApprovalPolicySources::DIRECT_ACCESS, $this->owner->id)['stages']);
        $this->assertSame([], ApprovalPolicySources::resolve($business, ApprovalPolicySources::POLICY_CHANGE, $this->owner->id)['stages']);
        $this->getJson('/api/v1/authorization/access-action-targets/'.ApprovalPolicySources::POLICY_CHANGE)->assertNotFound();
    }

    public function test_authorized_user_no_approval_does_not_require_a_separate_governing_flag(): void
    {
        [$business, $user] = $this->context('Shop');
        $this->grantPolicyManagement();
        $base = "/api/v1/authorization/operation-policies/{$business}/";
        $management = $base.ApprovalPolicySources::POLICY_CHANGE;
        $action = $base.ApprovalPolicySources::DIRECT_ACCESS;
        $this->putJson($management, ['expected_version' => 0, 'expiry_minutes' => null, 'stages' => [], 'reason' => 'Direct configuration', 'risk_confirmed' => true])->assertOk();
        $this->putJson($action, ['expected_version' => 0, 'expiry_minutes' => null, 'stages' => [['reviewers' => [$this->reviewer->id], 'required' => 1]], 'reason' => 'Business approval', 'risk_confirmed' => true])->assertOk();
        $proposal = ['source' => 'user', 'user_id' => $user->id, 'expected_version' => 0, 'expiry_minutes' => null, 'stages' => [], 'reason' => 'Authorized user exception'];
        $this->putJson($action.'/sources', $proposal)->assertUnprocessable();
        $id = $this->putJson($action.'/sources', [...$proposal, 'risk_confirmed' => true])->assertOk()->json('source_id');
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $id, 'explicit_no_approval' => true, 'version' => 1]);
        $this->assertSame([], ApprovalPolicySources::resolve($business, ApprovalPolicySources::DIRECT_ACCESS, $user->id)['stages']);
        $this->assertCount(1, ApprovalPolicySources::resolve($business, ApprovalPolicySources::DIRECT_ACCESS, $this->owner->id)['stages']);
        $this->putJson($action.'/sources', [...$proposal, 'source_id' => $id, 'expected_version' => 1,
            'reason' => 'Restore independent action approval', 'stages' => [['reviewers' => [$this->reviewer->id], 'required' => 1]], 'risk_confirmed' => true])->assertOk()->assertJsonPath('version', 2);
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $id, 'explicit_no_approval' => false, 'version' => 2]);
        $this->assertCount(1, ApprovalPolicySources::resolve($business, ApprovalPolicySources::DIRECT_ACCESS, $user->id)['stages']);
    }

    public function test_structural_parent_role_management_requires_explicit_authority_and_child_scope(): void
    {
        [$organization, $actor] = $this->context('Organization');
        $shop = $this->entity('Shop', $organization);
        $sibling = $this->entity('Distributor', $organization);
        DB::table('customer_permissions')->insert(['user_id' => $actor->id, 'business_id' => $organization, 'action' => 'entity_roles.manage']);
        DB::table('customer_business_associations')->insert(['user_id' => $actor->id, 'business_id' => $shop, 'active' => true]);
        DB::table('customer_business_scopes')->insert(['user_id' => $actor->id, 'business_id' => $shop]);
        $this->actingAs($actor)->getJson('/api/v1/entities/'.$shop.'/roles/catalogue')->assertForbidden();
        DB::table('customer_permissions')->insert(['user_id' => $actor->id, 'business_id' => $organization, 'action' => 'entity_roles.manage_child_permissions']);
        $this->getJson('/api/v1/entities/'.$shop.'/roles/catalogue')->assertOk()->assertJsonPath('can_set_grant_limits', true);
        $this->getJson('/api/v1/entities/'.$sibling.'/roles/catalogue')->assertForbidden();
        DB::table('customer_business_scopes')->where(['user_id' => $actor->id, 'business_id' => $shop])->delete();
        $this->getJson('/api/v1/entities/'.$shop.'/roles/catalogue')->assertForbidden();
    }

    public function test_local_policy_manager_can_configure_only_authorized_business(): void
    {
        [$shop, $actor] = $this->context('Shop');
        [$other] = $this->context('Shop');
        $path = '/api/v1/authorization/operation-policies/'.$shop.'/'.ApprovalPolicySources::DIRECT_ACCESS;
        $this->actingAs($actor)->getJson($path)->assertForbidden();
        DB::table('customer_permissions')->insert(['user_id' => $actor->id, 'business_id' => $shop, 'action' => ApprovalPolicyChanges::MANAGE]);
        $this->getJson($path)->assertOk()->assertJsonPath('governing_editable', false);
        $this->getJson('/api/v1/authorization/operation-policies/'.$other.'/'.ApprovalPolicySources::DIRECT_ACCESS)->assertForbidden();
        $proposal = ['expected_version' => 0, 'stages' => [], 'expiry_minutes' => null, 'reason' => 'Local approval configuration', 'risk_confirmed' => true];
        $this->putJson($path, $proposal)->assertOk();
        $this->putJson($path.'/sources', [...$proposal, 'source' => 'inherited'])->assertForbidden();
        $this->getJson('/api/v1/authorization/permissions')->assertForbidden();
    }

    public function test_structural_parent_owns_only_its_scoped_child_inherited_policy(): void
    {
        [$organization, $actor, $tenant] = $this->context('Organization');
        $shop = $this->entity('Shop', $organization);
        $sibling = $this->entity('Distributor', $organization);
        [$foreign] = $this->context('Shop');
        $local = $this->user();
        DB::table('customer_accounts')->insert(['user_id' => $local->id, 'tenant_id' => $tenant, 'state' => 'Active']);
        foreach ([$actor, $local] as $user) {
            DB::table('customer_business_associations')->insert(['user_id' => $user->id, 'business_id' => $shop, 'active' => true]);
            DB::table('customer_business_scopes')->insert(['user_id' => $user->id, 'business_id' => $shop]);
        }
        DB::table('customer_permissions')->insert([
            ['user_id' => $actor->id, 'business_id' => $organization, 'action' => ApprovalPolicyChanges::MANAGE],
            ['user_id' => $local->id, 'business_id' => $shop, 'action' => ApprovalPolicyChanges::MANAGE],
        ]);
        $this->grantPolicyManagement();
        $portalSource = $this->source($shop, $this->portal, 'inherited', $this->reviewer->id);
        $path = '/api/v1/authorization/operation-policies/'.$shop.'/assign';
        $proposal = ['source' => 'inherited', 'expected_version' => 0, 'expiry_minutes' => null,
            'stages' => [], 'reason' => 'Scoped parent default', 'risk_confirmed' => true];
        $this->actingAs($actor)->getJson($path)->assertOk()->assertJsonPath('governing_editable', true);
        $this->getJson($path.'/sources')->assertOk()->assertJsonCount(0);
        $this->putJson($path.'/sources', [...$proposal, 'governing_business_id' => $this->portal])->assertUnprocessable();
        $this->putJson($path.'/sources', [...$proposal, 'source_id' => $portalSource, 'expected_version' => 1])->assertNotFound();
        foreach ([$sibling, $foreign] as $other) {
            $this->putJson('/api/v1/authorization/operation-policies/'.$other.'/assign/sources', $proposal)->assertForbidden();
        }
        $parentSource = $this->putJson($path.'/sources', $proposal)->assertOk()->assertJsonPath('version', 1)->json('source_id');
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $parentSource, 'business_id' => $shop,
            'governing_business_id' => $organization, 'source' => 'inherited']);
        $this->assertSame([], json_decode((string) DB::table('approval_policy_sources')->where('id', $parentSource)->value('stages'), true));
        $this->getJson($path.'/sources')->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $parentSource);
        $this->assertSame([], ApprovalPolicySources::resolve($shop, 'assign', $local->id)['stages']);
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $portalSource, 'version' => 1]);
        $this->actingAs($local)->getJson($path)->assertOk()->assertJsonPath('governing_editable', false);
        $this->getJson($path.'/sources')->assertOk()->assertJsonCount(0);
        $this->putJson($path.'/sources', [...$proposal, 'source_id' => $parentSource, 'expected_version' => 1])->assertForbidden();
        $this->actingAs($this->owner)->getJson($path.'/sources')->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $portalSource);
        $this->putJson($path.'/sources', [...$proposal, 'source_id' => $parentSource, 'expected_version' => 1])->assertNotFound();
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $parentSource, 'version' => 1]);
    }

    public function test_structural_parent_inherited_policy_change_requires_current_configured_independent_review(): void
    {
        [$organization, $actor] = $this->context('Organization');
        $business = $this->entity('Distributor', $organization);
        $scope = ['user_id' => $actor->id, 'business_id' => $business];
        DB::table('customer_business_associations')->insert([...$scope, 'active' => true]);
        DB::table('customer_business_scopes')->insert($scope);
        DB::table('customer_permissions')->insert(['user_id' => $actor->id, 'business_id' => $organization, 'action' => ApprovalPolicyChanges::MANAGE]);
        $source = $this->source($business, $organization, 'inherited', $this->reviewer->id);
        $this->configurePolicyReview($business);
        $path = '/api/v1/authorization/operation-policies/'.$business.'/assign';
        $proposal = ['source' => 'inherited', 'source_id' => $source, 'expected_version' => 1,
            'expiry_minutes' => null, 'stages' => [], 'reason' => 'Reconfigure scoped parent default', 'risk_confirmed' => true];
        $this->actingAs($actor)->putJson($path.'/sources', [...$proposal, 'risk_confirmed' => false])->assertUnprocessable();
        $id = $this->putJson($path.'/sources', $proposal)->assertAccepted()->json('id');
        $decision = $path.'/approvals/'.$id.'/decision';
        $this->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $source, 'version' => 1]);
        DB::table('customer_business_scopes')->where($scope)->delete();
        $this->actingAs($this->reviewer)->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $source, 'version' => 1]);
        DB::table('customer_business_scopes')->insert($scope);
        $id = $this->actingAs($actor)->putJson($path.'/sources', $proposal)->assertAccepted()->json('id');
        $decision = $path.'/approvals/'.$id.'/decision';
        $this->actingAs($this->reviewer)->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->postJson($decision, ['decision' => 'approve'])->assertConflict();
        $this->assertDatabaseHas('approval_policy_sources', ['id' => $source, 'governing_business_id' => $organization, 'version' => 2]);
        $this->assertSame([], json_decode((string) DB::table('approval_policy_sources')->where('id', $source)->value('stages'), true));
    }

    public function test_local_policy_reviewer_is_independent_and_bound_to_business(): void
    {
        [$shop, $actor, $tenant] = $this->context('Shop');
        $reviewer = $this->user();
        DB::table('customer_accounts')->insert(['user_id' => $reviewer->id, 'tenant_id' => $tenant, 'state' => 'Active']);
        DB::table('customer_business_associations')->insert(['user_id' => $reviewer->id, 'business_id' => $shop, 'active' => true]);
        DB::table('customer_business_scopes')->insert(['user_id' => $reviewer->id, 'business_id' => $shop]);
        DB::table('customer_permissions')->insert([
            ['user_id' => $actor->id, 'business_id' => $shop, 'action' => ApprovalPolicyChanges::MANAGE],
            ['user_id' => $reviewer->id, 'business_id' => $shop, 'action' => ApprovalPolicyChanges::REVIEW_POLICY],
        ]);
        $base = '/api/v1/authorization/operation-policies/'.$shop.'/';
        $proposal = ['expected_version' => 0, 'stages' => [], 'expiry_minutes' => null, 'reason' => 'Independent policy review', 'risk_confirmed' => true];
        $this->actingAs($actor)->putJson($base.ApprovalPolicySources::POLICY_CHANGE, [...$proposal, 'stages' => [['reviewers' => [$reviewer->id], 'required' => 1]]])->assertOk();
        $path = $base.ApprovalPolicySources::DIRECT_ACCESS;
        $request = $this->putJson($path, $proposal)->assertAccepted()->json('id');
        $decision = $path.'/approvals/'.$request.'/decision';
        $this->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($reviewer)->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
    }

    public function test_main_portal_typed_review_requires_the_exact_effective_permission(): void
    {
        [$shop] = $this->context('Shop');
        [$organization] = $this->context('Organization');
        [$provider] = $this->context('Sub-Portal');
        $targets = [ApprovalPolicySources::PROVISION => $provider,
            ApprovalPolicySources::RESTORE_ACCOUNT => $organization,
            ApprovalPolicySources::DIRECT_ACCESS => $shop, ApprovalPolicySources::DELEGATE_ACCESS => $shop];
        $reviewer = $this->user();
        DB::table('entity_user_scopes')->insert(['user_id' => $reviewer->id, 'business_id' => $this->portal]);
        $changes = app(ApprovalPolicyChanges::class);
        foreach ($targets as $operation => $business) {
            $permission = ApprovalPolicyChanges::ACTION_REVIEW_PERMISSIONS[$operation];
            $binding = ['user_id' => $reviewer->id, 'business_id' => $this->portal, 'permission' => $permission];
            $this->assertFalse($changes->accessPolicyReviewerAllowed($this->owner->id, $business, $operation));
            DB::table('portal_grants')->insert($binding);
            foreach ($targets as $candidateOperation => $candidateBusiness) {
                $this->assertSame($candidateOperation === $operation,
                    $changes->accessPolicyReviewerAllowed($reviewer->id, $candidateBusiness, $candidateOperation));
            }
            $this->actingAs($reviewer)->getJson('/api/v1/authorization/access-action-targets/'.$operation)
                ->assertOk()->assertJsonFragment(['id' => $business, 'can_execute' => false]);
            $this->assertFalse(app(MainPortalAccess::class)->allows($reviewer->id, MainPortalAccess::ADMINISTRATION_PERMISSION));
            $this->assertFalse(app(MainPortalAccess::class)->allows($reviewer->id, 'provider_users.manage'));
            DB::table('permission_definitions')->where('code', $permission)->update(['active' => false]);
            $this->assertFalse($changes->accessPolicyReviewerAllowed($reviewer->id, $business, $operation));
            $this->assertDatabaseHas('portal_grants', $binding);
            DB::table('permission_definitions')->where('code', $permission)->update(['active' => true]);
            DB::table('entity_user_scopes')->where(['user_id' => $reviewer->id, 'business_id' => $this->portal])->delete();
            $this->assertFalse($changes->accessPolicyReviewerAllowed($reviewer->id, $business, $operation));
            DB::table('entity_user_scopes')->insert(['user_id' => $reviewer->id, 'business_id' => $this->portal]);
            DB::table('portal_grants')->where($binding)->delete();
        }
    }

    public function test_main_portal_direct_access_review_cannot_be_replaced_by_administration_authority(): void
    {
        [$shop, $target, $tenant] = $this->context('Shop');
        $reviewer = $this->user();
        $scope = ['user_id' => $reviewer->id, 'business_id' => $this->portal];
        $general = [...$scope, 'permission' => MainPortalAccess::ADMINISTRATION_PERMISSION];
        $review = [...$scope, 'permission' => ApprovalPolicyChanges::ACTION_REVIEW_PERMISSIONS[ApprovalPolicySources::DIRECT_ACCESS]];
        DB::table('entity_user_scopes')->insert($scope);
        DB::table('portal_grants')->insert($general);
        $this->configureApproval($shop, ApprovalPolicySources::DIRECT_ACCESS, [$reviewer->id]);
        $path = '/api/v1/tenants/'.$tenant.'/organization-users/'.$target->code.'/business-access/'.$shop;
        $input = ['associated' => true, 'in_scope' => true, 'actions' => ['mapping.initiate'], 'reason' => 'Independent review'];
        $this->postJson($path, $input)->assertUnprocessable();
        $this->assertDatabaseMissing('customer_permissions', ['user_id' => $target->id, 'business_id' => $shop, 'action' => 'mapping.initiate']);
        DB::table('portal_grants')->where($general)->delete();
        DB::table('portal_grants')->insert($review);
        $id = $this->postJson($path, $input)->assertAccepted()->json('id');
        $this->getJson($path.'/approvals')->assertOk()->assertJsonPath('0.id', $id)->assertJsonPath('0.can_decide', false);
        $decision = $path.'/approvals/'.$id.'/decision';
        $this->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($reviewer)->postJson($path, $input)->assertForbidden();
        $this->getJson($path.'/approvals')->assertOk()->assertJsonPath('0.id', $id)->assertJsonPath('0.can_decide', true);
        $this->postJson('/api/v1/tenants/'.$tenant.'/businesses/'.$shop.'/access-delegations/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertForbidden();
        DB::table('portal_grants')->where($review)->delete();
        $this->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        DB::table('portal_grants')->insert($review);
        $this->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->postJson($decision, ['decision' => 'approve'])->assertConflict();
        $this->assertDatabaseHas('customer_permissions', ['user_id' => $target->id, 'business_id' => $shop, 'action' => 'mapping.initiate']);
    }

    public function test_local_action_reviewer_can_review_only_the_exact_configured_operation(): void
    {
        [$shop, $target, $tenant] = $this->context('Shop');
        $local = $this->user();
        DB::table('customer_accounts')->insert(['user_id' => $local->id, 'tenant_id' => $tenant, 'state' => 'Active']);
        DB::table('customer_business_associations')->insert(['user_id' => $local->id, 'business_id' => $shop, 'active' => true]);
        DB::table('customer_business_scopes')->insert(['user_id' => $local->id, 'business_id' => $shop]);
        DB::table('customer_permissions')->insert(['user_id' => $local->id, 'business_id' => $shop,
            'action' => ApprovalPolicyChanges::ACTION_REVIEW_PERMISSIONS[ApprovalPolicySources::DIRECT_ACCESS]]);
        DB::table('role_approval_policies')->insert(['business_id' => $shop, 'operation' => ApprovalPolicySources::DIRECT_ACCESS,
            'stages' => json_encode([['reviewers' => [$local->id], 'required' => 1]], JSON_THROW_ON_ERROR)]);
        $path = '/api/v1/tenants/'.$tenant.'/organization-users/'.$target->code.'/business-access/'.$shop;
        $input = ['associated' => true, 'in_scope' => true, 'actions' => ['mapping.initiate'], 'reason' => 'Exact scoped review'];
        $id = $this->postJson($path, $input)->assertAccepted()->json('id');
        $this->actingAs($local)->postJson($path, $input)->assertForbidden();
        $this->getJson($path.'/approvals')->assertOk()->assertJsonPath('0.id', $id)->assertJsonPath('0.can_decide', true);
        $this->postJson('/api/v1/tenants/'.$tenant.'/businesses/'.$shop.'/access-delegations/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertForbidden();
        $this->postJson($path.'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('customer_permissions', ['user_id' => $target->id, 'business_id' => $shop, 'action' => 'mapping.initiate']);
    }

    public function test_parent_direct_permission_management_requires_explicit_child_authority_without_scope_widening(): void
    {
        [$organization, $manager, $tenant] = $this->context('Organization');
        $shop = $this->entity('Shop', $organization);
        $target = $this->user();
        DB::table('customer_accounts')->insert(['user_id' => $target->id, 'tenant_id' => $tenant, 'state' => 'Active']);
        foreach ([$manager, $target] as $user) {
            DB::table('customer_business_associations')->insert(['user_id' => $user->id, 'business_id' => $shop, 'active' => true]);
            DB::table('customer_business_scopes')->insert(['user_id' => $user->id, 'business_id' => $shop]);
        }
        DB::table('customer_permissions')->insert(['user_id' => $manager->id, 'business_id' => $organization, 'action' => EntityRoleAccess::MANAGE_DIRECT_PERMISSIONS]);
        $path = '/api/v1/tenants/'.$tenant.'/organization-users/'.$target->code.'/business-access/'.$shop;
        $input = ['associated' => true, 'in_scope' => true, 'actions' => ['mapping.initiate'], 'reason' => 'Scoped direct grant'];
        $this->actingAs($manager)->postJson($path, $input)->assertForbidden();
        DB::table('customer_permissions')->insert(['user_id' => $manager->id, 'business_id' => $organization, 'action' => EntityRoleAccess::MANAGE_CHILD_PERMISSIONS]);
        $this->postJson($path, $input)->assertOk();
        $choices = $this->getJson('/api/v1/authorization/access-action-targets/direct_access/'.$shop.'/permissions')->assertOk()
            ->assertJsonPath('scope_editable', false);
        $this->assertContains('mapping.initiate', $choices->json('data'));
        $this->assertDatabaseHas('customer_permissions', ['user_id' => $target->id, 'business_id' => $shop, 'action' => 'mapping.initiate']);
        $this->postJson($path, [...$input, 'in_scope' => false])->assertForbidden();
        DB::table('customer_business_scopes')->where(['user_id' => $manager->id, 'business_id' => $shop])->delete();
        $this->postJson($path, [...$input, 'actions' => []])->assertForbidden();
        $this->assertDatabaseHas('customer_permissions', ['user_id' => $target->id, 'business_id' => $shop, 'action' => 'mapping.initiate']);
    }

    public function test_direct_deny_requires_the_exact_account_context_even_without_scope(): void
    {
        [$business, $beneficiary] = $this->context('Shop');
        [, $foreign] = $this->context('Shop');
        $path = $this->url($business).'/denies';
        $body = ['action' => 'mapping.initiate', 'reason' => 'Protect account'];
        $this->postJson($path, [...$body, 'user_id' => $foreign->id])->assertForbidden();
        $this->assertDatabaseMissing('entity_permission_denies', ['business_id' => $business, 'user_id' => $foreign->id]);
        DB::table('customer_business_scopes')->where('user_id', $beneficiary->id)->delete();
        DB::table('customer_accounts')->where('user_id', $beneficiary->id)->update(['state' => 'Suspended']);
        $this->postJson($path, [...$body, 'user_id' => $beneficiary->id])->assertCreated();
        $this->assertDatabaseHas('entity_permission_denies', ['business_id' => $business, 'user_id' => $beneficiary->id]);
    }

    public function test_deny_candidate_discovery_requires_restriction_authority_not_clearance_authority(): void
    {
        [$business, $beneficiary, $tenant] = $this->context('Shop');
        $manager = $this->user();
        DB::table('customer_accounts')->insert(['user_id' => $manager->id, 'tenant_id' => $tenant, 'state' => 'Active']);
        foreach ([$business] as $entity) {
            DB::table('customer_business_associations')->insert(['user_id' => $manager->id, 'business_id' => $entity, 'active' => true]);
        }
        DB::table('customer_business_scopes')->insert(['user_id' => $manager->id, 'business_id' => $business]);
        $managerRole = $this->createRole($business, ['entity_roles.manage'], ['mapping.initiate']);
        $this->assign($business, $managerRole, $manager)->assertOk();
        $path = $this->url($business).'/denies/candidates?search=ER';
        $this->actingAs($manager)->getJson($path)->assertOk();
        $labels = collect($this->actingAs($manager)->getJson($path)->json('data'))->pluck('id');
        $this->assertContains($beneficiary->id, $labels);
        $this->assertNotContains($manager->id, $labels);
        [, $foreign] = $this->context('Shop');
        $allIds = collect($this->actingAs($manager)->getJson($this->url($business).'/denies/candidates')->json('data'))->pluck('id');
        $this->assertNotContains($foreign->id, $allIds);
        // Restriction authority alone must not reach the clearance-management candidate source:
        // the endpoint is not usable by this manager (forbidden or not enumerable).
        $clearance = $this->getJson($this->url($business).'/clearances/candidates?source=user');
        $this->assertContains($clearance->status(), [403, 404]);
        $this->actingAs($manager);
    }

    public function test_existing_nonassignable_permission_can_be_restored_by_configured_restriction_review(): void
    {
        [$business, $user] = $this->context('Shop');
        $role = $this->createRole($business, ['mapping.initiate']);
        $this->assign($business, $role, $user)->assertOk();
        DB::table('permission_definitions')->where('code', 'mapping.initiate')->update(['assignable' => false]);
        $deny = $this->postJson($this->url($business).'/denies', [
            'user_id' => $user->id, 'action' => 'mapping.initiate', 'reason' => 'Security review',
        ])->assertCreated()->json('id');
        $this->configureApproval($business, ApprovalPolicySources::DENY_REMOVE);
        $change = $this->deleteJson($this->url($business).'/denies/'.$deny, ['reason' => 'Review complete'])->assertAccepted()->json('id');
        $this->actingAs($this->reviewer)->postJson($this->url($business).'/restrictions/approvals/'.$change.'/decision', ['decision' => 'approve'])
            ->assertOk()->assertJsonPath('status', 'approved');
        $this->assertTrue(app(EntityRoleAccess::class)->allows($user->id, $business, 'mapping.initiate'));
        $this->assertDatabaseHas('organization_role_assignments', ['role_id' => $role, 'user_id' => $user->id]);
    }

    public function test_scope_manager_needs_live_association_not_only_stored_child_scope(): void
    {
        [$organization, $manager, $tenant] = $this->context('Organization');
        $shop = $this->entity('Shop', $organization);
        $target = $this->user();
        DB::table('customer_accounts')->insert(['user_id' => $target->id, 'tenant_id' => $tenant, 'state' => 'Active']);
        foreach ([$organization, $shop] as $business) {
            DB::table('customer_business_associations')->insert(['user_id' => $target->id, 'business_id' => $business, 'active' => true]);
        }
        DB::table('customer_business_scopes')->insert([
            ['user_id' => $manager->id, 'business_id' => $shop],
            ['user_id' => $target->id, 'business_id' => $organization],
        ]);
        DB::table('customer_permissions')->insert(['user_id' => $manager->id, 'business_id' => $organization, 'action' => 'authorization_scope.manage']);
        $path = '/api/v1/authorization/scopes/users/'.$target->code.'/changes';
        $proposal = ['selector' => 'selected', 'targets' => [$shop], 'exclusions' => [], 'kinds' => [], 'expected_version' => 0, 'reason' => 'Assign child scope'];
        $this->actingAs($manager)->postJson($path, $proposal)->assertForbidden();
        $this->assertDatabaseMissing('authorization_scope_profiles', ['user_id' => $target->id]);
        DB::table('customer_business_associations')->insert(['user_id' => $manager->id, 'business_id' => $shop, 'active' => true]);
        $this->postJson($path, $proposal)->assertOk()->assertJsonPath('status', 'executed');
    }

    public function test_parent_restriction_reviewer_requires_live_child_scope_and_exact_operation(): void
    {
        [$business, $beneficiary, $tenant] = $this->context('Shop');
        $parent = DB::table('business_identities')->where('id', $business)->value('parent_id');
        $reviewer = $this->user();
        DB::table('customer_accounts')->insert(['user_id' => $reviewer->id, 'tenant_id' => $tenant, 'state' => 'Active']);
        foreach ([$parent, $business] as $entity) {
            DB::table('customer_business_associations')->insert(['user_id' => $reviewer->id, 'business_id' => $entity, 'active' => true]);
            DB::table('customer_business_scopes')->insert(['user_id' => $reviewer->id, 'business_id' => $entity]);
        }
        DB::table('customer_permissions')->insert(['user_id' => $reviewer->id, 'business_id' => $parent,
            'action' => EntityRoleAccess::RESTRICTION_REVIEW_PERMISSIONS[ApprovalPolicySources::DENY_REMOVE]]);
        $access = app(EntityRoleAccess::class);
        $this->assertFalse($access->manages($reviewer->id, $business));
        $this->assertFalse($access->restrictionReviewAuthority($reviewer->id, $business, ApprovalPolicySources::DENY_EXPIRY));
        $deny = $this->postJson($this->url($business).'/denies', ['user_id' => $beneficiary->id, 'action' => 'mapping.initiate', 'reason' => 'Restrict'])->assertCreated()->json('id');
        $this->configureApproval($business, ApprovalPolicySources::DENY_REMOVE, [$reviewer->id]);
        $change = $this->deleteJson($this->url($business).'/denies/'.$deny, ['reason' => 'Review complete'])->assertAccepted()->json('id');
        $path = $this->url($business).'/restrictions/approvals';
        $this->actingAs($reviewer)->getJson($path)->assertOk()->assertJsonPath('data.0.can_decide', true);
        DB::table('customer_business_associations')->where(['user_id' => $reviewer->id, 'business_id' => $business])->update(['active' => false]);
        $this->postJson($path.'/'.$change.'/decision', ['decision' => 'approve'])->assertForbidden();
        $this->assertDatabaseHas('entity_permission_denies', ['id' => $deny]);
        DB::table('customer_business_associations')->where(['user_id' => $reviewer->id, 'business_id' => $business])->update(['active' => true]);
        $this->postJson($path.'/'.$change.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
    }

    private function grantPolicyManagement(): void
    {
        DB::table('portal_grants')->insert(['business_id' => $this->portal, 'user_id' => $this->owner->id, 'permission' => 'organization_roles.approval_policy']);
    }

    private function source(string $business, string $governor, string $source, string $reviewer, array $overrides = []): string
    {
        $id = (string) Str::uuid7();
        DB::table('approval_policy_sources')->insert(array_replace([
            'id' => $id, 'business_id' => $business, 'governing_business_id' => $governor,
            'operation' => 'assign', 'source' => $source,
            'stages' => json_encode([['reviewers' => [$reviewer], 'required' => 1]], JSON_THROW_ON_ERROR),
        ], $overrides));

        return $id;
    }

    private function configurePolicyReview(string $business, int $stageCount = 1, ?int $expiry = null): void
    {
        DB::table('role_approval_policies')->insert([
            'business_id' => $business, 'operation' => ApprovalPolicySources::POLICY_CHANGE,
            'expiry_minutes' => $expiry,
            'stages' => json_encode(array_fill(0, $stageCount, ['reviewers' => [$this->reviewer->id], 'required' => 1]), JSON_THROW_ON_ERROR),
        ]);
    }

    private function configureApproval(string $business, string $operation, ?array $reviewers = null): void
    {
        DB::table('role_approval_policies')->insert([
            'business_id' => $business, 'operation' => $operation,
            'stages' => json_encode([['reviewers' => $reviewers ?? [$this->reviewer->id], 'required' => 1]], JSON_THROW_ON_ERROR),
        ]);
    }

    private function createRole(string $business, array $actions, array $limits = []): string
    {
        return $this->postJson($this->url($business), ['name' => 'Manager', 'actions' => $actions, 'grant_actions' => $limits])->assertCreated()->json('id');
    }

    private function assign(string $business, string $role, User $user)
    {
        return $this->postJson($this->url($business).'/'.$role.'/assign', ['code' => $user->code, 'expected_version' => 1]);
    }

    private function url(string $business): string
    {
        return '/api/v1/entities/'.$business.'/roles';
    }

    private function entity(string $kind, ?string $parent = null): string
    {
        $id = (string) Str::uuid7();
        DB::table('business_identities')->insert(['id' => $id, 'kind' => $kind, 'professional_name' => $kind, 'parent_id' => $parent]);

        return $id;
    }

    private function user(): User
    {
        $id = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $id, 'code' => sprintf('ER%04d', ++$this->sequence), 'email' => 'user'.$this->sequence.'@test.invalid', 'password' => 'unused']);

        return User::findOrFail($id);
    }

    private function context(string $kind): array
    {
        $user = $this->user();
        if ($kind === 'Main Portal' || $kind === 'Sub-Portal') {
            $business = $kind === 'Main Portal' ? $this->portal : $this->entity($kind, $this->portal);
            if ($kind === 'Sub-Portal') {
                DB::table('provider_accounts')->insert(['user_id' => $user->id, 'provider_id' => $business, 'state' => 'Active']);
            }
            DB::table('entity_user_scopes')->insert(['user_id' => $user->id, 'business_id' => $business]);

            return [$business, $user, null];
        }
        $organization = $this->entity('Organization');
        $tenant = (string) Str::uuid7();
        DB::table('customer_tenants')->insert(['id' => $tenant, 'organization_id' => $organization, 'provider_id' => $this->portal]);
        $business = $kind === 'Organization' ? $organization : $this->entity($kind, $organization);
        DB::table('customer_accounts')->insert(['user_id' => $user->id, 'tenant_id' => $tenant, 'state' => 'Active']);
        DB::table('customer_business_associations')->insert(['user_id' => $user->id, 'business_id' => $business, 'active' => true]);
        DB::table('customer_business_scopes')->insert(['user_id' => $user->id, 'business_id' => $business]);

        return [$business, $user, $tenant];
    }
}
