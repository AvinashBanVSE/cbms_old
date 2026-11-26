<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class BusinessTimePresentationTest extends TestCase
{
    use RefreshDatabase;

    public function test_clock_settings_respect_hierarchy_locks_versions_and_authority(): void
    {
        $portal = $this->business('Main Portal');
        $organization = $this->business('Organization');
        $shop = $this->business('Shop', $organization);
        $distributor = $this->business('Distributor', $organization);
        $otherOrganization = $this->business('Organization');
        $provider = $this->business('Sub-Portal');
        $id = Str::uuid7()->toString();
        DB::table('portal_installation')->where('id', 1)->update(['stage' => 'ready', 'portal_id' => $portal]);
        DB::table('users')->insert(['id' => $id, 'email' => 'settings@example.test', 'code' => 'AA8881', 'password' => 'unused']);
        $base = '/api/v1/global-business-settings/time-presentation';
        $command = ['clock' => '24-hour', 'expected_version' => 0, 'override_allowed' => false, 'locked' => false];

        $this->getJson($base)->assertUnauthorized();
        $this->actingAs(User::findOrFail($id));
        $this->getJson($base)->assertForbidden();
        DB::table('portal_grants')->insert([
            'user_id' => $id, 'business_id' => $portal, 'permission' => 'global_business_settings.view',
        ]);
        DB::table('entity_user_scopes')->insertOrIgnore(['user_id' => $id, 'business_id' => $portal]);
        $this->getJson($base)->assertOk()->assertJsonPath('effective.source', 'locale_default')->assertJsonPath('can_manage', false);
        $this->postJson($base, $command)->assertForbidden();
        $this->getJson($base.'/'.$provider)->assertNotFound();
        DB::table('portal_grants')->insert([
            'user_id' => $id, 'business_id' => $portal, 'permission' => 'global_business_settings.manage',
        ]);
        DB::table('entity_user_scopes')->insertOrIgnore(['user_id' => $id, 'business_id' => $portal]);
        $this->postJson($base, [...$command, 'clock' => '25-hour'])->assertUnprocessable();
        $this->postJson($base, $command)->assertOk()->assertJsonPath('local.version', 1)->assertJsonPath('can_manage', true);
        $this->postJson($base, $command)->assertConflict();
        $this->postJson($base, [...$command, 'expected_version' => 1])->assertOk()->assertJsonPath('local.version', 1);
        $this->getJson($base.'/'.$shop)->assertOk()->assertJsonPath('effective.clock', '24-hour')->assertJsonPath('effective.source', 'platform');
        $this->postJson($base.'/'.$shop, [...$command, 'clock' => '12-hour'])->assertUnprocessable();

        $this->postJson($base.'/'.$organization, [...$command, 'clock' => '12-hour', 'override_allowed' => true, 'locked' => true])->assertOk();
        $this->getJson($base.'/'.$shop)->assertOk()->assertJsonPath('effective.source', 'organization')
            ->assertJsonPath('effective.clock', '12-hour')->assertJsonPath('upstream_lock', 'organization');
        $this->getJson($base.'/'.$otherOrganization)->assertOk()->assertJsonPath('effective.clock', '24-hour');
        $this->postJson($base.'/'.$shop, [...$command, 'override_allowed' => true])->assertUnprocessable();
        $this->postJson($base.'/'.$organization, [...$command, 'clock' => '12-hour', 'override_allowed' => true, 'expected_version' => 1])->assertOk();
        $this->postJson($base.'/'.$shop, [...$command, 'override_allowed' => true])->assertOk()->assertJsonPath('effective.source', 'business');
        $this->getJson($base.'/'.$distributor)->assertOk()->assertJsonPath('effective.clock', '12-hour');

        $this->postJson($base, [...$command, 'expected_version' => 1, 'locked' => true])->assertOk();
        $this->getJson($base.'/'.$shop)->assertOk()->assertJsonPath('effective.source', 'platform')->assertJsonPath('upstream_lock', 'platform');
        $this->postJson($base.'/'.$organization, [...$command, 'override_allowed' => true, 'expected_version' => 2])->assertUnprocessable();
        $this->postJson($base, [...$command, 'expected_version' => 2])->assertOk();
        $this->getJson($base.'/'.$shop)->assertOk()->assertJsonPath('effective.source', 'business');
        $this->assertSame(6, DB::table('portal_events')->where('action', 'global_business_settings.time_presentation_changed')->count());

        $workingDays = '/api/v1/global-business-settings/calendar-presentation/working_days';
        $days = ['working_days' => ['5', '1', '3'], 'expected_version' => 0, 'override_allowed' => false, 'locked' => false];
        $this->postJson($workingDays, [...$days, 'working_days' => ['1', '1']])->assertUnprocessable();
        $this->postJson($workingDays, $days)->assertOk()->assertJsonPath('effective.working_days', ['1', '3', '5']);
        $this->getJson($workingDays.'/'.$shop)->assertOk()->assertJsonPath('effective.source', 'platform');
        $this->postJson($workingDays.'/'.$organization, [...$days, 'working_days' => [], 'override_allowed' => true])
            ->assertOk()->assertJsonPath('effective.working_days', []);
        $this->getJson($workingDays.'/'.$shop)->assertOk()->assertJsonPath('effective.working_days', [])
            ->assertJsonPath('effective.source', 'organization');
        $this->getJson($workingDays.'/'.$otherOrganization)->assertOk()->assertJsonPath('effective.working_days', ['1', '3', '5']);
        $this->postJson($workingDays.'/'.$organization, [...$days, 'working_days' => null, 'expected_version' => 1, 'override_allowed' => true])
            ->assertOk()->assertJsonPath('effective.working_days', ['1', '3', '5'])->assertJsonPath('effective.source', 'platform');
    }

    public function test_delegated_editor_can_change_only_the_authorized_organization_clock(): void
    {
        $portal = $this->business('Main Portal');
        $organization = $this->business('Organization');
        $other = $this->business('Organization');
        $shop = $this->business('Shop', $organization);
        $tenant = Str::uuid7()->toString();
        $mainUser = Str::uuid7()->toString();
        $editor = Str::uuid7()->toString();
        DB::table('business_identities')->where('id', $organization)->update(['operational_state' => 'Active']);
        DB::table('portal_installation')->where('id', 1)->update(['stage' => 'ready', 'portal_id' => $portal]);
        DB::table('customer_tenants')->insert(['id' => $tenant, 'organization_id' => $organization, 'provider_id' => $portal]);
        foreach ([$mainUser => 'AA8882', $editor => 'AA8883'] as $id => $code) {
            DB::table('users')->insert(['id' => $id, 'email' => $code.'@example.test', 'code' => $code, 'password' => 'unused']);
        }
        DB::table('portal_grants')->insert(['user_id' => $mainUser, 'business_id' => $portal, 'permission' => 'global_business_settings.manage']);
        DB::table('entity_user_scopes')->insertOrIgnore(['user_id' => $mainUser, 'business_id' => $portal]);
        DB::table('customer_accounts')->insert(['user_id' => $editor, 'tenant_id' => $tenant, 'state' => 'Active']);
        $binding = ['user_id' => $editor, 'business_id' => $organization];
        DB::table('customer_business_associations')->insert([...$binding, 'active' => true]);
        $base = '/api/v1/global-business-settings/time-presentation';
        $settings = '/api/v1/organization-time-presentation';
        $access = $base.'/'.$organization.'/access';
        $grant = ['code' => 'AA8883', 'enabled' => true];
        $clock = ['clock' => '12-hour', 'expected_version' => 1];

        $this->actingAs(User::findOrFail($editor));
        $this->getJson($settings)->assertForbidden();
        $this->postJson($access, $grant)->assertForbidden();
        $this->actingAs(User::findOrFail($mainUser));
        $this->postJson($base.'/'.$other.'/access', $grant)->assertNotFound();
        $this->postJson($access, $grant)->assertOk()->assertJsonPath('enabled', true);
        $this->postJson($base.'/'.$organization, [
            'clock' => null, 'override_allowed' => true, 'locked' => false, 'expected_version' => 0,
        ])->assertOk();
        $this->actingAs(User::findOrFail($editor));
        $this->getJson($settings)->assertForbidden();
        DB::table('customer_business_scopes')->insert($binding);
        $this->getJson('/api/v1/workspace-access')->assertOk()->assertJsonPath('organization_time_presentation.id', $organization);
        $this->getJson($settings)->assertOk()->assertJsonPath('business_id', $organization)->assertJsonPath('can_manage', true);
        $this->getJson($base.'/'.$other)->assertForbidden();
        $this->postJson($settings, [...$clock, 'locked' => true])->assertUnprocessable();
        $this->postJson($settings, $clock)->assertOk()->assertJsonPath('local.version', 2);
        $this->assertDatabaseMissing('business_time_presentation', ['business_id' => $other]);
        $this->assertDatabaseMissing('business_time_presentation', ['business_id' => $shop]);
        $this->assertDatabaseHas('portal_events', ['action' => 'global_business_settings.time_presentation_changed', 'actor_id' => $editor, 'subject_id' => $organization]);

        $this->actingAs(User::findOrFail($mainUser));
        $calendar = '/api/v1/global-business-settings/calendar-presentation';
        $organizationDate = '/api/v1/organization-calendar-presentation/date_format';
        $this->postJson($calendar.'/unexpected', ['date_format' => 'year-month-day'])->assertNotFound();
        $this->postJson($calendar.'/date_format/'.$organization, [
            'date_format' => null, 'override_allowed' => true, 'locked' => false, 'expected_version' => 0,
        ])->assertOk();
        $this->postJson($calendar.'/week_start', [
            'week_start' => 'monday', 'override_allowed' => false, 'locked' => true, 'expected_version' => 0,
        ])->assertOk();
        $this->actingAs(User::findOrFail($editor));
        $this->getJson($organizationDate)->assertForbidden();
        $this->actingAs(User::findOrFail($mainUser));
        $this->postJson($calendar.'/date_format/'.$organization.'/access', $grant)->assertOk();
        $this->actingAs(User::findOrFail($editor));
        $this->getJson('/api/v1/workspace-access')->assertOk()->assertJsonPath('organization_time_presentation.settings', ['clock', 'date_format']);
        $this->postJson($organizationDate, ['date_format' => 'yyyy', 'expected_version' => 1])->assertUnprocessable();
        $this->postJson($organizationDate, ['date_format' => 'year-month-day', 'expected_version' => 1])
            ->assertOk()->assertJsonPath('effective.date_format', 'year-month-day')->assertJsonPath('effective.source', 'organization');
        $this->getJson('/api/v1/organization-calendar-presentation/week_start')->assertForbidden();
        $this->actingAs(User::findOrFail($mainUser));
        DB::table('portal_grants')->insert(['user_id' => $mainUser, 'business_id' => $portal, 'permission' => 'global_business_settings.view']);
        DB::table('entity_user_scopes')->insertOrIgnore(['user_id' => $mainUser, 'business_id' => $portal]);
        $this->getJson($calendar.'/date_format/'.$shop)->assertOk()->assertJsonPath('effective.date_format', 'year-month-day');
        $this->getJson($calendar.'/date_format/'.$other)->assertOk()->assertJsonPath('effective.date_format', null);
        $this->getJson($calendar.'/week_start/'.$shop)->assertOk()->assertJsonPath('effective.week_start', 'monday')
            ->assertJsonPath('upstream_lock', 'platform');

        $this->postJson($base, ['clock' => '24-hour', 'override_allowed' => false, 'locked' => true, 'expected_version' => 0])->assertOk();
        $this->actingAs(User::findOrFail($editor));
        $this->getJson($settings)->assertOk()->assertJsonPath('can_manage', false)->assertJsonPath('effective.clock', '24-hour');
        $this->getJson($organizationDate)->assertOk()->assertJsonPath('can_manage', true)
            ->assertJsonPath('effective.date_format', 'year-month-day');
        $this->postJson($settings, [...$clock, 'expected_version' => 2])->assertForbidden();
        $this->actingAs(User::findOrFail($mainUser));
        $this->postJson($access, [...$grant, 'enabled' => false, 'reason' => 'Revoke clock editor'])->assertOk()->assertJsonPath('enabled', false);
        $this->actingAs(User::findOrFail($editor));
        $this->getJson($settings)->assertForbidden();
    }

    public function test_organization_direct_grant_endpoints_share_configured_independent_approval_and_freeze(): void
    {
        $portal = $this->business('Main Portal');
        $organization = $this->business('Organization');
        $other = $this->business('Organization');
        $tenant = (string) Str::uuid7();
        $otherTenant = (string) Str::uuid7();
        $manager = (string) Str::uuid7();
        $reviewer = (string) Str::uuid7();
        $administrator = (string) Str::uuid7();
        $target = (string) Str::uuid7();
        DB::table('business_identities')->whereIn('id', [$organization, $other])->update(['operational_state' => 'Active']);
        DB::table('portal_installation')->where('id', 1)->update(['stage' => 'ready', 'portal_id' => $portal]);
        DB::table('customer_tenants')->insert([
            ['id' => $tenant, 'organization_id' => $organization, 'provider_id' => $portal],
            ['id' => $otherTenant, 'organization_id' => $other, 'provider_id' => $portal],
        ]);
        foreach ([$manager => 'AA8890', $reviewer => 'AA8891', $administrator => 'AA8892', $target => 'AA8893'] as $id => $code) {
            DB::table('users')->insert(['id' => $id, 'code' => $code, 'email' => $code.'@example.test', 'password' => 'unused']);
        }
        foreach ([$manager => 'global_business_settings.manage', $reviewer => 'approval_operations.review_direct_access',
            $administrator => 'organization_users.manage'] as $id => $permission) {
            DB::table('portal_grants')->insert(['user_id' => $id, 'business_id' => $portal, 'permission' => $permission]);
            DB::table('entity_user_scopes')->insert(['user_id' => $id, 'business_id' => $portal]);
        }
        DB::table('customer_accounts')->insert(['user_id' => $target, 'tenant_id' => $tenant, 'state' => 'Active']);
        $binding = ['user_id' => $target, 'business_id' => $organization];
        $onboarding = [...$binding, 'action' => 'organization_users.provision'];
        $clock = [...$binding, 'action' => 'business_time_presentation.update'];
        DB::table('customer_permissions')->insert($onboarding);
        DB::table('role_approval_policies')->insert(['business_id' => $organization, 'operation' => 'direct_access',
            'stages' => json_encode([['reviewers' => [$reviewer], 'required' => 1]], JSON_THROW_ON_ERROR)]);
        $specialized = '/api/v1/global-business-settings/time-presentation/'.$organization.'/access';
        $path = "/api/v1/tenants/{$tenant}/organization-users/AA8893/business-access/{$organization}";
        $grant = ['code' => 'AA8893', 'enabled' => true, 'reason' => 'Grant presentation authority'];
        $this->actingAs(User::findOrFail($manager));
        $id = $this->postJson($specialized, $grant)->assertAccepted()->json('id');
        $this->postJson($specialized, $grant)->assertAccepted()->assertJsonPath('id', $id);
        $this->assertDatabaseMissing('customer_permissions', $clock);
        $this->assertDatabaseHas('customer_permissions', $onboarding);
        $this->getJson($path)->assertOk()->assertJsonPath('actions', []);
        $this->postJson($path, ['associated' => true, 'in_scope' => false, 'actions' => []])->assertUnprocessable();
        $this->getJson(str_replace($tenant, $otherTenant, $path))->assertNotFound();
        $decision = $path.'/approvals/'.$id.'/decision';
        $this->actingAs(User::findOrFail($administrator))->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        $this->postJson($specialized, $grant)->assertForbidden();
        $this->actingAs(User::findOrFail($reviewer));
        $this->getJson($path)->assertForbidden();
        $this->postJson($specialized, $grant)->assertForbidden();
        $this->getJson($path.'/approvals')->assertOk()->assertJsonFragment(['id' => $id, 'can_decide' => true]);
        $this->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('customer_permissions', $clock);
        $this->assertDatabaseHas('customer_permissions', $onboarding);
        $this->assertDatabaseMissing('customer_business_associations', $binding);
        $this->assertDatabaseMissing('customer_business_scopes', $binding);
        $this->actingAs(User::findOrFail($administrator));
        $revoke = $this->postJson("/api/v1/tenants/{$tenant}/organization-users/revoke-onboarding", [
            'code' => 'AA8893', 'reason' => 'Revoke onboarding authority',
        ])->assertAccepted()->json('id');
        $this->assertDatabaseHas('customer_permissions', $onboarding);
        $this->actingAs(User::findOrFail($reviewer))->postJson($path.'/approvals/'.$revoke.'/decision', ['decision' => 'approve'])
            ->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseMissing('customer_permissions', $onboarding);
        $this->assertDatabaseHas('customer_permissions', $clock);
        $this->actingAs(User::findOrFail($manager));
        $remove = [...$grant, 'enabled' => false, 'reason' => 'Remove presentation authority'];
        $pending = $this->postJson($specialized, $remove)->assertAccepted()->json('id');
        DB::table('permission_definitions')->where('code', $clock['action'])->update(['active' => false]);
        $this->postJson($specialized, $remove)->assertUnprocessable();
        $this->actingAs(User::findOrFail($reviewer))->postJson($path.'/approvals/'.$pending.'/decision', ['decision' => 'approve'])
            ->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseHas('customer_permissions', $clock);
    }

    private function business(string $kind, ?string $parent = null): string
    {
        $id = Str::uuid7()->toString();
        DB::table('business_identities')->insert([
            'id' => $id, 'kind' => $kind, 'professional_name' => $kind, 'parent_id' => $parent,
        ]);

        return $id;
    }
}
