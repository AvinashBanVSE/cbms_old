<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Approval\ApprovalPolicyChanges;
use App\Approval\BusinessClosureApproval;
use App\Domain\BusinessLifecycle;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class BusinessLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_cascade_restores_only_the_exact_changed_businesses_and_eligible_mappings(): void
    {
        $organization = $this->business('Organization');
        $other = $this->business('Organization');
        $shop = $this->business('Shop', $organization);
        $priorSuspended = $this->business('Shop', $organization, 'Suspended');
        $distributor = $this->business('Distributor', $other);
        $mapping = Str::uuid7()->toString();
        DB::table('distributor_shop_mappings')->insert(['id' => $mapping, 'shop_id' => $shop, 'distributor_id' => $distributor, 'state' => 'Active']);
        $path = "/api/v1/businesses/{$organization}/lifecycle";
        $this->getJson($path)->assertUnauthorized();
        $this->authenticate();
        $this->getJson($path)->assertOk()->assertJsonPath('state', 'Active');
        $this->postJson($path, $this->command('Closed', 0))->assertConflict();
        $suspend = $this->command('Suspended', 0);
        $result = $this->postJson($path, $suspend)->assertOk()->assertJsonPath('changed_businesses', 2)->assertJsonPath('changed_mappings', 1)->json();
        $this->postJson($path, $suspend)->assertExactJson($result);
        $this->postJson($path, [...$suspend, 'state' => 'Active'])->assertConflict();
        $this->postJson($path, [...$suspend, 'expected_version' => 1])->assertConflict();
        $this->postJson($path, [...$suspend, 'verification_confirmed' => true])->assertConflict();
        $this->assertDatabaseCount('business_lifecycle_operations', 1);
        $this->assertDatabaseHas('business_identities', ['id' => $distributor, 'operational_state' => 'Active']);
        $snapshot = json_decode(DB::table('business_lifecycle_operations')->value('snapshot'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Suspended', $snapshot['entities'][$priorSuspended]['before']);
        $this->assertNull($snapshot['entities'][$priorSuspended]['after']);
        $this->assertSame('Active', $snapshot['mappings'][$mapping]['before']);

        $this->postJson($path, $this->command('Active', 1))->assertOk()->assertJsonPath('restores_operation_id', $suspend['operation_id']);
        $this->assertDatabaseHas('business_identities', ['id' => $shop, 'operational_state' => 'Active']);
        $this->assertDatabaseHas('business_identities', ['id' => $priorSuspended, 'operational_state' => 'Suspended']);
        $this->assertDatabaseHas('distributor_shop_mappings', ['id' => $mapping, 'state' => 'Active']);

        $this->postJson($path, $this->command('Deactivated', 2))->assertOk()->assertJsonPath('changed_businesses', 3);
        $this->postJson("/api/v1/businesses/{$distributor}/lifecycle", $this->command('Suspended', 0))->assertOk();
        $this->postJson($path, $this->command('Active', 3))->assertOk()->assertJsonPath('changed_mappings', 0);
        $this->assertDatabaseHas('distributor_shop_mappings', ['id' => $mapping, 'state' => 'Deactivated']);
        $this->assertDatabaseHas('business_identities', ['id' => $priorSuspended, 'operational_state' => 'Suspended']);
        $this->assertDatabaseHas('portal_events', ['action' => 'business.lifecycle_changed', 'subject_id' => $organization]);
        $this->assertDatabaseHas('business_lifecycle_history', ['business_id' => $shop, 'operation_id' => $suspend['operation_id'], 'to_state' => 'Suspended']);
    }

    public function test_restoration_preserves_a_later_independent_child_transition(): void
    {
        $organization = $this->business('Organization');
        $shop = $this->business('Shop', $organization);
        $distributor = $this->business('Distributor', $organization);
        $this->authenticate();

        $organizationPath = "/api/v1/businesses/{$organization}/lifecycle";
        $suspend = $this->command('Suspended', 0);
        $this->postJson($organizationPath, $suspend)->assertOk()->assertJsonPath('changed_businesses', 3);
        $snapshot = DB::table('business_lifecycle_operations')->where('id', $suspend['operation_id'])->value('snapshot');

        $independent = $this->command('Deactivated', 1);
        $this->postJson("/api/v1/businesses/{$shop}/lifecycle", $independent)->assertOk()->assertJsonPath('state', 'Deactivated');
        $restore = $this->command('Active', 1);
        $this->postJson($organizationPath, $restore)->assertOk()
            ->assertJsonPath('restores_operation_id', $suspend['operation_id'])->assertJsonPath('changed_businesses', 2);
        $this->assertSame($snapshot, DB::table('business_lifecycle_operations')->where('id', $suspend['operation_id'])->value('snapshot'));
        $this->assertDatabaseHas('business_identities', [
            'id' => $shop, 'parent_id' => $organization, 'operational_state' => 'Deactivated',
            'lifecycle_version' => 2, 'lifecycle_operation_id' => $independent['operation_id'],
        ]);
        $this->assertDatabaseHas('business_identities', [
            'id' => $distributor, 'parent_id' => $organization, 'operational_state' => 'Active',
            'lifecycle_version' => 2, 'lifecycle_operation_id' => $restore['operation_id'],
        ]);
        $this->assertDatabaseMissing('business_lifecycle_history', ['business_id' => $shop, 'operation_id' => $restore['operation_id']]);
    }

    public function test_children_cannot_activate_under_an_inactive_organization_and_closure_is_terminal(): void
    {
        $organization = $this->business('Organization', state: 'Draft');
        $shop = $this->business('Shop', $organization, 'Draft');
        $this->authenticate();
        $child = "/api/v1/businesses/{$shop}/lifecycle";
        $parent = "/api/v1/businesses/{$organization}/lifecycle";
        $this->postJson($child, $this->command('Active', 0))->assertConflict();
        $this->postJson($parent, $this->command('Active', 0))->assertOk();
        $this->postJson($child, $this->command('Pending Verification', 0))->assertOk();
        $this->postJson($child, $this->command('Active', 1))->assertUnprocessable();
        $this->postJson($child, [...$this->command('Active', 1), 'verification_confirmed' => true])->assertOk();
        $this->postJson($child, $this->command('Closed', 2))->assertOk();
        $this->postJson($parent, $this->command('Closed', 1))->assertOk();
        $this->postJson($child, $this->command('Active', 3))->assertConflict();
        $this->postJson($parent, $this->command('Active', 2))->assertConflict();
        $this->getJson($parent)->assertJsonPath('allowed_transitions', []);
    }

    public function test_configured_closure_requires_an_independent_current_authorized_reviewer(): void
    {
        $business = $this->business('Organization');
        $other = $this->business('Organization');
        $this->authenticate();
        $requester = User::where('code', 'AA1932')->firstOrFail();
        $portal = DB::table('portal_installation')->value('portal_id');
        $reviewer = Str::uuid7()->toString();
        DB::table('users')->insert(['id' => $reviewer, 'code' => 'AA1933', 'email' => 'reviewer@example.test', 'password' => 'unused']);
        $permission = ['business_id' => $portal, 'user_id' => $reviewer, 'permission' => 'business_structure.lifecycle_review'];
        DB::table('portal_grants')->insert($permission);
        DB::table('entity_user_scopes')->insert(['user_id' => $reviewer, 'business_id' => $portal]);
        $path = "/api/v1/businesses/{$business}/lifecycle";
        $policy = ['stages' => [['reviewers' => ['AA1933'], 'required' => 1]], 'expiry_minutes' => 1, 'expected_version' => 0];
        $this->postJson($path.'/closure-policy', $policy)->assertForbidden();
        DB::table('portal_grants')->insert([
            'business_id' => $portal, 'user_id' => $requester->id, 'permission' => 'business_structure.closure_policy',
        ]);
        DB::table('entity_user_scopes')->insertOrIgnore(['user_id' => $requester->id, 'business_id' => $portal]);
        $this->postJson($path.'/closure-policy', [...$policy, 'stages' => [['reviewers' => ['AA9999'], 'required' => 1]]])->assertUnprocessable();
        $unverified = $this->business('Organization', null, 'Pending Verification');
        $activation = "/api/v1/businesses/{$unverified}/lifecycle";
        $this->postJson($activation.'/closure-policy', [...$policy, 'target_state' => 'Active'])->assertOk();
        $command = $this->command('Active', 0);
        $this->postJson($activation, $command)->assertUnprocessable();
        $this->assertDatabaseMissing('business_closure_approvals', ['id' => $command['operation_id']]);
        $this->postJson($activation, [...$command, 'verification_confirmed' => true])->assertAccepted();

        $second = Str::uuid7()->toString();
        DB::table('users')->insert(['id' => $second, 'code' => 'AA1938', 'email' => 'second-reviewer@example.test', 'password' => 'unused']);
        DB::table('portal_grants')->insert([...$permission, 'user_id' => $second]);
        DB::table('entity_user_scopes')->insert(['user_id' => $second, 'business_id' => $portal]);
        $this->postJson($path.'/closure-policy', [...$policy, 'stages' => [['reviewers' => ['AA1933'], 'required' => 2]]])->assertUnprocessable();
        $this->postJson($path.'/closure-policy', [
            ...$policy, 'stages' => [['reviewers' => ['AA1933', 'AA1938'], 'required' => 2]],
        ])->assertOk();
        $multiple = $this->command('Closed', 0);
        $this->postJson($path, $multiple)->assertAccepted();
        $multipleDecision = $path.'/closure-approvals/'.$multiple['operation_id'];
        $this->actingAs(User::findOrFail($reviewer));
        $this->postJson($multipleDecision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'pending');
        $this->getJson($path.'/closure-approvals')->assertOk()->assertJsonFragment(['id' => $multiple['operation_id'], 'can_decide' => false]);
        $this->postJson($multipleDecision, ['decision' => 'approve'])->assertConflict();
        DB::table('portal_grants')->where($permission)->delete();
        $this->actingAs(User::findOrFail($second));
        $this->postJson($multipleDecision, ['decision' => 'approve'])->assertConflict()->assertJsonPath('status', 'stale');
        $this->assertDatabaseHas('business_identities', ['id' => $business, 'operational_state' => 'Active']);
        DB::table('portal_grants')->insert($permission);
        $this->actingAs($requester);
        $this->postJson($multipleDecision, ['decision' => 'withdraw'])->assertConflict();
        $this->assertDatabaseHas('business_closure_approvals', ['id' => $multiple['operation_id'], 'status' => 'stale']);
        $this->postJson($path.'/closure-policy', [...$policy, 'expected_version' => 1, 'reason' => 'Reduce reviewer quorum', 'risk_confirmed' => true])->assertOk()->assertJsonPath('stage_count', 1);
        $this->actingAs($requester);
        $cancelled = $this->command('Closed', 0);
        $this->postJson($path, $cancelled)->assertAccepted();
        $this->postJson($path.'/closure-policy', [...$policy, 'expected_version' => 2])->assertOk();
        $this->assertDatabaseHas('business_closure_approvals', ['id' => $cancelled['operation_id'], 'status' => 'pending']);
        $this->postJson($path.'/closure-policy', [...$policy, 'cancel_pending' => true, 'risk_confirmed' => true, 'expected_version' => 2, 'reason' => 'Cancel pending transition'])
            ->assertExactJson(['stage_count' => 1, 'cancelled_requests' => 1]);
        $this->assertDatabaseHas('business_closure_approvals', ['id' => $cancelled['operation_id'], 'status' => 'cancelled']);
        $this->actingAs(User::findOrFail($reviewer));
        $this->postJson($path.'/closure-approvals/'.$cancelled['operation_id'], ['decision' => 'approve'])->assertConflict();
        $this->actingAs($requester);

        $withdrawn = $this->command('Closed', 0);
        $this->postJson($path, $withdrawn)->assertAccepted();
        $withdrawal = $path.'/closure-approvals/'.$withdrawn['operation_id'];
        $this->actingAs(User::findOrFail($reviewer));
        $this->postJson($withdrawal, ['decision' => 'withdraw'])->assertForbidden();
        $this->actingAs($requester);
        $this->postJson($withdrawal, ['decision' => 'withdraw'])->assertOk()->assertJsonPath('status', 'withdrawn');
        $this->actingAs(User::findOrFail($reviewer));
        $this->postJson($withdrawal, ['decision' => 'approve'])->assertConflict();
        $this->actingAs($requester);
        $this->assertDatabaseHas('business_identities', ['id' => $business, 'operational_state' => 'Active']);

        $this->freezeSecond();
        $first = $this->command('Closed', 0);
        $this->postJson($path, $first)->assertAccepted()->assertJsonPath('approval_id', $first['operation_id']);
        $this->postJson($path, $first)->assertAccepted()->assertJsonPath('approval_id', $first['operation_id']);
        $this->getJson($path.'/closure-approvals')->assertOk()->assertJsonPath('data.0.id', $first['operation_id'])
            ->assertJsonPath('data.0.can_decide', false);
        $observer = Str::uuid7()->toString();
        DB::table('users')->insert(['id' => $observer, 'code' => 'AA1934', 'email' => 'observer@example.test', 'password' => 'unused']);
        DB::table('portal_grants')->insert([...$permission, 'user_id' => $observer]);
        DB::table('entity_user_scopes')->insert(['user_id' => $observer, 'business_id' => $portal]);
        $this->actingAs(User::findOrFail($observer));
        $this->getJson($path.'/closure-approvals')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($requester);
        $decision = $path.'/closure-approvals/'.$first['operation_id'];
        $this->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        $this->actingAs(User::findOrFail($reviewer));
        $this->getJson($path.'/closure-approvals')->assertOk()->assertJsonPath('data.0.can_decide', true);
        $this->postJson(str_replace($business, $other, $decision), ['decision' => 'approve'])->assertNotFound();
        $this->travel(1)->minute();
        $this->postJson($decision, ['decision' => 'approve'])->assertConflict()->assertJsonPath('status', 'expired');

        $this->actingAs($requester);
        $this->postJson($path.'/closure-policy', [...$policy, 'target_state' => 'Suspended'])->assertOk();
        $suspension = $this->command('Suspended', 0);
        $this->postJson($path, $suspension)->assertAccepted();
        $this->getJson($path.'/closure-approvals')->assertOk()->assertJsonPath('data.0.target_state', 'Suspended');
        $this->actingAs(User::findOrFail($reviewer));
        $this->postJson($path.'/closure-approvals/'.$suspension['operation_id'], ['decision' => 'reject'])
            ->assertOk()->assertJsonPath('status', 'rejected');
        $this->assertDatabaseHas('business_identities', ['id' => $business, 'operational_state' => 'Active']);
        $this->actingAs($requester);
        $this->postJson($path.'/closure-policy', [...$policy, 'target_state' => 'Suspended', 'stages' => [], 'expected_version' => 1, 'reason' => 'Remove suspension review', 'risk_confirmed' => true])->assertOk();
        $this->actingAs($requester);
        $stale = $this->command('Closed', 0);
        $this->postJson($path, $stale)->assertAccepted();
        $this->postJson($path, $this->command('Suspended', 0))->assertOk();
        $this->actingAs(User::findOrFail($reviewer));
        $this->postJson($path.'/closure-approvals/'.$stale['operation_id'], ['decision' => 'approve'])
            ->assertConflict()->assertJsonPath('status', 'stale');

        $this->actingAs($requester);
        $fresh = $this->command('Closed', 1);
        $this->postJson($path, $fresh)->assertAccepted();
        $decision = $path.'/closure-approvals/'.$fresh['operation_id'];
        $this->actingAs(User::findOrFail($reviewer));
        DB::table('portal_grants')->where($permission)->delete();
        $this->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        $this->assertDatabaseHas('business_identities', ['id' => $business, 'operational_state' => 'Suspended']);
        DB::table('portal_grants')->insert($permission);
        $this->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved')->assertJsonPath('state', 'Closed');
        $this->postJson($decision, ['decision' => 'approve'])->assertConflict();
        $this->actingAs($requester);
        $this->postJson($path, $fresh)->assertOk()->assertJsonPath('state', 'Closed');
        $this->assertDatabaseHas('portal_events', [
            'action' => 'business.closure_approval_finished', 'subject_id' => $fresh['operation_id'], 'actor_id' => $reviewer,
        ]);
    }

    public function test_lifecycle_policy_version_changes_invalidate_pending_requests_even_after_reverting(): void
    {
        $business = $this->business('Organization');
        $this->authenticate();
        $requester = User::where('code', 'AA1932')->firstOrFail();
        $portal = DB::table('portal_installation')->value('portal_id');
        $reviewer = Str::uuid7()->toString();
        DB::table('users')->insert(['id' => $reviewer, 'code' => 'AA1933', 'email' => 'reviewer@example.test', 'password' => 'unused']);
        DB::table('portal_grants')->insert([
            ['business_id' => $portal, 'user_id' => $requester->id, 'permission' => 'business_structure.closure_policy'],
            ['business_id' => $portal, 'user_id' => $reviewer, 'permission' => 'business_structure.lifecycle_review'],
        ]);
        DB::table('entity_user_scopes')->insert(['user_id' => $reviewer, 'business_id' => $portal]);
        $path = "/api/v1/businesses/{$business}/lifecycle";
        foreach (['Closed', 'Suspended'] as $state) {
            $policy = ['target_state' => $state, 'stages' => [['reviewers' => ['AA1933'], 'required' => 1]], 'expiry_minutes' => 10, 'expected_version' => 0];
            $this->actingAs($requester);
            $this->postJson($path.'/closure-policy', $policy)->assertOk();
            $command = $this->command($state, 0);
            $this->postJson($path, $command)->assertAccepted();
            $this->postJson($path.'/closure-policy', [...$policy, 'expected_version' => 1])->assertOk();
            $this->postJson($path, $command)->assertAccepted();
            $this->postJson($path.'/closure-policy', [...$policy, 'expiry_minutes' => 5, 'expected_version' => 1])->assertOk();
            $this->postJson($path.'/closure-policy', [...$policy, 'expected_version' => 2, 'reason' => 'Restore previous expiry', 'risk_confirmed' => true])->assertOk();
            $this->actingAs($requester);
            $this->postJson($path, $command)->assertConflict();
            $this->actingAs(User::findOrFail($reviewer));
            $this->postJson($path.'/closure-approvals/'.$command['operation_id'], ['decision' => 'approve'])
                ->assertConflict()->assertJsonPath('status', 'stale');
            $this->assertDatabaseMissing('business_lifecycle_operations', ['id' => $command['operation_id']]);
        }
        $this->assertDatabaseHas('business_identities', ['id' => $business, 'operational_state' => 'Active']);
    }

    public function test_malformed_lifecycle_policy_is_not_an_empty_approval_policy(): void
    {
        $business = $this->business('Organization');
        $this->authenticate();
        DB::table('business_transition_policies')->insert([
            'business_id' => $business, 'target_state' => 'Closed', 'stages' => '{}',
        ]);
        $command = $this->command('Closed', 0);
        $this->postJson("/api/v1/businesses/{$business}/lifecycle", $command)->assertUnprocessable();
        $this->assertDatabaseMissing('business_lifecycle_operations', ['id' => $command['operation_id']]);
        $this->assertDatabaseHas('business_identities', ['id' => $business, 'operational_state' => 'Active']);
    }

    public function test_lifecycle_reviewers_are_frozen_after_independent_eligibility_filtering(): void
    {
        $business = $this->business('Organization');
        $this->authenticate();
        $requester = User::where('code', 'AA1932')->firstOrFail();
        $portal = DB::table('portal_installation')->value('portal_id');
        $reviewer = Str::uuid7()->toString();
        DB::table('users')->insert(['id' => $reviewer, 'code' => 'AA1933', 'email' => 'reviewer@example.test', 'password' => 'unused']);
        DB::table('portal_grants')->insert([
            ['business_id' => $portal, 'user_id' => $requester->id, 'permission' => 'business_structure.closure_policy'],
            ['business_id' => $portal, 'user_id' => $reviewer, 'permission' => 'business_structure.lifecycle_review'],
        ]);
        DB::table('entity_user_scopes')->insert(['user_id' => $reviewer, 'business_id' => $portal]);
        $path = "/api/v1/businesses/{$business}/lifecycle";
        DB::table('portal_grants')->insert(['business_id' => $portal, 'user_id' => $requester->id, 'permission' => 'business_structure.lifecycle_review']);
        $policy = ['stages' => [['reviewers' => ['AA1932', 'AA1933'], 'required' => 2]], 'expected_version' => 0];
        $this->postJson($path.'/closure-policy', $policy)->assertOk();
        $this->postJson($path, $this->command('Closed', 0))->assertUnprocessable();
        // The separately configured management quorum, not the action policy, prevents self-approval.
        $this->policyReview($business, [$requester->id, $reviewer], 2);
        $this->postJson($path.'/closure-policy', [...$policy, 'stages' => [['reviewers' => ['AA1932', 'AA1933'], 'required' => 1]], 'expected_version' => 1, 'reason' => 'Lower quorum', 'risk_confirmed' => true])->assertUnprocessable();
        // A different authorized manager who is not in the old reviewer pool may request it.
        $manager = Str::uuid7()->toString();
        DB::table('users')->insert(['id' => $manager, 'code' => 'AA1934', 'email' => 'manager@example.test', 'password' => 'unused']);
        DB::table('portal_grants')->insert(['business_id' => $portal, 'user_id' => $manager, 'permission' => 'business_structure.closure_policy']);
        DB::table('entity_user_scopes')->insert(['user_id' => $manager, 'business_id' => $portal]);
        $this->actingAs(User::findOrFail($manager));
        $change = $this->postJson($path.'/closure-policy', [...$policy, 'stages' => [['reviewers' => ['AA1932', 'AA1933'], 'required' => 1]], 'expected_version' => 1, 'reason' => 'Lower quorum', 'risk_confirmed' => true])->assertAccepted()->json('approval_id');
        $this->getJson($path.'/closure-approvals')->assertOk()->assertJsonPath('data.0.id', $change)->assertJsonPath('data.0.can_decide', false);
        $this->actingAs($requester);
        $this->postJson($path.'/closure-approvals/'.$change, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'pending');
        $this->actingAs(User::findOrFail($reviewer));
        $this->postJson($path.'/closure-approvals/'.$change, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->actingAs($requester);
        $command = $this->command('Closed', 0);
        $this->postJson($path, $command)->assertAccepted();
        $request = DB::table('business_closure_approvals')->where('id', $command['operation_id'])->first();
        $this->assertSame([$reviewer], json_decode($request->stages, true, flags: JSON_THROW_ON_ERROR)[0]['reviewers']);
        // A mismatched captured policy version cannot authorize execution.
        DB::table('business_closure_approvals')->where('id', $command['operation_id'])->update(['policy_version' => 0]);
        $this->actingAs(User::findOrFail($reviewer));
        $this->postJson($path.'/closure-approvals/'.$command['operation_id'], ['decision' => 'approve'])
            ->assertConflict()->assertJsonPath('status', 'stale');
        $this->assertDatabaseMissing('business_lifecycle_operations', ['id' => $command['operation_id']]);
    }

    public function test_lifecycle_policy_weakening_uses_configured_management_quorum_and_never_executes_a_transition(): void
    {
        $business = $this->business('Organization');
        $other = $this->business('Organization');
        $this->authenticate();
        $requester = User::where('code', 'AA1932')->firstOrFail();
        $portal = DB::table('portal_installation')->value('portal_id');
        DB::table('portal_grants')->insert(['business_id' => $portal, 'user_id' => $requester->id, 'permission' => 'business_structure.closure_policy']);
        $reviewers = [];
        foreach (['AA1933', 'AA1934', 'AA1935'] as $code) {
            $id = Str::uuid7()->toString();
            DB::table('users')->insert(['id' => $id, 'code' => $code, 'email' => $code.'@example.test', 'password' => 'unused']);
            DB::table('portal_grants')->insert(['business_id' => $portal, 'user_id' => $id, 'permission' => 'business_structure.lifecycle_review']);
            DB::table('entity_user_scopes')->insert(['user_id' => $id, 'business_id' => $portal]);
            $reviewers[] = User::findOrFail($id);
        }
        $path = "/api/v1/businesses/{$business}/lifecycle";
        $this->postJson($path.'/closure-policy', ['stages' => [['reviewers' => ['AA1933', 'AA1934'], 'required' => 2]], 'expected_version' => 0])->assertOk();
        $this->getJson($path.'/closure-policy')->assertOk()->assertJsonPath('version', 1)->assertJsonPath('stages.0.required', 2);
        $proposal = ['stages' => [['reviewers' => ['AA1935'], 'required' => 1]], 'expected_version' => 1, 'reason' => 'Replace reviewers', 'cancel_pending' => true, 'risk_confirmed' => true];
        $this->postJson($path.'/closure-policy', ['stages' => []])->assertUnprocessable();
        $this->postJson($path.'/closure-policy', ['stages' => [], 'expected_version' => 1, 'reason' => 'Remove approval'])->assertUnprocessable();
        $this->postJson($path.'/closure-policy', [...$proposal, 'expected_version' => 0])->assertConflict();
        $command = $this->command('Closed', 0);
        $this->postJson($path, $command)->assertAccepted();
        $this->policyReview($business, [$reviewers[0]->id, $reviewers[1]->id], 2);
        $change = $this->postJson($path.'/closure-policy', $proposal)->assertAccepted()->json('approval_id');
        $this->postJson($path.'/closure-policy', $proposal)->assertConflict();
        $this->postJson($path.'/closure-approvals/'.$change, ['decision' => 'approve'])->assertForbidden();
        $this->postJson($path, [...$command, 'operation_id' => $change])->assertConflict();
        $this->assertDatabaseHas('business_transition_policies', ['business_id' => $business, 'target_state' => 'Closed', 'version' => 1]);
        $this->assertSame(2, json_decode(DB::table('business_transition_policies')->where(['business_id' => $business, 'target_state' => 'Closed'])->value('stages'), true, flags: JSON_THROW_ON_ERROR)[0]['required']);
        $this->assertDatabaseHas('business_closure_approvals', ['id' => $command['operation_id'], 'status' => 'pending']);
        $this->actingAs($reviewers[2]);
        $this->postJson($path.'/closure-approvals/'.$change, ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($reviewers[0]);
        $this->getJson($path.'/closure-approvals')->assertOk()->assertJsonFragment(['request_kind' => 'policy_change', 'proposed_policy' => ['stages' => [['reviewers' => [$reviewers[2]->id], 'reviewer_roles' => [], 'required' => 1]], 'expiry' => null]]);
        $this->postJson(str_replace($business, $other, $path).'/closure-approvals/'.$change, ['decision' => 'approve'])->assertNotFound();
        $this->postJson($path.'/closure-approvals/'.$change, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'pending');
        $this->postJson($path.'/closure-approvals/'.$change, ['decision' => 'approve'])->assertConflict();
        $this->actingAs($reviewers[1]);
        $this->postJson($path.'/closure-approvals/'.$change, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->postJson($path.'/closure-approvals/'.$change, ['decision' => 'approve'])->assertConflict();
        $this->assertDatabaseHas('business_transition_policies', ['business_id' => $business, 'target_state' => 'Closed', 'version' => 2]);
        $this->assertSame(1, json_decode(DB::table('business_transition_policies')->where(['business_id' => $business, 'target_state' => 'Closed'])->value('stages'), true, flags: JSON_THROW_ON_ERROR)[0]['required']);
        $this->assertDatabaseHas('business_closure_approvals', ['id' => $command['operation_id'], 'status' => 'cancelled']);
        $this->assertDatabaseCount('business_lifecycle_operations', 0);
        $this->assertDatabaseHas('business_identities', ['id' => $business, 'operational_state' => 'Active']);
    }

    public function test_lifecycle_policy_change_cannot_reuse_a_revoked_recorded_vote(): void
    {
        $business = $this->business('Organization');
        $this->authenticate();
        $requester = User::where('code', 'AA1932')->firstOrFail();
        $portal = DB::table('portal_installation')->value('portal_id');
        DB::table('portal_grants')->insert(['business_id' => $portal, 'user_id' => $requester->id, 'permission' => 'business_structure.closure_policy']);
        $reviewers = [];
        foreach (['AA1933', 'AA1934', 'AA1935'] as $code) {
            $id = Str::uuid7()->toString();
            DB::table('users')->insert(['id' => $id, 'code' => $code, 'email' => $code.'@example.test', 'password' => 'unused']);
            DB::table('portal_grants')->insert(['business_id' => $portal, 'user_id' => $id, 'permission' => 'business_structure.lifecycle_review']);
            DB::table('entity_user_scopes')->insert(['user_id' => $id, 'business_id' => $portal]);
            $reviewers[] = User::findOrFail($id);
        }
        $path = "/api/v1/businesses/{$business}/lifecycle";
        $this->postJson($path.'/closure-policy', ['stages' => [['reviewers' => ['AA1933', 'AA1934', 'AA1935'], 'required' => 2]], 'expected_version' => 0])->assertOk();
        $this->policyReview($business, array_map(fn (User $reviewer): string => $reviewer->id, $reviewers), 2);
        $change = $this->postJson($path.'/closure-policy', ['stages' => [['reviewers' => ['AA1935'], 'required' => 1]], 'expected_version' => 1, 'reason' => 'Replace reviewers', 'risk_confirmed' => true])->assertAccepted()->json('approval_id');
        $decision = $path.'/closure-approvals/'.$change;
        $this->actingAs($reviewers[0])->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'pending');
        $grant = ['business_id' => $portal, 'user_id' => $reviewers[0]->id, 'permission' => ApprovalPolicyChanges::REVIEW_POLICY];
        DB::table('portal_grants')->where($grant)->delete();
        $this->actingAs($reviewers[1])->postJson($decision, ['decision' => 'approve'])->assertConflict()->assertJsonPath('status', 'invalidated');
        DB::table('portal_grants')->insert($grant);
        $this->actingAs($reviewers[2])->postJson($decision, ['decision' => 'approve'])->assertConflict();
        $this->assertDatabaseHas('business_transition_policies', ['business_id' => $business, 'target_state' => 'Closed', 'version' => 1]);
        $this->assertSame(2, json_decode(DB::table('business_transition_policies')->where(['business_id' => $business, 'target_state' => 'Closed'])->value('stages'), true, flags: JSON_THROW_ON_ERROR)[0]['required']);
        $this->assertDatabaseHas('approval_policy_changes', ['id' => $change, 'status' => 'invalidated']);
        $this->assertDatabaseCount('business_lifecycle_operations', 0);
    }

    public function test_lifecycle_policy_change_revalidates_version_requester_and_proposed_reviewers(): void
    {
        $business = $this->business('Organization');
        $this->authenticate();
        $requester = User::where('code', 'AA1932')->firstOrFail();
        $portal = DB::table('portal_installation')->value('portal_id');
        $manager = ['business_id' => $portal, 'user_id' => $requester->id, 'permission' => 'business_structure.closure_policy'];
        DB::table('portal_grants')->insert($manager);
        $reviewer = Str::uuid7()->toString();
        $replacement = Str::uuid7()->toString();
        foreach ([$reviewer => 'AA1933', $replacement => 'AA1934'] as $id => $code) {
            DB::table('users')->insert(['id' => $id, 'code' => $code, 'email' => $code.'@example.test', 'password' => 'unused']);
            DB::table('portal_grants')->insert(['business_id' => $portal, 'user_id' => $id, 'permission' => 'business_structure.lifecycle_review']);
            DB::table('entity_user_scopes')->insert(['user_id' => $id, 'business_id' => $portal]);
        }
        $path = "/api/v1/businesses/{$business}/lifecycle";
        $policy = ['target_state' => 'Suspended', 'stages' => [['reviewers' => ['AA1933'], 'required' => 1]], 'expiry_minutes' => 10, 'expected_version' => 0];
        $this->postJson($path.'/closure-policy', $policy)->assertOk();
        $this->policyReview($business, [$reviewer], 1);
        $proposal = [...$policy, 'stages' => [['reviewers' => ['AA1934'], 'required' => 1]], 'expected_version' => 1, 'reason' => 'Replace reviewer', 'risk_confirmed' => true];
        $change = $this->postJson($path.'/closure-policy', $proposal)->assertAccepted()->json('approval_id');
        DB::table('business_transition_policies')->where(['business_id' => $business, 'target_state' => 'Suspended'])->update(['expiry_minutes' => 5, 'version' => 2]);
        $this->actingAs(User::findOrFail($reviewer));
        $this->postJson($path.'/closure-approvals/'.$change, ['decision' => 'approve'])->assertConflict()->assertJsonPath('status', 'invalidated');
        $this->actingAs($requester);
        $proposal['expected_version'] = 2;
        $change = $this->postJson($path.'/closure-policy', $proposal)->assertAccepted()->json('approval_id');
        DB::table('portal_grants')->where($manager)->delete();
        $this->actingAs(User::findOrFail($reviewer));
        $this->postJson($path.'/closure-approvals/'.$change, ['decision' => 'approve'])->assertConflict()->assertJsonPath('status', 'invalidated');
        DB::table('portal_grants')->insert($manager);
        $this->actingAs($requester);
        $change = $this->postJson($path.'/closure-policy', $proposal)->assertAccepted()->json('approval_id');
        DB::table('portal_grants')->where(['business_id' => $portal, 'user_id' => $replacement, 'permission' => 'business_structure.lifecycle_review'])->delete();
        $this->actingAs(User::findOrFail($reviewer));
        $this->postJson($path.'/closure-approvals/'.$change, ['decision' => 'approve'])->assertConflict()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseHas('business_transition_policies', ['business_id' => $business, 'target_state' => 'Suspended', 'version' => 2]);
        $this->assertDatabaseCount('business_lifecycle_operations', 0);
    }

    public function test_rejected_withdrawn_or_expired_lifecycle_policy_changes_never_apply(): void
    {
        $business = $this->business('Organization');
        $this->authenticate();
        $requester = User::where('code', 'AA1932')->firstOrFail();
        $portal = DB::table('portal_installation')->value('portal_id');
        $reviewer = Str::uuid7()->toString();
        DB::table('users')->insert(['id' => $reviewer, 'code' => 'AA1933', 'email' => 'reviewer@example.test', 'password' => 'unused']);
        DB::table('portal_grants')->insert([
            ['business_id' => $portal, 'user_id' => $requester->id, 'permission' => 'business_structure.closure_policy'],
            ['business_id' => $portal, 'user_id' => $reviewer, 'permission' => 'business_structure.lifecycle_review'],
        ]);
        DB::table('entity_user_scopes')->insert(['user_id' => $reviewer, 'business_id' => $portal]);
        $path = "/api/v1/businesses/{$business}/lifecycle";
        $this->postJson($path.'/closure-policy', ['stages' => [['reviewers' => ['AA1933'], 'required' => 1]], 'expiry_minutes' => 1, 'expected_version' => 0])->assertOk();
        $this->policyReview($business, [$reviewer], 1, 1);
        $proposal = ['stages' => [], 'expected_version' => 1, 'reason' => 'Remove approval', 'risk_confirmed' => true];
        $this->freezeSecond();
        foreach (['reject' => 'rejected', 'withdraw' => 'withdrawn', 'approve' => 'expired'] as $decision => $status) {
            $this->actingAs($requester);
            $change = $this->postJson($path.'/closure-policy', $proposal)->assertAccepted()->json('approval_id');
            if ($decision !== 'withdraw') {
                $this->actingAs(User::findOrFail($reviewer));
            }
            if ($status === 'expired') {
                $this->travel(1)->minute();
            }
            $this->postJson($path.'/closure-approvals/'.$change, ['decision' => $decision])
                ->assertStatus($status === 'expired' ? 409 : 200)->assertJsonPath('status', $status);
            $this->assertDatabaseHas('business_transition_policies', ['business_id' => $business, 'target_state' => 'Closed', 'version' => 1]);
            $this->assertSame(1, json_decode(DB::table('business_transition_policies')->where(['business_id' => $business, 'target_state' => 'Closed'])->value('stages'), true, flags: JSON_THROW_ON_ERROR)[0]['required']);
            $this->assertDatabaseCount('business_lifecycle_operations', 0);
        }
        $this->actingAs($requester);
        $this->postJson($path, $this->command('Closed', 0))->assertAccepted();
    }

    public function test_lifecycle_requests_bind_payload_expiry_and_policy_context(): void
    {
        $business = $this->business('Organization');
        $this->authenticate();
        $requester = User::where('code', 'AA1932')->firstOrFail();
        $portal = DB::table('portal_installation')->value('portal_id');
        $reviewer = Str::uuid7()->toString();
        DB::table('users')->insert(['id' => $reviewer, 'code' => 'AA1933', 'email' => 'reviewer@example.test', 'password' => 'unused']);
        DB::table('portal_grants')->insert([
            ['business_id' => $portal, 'user_id' => $requester->id, 'permission' => 'business_structure.closure_policy'],
            ['business_id' => $portal, 'user_id' => $reviewer, 'permission' => 'business_structure.lifecycle_review'],
        ]);
        DB::table('entity_user_scopes')->insert(['user_id' => $reviewer, 'business_id' => $portal]);
        $path = "/api/v1/businesses/{$business}/lifecycle";
        $this->postJson($path.'/closure-policy', ['stages' => [['reviewers' => ['AA1933'], 'required' => 1]], 'expiry_minutes' => 10, 'expected_version' => 0])->assertOk();
        foreach (['command', 'expires_at', 'fingerprint', 'catalogue'] as $field) {
            $this->actingAs($requester);
            $command = $this->command('Closed', 0);
            $this->postJson($path, $command)->assertAccepted();
            $request = DB::table('business_closure_approvals')->where('id', $command['operation_id']);
            if ($field === 'catalogue') {
                DB::table('permission_definitions')->where('code', 'business_structure.lifecycle')->increment('version');
            } else {
                $request->update(match ($field) {
                    'command' => ['command' => json_encode([...$command, 'reason' => 'Modified reason'], JSON_THROW_ON_ERROR)],
                    'expires_at' => ['expires_at' => now()->addMinutes(60)],
                    'fingerprint' => ['fingerprint' => str_repeat('0', 64)],
                });
            }
            $this->actingAs(User::findOrFail($reviewer))->postJson($path.'/closure-approvals/'.$command['operation_id'], ['decision' => 'approve'])
                ->assertConflict()->assertJsonPath('status', 'stale');
            $this->assertDatabaseMissing('business_lifecycle_operations', ['id' => $command['operation_id']]);
        }
        $this->actingAs($requester);
        $this->policyReview($business, [$reviewer], 1);
        $proposal = ['stages' => [], 'expected_version' => 1, 'reason' => 'Remove closure review', 'risk_confirmed' => true];
        $change = $this->postJson($path.'/closure-policy', $proposal)->assertAccepted()->json('approval_id');
        $request = DB::table('approval_policy_changes')->where('id', $change);
        $payload = json_decode($request->value('payload'), true, flags: JSON_THROW_ON_ERROR);
        $payload['plan']['input']['reason'] = 'Tampered reason';
        $request->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);
        $this->actingAs(User::findOrFail($reviewer))->postJson($path.'/closure-approvals/'.$change, ['decision' => 'approve'])
            ->assertConflict()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseHas('business_transition_policies', ['business_id' => $business, 'target_state' => 'Closed', 'version' => 1]);
        $this->assertDatabaseHas('business_identities', ['id' => $business, 'operational_state' => 'Active']);
    }

    public function test_approved_lifecycle_status_without_committed_execution_cannot_replay(): void
    {
        $business = $this->business('Organization');
        $this->authenticate();
        $requester = User::where('code', 'AA1932')->firstOrFail();
        $portal = DB::table('portal_installation')->value('portal_id');
        $reviewer = Str::uuid7()->toString();
        DB::table('users')->insert(['id' => $reviewer, 'code' => 'AA1933', 'email' => 'reviewer@example.test', 'password' => 'unused']);
        DB::table('portal_grants')->insert([
            ['business_id' => $portal, 'user_id' => $requester->id, 'permission' => 'business_structure.closure_policy'],
            ['business_id' => $portal, 'user_id' => $reviewer, 'permission' => 'business_structure.lifecycle_review'],
        ]);
        DB::table('entity_user_scopes')->insert(['user_id' => $reviewer, 'business_id' => $portal]);
        $path = "/api/v1/businesses/{$business}/lifecycle";
        $this->postJson($path.'/closure-policy', ['stages' => [['reviewers' => ['AA1933'], 'required' => 1]], 'expected_version' => 0])->assertOk();
        $command = $this->command('Closed', 0);
        $this->postJson($path, $command)->assertAccepted();
        DB::table('business_closure_approvals')->where('id', $command['operation_id'])->update(['status' => 'approved']);
        $this->postJson($path, $command)->assertConflict();
        $this->assertDatabaseMissing('business_lifecycle_operations', ['id' => $command['operation_id']]);
        $this->assertDatabaseHas('business_identities', ['id' => $business, 'operational_state' => 'Active']);
    }

    public function test_direct_lifecycle_writer_requires_live_authority_and_completed_configured_approval(): void
    {
        $business = $this->business('Organization');
        $this->authenticate();
        $requester = User::where('code', 'AA1932')->firstOrFail();
        $portal = DB::table('portal_installation')->value('portal_id');
        $reviewer = Str::uuid7()->toString();
        DB::table('users')->insert(['id' => $reviewer, 'code' => 'AA1933', 'email' => 'reviewer@example.test', 'password' => 'unused']);
        DB::table('portal_grants')->insert([
            ['business_id' => $portal, 'user_id' => $requester->id, 'permission' => 'business_structure.closure_policy'],
            ['business_id' => $portal, 'user_id' => $reviewer, 'permission' => 'business_structure.lifecycle_review'],
        ]);
        DB::table('entity_user_scopes')->insert(['user_id' => $reviewer, 'business_id' => $portal]);
        $path = "/api/v1/businesses/{$business}/lifecycle";
        $command = $this->command('Closed', 0);
        $writer = app(BusinessLifecycle::class);
        $assertBlocked = function (string $actor, int $status) use ($writer, $business, $command): void {
            try {
                $writer->transition($business, $actor, $command);
                $this->fail('A direct lifecycle writer bypassed execution governance.');
            } catch (HttpExceptionInterface $exception) {
                $this->assertSame($status, $exception->getStatusCode());
            }
            $this->assertDatabaseMissing('business_lifecycle_operations', ['id' => $command['operation_id']]);
            $this->assertDatabaseHas('business_identities', ['id' => $business, 'operational_state' => 'Active']);
        };
        $assertBlocked(Str::uuid7()->toString(), 403);
        $this->postJson($path.'/closure-policy', ['stages' => [['reviewers' => ['AA1933'], 'required' => 1]], 'expected_version' => 0])->assertOk();
        $assertBlocked($requester->id, 422);
        $this->postJson($path, $command)->assertAccepted();
        $assertBlocked($requester->id, 409);
        $this->actingAs(User::findOrFail($reviewer))->postJson($path.'/closure-approvals/'.$command['operation_id'], ['decision' => 'approve'])->assertOk();
        $this->assertDatabaseHas('business_identities', ['id' => $business, 'operational_state' => 'Closed']);
        $this->assertSame('Closed', $writer->transition($business, $requester->id, $command)['state']);
        $this->assertDatabaseCount('business_lifecycle_operations', 1);
    }

    public function test_initial_and_shorter_lifecycle_policy_changes_follow_separate_sequential_management_approval(): void
    {
        $business = $this->business('Organization');
        $unrelated = $this->business('Organization');
        $this->authenticate();
        $requester = User::where('code', 'AA1932')->firstOrFail();
        $portal = DB::table('portal_installation')->value('portal_id');
        DB::table('portal_grants')->insert(['business_id' => $portal, 'user_id' => $requester->id, 'permission' => 'business_structure.closure_policy']);
        $reviewers = [];
        foreach (['AA1933', 'AA1934', 'AA1935'] as $code) {
            $id = (string) Str::uuid7();
            DB::table('users')->insert(['id' => $id, 'code' => $code, 'email' => $code.'@example.test', 'password' => 'unused']);
            DB::table('entity_user_scopes')->insert(['user_id' => $id, 'business_id' => $portal]);
            $reviewers[] = $id;
        }
        [$transitionReviewer, $first, $second] = $reviewers;
        DB::table('portal_grants')->insert(['business_id' => $portal, 'user_id' => $transitionReviewer, 'permission' => 'business_structure.lifecycle_review']);
        $this->policyReview($business, [$first, $second], 1);
        DB::table('role_approval_policies')->where(['business_id' => $business, 'operation' => 'approval_policy_change'])
            ->update(['stages' => json_encode([['reviewers' => [$first], 'required' => 1], ['reviewers' => [$second], 'required' => 1]], JSON_THROW_ON_ERROR)]);
        $path = "/api/v1/businesses/{$business}/lifecycle";
        $proposal = ['stages' => [['reviewers' => ['AA1933'], 'required' => 1]], 'expiry_minutes' => 10, 'expected_version' => 0];
        $change = $this->postJson($path.'/closure-policy', $proposal)->assertAccepted()->json('approval_id');
        $this->assertDatabaseMissing('business_transition_policies', ['business_id' => $business, 'target_state' => 'Closed']);
        $this->assertDatabaseHas('approval_policy_changes', ['id' => $change, 'operation' => 'lifecycle_policy_change', 'status' => 'pending']);
        $this->assertDatabaseMissing('business_closure_approvals', ['id' => $change]);
        // A manager cannot bypass the configured approval by calling the policy writer directly.
        try {
            DB::transaction(function () use ($business, $requester, $proposal): void {
                $writer = app(BusinessClosureApproval::class);
                $writer->executePolicy($requester->id, $writer->policyPlan($business, $requester->id, $proposal), null);
            });
            $this->fail('A direct policy writer bypassed the management approval.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }
        $this->postJson($path, [...$this->command('Closed', 0), 'operation_id' => $change])->assertConflict();
        $decision = $path.'/closure-approvals/'.$change;
        $this->actingAs(User::findOrFail($transitionReviewer))->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        $this->actingAs(User::findOrFail($second))->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        $this->actingAs(User::findOrFail($first));
        $this->getJson('/api/v1/authorization/lifecycle-targets')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $business)
            ->assertJsonPath('data.0.can_execute', false)->assertJsonPath('data.0.can_configure_closure', false);
        $this->getJson($path.'/closure-approvals')->assertOk()->assertJsonPath('data.0.can_decide', true);
        $this->postJson($path, $this->command('Closed', 0))->assertForbidden();
        $this->postJson(str_replace($business, $unrelated, $decision), ['decision' => 'approve'])->assertNotFound();
        $this->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'pending');
        $this->assertDatabaseMissing('business_transition_policies', ['business_id' => $business, 'target_state' => 'Closed']);
        $this->actingAs(User::findOrFail($second))->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('business_transition_policies', ['business_id' => $business, 'target_state' => 'Closed', 'version' => 1, 'expiry_minutes' => 10]);
        $this->actingAs($requester);
        $shorter = $this->postJson($path.'/closure-policy', [...$proposal, 'expected_version' => 1, 'expiry_minutes' => 5])->assertAccepted()->json('approval_id');
        $this->actingAs(User::findOrFail($first))->postJson($path.'/closure-approvals/'.$shorter, ['decision' => 'reject'])->assertOk()->assertJsonPath('status', 'rejected');
        $this->assertDatabaseHas('business_transition_policies', ['business_id' => $business, 'target_state' => 'Closed', 'version' => 1, 'expiry_minutes' => 10]);
        $this->assertDatabaseCount('business_lifecycle_operations', 0);
    }

    public function test_transition_stages_use_distinct_role_members_and_require_every_current_quorum(): void
    {
        $business = $this->business('Organization');
        $this->authenticate();
        $requester = User::where('code', 'AA1932')->firstOrFail();
        $portal = DB::table('portal_installation')->value('portal_id');
        DB::table('portal_grants')->insert(['business_id' => $portal, 'user_id' => $requester->id, 'permission' => 'business_structure.closure_policy']);
        $reviewers = [];
        foreach (['AA1933', 'AA1934', 'AA1935'] as $code) {
            $id = Str::uuid7()->toString();
            DB::table('users')->insert(['id' => $id, 'code' => $code, 'email' => $code.'@example.test', 'password' => 'unused']);
            DB::table('portal_grants')->insert(['business_id' => $portal, 'user_id' => $id, 'permission' => 'business_structure.lifecycle_review']);
            DB::table('entity_user_scopes')->insert(['user_id' => $id, 'business_id' => $portal]);
            $reviewers[] = User::findOrFail($id);
        }
        [$first, $second, $last] = $reviewers;
        $role = Str::uuid7()->toString();
        DB::table('organization_business_roles')->insert(['id' => $role, 'business_id' => $portal, 'name' => 'Transition reviewers']);
        DB::table('organization_role_assignments')->insert([['role_id' => $role, 'user_id' => $first->id], ['role_id' => $role, 'user_id' => $second->id]]);
        $path = "/api/v1/businesses/{$business}/lifecycle";
        $stages = [
            ['reviewers' => ['AA1933'], 'reviewer_roles' => [$role], 'required' => 2],
            ['reviewers' => ['AA1935'], 'required' => 1],
        ];
        $this->getJson($path.'/closure-policy/reviewer-roles')->assertOk()->assertJsonPath('data.0.id', $role);
        $this->postJson($path.'/closure-policy', ['stages' => $stages, 'expected_version' => 0])->assertOk()->assertJsonPath('stage_count', 2);
        $this->getJson($path.'/closure-policy')->assertOk()->assertJsonPath('stages.0.required', 2)->assertJsonPath('stages.0.reviewer_roles.0', $role);
        $command = $this->command('Closed', 0);
        $this->postJson($path, $command)->assertAccepted();
        $decision = $path.'/closure-approvals/'.$command['operation_id'];
        $this->actingAs($last)->getJson($path.'/closure-policy/reviewer-roles')->assertForbidden();
        $this->getJson($path.'/closure-approvals')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($first)->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'pending');
        $this->postJson($decision, ['decision' => 'approve'])->assertConflict();
        $this->actingAs($second)->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'pending');
        $this->assertDatabaseMissing('business_lifecycle_operations', ['id' => $command['operation_id']]);
        $this->actingAs($last)->getJson($path.'/closure-approvals')->assertOk()->assertJsonPath('data.0.stage', 1)->assertJsonPath('data.0.can_decide', true);
        DB::table('portal_grants')->where(['business_id' => $portal, 'user_id' => $first->id, 'permission' => 'business_structure.lifecycle_review'])->delete();
        $this->postJson($decision, ['decision' => 'approve'])->assertConflict()->assertJsonPath('status', 'stale');
        $this->assertDatabaseMissing('business_lifecycle_operations', ['id' => $command['operation_id']]);
        DB::table('portal_grants')->insert(['business_id' => $portal, 'user_id' => $first->id, 'permission' => 'business_structure.lifecycle_review']);
        $this->actingAs($requester);
        $command = $this->command('Closed', 0);
        $this->postJson($path, $command)->assertAccepted();
        $decision = $path.'/closure-approvals/'.$command['operation_id'];
        $this->actingAs($first)->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'pending');
        $this->actingAs($second)->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'pending');
        $this->actingAs($last)->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('business_identities', ['id' => $business, 'operational_state' => 'Closed']);
        $this->assertDatabaseCount('business_lifecycle_operations', 1);
    }

    private function policyReview(string $business, array $reviewers, int $required, ?int $expiry = null): void
    {
        $portal = DB::table('portal_installation')->value('portal_id');
        foreach ($reviewers as $reviewer) {
            DB::table('portal_grants')->insertOrIgnore(['business_id' => $portal, 'user_id' => $reviewer, 'permission' => ApprovalPolicyChanges::REVIEW_POLICY]);
        }
        DB::table('role_approval_policies')->insert(['business_id' => $business, 'operation' => 'approval_policy_change',
            'stages' => json_encode([['reviewers' => $reviewers, 'required' => $required]], JSON_THROW_ON_ERROR), 'expiry_minutes' => $expiry]);
    }

    private function authenticate(): void
    {
        $portal = $this->business('Main Portal');
        $id = Str::uuid7()->toString();
        DB::table('portal_installation')->where('id', 1)->update(['portal_id' => $portal, 'stage' => 'ready']);
        DB::table('users')->insert(['id' => $id, 'code' => 'AA1932', 'email' => 'administrator@example.test', 'password' => 'unused']);
        DB::table('portal_grants')->insert(['business_id' => $portal, 'user_id' => $id, 'permission' => 'business_structure.lifecycle']);
        DB::table('entity_user_scopes')->insertOrIgnore(['user_id' => $id, 'business_id' => $portal]);
        $this->actingAs(User::findOrFail($id));
    }

    private function command(string $state, int $version): array
    {
        return ['state' => $state, 'expected_version' => $version, 'operation_id' => Str::uuid7()->toString(), 'reason' => 'Authorized lifecycle change'];
    }

    private function business(string $kind, ?string $parent = null, string $state = 'Active'): string
    {
        $id = Str::uuid7()->toString();
        DB::table('business_identities')->insert([
            'id' => $id, 'kind' => $kind, 'parent_id' => $parent, 'professional_name' => $kind, 'operational_state' => $state,
        ]);

        return $id;
    }
}
