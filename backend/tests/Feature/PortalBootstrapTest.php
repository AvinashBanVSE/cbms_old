<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Accounts\PortalOwnerRecovery;
use App\Authorization\EntityRoles;
use App\Authorization\MainPortalAccess;
use App\Authorization\ScopeAdministration;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class PortalBootstrapTest extends TestCase
{
    use RefreshDatabase;

    private const CODE = 'installation-test-secret-at-least-32-characters';

    protected function setUp(): void
    {
        parent::setUp();
        config(['portal.setup_digest' => hash('sha256', self::CODE)]);
        $this->mock(UncompromisedVerifier::class)->shouldReceive('verify')->andReturn(true);
    }

    public function test_setup_requires_deployment_secret(): void
    {
        $this->postJson('/api/v1/installation/setup')->assertForbidden();
        $this->assertDatabaseCount('business_identities', 0);
    }

    public function test_owner_can_sign_in_and_read_catalogue_after_setup(): void
    {
        config(['session.driver' => 'database']);
        $headers = ['X-Setup-Code' => self::CODE];
        $portal = ['legal_name' => 'Portal Operator', 'professional_name' => 'CBM'];
        $credentials = ['email' => 'owner@example.test', 'password' => 'Only-for-automated-tests-879'];
        $this->postJson('/api/v1/installation/owner', [], $headers)->assertConflict();
        $this->postJson('/api/v1/installation/setup', $portal, $headers)->assertCreated();
        $this->postJson('/api/v1/installation/setup', $portal, $headers)->assertConflict();
        $this->postJson('/api/v1/installation/owner', [
            'name' => 'Owner', ...$credentials, 'password' => str_repeat('अ', 25),
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors(['password']);
        $this->assertDatabaseCount('users', 0);
        $owner = $this->postJson('/api/v1/installation/owner', ['name' => 'Owner', ...$credentials], $headers)->assertCreated();
        $this->assertMatchesRegularExpression('/^[A-Z]{2}[0-9]{4}$/', $owner->json('user_code'));
        $this->getJson('/api/v1/services/categories')->assertUnauthorized();
        $this->getJson('/api/v1/global-business-settings')->assertUnauthorized();
        $this->getJson('/api/v1/workspace-access')->assertUnauthorized();
        $this->postJson('/api/v1/installation/owner', [], $headers)->assertConflict();
        $this->postJson('/api/v1/login', ['code' => $owner->json('user_code'), ...$credentials, 'password' => 'invalid'])->assertUnauthorized();
        $this->assertDatabaseHas('portal_events', ['action' => 'login.failed']);
        $this->postJson('/api/v1/login', ['code' => $owner->json('user_code'), ...$credentials])->assertNoContent();
        $this->assertDatabaseHas('sessions', [
            'user_id' => DB::table('users')->where('code', $owner->json('user_code'))->value('id'),
        ]);
        $this->getJson('/api/v1/services/categories')->assertOk()->assertJsonCount(15);
        $this->getJson('/api/v1/workspace-access')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['administration' => ['services', 'businesses', 'identities', 'users', 'commercial', 'provider_users', 'audit', 'business_settings'], 'mapping_contexts' => [], 'delegations' => []]);
        $this->getJson('/api/v1/audit-trail')->assertOk();
        $this->getJson('/api/v1/global-business-settings')->assertOk()->assertExactJson([
            'stable_core' => [
                'country' => 'IN', 'currency' => 'INR', 'time_zone' => 'Asia/Kolkata',
                'number_grouping' => 'Indian', 'calendar' => 'Gregorian', 'measurement_system' => 'Metric',
            ],
            'platform_defaults' => ['language' => 'en', 'financial_year_start' => '04-01', 'financial_year_end' => '03-31'],
            'reference_data' => [
                'units' => ['mass' => ['kg', 'g', 't'], 'length' => ['m', 'cm', 'mm'], 'volume' => ['L', 'mL'], 'area' => ['m²', 'ft²', 'acre']],
                'address_fields' => ['locality', 'district', 'state_or_union_territory', 'pin_code'],
            ],
        ]);
        $postal = '/api/v1/global-business-settings/postal-locations';
        $this->getJson($postal.'?pin_code=411001')->assertServiceUnavailable();
        $directory = tempnam(sys_get_temp_dir(), 'cbm-postal-');
        try {
            file_put_contents($directory, 'CircleName,OfficeName,Pincode,District,StateName
Example,Test Office,411001,Test District,MAHARASHTRA
Example,Second Office,411001,Test District,MAHARASHTRA
');
            $this->artisan('reference:import-postal', ['file' => $directory])->assertSuccessful();
            $this->getJson($postal.'?pin_code=411001')->assertOk()->assertJsonCount(2, 'data')
                ->assertJsonPath('data.0.office', 'Second Office');
            $this->getJson($postal.'?pin_code=999999')->assertOk()->assertJsonCount(0, 'data');
            file_put_contents($directory, 'OfficeName,Pincode,District,StateName
Broken,123,Bad,Invalid
');
            $this->artisan('reference:import-postal', ['file' => $directory])->assertFailed();
            $this->getJson($postal.'?pin_code=411001')->assertOk()->assertJsonCount(2, 'data');
        } finally {
            unlink($directory);
        }
        $pinFormat = '/api/v1/global-business-settings/pin-format';
        $this->getJson($pinFormat.'?pin_code=411001')
            ->assertOk()->assertExactJson(['pin_code' => '411001', 'validation' => 'format']);
        $this->getJson($pinFormat.'?pin_code=41101')->assertUnprocessable()->assertJsonValidationErrors('pin_code');
        $conversion = '/api/v1/global-business-settings/unit-conversion';
        $this->getJson($conversion.'?quantity=2&from=kg&to=g')->assertOk()->assertExactJson(['quantity' => 2000, 'unit' => 'g']);
        $this->getJson($conversion.'?quantity=2&from=kg&to=m')->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->postJson('/api/v1/global-business-settings', ['currency' => 'USD'])->assertMethodNotAllowed();
        $service = ['category' => 'B1', 'name' => 'Delivery', 'purpose' => 'Deliver approved messages', 'scopes' => ['Tenant-scoped', 'Business-context-scoped']];
        $id = $this->postJson('/api/v1/services', $service)->assertCreated()->json('id');
        $this->getJson('/api/v1/services')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->postJson('/api/v1/services', $service)->assertConflict();
        $capabilities = "/api/v1/services/{$id}/capabilities";
        $this->postJson($capabilities, ['name' => 'Email', 'purpose' => 'Deliver email'])->assertCreated();
        $restricted = ['name' => 'Restricted delivery', 'purpose' => 'Deliver within the business'];
        $this->postJson($capabilities, [...$restricted, 'scopes' => ['Ecosystem-wide']])
            ->assertUnprocessable()->assertJsonValidationErrors('scopes.0');
        $this->postJson($capabilities, [...$restricted, 'scopes' => ['Business-context-scoped']])->assertCreated();
        $this->getJson($capabilities)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'Email')->assertJsonPath('data.0.scope_source', 'service')
            ->assertJsonPath('data.0.effective_scopes', ['Tenant-scoped', 'Business-context-scoped'])
            ->assertJsonPath('data.1.name', 'Restricted delivery')->assertJsonPath('data.1.scope_source', 'capability')
            ->assertJsonPath('data.1.effective_scopes', ['Business-context-scoped']);
        $this->getJson('/api/v1/services/018f0000-0000-7000-8000-000000000000/capabilities')->assertNotFound();
        $other = $this->postJson('/api/v1/services', [...$service, 'name' => 'Other'])->assertCreated()->json('id');
        $this->getJson("/api/v1/services/{$other}/capabilities")->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/businesses')->assertOk()->assertJsonPath('data.0.kind', 'Main Portal');
        $this->postJson('/api/v1/businesses', [
            'kind' => 'Organization', 'legal_name' => 'Customer Ltd', 'professional_name' => 'Customer',
            'provider_id' => DB::table('portal_installation')->value('portal_id'), 'new_owner_name' => 'Customer owner',
        ])->assertCreated();
        DB::table('portal_grants')->where('permission', '!=', 'commercial.manage')->delete();
        $this->getJson('/api/v1/workspace-access')->assertOk()
            ->assertExactJson(['administration' => ['commercial'], 'mapping_contexts' => [], 'delegations' => []]);
        $this->getJson('/api/v1/commercial?section=accounts')->assertOk();
        $this->getJson('/api/v1/audit-trail')->assertForbidden();
        $this->getJson('/api/v1/global-business-settings')->assertForbidden();
        $this->getJson("/api/v1/services/{$id}/capabilities")->assertForbidden();
        $this->postJson('/api/v1/services', $service)->assertForbidden();
        $this->getJson('/api/v1/services/categories')->assertForbidden();
        DB::table('portal_grants')->delete();
        $this->getJson('/api/v1/workspace-access')->assertOk()
            ->assertExactJson(['administration' => [], 'mapping_contexts' => [], 'delegations' => []]);
        $this->postJson('/api/v1/logout')->assertNoContent();
        $this->assertDatabaseHas('portal_events', ['action' => 'login.succeeded']);
        $this->assertDatabaseHas('portal_events', ['action' => 'logout']);
        $this->getJson('/api/v1/services/categories')->assertUnauthorized();
    }

    private function installedOwner(): array
    {
        $headers = ['X-Setup-Code' => self::CODE];
        $this->postJson('/api/v1/installation/setup', ['legal_name' => 'Portal Operator', 'professional_name' => 'CBM'], $headers)->assertCreated();
        $credentials = ['email' => 'owner@example.test', 'password' => 'Only-for-automated-tests-879'];
        $code = $this->postJson('/api/v1/installation/owner', ['name' => 'Owner', ...$credentials], $headers)->assertCreated()->json('user_code');
        $installation = DB::table('portal_installation')->where('id', 1)->first();
        $this->assertSame($installation->owner_user_id, DB::table('users')->where('code', $code)->value('id'));

        return [$code, $installation->owner_user_id, $installation->portal_id, $credentials];
    }

    public function test_console_owner_suspension_invalidates_existing_session_and_restore_does_not_recreate_owner(): void
    {
        [$code, $owner, $portal, $credentials] = $this->installedOwner();
        $this->postJson('/api/v1/login', ['code' => $code, ...$credentials])->assertNoContent();
        $this->getJson('/api/v1/services/categories')->assertOk();
        $this->artisan('portal:recover-owner', ['code' => $code, 'operation' => 'suspend'])
            ->expectsQuestion('Type the Owner User Code again to confirm', $code)
            ->expectsConfirmation('Execute suspend for the existing Owner?', 'yes')->assertSuccessful();
        $this->assertDatabaseHas('portal_installation', ['owner_user_id' => $owner, 'owner_account_state' => 'Suspended', 'owner_session_version' => 1]);
        $this->assertFalse(app(MainPortalAccess::class)->allows($owner, MainPortalAccess::ADMINISTRATION_PERMISSION));
        $this->getJson('/api/v1/services/categories')->assertUnauthorized();
        $this->postJson('/api/v1/login', ['code' => $code, ...$credentials])->assertUnauthorized();
        app(PortalOwnerRecovery::class)->execute($code, 'restore');
        $this->assertDatabaseHas('portal_installation', ['owner_user_id' => $owner, 'owner_account_state' => 'Active', 'owner_session_version' => 2]);
        $this->postJson('/api/v1/login', ['code' => $code, ...$credentials])->assertNoContent();
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('portal_events', ['action' => 'portal_owner.recovered', 'subject_id' => $owner, 'actor_id' => null]);
    }

    public function test_owner_password_recovery_preserves_authority_and_mfa_and_retires_password(): void
    {
        [$code, $owner, $portal, $credentials] = $this->installedOwner();
        $factor = Crypt::encryptString('test-only-factor');
        DB::table('user_authenticators')->insert(['user_id' => $owner, 'secret' => $factor, 'version' => 1]);
        $grants = DB::table('portal_grants')->where('user_id', $owner)->count();
        $replacement = 'Replacement-test-only-759';
        app(PortalOwnerRecovery::class)->execute($code, 'password', $replacement);
        $this->assertTrue(Hash::check($replacement, DB::table('users')->where('id', $owner)->value('password')));
        $this->assertDatabaseHas('user_authenticators', ['user_id' => $owner, 'secret' => $factor, 'version' => 1]);
        $this->assertSame($grants, DB::table('portal_grants')->where('user_id', $owner)->count());
        $this->assertDatabaseHas('user_password_history', ['user_id' => $owner, 'sequence' => 1]);
        $this->assertStringNotContainsString($replacement, DB::table('portal_events')->where('action', 'portal_owner.recovered')->value('details'));
        try {
            app(PortalOwnerRecovery::class)->execute($code, 'password', $credentials['password']);
            $this->fail('Previous password must not be reused.');
        } catch (ValidationException) {
            $this->assertDatabaseHas('portal_installation', ['owner_user_id' => $owner, 'owner_session_version' => 1]);
        }
        app(PortalOwnerRecovery::class)->execute($code, 'mfa');
        $this->assertDatabaseHas('user_authenticators', ['user_id' => $owner, 'secret' => null, 'version' => 2, 'reenrollment_required' => true]);
        $this->postJson('/api/v1/login', ['code' => $code, 'email' => $credentials['email'], 'password' => $replacement])
            ->assertStatus(202)->assertJsonPath('stage', 'authenticator_enrollment_required');
    }

    public function test_last_live_administrator_can_be_restricted_when_console_recovery_is_viable(): void
    {
        [$code, $owner, $portal] = $this->installedOwner();
        $manager = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $manager, 'code' => 'ZX9876', 'email' => 'restriction-manager@example.test', 'password' => 'unused']);
        DB::table('entity_user_scopes')->insert(['user_id' => $manager, 'business_id' => $portal]);
        foreach (['entity_roles.manage', 'authorization_scope.manage'] as $permission) {
            DB::table('portal_grants')->insert(['user_id' => $manager, 'business_id' => $portal, 'permission' => $permission]);
        }
        $access = app(MainPortalAccess::class);
        $recovery = app(PortalOwnerRecovery::class);
        $this->assertTrue($access->hasAdministrativePath());
        $this->assertTrue($recovery->hasRecoverableAdministrativePath());
        app(EntityRoles::class)->deny($manager, $portal, $owner, MainPortalAccess::ADMINISTRATION_PERMISSION, 'Compromised authority', null);
        $this->assertFalse($access->hasAdministrativePath());
        $this->assertTrue($access->hasAdministrativeOrRecoveryPath());
        $this->assertFalse($access->allows($owner, MainPortalAccess::ADMINISTRATION_PERMISSION));
        $recovery->execute($code, 'suspend');
        $this->assertTrue($recovery->hasRecoverableAdministrativePath());
        $recovery->execute($code, 'authority');
        $this->assertFalse($access->allows($owner, MainPortalAccess::ADMINISTRATION_PERMISSION));
        $recovery->execute($code, 'restore');
        $this->assertTrue($access->allows($owner, MainPortalAccess::ADMINISTRATION_PERMISSION));
        app(ScopeAdministration::class)->exclude($manager, $owner, $portal, 0, 'Restrict compromised scope');
        $this->assertFalse($access->hasAdministrativePath());
        $this->assertTrue($access->hasAdministrativeOrRecoveryPath());
        $recovery->execute($code, 'authority');
        $this->assertTrue($access->hasAdministrativePath());
    }

    public function test_last_role_grant_cannot_be_removed_if_the_catalogue_prevents_console_recovery(): void
    {
        [$code, $owner, $portal] = $this->installedOwner();
        $action = MainPortalAccess::ADMINISTRATION_PERMISSION;
        $roles = app(EntityRoles::class);
        $manager = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $manager, 'code' => 'ZX9876', 'email' => 'restriction-manager@example.test', 'password' => 'unused']);
        DB::table('entity_user_scopes')->insert(['user_id' => $manager, 'business_id' => $portal]);
        DB::table('portal_grants')->insert(['user_id' => $manager, 'business_id' => $portal, 'permission' => 'entity_roles.manage']);
        $role = (string) Str::uuid7();
        DB::table('organization_business_roles')->insert(['id' => $role, 'business_id' => $portal, 'name' => 'Administration']);
        DB::table('organization_role_permissions')->insert(['role_id' => $role, 'action' => $action]);
        DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $owner]);
        DB::table('portal_grants')->where(['business_id' => $portal, 'user_id' => $owner, 'permission' => $action])->delete();
        DB::table('permission_definitions')->where('code', $action)->update(['assignable' => false]);
        try {
            $roles->revoke($manager, $portal, $role, $owner, 'Compromised role', emergency: true);
            $this->fail('The last recoverable grant must not be removed.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertDatabaseHas('organization_role_assignments', ['role_id' => $role, 'user_id' => $owner]);
        DB::table('permission_definitions')->where('code', $action)->update(['assignable' => true]);
        $roles->revoke($manager, $portal, $role, $owner, 'Compromised role', emergency: true);
        $this->assertDatabaseMissing('organization_role_assignments', ['role_id' => $role, 'user_id' => $owner]);
        $this->assertFalse(app(MainPortalAccess::class)->hasAdministrativePath());
        $this->assertTrue(app(PortalOwnerRecovery::class)->hasRecoverableAdministrativePath());
        app(PortalOwnerRecovery::class)->execute($code, 'authority');
        $this->assertTrue(app(MainPortalAccess::class)->hasAdministrativePath());
    }

    public function test_console_recovery_path_respects_catalogue_and_never_confers_live_authority(): void
    {
        [$code, $owner, $portal] = $this->installedOwner();
        $action = MainPortalAccess::ADMINISTRATION_PERMISSION;
        $access = app(MainPortalAccess::class);
        $recovery = app(PortalOwnerRecovery::class);
        $recovery->execute($code, 'suspend');
        DB::table('permission_definitions')->where('code', $action)->update(['assignable' => false]);
        $this->assertTrue($recovery->hasRecoverableAdministrativePath());
        $this->assertFalse($access->hasAdministrativePath());
        DB::table('portal_grants')->where(['business_id' => $portal, 'user_id' => $owner, 'permission' => $action])->delete();
        $this->assertFalse($recovery->hasRecoverableAdministrativePath());
        $this->assertFalse($access->hasAdministrativeOrRecoveryPath());
        DB::table('permission_definitions')->where('code', $action)->update(['assignable' => true]);
        $this->assertTrue($recovery->hasRecoverableAdministrativePath());
        DB::table('permission_definitions')->where('code', $action)->update(['active' => false]);
        $this->assertFalse($access->hasAdministrativeOrRecoveryPath());
    }

    public function test_owner_authority_recovery_only_restores_established_administrative_entry_point(): void
    {
        [$code, $owner, $portal] = $this->installedOwner();
        DB::table('portal_grants')->where('user_id', $owner)->delete();
        DB::table('entity_user_scopes')->where('user_id', $owner)->delete();
        $this->assertFalse(app(MainPortalAccess::class)->allows($owner, MainPortalAccess::ADMINISTRATION_PERMISSION));
        app(PortalOwnerRecovery::class)->execute($code, 'authority');
        $this->assertTrue(app(MainPortalAccess::class)->allows($owner, MainPortalAccess::ADMINISTRATION_PERMISSION));
        $this->assertSame([MainPortalAccess::ADMINISTRATION_PERMISSION], DB::table('portal_grants')->where('user_id', $owner)->pluck('permission')->all());
        $this->assertDatabaseHas('entity_user_scopes', ['user_id' => $owner, 'business_id' => $portal]);
        DB::table('permission_definitions')->where('code', MainPortalAccess::ADMINISTRATION_PERMISSION)->update(['active' => false]);
        $this->expectException(HttpException::class);
        app(PortalOwnerRecovery::class)->execute($code, 'authority');
    }
}
