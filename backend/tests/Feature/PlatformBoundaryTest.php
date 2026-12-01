<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Accounts\PortalOwnerRecovery;
use App\Approval\ApprovalPolicySources;
use App\Authorization\AuthorizationEvaluator;
use App\Authorization\CustomerPermissionGrants;
use App\Authorization\EffectiveGrants;
use App\Authorization\EntityRoleAccess;
use App\Authorization\MainPortalAccess;
use App\Authorization\ProviderAccess;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\CreatesMappingRecords;
use Tests\TestCase;

/** D1/D2: the same independent mandatory boundary applies to every effective grant source. */
final class PlatformBoundaryTest extends TestCase
{
    use CreatesMappingRecords, RefreshDatabase;

    private string $portal;

    private string $provider;

    private string $organization;

    private string $shop;

    private string $tenant;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->portal = $this->entity('Main Portal');
        $this->provider = $this->entity('Sub-Portal', $this->portal);
        $this->organization = $this->entity('Organization');
        $this->shop = $this->entity('Shop', $this->organization);
        DB::table('portal_installation')->where('id', 1)->update(['portal_id' => $this->portal, 'stage' => 'ready']);
        $this->tenant = (string) Str::uuid7();
        DB::table('customer_tenants')->insert(['id' => $this->tenant, 'organization_id' => $this->organization, 'provider_id' => $this->provider]);
    }

    private function entity(string $kind, ?string $parent = null): string
    {
        $id = (string) Str::uuid7();
        DB::table('business_identities')->insert(['id' => $id, 'kind' => $kind, 'professional_name' => $kind, 'parent_id' => $parent]);

        return $id;
    }

    private function user(): string
    {
        $id = (string) Str::uuid7();
        $code = sprintf('PB%04d', ++$this->sequence);
        DB::table('users')->insert(['id' => $id, 'code' => $code, 'email' => $code.'@test.invalid', 'password' => 'unused']);

        return $id;
    }

    private function role(string $user, string $business, string $action): string
    {
        $id = (string) Str::uuid7();
        DB::table('organization_business_roles')->insert(['id' => $id, 'business_id' => $business, 'name' => $id]);
        DB::table('organization_role_permissions')->insert(['role_id' => $id, 'action' => $action]);
        DB::table('organization_role_assignments')->insert(['role_id' => $id, 'user_id' => $user]);

        return $id;
    }

    private function scope(string $user, string $business): array
    {
        return ['user_id' => $user, 'business_id' => $business];
    }

    private function customer(string $user, string $business, bool $scope): void
    {
        DB::table('customer_accounts')->insert(['user_id' => $user, 'tenant_id' => $this->tenant, 'state' => 'Active']);
        DB::table('customer_business_associations')->insert([...$this->scope($user, $business), 'active' => true]);
        if ($scope) {
            DB::table('customer_business_scopes')->insert($this->scope($user, $business));
        }
    }

    private function deny(string $user, string $business, string $action, string $actor): string
    {
        $id = (string) Str::uuid7();
        DB::table('entity_permission_denies')->insert([
            'id' => $id, 'user_id' => $user, 'business_id' => $business, 'action' => $action,
            'reason' => 'boundary regression', 'created_by' => $actor,
        ]);

        return $id;
    }

    public function test_main_portal_scope_is_required_for_direct_role_and_combined_grants(): void
    {
        $portal = app(MainPortalAccess::class);
        $action = 'organization_users.manage';
        foreach (['direct', 'role', 'combined'] as $source) {
            $user = $this->user();
            if ($source !== 'role') {
                DB::table('portal_grants')->insert([...$this->scope($user, $this->portal), 'permission' => $action]);
            }
            if ($source !== 'direct') {
                $this->role($user, $this->portal, $action);
            }
            $listed = fn (): bool => $portal->grantsFor($user)->where('permission', $action)->exists();
            $this->assertFalse($portal->allows($user, $action), $source);
            $this->assertFalse($listed(), $source);
            $this->actingAs(User::findOrFail($user))->getJson('/api/v1/authorization/permissions')->assertForbidden();
            DB::table('entity_user_scopes')->insert($this->scope($user, $this->portal));
            $this->assertTrue($portal->allows($user, $action), $source);
            $this->assertTrue($listed(), $source);
            $this->getJson('/api/v1/authorization/permissions')->assertOk();
            DB::table('entity_user_scopes')->where($this->scope($user, $this->portal))->delete();
            $this->assertFalse($portal->allows($user, $action), $source);
            $this->assertFalse($listed(), $source);
            $this->getJson('/api/v1/authorization/permissions')->assertForbidden();
        }
    }

    public function test_sub_portal_scope_is_required_for_direct_role_and_combined_grants(): void
    {
        $providers = app(ProviderAccess::class);
        $action = ProviderAccess::DIRECTORY;
        foreach (['direct', 'role', 'combined'] as $source) {
            $user = $this->user();
            DB::table('provider_accounts')->insert(['user_id' => $user, 'provider_id' => $this->provider, 'state' => 'Active']);
            if ($source !== 'role') {
                DB::table('provider_account_permissions')->insert(['user_id' => $user, 'permission' => $action]);
            }
            if ($source !== 'direct') {
                $this->role($user, $this->provider, $action);
            }
            $this->assertFalse($providers->allows($user, $this->provider, $action), $source);
            $this->assertNull($providers->directoryFor($user));
            DB::table('entity_user_scopes')->insert($this->scope($user, $this->provider));
            $this->assertTrue($providers->allows($user, $this->provider, $action), $source);
            $this->assertSame($this->provider, $providers->directoryFor($user)?->id);
            DB::table('entity_user_scopes')->where($this->scope($user, $this->provider))->delete();
            $this->assertFalse($providers->allows($user, $this->provider, $action), $source);
            $this->assertNull($providers->directoryFor($user));
        }
    }

    public function test_portal_administration_cannot_bypass_deny_or_scope_removal(): void
    {
        $user = $this->user();
        $actor = $this->user();
        $action = 'organization_users.manage';
        DB::table('portal_grants')->insert([...$this->scope($user, $this->portal), 'permission' => $action]);
        $this->role($user, $this->portal, $action);
        DB::table('entity_user_scopes')->insert($this->scope($user, $this->portal));
        $access = app(EntityRoleAccess::class);
        $this->assertTrue($access->portal($user));
        $this->assertTrue($access->manages($user, $this->shop));
        $this->assertTrue($access->canGrant($user, $this->shop, ['mapping.initiate']));
        $operation = ApprovalPolicySources::DENY_REMOVE;
        $reviewPermission = EntityRoleAccess::RESTRICTION_REVIEW_PERMISSIONS[$operation];
        $this->assertFalse($access->canReviewRestriction($user, $this->shop, $operation, 'mapping.initiate'));
        DB::table('portal_grants')->insert([...$this->scope($user, $this->portal), 'permission' => $reviewPermission]);
        $this->assertTrue($access->canReviewRestriction($user, $this->shop, $operation, 'mapping.initiate'));
        $deny = $this->deny($user, $this->portal, $action, $actor);
        $this->assertFalse($access->portal($user));
        $this->assertFalse($access->manages($user, $this->shop));
        $this->assertFalse($access->canGrant($user, $this->shop, ['mapping.initiate']));
        $this->assertTrue($access->canReviewRestriction($user, $this->shop, $operation, 'mapping.initiate'));
        $reviewDeny = $this->deny($user, $this->portal, $reviewPermission, $actor);
        $this->assertFalse($access->canReviewRestriction($user, $this->shop, $operation, 'mapping.initiate'));
        DB::table('entity_permission_denies')->where('id', $reviewDeny)->delete();
        $this->actingAs(User::findOrFail($user))->getJson("/api/v1/entities/{$this->shop}/roles")->assertForbidden();
        DB::table('entity_permission_denies')->where('id', $deny)->delete();
        $this->assertTrue($access->portal($user));
        DB::table('entity_user_scopes')->where($this->scope($user, $this->portal))->delete();
        $this->assertFalse($access->portal($user));
        $this->assertFalse($access->canReviewRestriction($user, $this->shop, $operation, 'mapping.initiate'));
    }

    public function test_provider_account_cannot_use_portal_grants_even_with_a_portal_scope(): void
    {
        $user = $this->user();
        DB::table('provider_accounts')->insert(['user_id' => $user, 'provider_id' => $this->provider, 'state' => 'Active']);
        DB::table('portal_grants')->insert([...$this->scope($user, $this->portal), 'permission' => 'organization_users.manage']);
        DB::table('entity_user_scopes')->insert($this->scope($user, $this->portal));
        $this->assertFalse(app(MainPortalAccess::class)->allows($user, 'organization_users.manage'));
        $this->assertFalse(app(MainPortalAccess::class)->grantsFor($user)->exists());
        $this->assertFalse(app(EntityRoleAccess::class)->portal($user));
    }

    public function test_conflicting_customer_and_provider_bindings_disable_every_effective_path(): void
    {
        $user = $this->user();
        $this->customer($user, $this->organization, true);
        DB::table('customer_permissions')->insert([...$this->scope($user, $this->organization), 'action' => 'clients.activate']);
        $this->role($user, $this->organization, 'organization_users.recover');
        $this->assertTrue(CustomerPermissionGrants::forUser($user)->exists());
        $this->assertSame('Active', ProviderAccess::sessionAccount($user)?->state);

        // Database integrity rejects the contradictory context before lookup-order ambiguity can persist.
        $this->expectException(\Throwable::class);
        DB::table('provider_accounts')->insert(['user_id' => $user, 'provider_id' => $this->provider, 'state' => 'Active']);
        DB::table('provider_account_permissions')->insert(['user_id' => $user, 'permission' => ProviderAccess::DIRECTORY]);
        DB::table('entity_user_scopes')->insert($this->scope($user, $this->provider));
        $this->assertFalse(EffectiveGrants::for($user, null)->exists());
        $this->assertFalse(CustomerPermissionGrants::forUser($user)->exists());
        $this->assertFalse(app(EntityRoleAccess::class)->eligible($user, $this->organization));
        $this->assertFalse(app(EntityRoleAccess::class)->allows($user, $this->organization, 'clients.activate'));
        $this->assertFalse(app(EntityRoleAccess::class)->allows($user, $this->organization, 'organization_users.recover'));
        $this->assertFalse(app(ProviderAccess::class)->allows($user, $this->provider, ProviderAccess::DIRECTORY));
        $this->assertNull(app(ProviderAccess::class)->directoryFor($user));
        $this->assertSame('Suspended', ProviderAccess::sessionAccount($user)?->state);
        $this->assertDatabaseHas('customer_permissions', [...$this->scope($user, $this->organization), 'action' => 'clients.activate']);
        $this->assertDatabaseHas('provider_account_permissions', ['user_id' => $user, 'permission' => ProviderAccess::DIRECTORY]);

        $password = 'test-only-customer-password';
        DB::table('users')->where('id', $user)->update(['password' => Hash::make($password)]);
        $identity = DB::table('users')->where('id', $user)->first(['code', 'email']);
        $this->postJson('/api/v1/login', ['code' => $identity->code, 'email' => $identity->email, 'password' => $password])->assertUnauthorized();

        // Correcting the invalid fixture restores only the original independently scoped grants.
        DB::table('provider_account_permissions')->where('user_id', $user)->delete();
        DB::table('provider_accounts')->where('user_id', $user)->delete();
        $this->assertTrue(app(EntityRoleAccess::class)->allows($user, $this->organization, 'clients.activate'));
        $this->assertFalse(app(ProviderAccess::class)->allows($user, $this->provider, ProviderAccess::DIRECTORY));
        $this->assertSame('Active', ProviderAccess::sessionAccount($user)?->state);
    }

    public function test_installed_owner_collision_is_neither_live_authority_nor_a_console_recovery_path(): void
    {
        $owner = $this->user();
        DB::table('portal_installation')->where('id', 1)->update(['owner_user_id' => $owner]);
        DB::table('entity_user_scopes')->insert($this->scope($owner, $this->portal));
        DB::table('portal_grants')->insert([...$this->scope($owner, $this->portal), 'permission' => MainPortalAccess::ADMINISTRATION_PERMISSION]);
        $this->assertTrue(app(MainPortalAccess::class)->hasAdministrativePath());
        $this->assertTrue(app(PortalOwnerRecovery::class)->hasRecoverableAdministrativePath());
        $this->expectException(\Throwable::class);
        $this->customer($owner, $this->organization, true);
        DB::table('customer_permissions')->insert([...$this->scope($owner, $this->organization), 'action' => 'clients.activate']);
        $this->assertFalse(EffectiveGrants::for($owner, null)->exists());
        $this->assertFalse(app(MainPortalAccess::class)->hasAdministrativeOrRecoveryPath());
        $this->assertSame('Suspended', ProviderAccess::sessionAccount($owner)?->state);
        $this->assertDatabaseHas('portal_installation', ['id' => 1, 'owner_user_id' => $owner]);
        $this->assertDatabaseHas('portal_grants', [...$this->scope($owner, $this->portal), 'permission' => MainPortalAccess::ADMINISTRATION_PERMISSION]);
    }

    public function test_another_customer_scope_cannot_satisfy_the_grantee_boundary(): void
    {
        $grantee = $this->user();
        $other = $this->user();
        $this->customer($grantee, $this->organization, false);
        $this->customer($other, $this->organization, true);
        DB::table('customer_permissions')->insert([...$this->scope($grantee, $this->organization), 'action' => 'clients.activate']);
        $this->assertFalse(CustomerPermissionGrants::forUser($grantee)->exists());
        $this->assertFalse(EffectiveGrants::for($grantee, $this->organization)->exists());
        $this->assertFalse(app(EntityRoleAccess::class)->allows($grantee, $this->organization, 'clients.activate'));
        DB::table('customer_business_scopes')->insert($this->scope($grantee, $this->organization));
        $this->assertTrue(CustomerPermissionGrants::forUser($grantee)->exists());
        $this->assertTrue(app(EntityRoleAccess::class)->allows($grantee, $this->organization, 'clients.activate'));
        DB::table('permission_definitions')->where('code', 'clients.activate')->update(['active' => false]);
        $this->assertFalse(CustomerPermissionGrants::forUser($grantee)->exists());
        $this->assertFalse(app(EntityRoleAccess::class)->allows($grantee, $this->organization, 'clients.activate'));
    }

    public function test_customer_discovery_rejects_suspended_parent_and_archived_roles(): void
    {
        $user = $this->user();
        $this->customer($user, $this->shop, true);
        $role = $this->role($user, $this->shop, 'mapping.initiate');
        $this->assertTrue(CustomerPermissionGrants::forUser($user)->exists());
        DB::table('business_identities')->where('id', $this->organization)->update(['operational_state' => 'Suspended']);
        $this->assertFalse(CustomerPermissionGrants::forUser($user)->exists());
        $this->assertFalse(app(EntityRoleAccess::class)->allows($user, $this->shop, 'mapping.initiate'));
        DB::table('business_identities')->where('id', $this->organization)->update(['operational_state' => 'Active']);
        $this->assertTrue(CustomerPermissionGrants::forUser($user)->exists());
        DB::table('organization_business_roles')->where('id', $role)->update(['archived' => true]);
        $this->assertFalse(CustomerPermissionGrants::forUser($user)->exists());
        $this->assertFalse(app(EntityRoleAccess::class)->allows($user, $this->shop, 'mapping.initiate'));
    }

    public function test_record_waiver_cannot_survive_scope_revocation_or_waive_without_target(): void
    {
        $user = $this->user();
        $actor = $this->user();
        $this->customer($user, $this->shop, true);
        DB::table('customer_permissions')->insert([...$this->scope($user, $this->shop), 'action' => 'mapping.history.view']);
        $deny = $this->deny($user, $this->shop, 'mapping.history.view', $actor);
        $target = $this->mappingRecord($this->shop);
        foreach ([null, $target] as $id) {
            DB::table('entity_deny_exceptions')->insert([
                'id' => (string) Str::uuid7(), 'deny_id' => $deny, ...$this->scope($user, $this->shop),
                'action' => 'mapping.history.view', 'scope' => 'record', 'target_id' => $id, 'reason' => 'test carve-out',
                'granted_by' => $actor, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $decision = app(AuthorizationEvaluator::class)->decide($user, $this->shop);
        $this->assertFalse($decision->allows('mapping.history.view'));
        $this->assertTrue($decision->allows('mapping.history.view', $target));
        DB::table('customer_business_scopes')->where($this->scope($user, $this->shop))->delete();
        $this->assertFalse($decision->allows('mapping.history.view', $target));
        $this->assertFalse(app(EntityRoleAccess::class)->allows($user, $this->shop, 'mapping.history.view', $target));
    }
}
