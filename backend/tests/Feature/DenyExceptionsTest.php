<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Approval\ApprovalPolicySources;
use App\Authorization\DenyExceptions;
use App\Authorization\EntityRoleAccess;
use App\Authorization\RestrictionChanges;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\CreatesMappingRecords;
use Tests\TestCase;

/** Exercised D1 deny exceptions: narrower-context waiver of a matching deny. */
final class DenyExceptionsTest extends TestCase
{
    use CreatesMappingRecords, RefreshDatabase;

    private DenyExceptions $exceptions;

    private string $organization;

    private string $tenant;

    private string $portal;

    private object $manager;

    private object $user;

    private object $reviewer;

    private string $shop;

    private string $role;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exceptions = new DenyExceptions;

        $this->portal = (string) Str::uuid7();
        DB::table('business_identities')->insert(['id' => $this->portal, 'kind' => 'Main Portal', 'professional_name' => 'MP']);
        DB::table('portal_installation')->where('id', 1)->update(['stage' => 'ready', 'portal_id' => $this->portal]);

        $this->organization = (string) Str::uuid7();
        DB::table('business_identities')->insert(['id' => $this->organization, 'kind' => 'Organization', 'professional_name' => 'Org']);
        $this->tenant = (string) Str::uuid7();
        DB::table('customer_tenants')->insert(['id' => $this->tenant, 'organization_id' => $this->organization, 'provider_id' => $this->portal]);

        $this->shop = (string) Str::uuid7();
        DB::table('business_identities')->insert(['id' => $this->shop, 'kind' => 'Shop', 'professional_name' => 'Shop', 'parent_id' => $this->organization]);

        $this->manager = $this->user();
        $this->user = $this->user();
        DB::table('portal_grants')->insert(['user_id' => $this->manager->id, 'business_id' => $this->portal, 'permission' => 'organization_users.manage']);
        DB::table('entity_user_scopes')->insert(['user_id' => $this->manager->id, 'business_id' => $this->portal]);

        $this->reviewer = $this->user();
        DB::table('portal_grants')->insert(['user_id' => $this->reviewer->id, 'business_id' => $this->portal, 'permission' => EntityRoleAccess::RESTRICTION_REVIEW_PERMISSIONS[ApprovalPolicySources::DENY_EXCEPTION]]);
        DB::table('entity_user_scopes')->insert(['user_id' => $this->reviewer->id, 'business_id' => $this->portal]);

        // The review-focused scenarios explicitly configure the existing operation policy.
        DB::table('role_approval_policies')->insert([
            'business_id' => $this->shop, 'operation' => ApprovalPolicySources::DENY_EXCEPTION,
            'stages' => json_encode([['reviewers' => [$this->reviewer->id], 'required' => 1]], JSON_THROW_ON_ERROR),
        ]);

