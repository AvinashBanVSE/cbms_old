<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The Organization-kind root direct-access writer limits its own actor to a grant ceiling:
 * a presentation-authority holder may only add the presentation permissions, while the
 * onboarding/provision actions stay outside its additions. A ceiling holder cannot widen
 * its own authority by adding an onboarding action, on either path, and every permitted
 * change is audited.
 */
final class RootDirectGrantCeilingTest extends TestCase
{
    use RefreshDatabase;

    private string $portal;

    private string $organization;

    private string $tenant;

    private string $presentationManager;

    private string $onboardingManager;

    private string $target;

    protected function setUp(): void
    {
        parent::setUp();

        $id = static fn (): string => Str::uuid7()->toString();
        $this->portal = $id();
        $this->organization = $id();
        $this->tenant = $id();
        DB::table('business_identities')->insert([
            ['id' => $this->portal, 'kind' => 'Main Portal', 'professional_name' => 'MP', 'operational_state' => 'Active'],
            ['id' => $this->organization, 'kind' => 'Organization', 'professional_name' => 'Org', 'operational_state' => 'Active'],
        ]);
        DB::table('portal_installation')->where('id', 1)->update(['stage' => 'ready', 'portal_id' => $this->portal]);
        DB::table('customer_tenants')->insert([
            'id' => $this->tenant, 'organization_id' => $this->organization, 'provider_id' => $this->portal,
        ]);

        $this->presentationManager = $id();
        DB::table('users')->insert([
            'id' => $this->presentationManager, 'code' => 'AA8890',
            'email' => 'presentation-manager@example.test', 'password' => 'unused',
        ]);
        DB::table('portal_grants')->insert([
            'user_id' => $this->presentationManager, 'business_id' => $this->portal,
            'permission' => 'global_business_settings.manage',
        ]);
        DB::table('entity_user_scopes')->insert([
            'user_id' => $this->presentationManager, 'business_id' => $this->portal,
        ]);

        $this->target = $id();
        DB::table('users')->insert([
            'id' => $this->target, 'code' => 'AA8893',
            'email' => 'target@example.test', 'password' => 'unused',
        ]);
        DB::table('customer_accounts')->insert(['user_id' => $this->target, 'tenant_id' => $this->tenant, 'state' => 'Active']);

        // A second actor holds only the onboarding administration authority, not the
        // presentation authority, so its Organization additions ceiling is empty.
        $this->onboardingManager = $id();
        DB::table('users')->insert([
            'id' => $this->onboardingManager, 'code' => 'AA8895',
            'email' => 'onboarding-manager@example.test', 'password' => 'unused',
        ]);
        DB::table('portal_grants')->insert([
            'user_id' => $this->onboardingManager, 'business_id' => $this->portal,
            'permission' => 'organization_users.manage',
        ]);
        DB::table('entity_user_scopes')->insert([
            'user_id' => $this->onboardingManager, 'business_id' => $this->portal,
        ]);
    }

    private function path(string $tenant): string
    {
        return "/api/v1/tenants/{$tenant}/organization-users/AA8893/business-access/{$this->organization}";
    }

    public function test_organization_root_additions_ceiling_excludes_onboarding_actions(): void
    {
        $binding = ['user_id' => $this->target, 'business_id' => $this->organization];
        $path = $this->path($this->tenant);
        $this->actingAs(User::findOrFail($this->presentationManager));

        // The Organization root path can add only presentation actions: an onboarding action
        // sits outside its additions ceiling, so the change is refused (403) and nothing is granted.
        $this->postJson($path, ['associated' => false, 'in_scope' => false, 'actions' => ['organization_users.provision']])
            ->assertForbidden();
        $this->assertDatabaseMissing('customer_permissions', [...$binding, 'action' => 'organization_users.provision']);

        // Adding a presentation action is inside the additions ceiling, so it is permitted.
        $this->postJson($path, ['associated' => false, 'in_scope' => false, 'actions' => ['business_time_presentation.update']])
            ->assertOk();
        $this->assertDatabaseHas('customer_permissions', [...$binding, 'action' => 'business_time_presentation.update']);
    }

    public function test_onboarding_authority_alone_has_no_organization_addition_ceiling(): void
    {
        $binding = ['user_id' => $this->target, 'business_id' => $this->organization];
        $path = $this->path($this->tenant);
        $this->actingAs(User::findOrFail($this->onboardingManager));

        // Onboarding authority alone yields an empty presentation additions ceiling, so no
        // action can be added on the Organization root path (403) and nothing is granted.
        $this->postJson($path, ['associated' => false, 'in_scope' => false, 'actions' => ['business_time_presentation.update']])
            ->assertForbidden();
        $this->assertDatabaseMissing('customer_permissions', [...$binding, 'action' => 'business_time_presentation.update']);
        $this->postJson($path, ['associated' => false, 'in_scope' => false, 'actions' => ['organization_users.provision']])
            ->assertForbidden();
        $this->assertDatabaseMissing('customer_permissions', [...$binding, 'action' => 'organization_users.provision']);
    }

    public function test_cross_tenant_organization_root_path_is_isolated(): void
    {
        $id = static fn (): string => Str::uuid7()->toString();
        $otherOrganization = $id();
        $otherTenant = $id();
        DB::table('business_identities')->insert([
            'id' => $otherOrganization, 'kind' => 'Organization', 'professional_name' => 'Other', 'operational_state' => 'Active',
        ]);
        DB::table('customer_tenants')->insert([
            'id' => $otherTenant, 'organization_id' => $otherOrganization, 'provider_id' => $this->portal,
        ]);
        $otherUser = $id();
        DB::table('users')->insert(['id' => $otherUser, 'code' => 'AA8894', 'email' => 'other@example.test', 'password' => 'unused']);
        DB::table('customer_accounts')->insert(['user_id' => $otherUser, 'tenant_id' => $otherTenant, 'state' => 'Active']);

        $this->actingAs(User::findOrFail($this->presentationManager));
        $this->getJson($this->path($otherTenant))->assertNotFound();
        $this->postJson($this->path($otherTenant), ['associated' => false, 'in_scope' => false, 'actions' => []])->assertNotFound();
    }
}
