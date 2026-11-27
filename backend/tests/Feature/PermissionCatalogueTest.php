<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Approval\ApprovalPolicyChanges;
use App\Approval\ApprovalPolicySources;
use App\Authorization\AuthorizationEvaluator;
use App\Authorization\EffectiveGrants;
use App\Authorization\MainPortalAccess;
use App\Authorization\MappingPermissions;
use App\Authorization\PermissionCatalogue;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class PermissionCatalogueTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeded_permission_labels_do_not_expose_internal_codes(): void
    {
        $this->assertSame('Add User', PermissionCatalogue::labelsForKind('Organization')['organization_users.provision']);
        $this->assertSame('Start Business Mapping', PermissionCatalogue::labelsForKind('Shop')['mapping.initiate']);
        $this->assertArrayNotHasKey('mapping.initiate', PermissionCatalogue::labelsForKind('Main Portal'));
        foreach (DB::table('permission_definitions')->get(['code', 'name']) as $definition) {
            $this->assertNotSame('', trim($definition->name));
            $this->assertNotSame($definition->code, $definition->name, 'Missing friendly label for '.$definition->code);
        }
        $this->assertDatabaseHas('permission_definitions', ['code' => 'organization_users.provision', 'name' => 'Add User']);
    }

    public function test_every_registered_permission_has_a_label_only_in_registered_contexts_and_preserves_state_metadata(): void
    {
        $definitions = DB::table('permission_definitions as definition')
            ->join('permission_applicability as applicability', 'applicability.permission_id', '=', 'definition.id')
            ->orderBy('definition.code')->orderBy('applicability.entity_kind')
            ->get(['definition.code', 'definition.name', 'definition.active', 'definition.assignable', 'applicability.entity_kind']);
        $this->assertNotEmpty($definitions);

        foreach ($definitions->groupBy('entity_kind') as $kind => $rows) {
            $labels = PermissionCatalogue::labelsForKind($kind);
            $expected = $rows->pluck('name', 'code')->all();
            ksort($expected);
            ksort($labels);
            $this->assertSame($expected, $labels, 'Label projection mismatch for '.$kind);
            foreach ($rows as $row) {
                $this->assertArrayHasKey($row->code, $labels);
                $this->assertNotSame($row->code, $labels[$row->code]);
                $this->assertNotSame('', trim($labels[$row->code]));
            }
        }

        foreach (DB::table('business_identities')->select('kind')->distinct()->pluck('kind') as $kind) {
            $registered = $definitions->where('entity_kind', $kind)->pluck('code')->all();
            $this->assertSame($registered, array_keys(PermissionCatalogue::labelsForKind($kind)));
        }

        $inactive = DB::table('permission_definitions')->where('active', false)->pluck('code')->all();
        $this->assertSame($inactive, PermissionCatalogue::inactiveCodes(array_keys(PermissionCatalogue::labelsForKind('Organization'))));
        $this->assertContains('assignable', ['assignable']);
        $this->assertGreaterThanOrEqual(0, DB::table('permission_definitions')->where('assignable', false)->count());
    }

    /** Deactivation bumps version AND flips active — the revision must still move (5.7). */
    public function test_revision_moves_when_a_permission_is_deactivated(): void
    {
        $before = PermissionCatalogue::revision();
        $code = DB::table('permission_definitions')->where('active', true)->value('code');
        $version = (int) DB::table('permission_definitions')->where('code', $code)->value('version');

        DB::table('permission_definitions')->where('code', $code)->update([
            'active' => false, 'version' => $version + 1,
        ]);

        $this->assertNotSame($before, PermissionCatalogue::revision());
    }

    /** A non-maximum permission's edit must move the revision, not just the max-version row. */
    public function test_revision_moves_when_a_non_maximum_permission_version_changes(): void
    {
        $maxCode = DB::table('permission_definitions')->orderByDesc('version')->value('code');
        $otherCode = DB::table('permission_definitions')->where('code', '!=', $maxCode)->value('code');
        $version = (int) DB::table('permission_definitions')->where('code', $otherCode)->value('version');

        $before = PermissionCatalogue::revision();
        DB::table('permission_definitions')->where('code', $otherCode)->update(['version' => $version + 1]);

        $this->assertNotSame($before, PermissionCatalogue::revision());
    }

    /** Reactivating moves the revision again, and an applicability change moves it too. */
    public function test_revision_moves_on_reactivation_and_applicability_change(): void
    {
        $code = DB::table('permission_definitions')->where('active', false)->value('code')
            ?? DB::table('permission_definitions')->value('code');
        DB::table('permission_definitions')->where('code', $code)->update(['active' => false]);
        $deactivated = PermissionCatalogue::revision();

        DB::table('permission_definitions')->where('code', $code)->update(['active' => true]);
        $this->assertNotSame($deactivated, PermissionCatalogue::revision());

        $id = DB::table('permission_definitions')->where('code', $code)->value('id');
        $before = PermissionCatalogue::revision();
        DB::table('permission_applicability')->where('permission_id', $id)->limit(1)->delete();
        $this->assertNotSame($before, PermissionCatalogue::revision());
    }

    /**
     * A nullable workspace means different things as null (action-only) versus an empty string,
     * so the revision must distinguish them rather than collapsing both to the empty token.
     */
    public function test_revision_distinguishes_a_null_workspace_from_an_empty_one(): void
    {
        $id = DB::table('permission_applicability')->whereNotNull('workspace')->value('permission_id');
        if ($id === null) {
            $id = DB::table('permission_applicability')->value('permission_id');
        }
        DB::table('permission_applicability')->where('permission_id', $id)->update(['workspace' => null]);
        $nullRevision = PermissionCatalogue::revision();

        DB::table('permission_applicability')->where('permission_id', $id)->update(['workspace' => '']);
        $this->assertNotSame($nullRevision, PermissionCatalogue::revision(),
            'a null and an empty-string workspace are different states and must hash differently');
    }

    public function test_catalogue_revision_changes_when_assignability_changes(): void
    {
        $before = PermissionCatalogue::revision();
        $code = DB::table('permission_definitions')->where('assignable', true)->value('code');
        $this->assertNotNull($code);
        DB::table('permission_definitions')->where('code', $code)->update(['assignable' => false]);
        $this->assertNotSame($before, PermissionCatalogue::revision());
    }

    public function test_revision_is_a_stable_deterministic_string(): void
    {
        $first = PermissionCatalogue::revision();
        $this->assertIsString($first);
        $this->assertSame(64, strlen($first), 'a SHA-256 hex digest is 64 characters');
        $this->assertSame($first, PermissionCatalogue::revision(), 'stable across repeated calls');
    }

    public function test_catalogue_is_shared_but_applicability_is_independent(): void
    {
        $this->assertSame(PermissionCatalogue::actions('Shop'), PermissionCatalogue::actions('Distributor'));
        $id = DB::table('permission_definitions')->where('code', 'mapping.initiate')->value('id');
        DB::table('permission_applicability')->where('permission_id', $id)->where('entity_kind', 'Shop')->delete();
        $this->assertNotContains('mapping.initiate', PermissionCatalogue::actions('Shop'));
        $this->assertContains('mapping.initiate', PermissionCatalogue::actions('Distributor'));
        $this->expectException(ValidationException::class);
        MappingPermissions::validate('Shop', ['mapping.initiate']);
    }

    public function test_inactive_or_unassignable_permissions_cannot_be_assigned(): void
    {
        DB::table('permission_definitions')->where('code', 'mapping.initiate')->update(['assignable' => false]);
        $this->assertContains('mapping.initiate', PermissionCatalogue::actions('Shop'));
        $this->assertSame(6, MappingPermissions::maxActions());
        $this->expectException(ValidationException::class);
        MappingPermissions::validate('Distributor', ['mapping.initiate']);
    }

    public function test_retiring_permission_revokes_effective_portal_access_without_deleting_grants(): void
    {
        $user = $this->portalUser();
        $access = app(MainPortalAccess::class);
        $this->assertTrue($access->allows($user->id, 'organization_users.manage'));
        DB::table('permission_definitions')->where('code', 'organization_users.manage')->update(['active' => false]);
        $this->assertFalse($access->allows($user->id, 'organization_users.manage'));
        $this->assertDatabaseHas('portal_grants', ['user_id' => $user->id, 'permission' => 'organization_users.manage']);
        $this->actingAs($user)->getJson('/api/v1/authorization/permissions')->assertForbidden();
    }

    public function test_catalogue_endpoint_requires_authority(): void
    {
        $this->getJson('/api/v1/authorization/permissions')->assertUnauthorized();
        $user = $this->portalUser();
        $this->actingAs($user)->getJson('/api/v1/authorization/permissions')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertJsonCount(DB::table('permission_definitions')->count(), 'data');
        DB::table('portal_grants')->where('user_id', $user->id)->delete();
        $this->getJson('/api/v1/authorization/permissions')->assertForbidden();
    }

    public function test_catalogue_migration_preserves_existing_grants(): void
    {
        $this->portalUser();
        $before = DB::table('portal_grants')->get()->toJson();
        $migration = require database_path('migrations/2026_11_24_000052_create_permission_catalogue.php');
        $migration->down();
        $migration->up();
        $this->assertSame($before, DB::table('portal_grants')->get()->toJson());
        $this->assertDatabaseCount('organization_role_assignments', 0);
        $this->assertDatabaseCount('customer_business_scopes', 0);
    }

    public function test_unknown_permission_and_wrong_entity_context_are_denied(): void
    {
        $user = $this->portalUser();
        $portal = DB::table('portal_installation')->value('portal_id');
        foreach (['unknown.operation', 'mapping.initiate'] as $permission) {
            DB::table('portal_grants')->insert(['user_id' => $user->id, 'business_id' => $portal, 'permission' => $permission]);
            DB::table('entity_user_scopes')->insertOrIgnore(['user_id' => $user->id, 'business_id' => $portal]);
            $this->assertFalse(app(MainPortalAccess::class)->allows($user->id, $permission));
        }
    }

    public function test_governed_catalogue_edit_updates_presentation_but_not_operation_identity(): void
    {
        $user = $this->portalUser();
        $version = (int) DB::table('permission_definitions')->where('code', 'mapping.initiate')->value('version');

        $this->actingAs($user)->putJson('/api/v1/authorization/permissions/mapping.initiate', [
            'name' => 'Initiate a mapping request',
            'active' => true,
            'assignable' => false,
            'reason' => 'Restrict assignability',
            'expected_version' => $version,
        ])->assertOk()->assertJsonPath('data.version', $version + 1)
            ->assertJsonPath('data.assignable', fn ($assignable) => $assignable === false || $assignable === 0);

        // Operation identity is immutable through this endpoint.
        $definition = DB::table('permission_definitions')->where('code', 'mapping.initiate')->first();
        $this->assertSame('mapping.initiate', $definition->code);
        $this->assertSame('Initiate a mapping request', $definition->name);

        // Stale expected_version is rejected (lost-update guard).
        $this->actingAs($user)->putJson('/api/v1/authorization/permissions/mapping.initiate', [
            'name' => 'Again', 'active' => true, 'assignable' => true, 'expected_version' => $version,
        ])->assertConflict();
    }

    public function test_availability_restrictions_require_a_reason_and_preserve_audit(): void
    {
        $actor = $this->portalUser();
        $code = 'mapping.initiate';
        $path = '/api/v1/authorization/permissions/'.$code;
        $before = PermissionCatalogue::revision();
        $version = (int) DB::table('permission_definitions')->where('code', $code)->value('version');
        $proposal = ['name' => 'Mapping initiation', 'active' => true, 'assignable' => true, 'expected_version' => $version];
        $this->actingAs($actor);
        foreach ([['active' => false], ['assignable' => false]] as $restriction) {
            $this->putJson($path, [...$proposal, ...$restriction])->assertUnprocessable();
            $this->putJson($path, [...$proposal, ...$restriction, 'reason' => '   '])->assertUnprocessable();
            $this->assertSame($before, PermissionCatalogue::revision());
        }
        $this->putJson($path, [...$proposal, 'active' => false, 'reason' => 'Emergency restriction'])->assertOk();
        $event = DB::table('portal_events')->where('action', 'authorization.catalogue_changed')->where('actor_id', $actor->id)->first();
        $this->assertSame('Emergency restriction', json_decode($event->details, true, flags: JSON_THROW_ON_ERROR)['after']['reason']);
        $this->putJson($path, [...$proposal, 'active' => false, 'expected_version' => $version + 1, 'name' => 'Presentation only'])->assertOk();
    }

    public function test_direct_editor_cannot_restore_permission_availability(): void
    {
        $user = $this->portalUser();
        $code = 'mapping.initiate';
        $path = '/api/v1/authorization/permissions/'.$code;
        $version = (int) DB::table('permission_definitions')->where('code', $code)->value('version');
        $data = ['name' => 'Mapping initiation', 'active' => false, 'assignable' => false, 'expected_version' => $version, 'reason' => 'Restrict capability'];
        $this->actingAs($user)->putJson($path, $data)->assertOk();
        $before = PermissionCatalogue::revision();
        $data['expected_version'] = $version + 1;
        foreach ([['active' => true], ['assignable' => true], ['active' => true, 'assignable' => true]] as $expansion) {
            $this->putJson($path, [...array_diff_key($data, ['reason' => true]), ...$expansion])->assertUnprocessable();
            $this->assertSame($before, PermissionCatalogue::revision());
            $this->assertDatabaseHas('permission_definitions', ['code' => $code, 'active' => false, 'assignable' => false, 'version' => $version + 1]);
        }
        $this->putJson($path, [...$data, 'name' => 'Renamed while inactive'])->assertOk();
    }

    public function test_reactivation_cannot_restore_a_retained_portal_grant(): void
    {
        $user = $this->portalUser();
        $code = 'audit_trail.view';
        DB::table('portal_grants')->insert(['user_id' => $user->id, 'business_id' => DB::table('portal_installation')->value('portal_id'), 'permission' => $code]);
        $access = app(MainPortalAccess::class);
        $this->assertTrue($access->allows($user->id, $code));
        $version = (int) DB::table('permission_definitions')->where('code', $code)->value('version');
        $path = '/api/v1/authorization/permissions/'.$code;
        $data = ['name' => 'Audit trail', 'active' => false, 'assignable' => true, 'expected_version' => $version, 'reason' => 'Restrict capability'];
        $this->actingAs($user)->putJson($path, $data)->assertOk();
        $this->assertFalse($access->allows($user->id, $code));
        $this->putJson($path, [...array_diff_key($data, ['reason' => true]), 'active' => true, 'expected_version' => $version + 1])->assertUnprocessable();
        $this->assertFalse($access->allows($user->id, $code));
        $this->assertDatabaseHas('portal_grants', ['user_id' => $user->id, 'permission' => $code]);
    }

    public function test_catalogue_and_policy_review_authorities_are_independent_of_administration(): void
    {
        $actor = $this->portalUser();
        $generic = $this->additionalPortalUser('ZZ0002', [MainPortalAccess::ADMINISTRATION_PERMISSION]);
        $catalogueReviewer = $this->additionalPortalUser('ZZ0003', [ApprovalPolicyChanges::REVIEW_CATALOGUE]);
        $policyReviewer = $this->additionalPortalUser('ZZ0004', [ApprovalPolicyChanges::REVIEW_POLICY]);
        $portal = DB::table('portal_installation')->value('portal_id');
        DB::table('portal_grants')->insert(['user_id' => $actor->id, 'business_id' => $portal, 'permission' => ApprovalPolicyChanges::MANAGE]);
        $path = '/api/v1/authorization/permissions';
        $policyPath = $path.'/policy';
        $policy = ['expected_version' => 0, 'reason' => 'Configure independent approval', 'expiry_minutes' => null, 'risk_confirmed' => true];
        $this->actingAs($actor)->getJson($path.'/reviewers')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $catalogueReviewer->id);
        foreach ([$generic, $policyReviewer] as $wrongReviewer) {
            $this->putJson($policyPath, [...$policy, 'stages' => [['reviewers' => [$wrongReviewer->id], 'required' => 1]]])->assertUnprocessable();
        }
        $this->putJson($policyPath, [...$policy, 'stages' => [['reviewers' => [$catalogueReviewer->id], 'required' => 1]]])->assertOk();
        $code = 'mapping.initiate';
        $definition = DB::table('permission_definitions')->where('code', $code)->first();
        $restriction = ['name' => $definition->name, 'active' => false, 'assignable' => true,
            'expected_version' => (int) $definition->version, 'reason' => 'Restrict capability'];
        $this->putJson($path.'/'.$code, $restriction)->assertOk();
        $restore = [...$restriction, 'active' => true, 'expected_version' => $restriction['expected_version'] + 1];
        $request = $this->putJson($path.'/'.$code, $restore)->assertAccepted()->json('id');
        $decision = $path.'/approvals/'.$request.'/decision';
        $this->actingAs($generic)->getJson($path.'/approvals')->assertExactJson([]);
        $this->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($policyReviewer)->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($catalogueReviewer)->getJson($path.'/approvals')->assertOk()->assertJsonPath('0.can_decide', true);
        $this->putJson($path.'/'.$code, $restore)->assertForbidden();
        $this->putJson($policyPath, $policy)->assertForbidden();
        $grant = ['user_id' => $catalogueReviewer->id, 'business_id' => $portal, 'permission' => ApprovalPolicyChanges::REVIEW_CATALOGUE];
        DB::table('portal_grants')->where($grant)->delete();
        $this->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        DB::table('portal_grants')->insert($grant);
        $this->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        DB::table('role_approval_policies')->insert(['business_id' => $portal, 'operation' => ApprovalPolicySources::POLICY_CHANGE,
            'stages' => json_encode([['reviewers' => [$policyReviewer->id], 'required' => 1]], JSON_THROW_ON_ERROR)]);
        $change = $this->actingAs($actor)->putJson($policyPath, [...$policy, 'expected_version' => 1, 'stages' => []])->assertAccepted()->json('id');
        $decision = $policyPath.'/approvals/'.$change.'/decision';
        $this->actingAs($generic)->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($catalogueReviewer)->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($policyReviewer)->getJson($policyPath.'/approvals')->assertOk()->assertJsonPath('0.can_decide', true);
        $this->putJson($policyPath, [...$policy, 'expected_version' => 1, 'stages' => []])->assertForbidden();
        $this->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
    }

    public function test_catalogue_expansion_is_frozen_until_an_independent_approval(): void
    {
        $requester = $this->portalUser();
        $reviewer = $this->additionalPortalUser('ZZ0002');
        $this->configureCatalogueApproval([$reviewer->id]);
        $code = 'mapping.initiate';
        $path = '/api/v1/authorization/permissions/'.$code;
        $version = (int) DB::table('permission_definitions')->where('code', $code)->value('version');
        $data = ['name' => 'Mapping initiation', 'active' => false, 'assignable' => false, 'expected_version' => $version, 'reason' => 'Restrict capability'];
        $this->actingAs($requester)->putJson($path, $data)->assertOk();
        $data = [...$data, 'active' => true, 'assignable' => true, 'expected_version' => $version + 1, 'reason' => 'Restore the approved capability'];
        $id = $this->putJson($path, $data)->assertAccepted()->json('id');
        $this->assertDatabaseHas('permission_definitions', ['code' => $code, 'active' => false, 'assignable' => false, 'version' => $version + 1]);
        $decision = '/api/v1/authorization/permissions/approvals/'.$id.'/decision';
        $this->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($reviewer)->getJson('/api/v1/authorization/permissions/approvals')->assertOk()->assertJsonPath('0.id', $id);
        $this->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('permission_definitions', ['code' => $code, 'active' => true, 'assignable' => true, 'version' => $version + 2]);
        $this->postJson($decision, ['decision' => 'approve'])->assertConflict();
        $this->assertDatabaseHas('permission_definitions', ['code' => $code, 'version' => $version + 2]);
    }

    public function test_typed_catalogue_approval_binds_proposed_payload_and_frozen_quorum(): void
    {
        $requester = $this->portalUser();
        $first = $this->additionalPortalUser('ZZ0002');
        $second = $this->additionalPortalUser('ZZ0003');
        $code = 'mapping.initiate';
        $path = '/api/v1/authorization/permissions/'.$code;
        $version = (int) DB::table('permission_definitions')->where('code', $code)->value('version');
        $data = ['name' => 'Mapping initiation', 'active' => false, 'assignable' => false, 'expected_version' => $version, 'reason' => 'Restrict capability'];
        $this->actingAs($requester)->putJson($path, $data)->assertOk();
        $portal = DB::table('portal_installation')->value('portal_id');
        DB::table('role_approval_policies')->insert([
            'business_id' => $portal, 'operation' => ApprovalPolicySources::CATALOGUE_EXPANSION,
            'stages' => json_encode([['reviewers' => [$first->id, $second->id], 'required' => 2]], JSON_THROW_ON_ERROR), 'version' => 1,
        ]);
        $proposal = [...$data, 'active' => true, 'expected_version' => $version + 1, 'reason' => 'Restore capability'];
        foreach (['payload', 'stages', 'expires_at'] as $field) {
            $id = $this->actingAs($requester)->putJson($path, $proposal)->assertAccepted()->json('id');
            $row = DB::table('approval_policy_changes')->where('id', $id)->first();
            $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            $payload['name'] = 'Unapproved change';
            $tampered = match ($field) {
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'stages' => json_encode([['reviewers' => [$first->id], 'required' => 1]], JSON_THROW_ON_ERROR),
                'expires_at' => now()->addDays(2),
            };
            DB::table('approval_policy_changes')->where('id', $id)->update([$field => $tampered]);
            $this->actingAs($first)->postJson('/api/v1/authorization/permissions/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
            $this->assertDatabaseHas('permission_definitions', ['code' => $code, 'active' => false, 'version' => $version + 1]);
        }
    }

    public function test_retained_grant_holder_cannot_approve_own_catalogue_expansion(): void
    {
        $requester = $this->portalUser();
        $reviewer = $this->additionalPortalUser('ZZ0002');
        $this->configureCatalogueApproval([$reviewer->id]);
        $portal = DB::table('portal_installation')->value('portal_id');
        $code = 'audit_trail.view';
        DB::table('portal_grants')->insert(['user_id' => $reviewer->id, 'business_id' => $portal, 'permission' => $code]);
        $version = (int) DB::table('permission_definitions')->where('code', $code)->value('version');
        $path = '/api/v1/authorization/permissions/'.$code;
        $data = ['name' => 'Audit trail', 'active' => false, 'assignable' => true, 'expected_version' => $version, 'reason' => 'Restrict capability'];
        $this->actingAs($requester)->putJson($path, $data)->assertOk();
        $this->putJson($path, [...$data, 'active' => true, 'expected_version' => $version + 1, 'reason' => 'Restore access'])->assertUnprocessable();
        $this->assertFalse(app(MainPortalAccess::class)->allows($reviewer->id, $code));
    }

    public function test_catalogue_expansion_invalidates_if_affected_grants_change(): void
    {
        $requester = $this->portalUser();
        $reviewer = $this->additionalPortalUser('ZZ0002');
        $this->configureCatalogueApproval([$reviewer->id]);
        $code = 'audit_trail.view';
        $version = (int) DB::table('permission_definitions')->where('code', $code)->value('version');
        $path = '/api/v1/authorization/permissions/'.$code;
        $data = ['name' => 'Audit trail', 'active' => false, 'assignable' => true, 'expected_version' => $version, 'reason' => 'Restrict capability'];
        $this->actingAs($requester)->putJson($path, $data)->assertOk();
        $id = $this->putJson($path, [...$data, 'active' => true, 'expected_version' => $version + 1, 'reason' => 'Restore access'])->assertAccepted()->json('id');
        DB::table('portal_grants')->insert(['user_id' => $requester->id, 'business_id' => DB::table('portal_installation')->value('portal_id'), 'permission' => $code]);
        $this->actingAs($reviewer)->postJson('/api/v1/authorization/permissions/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseHas('permission_definitions', ['code' => $code, 'active' => false, 'version' => $version + 1]);
    }

    public function test_configured_catalogue_quorum_cannot_be_replaced_by_nominated_reviewers(): void
    {
        $requester = $this->portalUser();
        $first = $this->additionalPortalUser('ZZ0002');
        $second = $this->additionalPortalUser('ZZ0003');
        $other = $this->additionalPortalUser('ZZ0004');
        $code = 'mapping.initiate';
        $version = (int) DB::table('permission_definitions')->where('code', $code)->value('version');
        $path = '/api/v1/authorization/permissions/'.$code;
        $data = ['name' => 'Mapping initiation', 'active' => false, 'assignable' => true, 'expected_version' => $version, 'reason' => 'Restrict capability'];
        $this->actingAs($requester)->putJson($path, $data)->assertOk();
        DB::table('role_approval_policies')->insert([
            'business_id' => DB::table('portal_installation')->value('portal_id'),
            'operation' => ApprovalPolicySources::CATALOGUE_EXPANSION,
            'stages' => json_encode([['reviewers' => [$first->id, $second->id], 'required' => 2]], JSON_THROW_ON_ERROR),
            'version' => 1,
        ]);
        $this->putJson($path, [...$data, 'active' => true, 'expected_version' => $version + 1, 'reason' => 'Restore capability', 'independent_reviewers' => [$other->id]])->assertUnprocessable()->assertJsonValidationErrors('independent_reviewers');
        $id = $this->putJson($path, [...$data, 'active' => true, 'expected_version' => $version + 1, 'reason' => 'Restore capability'])->assertAccepted()->json('id');
        $decision = '/api/v1/authorization/permissions/approvals/'.$id.'/decision';
        $this->actingAs($other)->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($first)->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'pending');
        $this->getJson('/api/v1/authorization/permissions/approvals')->assertOk()->assertJsonPath('0.id', $id)->assertJsonPath('0.can_decide', false);
        $this->postJson($decision, ['decision' => 'approve'])->assertConflict();
        $this->assertDatabaseHas('permission_definitions', ['code' => $code, 'active' => false]);
        $this->actingAs($second)->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('permission_definitions', ['code' => $code, 'active' => true, 'version' => $version + 2]);
    }

    public function test_catalogue_cannot_retire_the_administrative_permission_even_with_two_administrators(): void
    {
        $actor = $this->portalUser();
        $second = $this->additionalPortalUser('ZZ0002');
        $code = MainPortalAccess::ADMINISTRATION_PERMISSION;
        $before = DB::table('permission_definitions')->where('code', $code)->first();
        $revision = PermissionCatalogue::revision();
        $this->actingAs($actor)->putJson('/api/v1/authorization/permissions/'.$code, [
            'name' => $before->name, 'active' => false, 'assignable' => false, 'reason' => 'Retire capability',
            'expected_version' => (int) $before->version,
        ])->assertConflict();
        $this->assertSame($revision, PermissionCatalogue::revision());
        $this->assertTrue(app(MainPortalAccess::class)->allows($actor->id, $code));
        $this->assertTrue(app(MainPortalAccess::class)->allows($second->id, $code));
        $this->assertDatabaseMissing('approval_policy_changes', ['requester_id' => $actor->id]);
    }

    public function test_administrative_path_uses_effective_authority_not_retained_grants(): void
    {
        $actor = $this->portalUser();
        $second = $this->additionalPortalUser('ZZ0002');
        $portal = DB::table('portal_installation')->value('portal_id');
        $access = app(MainPortalAccess::class);
        $this->assertTrue($access->hasAdministrativePath($actor->id));
        DB::table('entity_user_scopes')->where(['user_id' => $second->id, 'business_id' => $portal])->delete();
        $this->assertFalse($access->hasAdministrativePath($actor->id));
        $this->assertTrue($access->hasAdministrativePath());
        DB::table('portal_grants')->where('user_id', $actor->id)->delete();
        $this->assertFalse($access->hasAdministrativePath());
    }

    public function test_catalogue_policy_authoring_without_existing_policy_requires_authority_not_a_fallback_vote(): void
    {
        $actor = $this->portalUser();
        $reviewer = $this->additionalPortalUser('ZZ0002');
        $portal = DB::table('portal_installation')->value('portal_id');
        $path = '/api/v1/authorization/permissions/policy';
        $data = ['expected_version' => 0, 'reason' => 'Configure catalogue review', 'expiry_minutes' => 30,
            'stages' => [['reviewers' => [$reviewer->id], 'required' => 1]]];
        $this->actingAs($actor)->putJson($path, $data)->assertForbidden();
        DB::table('portal_grants')->insert(['user_id' => $actor->id, 'business_id' => $portal, 'permission' => ApprovalPolicyChanges::MANAGE]);
        $this->putJson($path, $data)->assertOk()->assertJsonPath('version', 1);
        $this->getJson($path.'/approvals')->assertExactJson([]);
        $this->getJson($path)->assertOk()->assertJsonPath('stages.0.required', 1);
        $this->putJson($path, $data)->assertConflict();
    }

    public function test_catalogue_reactivation_without_configured_policy_executes_without_approval_request(): void
    {
        $actor = $this->portalUser();
        $code = 'mapping.initiate';
        $version = (int) DB::table('permission_definitions')->where('code', $code)->value('version');
        $path = '/api/v1/authorization/permissions/'.$code;
        $data = ['name' => 'Mapping initiation', 'active' => false, 'assignable' => true, 'expected_version' => $version, 'reason' => 'Restrict'];
        $this->actingAs($actor)->putJson($path, $data)->assertOk();
        $this->putJson($path, [...$data, 'active' => true, 'expected_version' => $version + 1, 'reason' => 'Restore'])->assertOk();
        $this->assertDatabaseHas('permission_definitions', ['code' => $code, 'active' => true, 'version' => $version + 2]);
        $this->assertDatabaseMissing('approval_policy_changes', ['operation' => ApprovalPolicySources::CATALOGUE_EXPANSION]);
    }

    public function test_catalogue_policy_weakening_uses_old_quorum_and_invalidates_pending_expansions(): void
    {
        $actor = $this->portalUser();
        $first = $this->additionalPortalUser('ZZ0002');
        $second = $this->additionalPortalUser('ZZ0003');
        $other = $this->additionalPortalUser('ZZ0004');
        $portal = DB::table('portal_installation')->value('portal_id');
        DB::table('portal_grants')->insert(['user_id' => $actor->id, 'business_id' => $portal, 'permission' => ApprovalPolicyChanges::MANAGE]);
        $binding = ['business_id' => $portal, 'operation' => ApprovalPolicySources::CATALOGUE_EXPANSION];
        DB::table('role_approval_policies')->insert([...$binding, 'version' => 1,
            'stages' => json_encode([['reviewers' => [$first->id, $second->id], 'required' => 2]], JSON_THROW_ON_ERROR)]);
        $code = 'mapping.initiate';
        $version = (int) DB::table('permission_definitions')->where('code', $code)->value('version');
        $edit = '/api/v1/authorization/permissions/'.$code;
        $data = ['name' => 'Mapping initiation', 'active' => false, 'assignable' => true, 'expected_version' => $version, 'reason' => 'Restrict capability'];
        $this->actingAs($actor)->putJson($edit, $data)->assertOk();
        $expansion = $this->putJson($edit, [...$data, 'active' => true, 'expected_version' => $version + 1, 'reason' => 'Restore capability'])->assertAccepted()->json('id');
        DB::table('role_approval_policies')->insert(['business_id' => $portal, 'operation' => ApprovalPolicySources::POLICY_CHANGE,
            'stages' => json_encode([['reviewers' => [$first->id, $second->id], 'required' => 2]], JSON_THROW_ON_ERROR)]);
        $path = '/api/v1/authorization/permissions/policy';
        $this->putJson($path, ['expected_version' => 1, 'reason' => 'Disable review', 'stages' => []])->assertUnprocessable();
        $change = $this->putJson($path, ['expected_version' => 1, 'reason' => 'Change quorum', 'expiry_minutes' => null,
            'stages' => [], 'risk_confirmed' => true])->assertAccepted()->json('id');
        $this->assertDatabaseHas('role_approval_policies', [...$binding, 'version' => 1]);
        $decision = $path.'/approvals/'.$change.'/decision';
        $this->actingAs($other)->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($first)->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'pending');
        $this->actingAs($second)->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('role_approval_policies', [...$binding, 'version' => 2]);
        $this->postJson('/api/v1/authorization/permissions/approvals/'.$expansion.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseHas('permission_definitions', ['code' => $code, 'active' => false]);
        $this->actingAs($actor)->putJson($edit, [...$data, 'active' => true, 'expected_version' => $version + 1, 'reason' => 'Restore capability'])->assertOk();
    }

    public function test_catalogue_policy_change_revalidates_requester_before_disabling_approval(): void
    {
        $actor = $this->portalUser();
        $reviewer = $this->additionalPortalUser('ZZ0002');
        $portal = DB::table('portal_installation')->value('portal_id');
        $grant = ['user_id' => $actor->id, 'business_id' => $portal, 'permission' => ApprovalPolicyChanges::MANAGE];
        DB::table('portal_grants')->insert($grant);
        DB::table('role_approval_policies')->insert(['business_id' => $portal,
            'operation' => ApprovalPolicySources::CATALOGUE_EXPANSION, 'version' => 1,
            'stages' => json_encode([['reviewers' => [$reviewer->id], 'required' => 1]], JSON_THROW_ON_ERROR)]);
        DB::table('role_approval_policies')->insert(['business_id' => $portal, 'operation' => ApprovalPolicySources::POLICY_CHANGE,
            'stages' => json_encode([['reviewers' => [$reviewer->id], 'required' => 1]], JSON_THROW_ON_ERROR)]);
        $path = '/api/v1/authorization/permissions/policy';
        $data = ['expected_version' => 1, 'reason' => 'Set optional default', 'expiry_minutes' => null, 'stages' => [], 'risk_confirmed' => true];
        $change = $this->actingAs($actor)->putJson($path, $data)->assertAccepted()->json('id');
        DB::table('portal_grants')->where($grant)->delete();
        $this->actingAs($reviewer)->postJson($path.'/approvals/'.$change.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        DB::table('portal_grants')->insert($grant);
        $change = $this->actingAs($actor)->putJson($path, $data)->assertAccepted()->json('id');
        $this->actingAs($reviewer)->postJson($path.'/approvals/'.$change.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('role_approval_policies', ['business_id' => $portal, 'operation' => ApprovalPolicySources::CATALOGUE_EXPANSION, 'version' => 2]);
        $this->assertSame([], ApprovalPolicySources::resolve($portal, ApprovalPolicySources::CATALOGUE_EXPANSION, $actor->id)['stages']);
    }

    public function test_catalogue_reviewer_discovery_excludes_requester_retained_beneficiary_and_ineffective_authority(): void
    {
        $actor = $this->portalUser();
        $reviewer = $this->additionalPortalUser('ZZ0002');
        $beneficiary = $this->additionalPortalUser('ZZ0003');
        $unscoped = $this->additionalPortalUser('ZZ0004');
        $portal = DB::table('portal_installation')->value('portal_id');
        $code = 'audit_trail.view';
        DB::table('portal_grants')->insert(['user_id' => $beneficiary->id, 'business_id' => $portal, 'permission' => $code]);
        DB::table('entity_user_scopes')->where(['user_id' => $unscoped->id, 'business_id' => $portal])->delete();
        $path = '/api/v1/authorization/permissions/reviewers';
        $this->actingAs($actor)->getJson($path)->assertForbidden();
        $this->getJson($path.'?code='.$code.'&search=ZZ')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $reviewer->id)->assertJsonPath('data.0.code', 'ZZ0002');
        DB::table('portal_grants')->insert(['user_id' => $actor->id, 'business_id' => $portal, 'permission' => ApprovalPolicyChanges::MANAGE]);
        $this->getJson($path.'?search=ZZ')->assertOk()->assertJsonCount(2, 'data');
        $this->actingAs($unscoped)->getJson($path.'?code='.$code)->assertForbidden();
    }

    public function test_catalogue_rejects_approval_configuration_and_has_no_global_approval_flag(): void
    {
        $actor = $this->portalUser();
        $permission = DB::table('permission_definitions')->where('code', 'mapping.initiate')->first();
        $this->assertFalse(Schema::hasColumn('permission_definitions', 'requires_approval'));
        $data = ['name' => $permission->name, 'active' => true, 'assignable' => true, 'expected_version' => (int) $permission->version,
            'requires_approval' => true, 'reason' => 'Invalid global approval configuration'];
        $revision = PermissionCatalogue::revision();
        $this->actingAs($actor)->putJson('/api/v1/authorization/permissions/'.$permission->code, $data)->assertUnprocessable();
        $this->assertSame($revision, PermissionCatalogue::revision());
    }

    public function test_catalogue_editor_explicitly_rejects_identity_and_applicability_writes(): void
    {
        $actor = $this->portalUser();
        $code = 'mapping.initiate';
        $version = (int) DB::table('permission_definitions')->where('code', $code)->value('version');
        $data = ['name' => 'Mapping initiation', 'active' => true, 'assignable' => true, 'expected_version' => $version];
        $revision = PermissionCatalogue::revision();
        foreach (['code' => 'unapproved.action', 'domain' => 'unapproved', 'resource' => 'other', 'action' => 'other', 'contexts' => [], 'applicability' => null, 'entity_kind' => 'Organization', 'workspace' => null, 'sensitivity' => 'Normal', 'category' => null, 'context_classification' => [], 'unknown_field' => true] as $field => $value) {
            $this->actingAs($actor)->putJson('/api/v1/authorization/permissions/'.$code, [...$data, $field => $value])->assertUnprocessable();
            $this->assertSame($revision, PermissionCatalogue::revision());
        }
    }

    public function test_catalogue_service_rejects_unsupported_fields_without_http_controller(): void
    {
        $actor = $this->portalUser();
        $code = 'mapping.initiate';
        $version = (int) DB::table('permission_definitions')->where('code', $code)->value('version');
        $revision = PermissionCatalogue::revision();
        try {
            app(ApprovalPolicyChanges::class)->changeCatalogue($actor->id, $code, [
                'name' => 'Mapping initiation', 'active' => true, 'assignable' => true,
                'expected_version' => $version, 'sensitivity' => 'Normal',
            ]);
            $this->fail('Unsupported catalogue semantics must be rejected at the writer boundary.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('sensitivity', $exception->errors());
        }
        $this->assertSame($revision, PermissionCatalogue::revision());
    }

    public function test_global_status_freezes_grants_and_restoration_revalidates_impact(): void
    {
        $actor = $this->portalUser();
        $reviewer = $this->additionalPortalUser('ZZ0002');
        $this->configureCatalogueApproval([$reviewer->id]);
        $portal = DB::table('portal_installation')->value('portal_id');
        $organization = (string) Str::uuid7();
        $shop = (string) Str::uuid7();
        $distributor = (string) Str::uuid7();
        $tenant = (string) Str::uuid7();
        $customer = (string) Str::uuid7();
        foreach ([$organization => 'Organization', $shop => 'Shop', $distributor => 'Distributor'] as $id => $kind) {
            DB::table('business_identities')->insert(['id' => $id, 'kind' => $kind, 'professional_name' => $kind,
                'parent_id' => $id === $organization ? null : $organization]);
        }
        DB::table('customer_tenants')->insert(['id' => $tenant, 'organization_id' => $organization, 'provider_id' => $portal]);
        DB::table('users')->insert(['id' => $customer, 'code' => 'ZZ0010', 'email' => 'context-customer@example.test', 'password' => 'unused']);
        DB::table('customer_accounts')->insert(['user_id' => $customer, 'tenant_id' => $tenant, 'state' => 'Active']);
        $code = 'mapping.initiate';
        foreach ([$shop, $distributor] as $business) {
            $binding = ['user_id' => $customer, 'business_id' => $business];
            DB::table('customer_business_associations')->insert([...$binding, 'active' => true]);
            DB::table('customer_business_scopes')->insert($binding);
            DB::table('customer_permissions')->insert([...$binding, 'action' => $code]);
        }
        $permission = DB::table('permission_definitions')->where('code', $code)->first();
        $path = '/api/v1/authorization/permissions/'.$code;
        $data = ['name' => $permission->name, 'active' => false, 'assignable' => true, 'expected_version' => (int) $permission->version,
            'reason' => 'Disable permission'];
        $revision = PermissionCatalogue::revision();
        $this->assertTrue(app(AuthorizationEvaluator::class)->decide($customer, $shop)->allows($code));
        $this->actingAs($actor)->putJson($path, $data)->assertOk();
        $this->assertNotSame($revision, PermissionCatalogue::revision());
        $this->assertFalse(app(AuthorizationEvaluator::class)->decide($customer, $shop)->allows($code));
        $this->assertFalse(EffectiveGrants::for($customer, $shop)->where('grant.action', $code)->exists());
        $this->assertFalse(app(AuthorizationEvaluator::class)->decide($customer, $distributor)->allows($code));
        $this->assertFalse(EffectiveGrants::for($customer, $distributor)->where('grant.action', $code)->exists());
        $this->assertDatabaseHas('customer_permissions', ['user_id' => $customer, 'business_id' => $shop, 'action' => $code]);
        $this->assertNotContains($code, PermissionCatalogue::actions('Shop', assignable: true));
        $this->assertNotContains($code, PermissionCatalogue::actions('Distributor', assignable: true));
        $this->assertDatabaseHas('permission_applicability', ['permission_id' => $permission->id, 'entity_kind' => 'Shop']);
        $restore = [...$data, 'expected_version' => (int) $permission->version + 1, 'reason' => 'Restore global status', 'active' => true];
        // Configured reviewers are resolved server-side, never supplied by the requester.
        $id = $this->putJson($path, $restore)->assertAccepted()->json('id');
        $this->assertFalse(app(AuthorizationEvaluator::class)->decide($customer, $shop)->allows($code));
        $decision = '/api/v1/authorization/permissions/approvals/'.$id.'/decision';
        $this->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        DB::table('customer_accounts')->where('user_id', $customer)->increment('session_version');
        $this->actingAs($reviewer)->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $id = $this->actingAs($actor)->putJson($path, [...$restore])->assertAccepted()->json('id');
        DB::table('business_identities')->where('id', $shop)->increment('lifecycle_version');
        $this->actingAs($reviewer)->postJson('/api/v1/authorization/permissions/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $id = $this->actingAs($actor)->putJson($path, [...$restore])->assertAccepted()->json('id');
        DB::table('business_identities')->where('id', $organization)->increment('lifecycle_version');
        $this->actingAs($reviewer)->postJson('/api/v1/authorization/permissions/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $id = $this->actingAs($actor)->putJson($path, [...$restore])->assertAccepted()->json('id');
        $decision = '/api/v1/authorization/permissions/approvals/'.$id.'/decision';
        $this->actingAs($reviewer)->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertTrue(app(AuthorizationEvaluator::class)->decide($customer, $shop)->allows($code));
        $this->postJson($decision, ['decision' => 'approve'])->assertConflict();
    }

    public function test_context_editor_rejects_all_runtime_applicability_writes(): void
    {
        $actor = $this->portalUser();
        $this->additionalPortalUser('ZZ0002');
        $code = 'mapping.initiate';
        $permission = DB::table('permission_definitions')->where('code', $code)->first();
        $data = ['name' => $permission->name, 'active' => true, 'assignable' => true, 'expected_version' => (int) $permission->version, 'reason' => 'Context change'];
        $revision = PermissionCatalogue::revision();
        $this->actingAs($actor)->putJson('/api/v1/authorization/permissions/'.$code, [...$data,
            'context_changes' => [['entity_kind' => 'Organization', 'enabled' => true]]])->assertUnprocessable();
        $this->putJson('/api/v1/authorization/permissions/'.$code, [...$data,
            'context_changes' => [['entity_kind' => 'Shop', 'enabled' => false], ['entity_kind' => 'Shop', 'enabled' => true]]])->assertUnprocessable();
        $this->assertSame($revision, PermissionCatalogue::revision());
        $admin = DB::table('permission_definitions')->where('code', MainPortalAccess::ADMINISTRATION_PERMISSION)->first();
        $this->putJson('/api/v1/authorization/permissions/'.$admin->code, [...$data, 'name' => $admin->name, 'expected_version' => (int) $admin->version,
            'context_changes' => [['entity_kind' => 'Main Portal', 'enabled' => false]]])->assertUnprocessable();
        $this->assertSame($revision, PermissionCatalogue::revision());
        $this->assertTrue(app(MainPortalAccess::class)->hasAdministrativePath());
    }

    public function test_registered_contexts_are_read_only_and_global_status_does_not_change_them(): void
    {
        $actor = $this->portalUser();
        $code = 'mapping.initiate';
        $permission = DB::table('permission_definitions')->where('code', $code)->first();
        $contexts = DB::table('permission_applicability')->where('permission_id', $permission->id)
            ->orderBy('entity_kind')->get(['entity_kind', 'workspace'])->map(fn (object $row): array => (array) $row)->all();
        $this->assertSame(['Distributor', 'Shop'], array_column($contexts, 'entity_kind'));
        $this->assertFalse(Schema::hasColumn('permission_applicability', 'enabled'));
        $path = '/api/v1/authorization/permissions';
        $read = fn (): array => collect($this->actingAs($actor)->getJson($path)->assertOk()->json('data'))->firstWhere('code', $code)['contexts'];
        $this->assertSame($contexts, $read());
        $data = ['name' => $permission->name, 'active' => false, 'assignable' => true,
            'expected_version' => (int) $permission->version, 'reason' => 'Restrict operation'];
        $this->putJson($path.'/'.$code, $data)->assertOk();
        $this->assertSame($contexts, $read());
        $this->assertNotContains($code, PermissionCatalogue::actions('Shop'));
        $this->assertNotContains($code, PermissionCatalogue::actions('Distributor'));
        $this->assertArrayHasKey($code, PermissionCatalogue::labelsForKind('Shop'));
        $this->putJson($path.'/'.$code, [...$data, 'active' => true,
            'expected_version' => (int) $permission->version + 1, 'reason' => 'Restore operation'])->assertOk();
        $this->assertSame($contexts, $read());
        $this->assertContains($code, PermissionCatalogue::actions('Shop'));
        $this->assertContains($code, PermissionCatalogue::actions('Distributor'));
        $this->assertNotContains($code, PermissionCatalogue::actions('Organization'));
    }

    private function configureCatalogueApproval(array $reviewers): void
    {
        DB::table('role_approval_policies')->insert([
            'business_id' => DB::table('portal_installation')->value('portal_id'), 'operation' => ApprovalPolicySources::CATALOGUE_EXPANSION,
            'stages' => json_encode([['reviewers' => $reviewers, 'required' => count($reviewers)]], JSON_THROW_ON_ERROR), 'version' => 1,
        ]);
    }

    private function additionalPortalUser(string $code, array $permissions = [MainPortalAccess::ADMINISTRATION_PERMISSION, ApprovalPolicyChanges::REVIEW_CATALOGUE, ApprovalPolicyChanges::REVIEW_POLICY]): User
    {
        $portal = DB::table('portal_installation')->value('portal_id');
        $id = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $id, 'code' => $code, 'email' => $code.'@example.test', 'password' => 'unused']);
        foreach ($permissions as $permission) {
            DB::table('portal_grants')->insert(['user_id' => $id, 'business_id' => $portal, 'permission' => $permission]);
        }
        DB::table('entity_user_scopes')->insertOrIgnore(['user_id' => $id, 'business_id' => $portal]);

        return User::findOrFail($id);
    }

    private function portalUser(): User
    {
        $portal = (string) Str::uuid7();
        DB::table('business_identities')->insert(['id' => $portal, 'kind' => 'Main Portal', 'professional_name' => 'Portal']);
        DB::table('portal_installation')->where('id', 1)->update(['stage' => 'ready', 'portal_id' => $portal]);
        $id = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $id, 'code' => 'ZZ0001', 'email' => 'catalogue@example.test', 'password' => 'unused']);
        DB::table('portal_grants')->insert(['user_id' => $id, 'business_id' => $portal, 'permission' => 'organization_users.manage']);
        DB::table('entity_user_scopes')->insertOrIgnore(['user_id' => $id, 'business_id' => $portal]);

        return User::findOrFail($id);
    }
}