        // A governed role for the user with mapping.history.view.
        $this->role = (string) Str::uuid7();
        DB::table('organization_business_roles')->insert(['id' => $this->role, 'business_id' => $this->shop, 'name' => 'Worker', 'version' => 1]);
        DB::table('organization_role_permissions')->insert(['role_id' => $this->role, 'action' => 'mapping.history.view']);
        DB::table('organization_role_assignments')->insert(['role_id' => $this->role, 'user_id' => $this->user->id]);
        // Positive access path: association + scope + account so permissionsFor can grant.
        DB::table('customer_accounts')->insert(['user_id' => $this->user->id, 'tenant_id' => $this->tenant, 'state' => 'Active']);
        DB::table('customer_business_associations')->insert(['user_id' => $this->user->id, 'business_id' => $this->shop, 'active' => true]);
        DB::table('customer_business_scopes')->insert(['user_id' => $this->user->id, 'business_id' => $this->shop]);
        // Positive direct grant for the action (the deny will block it until the exception waives it).
        DB::table('customer_permissions')->insert(['user_id' => $this->user->id, 'business_id' => $this->shop, 'action' => 'mapping.history.view']);
    }

    private function user(): object
    {
        $this->sequence++;
        $id = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $id, 'code' => sprintf('DE%04d', $this->sequence), 'email' => 'de'.$this->sequence.'@test.invalid', 'password' => 'unused']);

        return DB::table('users')->where('id', $id)->first();
    }

    private function deny(): string
    {
        $id = (string) Str::uuid7();
        DB::table('entity_permission_denies')->insert([
            'id' => $id, 'business_id' => $this->shop, 'user_id' => $this->user->id,
            'action' => 'mapping.history.view', 'reason' => 'blocked', 'created_by' => $this->manager->id,
        ]);

        return $id;
    }

    public function test_record_scope_exception_requires_target_and_is_refused_without_it(): void
    {
        $this->deny();
        $this->expectException(ValidationException::class);
        $this->exceptions->save($this->manager->id, $this->shop, $this->user->id, [
            'action' => 'mapping.history.view', 'scope' => DenyExceptions::RECORD,
            'reason' => 'x', 'expected_version' => 0,
        ]);
    }

    /**
     * Finding 5.2: a record-scoped exception waives the deny ONLY for its own target. Record A
     * is allowed, Record B and an unknown record stay denied, and the action with no target at
     * all stays denied — the exception must never widen into a whole-action waiver.
     */
    public function test_record_scope_exception_applies_only_to_its_target(): void
    {
        $this->deny();
        $recordA = $this->mappingRecord($this->shop);
        $recordB = $this->mappingRecord($this->shop);
        $request = $this->exceptions->save($this->manager->id, $this->shop, $this->user->id, [
            'action' => 'mapping.history.view', 'scope' => DenyExceptions::RECORD, 'target_id' => $recordA,
            'reason' => 'approved for A', 'expected_version' => 0,
        ]);
        $access = new EntityRoleAccess;
        $this->assertSame('pending', $request['status']);
        $this->assertDatabaseCount('entity_deny_exceptions', 0);
        $this->assertFalse($access->allows($this->user->id, $this->shop, 'mapping.history.view', $recordA));
        $this->assertSame('approved', app(RestrictionChanges::class)->decide($this->reviewer->id, $this->shop, $request['id'], 'approve')['status']);
        $this->assertTrue($access->allows($this->user->id, $this->shop, 'mapping.history.view', $recordA), 'waived for Record A');
        $this->assertFalse($access->allows($this->user->id, $this->shop, 'mapping.history.view', $recordB), 'Record B stays denied');
        $this->assertFalse($access->allows($this->user->id, $this->shop, 'mapping.history.view'), 'action-level (no target) stays denied');
    }

    public function test_unconfigured_exception_executes_without_creating_an_approval_id(): void
    {
        DB::table('role_approval_policies')->where(['business_id' => $this->shop, 'operation' => ApprovalPolicySources::DENY_EXCEPTION])->delete();
        DB::table('role_approval_policies')->insert([
            'business_id' => $this->shop, 'operation' => ApprovalPolicySources::ASSIGN,
            'stages' => json_encode([['reviewers' => [$this->manager->id], 'required' => 1]], JSON_THROW_ON_ERROR),
        ]);
        $this->deny();
        $target = $this->mappingRecord($this->shop);
        $other = $this->mappingRecord($this->shop);
        $result = $this->requestException($target);
        $this->assertSame(['id' => null, 'status' => 'executed'], $result);
        $this->assertDatabaseCount('authorization_restriction_changes', 0);
        $this->assertTrue((new EntityRoleAccess)->allows($this->user->id, $this->shop, 'mapping.history.view', $target));
        $this->assertFalse((new EntityRoleAccess)->allows($this->user->id, $this->shop, 'mapping.history.view', $other));
        $this->assertFalse((new EntityRoleAccess)->allows($this->user->id, $this->shop, 'mapping.history.view'));
    }

    public function test_wrong_operation_and_generic_administration_cannot_supply_exception_review(): void
    {
        $this->deny();
        $target = $this->mappingRecord($this->shop);
        $wrong = EntityRoleAccess::RESTRICTION_REVIEW_PERMISSIONS[ApprovalPolicySources::DENY_REMOVE];
        $right = EntityRoleAccess::RESTRICTION_REVIEW_PERMISSIONS[ApprovalPolicySources::DENY_EXCEPTION];
        $grant = DB::table('portal_grants')->where(['user_id' => $this->reviewer->id, 'business_id' => $this->portal]);
        $grant->delete();
        foreach ([$wrong, 'organization_users.manage'] as $permission) {
            DB::table('portal_grants')->insert(['user_id' => $this->reviewer->id, 'business_id' => $this->portal, 'permission' => $permission]);
        }
        try {
            $this->requestException($target);
            $this->fail('Unrelated review authority must not freeze an exception request.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('approval', $exception->errors());
        }
        $this->assertDatabaseCount('authorization_restriction_changes', 0);
        $this->assertDatabaseCount('entity_deny_exceptions', 0);
        $grant->delete();
        DB::table('portal_grants')->insert(['user_id' => $this->reviewer->id, 'business_id' => $this->portal, 'permission' => $right]);
        $request = $this->requestException($target);
        $this->assertSame('pending', $request['status']);
        // Review-only authority does not permit writing a restriction change.
        $this->actingAs(\App\Models\User::findOrFail($this->reviewer->id))->postJson('/api/v1/entities/'.$this->shop.'/roles/denies/exceptions', [
            'user_id' => $this->user->id, 'action' => 'mapping.history.view', 'scope' => DenyExceptions::RECORD,
            'target_id' => $target, 'reason' => 'Reviewer is not a writer', 'expected_version' => 0,
        ])->assertForbidden();
        DB::table('permission_definitions')->where('code', $right)->update(['active' => false]);
        $this->actingAs(\App\Models\User::findOrFail($this->reviewer->id))->postJson('/api/v1/entities/'.$this->shop.'/roles/restrictions/approvals/'.$request['id'].'/decision', ['decision' => 'approve'])->assertForbidden();
        $this->assertDatabaseCount('entity_deny_exceptions', 0);
    }

    public function test_restriction_approval_cannot_apply_a_retargeted_frozen_exception(): void
    {
        $this->deny();
        $recordA = $this->mappingRecord($this->shop);
        $recordB = $this->mappingRecord($this->shop);
        $request = $this->exceptions->save($this->manager->id, $this->shop, $this->user->id, [
            'action' => 'mapping.history.view', 'scope' => DenyExceptions::RECORD, 'target_id' => $recordA,
            'reason' => 'Only record A', 'expected_version' => 0,
        ]);
        $row = DB::table('authorization_restriction_changes')->where('id', $request['id']);
        $payload = json_decode($row->value('payload'), true, flags: JSON_THROW_ON_ERROR);
        $payload['target_id'] = $recordB;
        $row->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);
        $this->assertSame('invalidated', app(RestrictionChanges::class)->decide($this->reviewer->id, $this->shop, $request['id'], 'approve')['status']);
        $this->assertDatabaseCount('entity_deny_exceptions', 0);
    }

    /** A pending restriction request past its own expires_at must be swept as expired when a new one is requested, not block it with 409. */
    public function test_a_new_exception_request_sweeps_an_expired_pending_request_instead_of_conflicting(): void
    {
        $this->deny();
        $target = $this->mappingRecord($this->shop);
        $stale = $this->exceptions->save($this->manager->id, $this->shop, $this->user->id, [
            'action' => 'mapping.history.view', 'scope' => DenyExceptions::RECORD, 'target_id' => $target,
            'reason' => 'stale request', 'expected_version' => 0,
        ]);
        $this->assertSame('pending', $stale['status']);
        DB::table('authorization_restriction_changes')->where('id', $stale['id'])->update(['expires_at' => now()->subMinute()]);

        $fresh = $this->exceptions->save($this->manager->id, $this->shop, $this->user->id, [
            'action' => 'mapping.history.view', 'scope' => DenyExceptions::RECORD, 'target_id' => $target,
            'reason' => 'fresh request', 'expected_version' => 0,
        ]);

        $this->assertSame('pending', $fresh['status'], 'a fresh request must not be blocked by a stale expired one');
        $this->assertNotSame($stale['id'], $fresh['id']);
        $this->assertDatabaseHas('authorization_restriction_changes', ['id' => $stale['id'], 'status' => 'expired']);
        $this->assertDatabaseHas('authorization_restriction_changes', ['id' => $fresh['id'], 'status' => 'pending']);
    }

    /**
     * Unsupported selector names must not be accepted as a whole-action waiver.
     */
    public function test_unsupported_self_selector_is_refused(): void
    {
        $this->deny();
        $this->expectException(ValidationException::class);
        $this->exceptions->save($this->manager->id, $this->shop, $this->user->id, [
            'action' => 'mapping.history.view', 'scope' => DenyExceptions::SELECTOR, 'selector' => 'self',
            'reason' => 'approved carve-out', 'expected_version' => 0,
        ]);
    }

    /** A legacy selector row can never grant access — it is inert, not a whole-action waiver. */
    public function test_legacy_selector_exception_does_not_waive_the_deny(): void
    {
        $denyId = $this->deny();
        DB::table('entity_deny_exceptions')->insert([
            'id' => (string) Str::uuid7(), 'deny_id' => $denyId, 'business_id' => $this->shop,
            'user_id' => $this->user->id, 'action' => 'mapping.history.view', 'scope' => DenyExceptions::SELECTOR,
            'selector' => 'self', 'reason' => 'legacy', 'granted_by' => $this->manager->id,
            'active' => true, 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $access = new EntityRoleAccess;
        $this->assertFalse($access->allows($this->user->id, $this->shop, 'mapping.history.view', $this->mappingRecord($this->shop)));
        $this->assertFalse($access->allows($this->user->id, $this->shop, 'mapping.history.view'));
    }

    public function test_exception_cannot_be_self_granted_or_created_without_a_deny(): void
    {
        $this->deny();
        $this->expectException(HttpException::class);
        $this->exceptions->save($this->user->id, $this->shop, $this->user->id, [
            'action' => 'mapping.history.view', 'scope' => DenyExceptions::RECORD, 'target_id' => (string) Str::uuid7(),
            'reason' => 'self', 'expected_version' => 0,
        ]);
    }

    public function test_exception_needs_an_existing_deny(): void
    {
        $this->expectException(HttpException::class);
        $this->exceptions->save($this->manager->id, $this->shop, $this->user->id, [
            'action' => 'mapping.history.view', 'scope' => DenyExceptions::RECORD, 'target_id' => (string) Str::uuid7(),
            'reason' => 'no deny', 'expected_version' => 0,
        ]);
    }

    public function test_stale_version_is_rejected(): void
    {
        $this->deny();
        $target = $this->mappingRecord($this->shop);
        $request = $this->exceptions->save($this->manager->id, $this->shop, $this->user->id, [
            'action' => 'mapping.history.view', 'scope' => DenyExceptions::RECORD, 'target_id' => $target,
            'reason' => 'first', 'expected_version' => 0,
        ]);
        app(RestrictionChanges::class)->decide($this->reviewer->id, $this->shop, $request['id'], 'approve');
        $this->expectException(HttpException::class);
        $this->exceptions->save($this->manager->id, $this->shop, $this->user->id, [
            'action' => 'mapping.history.view', 'scope' => DenyExceptions::RECORD, 'target_id' => $target,
            'reason' => 'second', 'expected_version' => 0,
        ]);
    }
    private function requestException(string $target, int $version = 0): array
    {
        return $this->exceptions->save($this->manager->id, $this->shop, $this->user->id, [
            'action' => 'mapping.history.view', 'scope' => DenyExceptions::RECORD,
            'target_id' => $target, 'reason' => 'Review this exact waiver', 'expected_version' => $version,
        ]);
    }

    public function test_requester_cannot_approve_own_exception(): void
    {
        $this->deny();
        $request = $this->requestException($this->mappingRecord($this->shop));
        try {
            app(RestrictionChanges::class)->decide($this->manager->id, $this->shop, $request['id'], 'approve');
            $this->fail('Requester must not approve.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertDatabaseCount('entity_deny_exceptions', 0);
    }

    public function test_rejected_exception_never_activates(): void
    {
        $this->deny();
        $request = $this->requestException($this->mappingRecord($this->shop));
        $result = app(RestrictionChanges::class)->decide($this->reviewer->id, $this->shop, $request['id'], 'reject');
        $this->assertSame('rejected', $result['status']);
        $this->assertDatabaseCount('entity_deny_exceptions', 0);
    }

    public function test_revoking_exception_invalidates_pending_expansion(): void
    {
        $deny = $this->deny();
        $target = $this->mappingRecord($this->shop);
        $request = $this->requestException($target);
        app(RestrictionChanges::class)->decide($this->reviewer->id, $this->shop, $request['id'], 'approve');
        $exception = DB::table('entity_deny_exceptions')->where('deny_id', $deny)->first();
        $update = $this->requestException($target, 1);
        $this->exceptions->remove($this->manager->id, $this->shop, $exception->id, 'Emergency withdrawal');
        $result = app(RestrictionChanges::class)->decide($this->reviewer->id, $this->shop, $update['id'], 'approve');
        $this->assertSame('invalidated', $result['status']);
        $this->assertDatabaseHas('entity_deny_exceptions', ['id' => $exception->id, 'active' => false, 'version' => 2]);
        $this->assertFalse((new EntityRoleAccess)->allows($this->user->id, $this->shop, 'mapping.history.view', $target));
    }

    public function test_no_independent_reviewer_blocks_exception_request(): void
    {
        $this->deny();
        DB::table('role_approval_policies')->where(['business_id' => $this->shop, 'operation' => ApprovalPolicySources::DENY_EXCEPTION])->update([
            'stages' => json_encode([['reviewers' => [$this->manager->id, $this->user->id], 'required' => 1]], JSON_THROW_ON_ERROR),
            'version' => 2,
        ]);
        try {
            $this->exceptions->save($this->manager->id, $this->shop, $this->user->id, [
                'action' => 'mapping.history.view', 'scope' => DenyExceptions::RECORD, 'target_id' => $this->mappingRecord($this->shop),
                'reason' => 'Unreviewed', 'expected_version' => 0,
            ]);
            $this->fail('No eligible independent reviewer.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('approval', $exception->errors());
        }
        $this->assertDatabaseCount('entity_deny_exceptions', 0);
        $this->assertDatabaseCount('authorization_restriction_changes', 0);
    }

    public function test_pending_restriction_inbox_exposes_user_codes_and_current_review_authority(): void
    {
        $this->deny();
        $request = $this->requestException($this->mappingRecord($this->shop));
        $workflow = app(RestrictionChanges::class);
        $managerRows = $workflow->pending($this->manager->id, $this->shop);
        $reviewerRows = $workflow->pending($this->reviewer->id, $this->shop);
        $this->assertCount(1, $managerRows);
        $this->assertCount(1, $reviewerRows);
        $this->assertSame($request['id'], $reviewerRows[0]['id']);
        $this->assertSame($this->user->code, $reviewerRows[0]['user_code']);
        $this->assertSame($this->manager->code, $reviewerRows[0]['requester_code']);
        $this->assertFalse($managerRows[0]['can_decide']);
        $this->assertTrue($reviewerRows[0]['can_decide']);
        $this->assertSame([], $workflow->pending($this->reviewer->id, $this->organization));
        $workflow->decide($this->reviewer->id, $this->shop, $request['id'], 'reject');
        $this->assertSame([], $workflow->pending($this->reviewer->id, $this->shop));
    }

    public function test_missing_foreign_and_wrong_resource_targets_are_rejected(): void
    {
        $this->deny();
        $foreignShop = (string) Str::uuid7();
        DB::table('business_identities')->insert([
            'id' => $foreignShop, 'kind' => 'Shop', 'professional_name' => 'Other shop',
            'parent_id' => $this->organization,
        ]);
        foreach ([(string) Str::uuid7(), $this->mappingRecord($foreignShop), $this->shop] as $target) {
            try {
                $this->requestException($target);
                $this->fail('Invalid record must not enter approval.');
            } catch (HttpException $exception) {
                $this->assertSame(422, $exception->getStatusCode());
            }
        }
        $this->assertDatabaseCount('authorization_restriction_changes', 0);
        $this->assertDatabaseCount('entity_deny_exceptions', 0);
    }

    public function test_record_deleted_before_approval_invalidates_request(): void
    {
        $this->deny();
        $target = $this->mappingRecord($this->shop);
        $request = $this->requestException($target);
        DB::table('distributor_shop_mappings')->where('id', $target)->delete();
        $this->assertSame('invalidated', app(RestrictionChanges::class)
            ->decide($this->reviewer->id, $this->shop, $request['id'], 'approve')['status']);
        $this->assertDatabaseCount('entity_deny_exceptions', 0);
    }

    public function test_approved_record_waiver_is_enforced_on_http_route_and_revoked_by_deletion(): void
    {
        $this->deny();
        $target = $this->mappingRecord($this->shop);
        $other = $this->mappingRecord($this->shop);
        $request = $this->requestException($target);
        $this->actingAs(\App\Models\User::findOrFail($this->user->id));
        $path = "/api/v1/businesses/{$this->shop}/mappings/{$target}/history";
        $this->getJson($path)->assertForbidden();
        $this->assertSame('approved', app(RestrictionChanges::class)
            ->decide($this->reviewer->id, $this->shop, $request['id'], 'approve')['status']);
        $this->getJson($path)->assertOk();
        $this->getJson("/api/v1/businesses/{$this->shop}/mappings/{$other}/history")->assertForbidden();
        DB::table('distributor_shop_mappings')->where('id', $target)->delete();
        $this->getJson($path)->assertForbidden();
        $this->assertFalse(\App\Authorization\EffectiveGrants::for($this->user->id, $this->shop, $target)->exists());
    }

    public function test_create_action_cannot_be_waived_by_existing_mapping_record(): void
    {
        DB::table('customer_permissions')->insert([
            'user_id' => $this->user->id, 'business_id' => $this->shop, 'action' => 'mapping.initiate',
        ]);
        $deny = $this->deny();
        DB::table('entity_permission_denies')->where('id', $deny)->update(['action' => 'mapping.initiate']);
        try {
            $this->exceptions->save($this->manager->id, $this->shop, $this->user->id, [
                'action' => 'mapping.initiate', 'scope' => DenyExceptions::RECORD,
                'target_id' => $this->mappingRecord($this->shop), 'reason' => 'Invalid create waiver',
                'expected_version' => 0,
            ]);
            $this->fail('Creation has no existing target record.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }
        $this->assertDatabaseCount('authorization_restriction_changes', 0);
    }

    public function test_corrupt_exception_binding_never_waives_a_matching_deny(): void
    {
        $deny = $this->deny();
        $target = $this->mappingRecord($this->shop);
        DB::table('entity_deny_exceptions')->insert([
            'id' => (string) Str::uuid7(), 'deny_id' => $deny, 'business_id' => $this->shop,
            'user_id' => $this->manager->id, 'action' => 'mapping.history.view',
            'scope' => DenyExceptions::RECORD, 'target_id' => $target,
            'reason' => 'Mismatched beneficiary', 'granted_by' => $this->manager->id,
            'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertFalse((new EntityRoleAccess)->allows($this->user->id, $this->shop, 'mapping.history.view', $target));
    }

    public function test_mapping_target_is_resolved_for_both_actual_participants_only(): void
    {
        $target = $this->mappingRecord($this->shop);
        $distributor = DB::table('distributor_shop_mappings')->where('id', $target)->value('distributor_id');
        foreach (\App\Authorization\RecordTargets::MAPPING_ACTIONS as $action) {
            $this->assertTrue(\App\Authorization\RecordTargets::exists($this->shop, $action, $target));
            $this->assertTrue(\App\Authorization\RecordTargets::exists($distributor, $action, $target));
            $this->assertFalse(\App\Authorization\RecordTargets::exists($this->organization, $action, $target));
        }
    }

    private function selectedRequest(array $targets, int $version = 0): array
    {
        return $this->exceptions->save($this->manager->id, $this->shop, $this->user->id, [
            'action' => 'mapping.history.view', 'scope' => DenyExceptions::SELECTOR,
            'selector' => 'selected', 'target_ids' => $targets, 'reason' => 'Explicit selected records',
            'expected_version' => $version,
        ]);
    }

    public function test_selected_records_require_approval_and_never_include_other_or_future_records(): void
    {
        $this->deny();
        $a = $this->mappingRecord($this->shop);
        $b = $this->mappingRecord($this->shop);
        $other = $this->mappingRecord($this->shop);
        $request = $this->selectedRequest([$a, $b]);
        $access = new EntityRoleAccess;
        $this->assertFalse($access->allows($this->user->id, $this->shop, 'mapping.history.view', $a));
        $this->assertSame('approved', app(RestrictionChanges::class)->decide($this->reviewer->id, $this->shop, $request['id'], 'approve')['status']);
        $this->assertDatabaseCount('entity_deny_exception_targets', 2);
        foreach ([$a, $b] as $target) {
            $this->assertTrue($access->allows($this->user->id, $this->shop, 'mapping.history.view', $target));
        }
        foreach ([$other, $this->mappingRecord($this->shop), null] as $target) {
            $this->assertFalse($access->allows($this->user->id, $this->shop, 'mapping.history.view', $target));
        }
    }

    public function test_selected_records_reject_missing_target_and_invalidate_deleted_target_at_approval(): void
    {
        $this->deny();
        $a = $this->mappingRecord($this->shop);
        try {
            $this->selectedRequest([$a, (string) Str::uuid7()]);
            $this->fail('An unresolved selected record must be rejected.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }
        $b = $this->mappingRecord($this->shop);
        $request = $this->selectedRequest([$a, $b]);
        DB::table('distributor_shop_mappings')->where('id', $b)->delete();
        $this->assertSame('invalidated', app(RestrictionChanges::class)->decide($this->reviewer->id, $this->shop, $request['id'], 'approve')['status']);
        $this->assertDatabaseCount('entity_deny_exception_targets', 0);
    }

    public function test_selected_exception_edit_replaces_frozen_set_and_revocation_blocks_all_members(): void
    {
        $deny = $this->deny();
        $a = $this->mappingRecord($this->shop);
        $b = $this->mappingRecord($this->shop);
        $workflow = app(RestrictionChanges::class);
        $request = $this->selectedRequest([$a]);
        $this->assertSame('approved', $workflow->decide($this->reviewer->id, $this->shop, $request['id'], 'approve')['status']);
        $edit = $this->selectedRequest([$b], 1);
        $access = new EntityRoleAccess;
        $this->assertTrue($access->allows($this->user->id, $this->shop, 'mapping.history.view', $a));
        $this->assertFalse($access->allows($this->user->id, $this->shop, 'mapping.history.view', $b));
        $this->assertSame('approved', $workflow->decide($this->reviewer->id, $this->shop, $edit['id'], 'approve')['status']);
        $this->assertFalse($access->allows($this->user->id, $this->shop, 'mapping.history.view', $a));
        $this->assertTrue($access->allows($this->user->id, $this->shop, 'mapping.history.view', $b));
        $exception = DB::table('entity_deny_exceptions')->where('deny_id', $deny)->first();
        $this->exceptions->remove($this->manager->id, $this->shop, $exception->id, 'Revoke selected waiver');
        $this->assertFalse($access->allows($this->user->id, $this->shop, 'mapping.history.view', $b));
    }

    public function test_selected_exception_cannot_include_foreign_mapping(): void
    {
        $this->deny();
        $foreign = (string) Str::uuid7();
        DB::table('business_identities')->insert(['id' => $foreign, 'kind' => 'Shop', 'professional_name' => 'Foreign shop', 'parent_id' => $this->organization]);
        $this->expectException(HttpException::class);
        $this->selectedRequest([$this->mappingRecord($this->shop), $this->mappingRecord($foreign)]);
    }

}
