<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\ValidateOrganizationSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Suspending a customer account must end its already-authenticated session. A session that
 * was opened before the account was suspended may not keep exercising the API, otherwise a
 * compromised account could outlive the suspension that should have cut it off.
 */
final class SessionInvalidationOnSuspensionTest extends TestCase
{
    use RefreshDatabase;

    private string $portal;

    private string $organization;

    private string $shop;

    private string $tenant;

    private string $staffId;

    private string $targetId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->portal = (string) Str::uuid7();
        DB::table('business_identities')->insert(['id' => $this->portal, 'kind' => 'Main Portal', 'professional_name' => 'MP']);
        DB::table('portal_installation')->where('id', 1)->update(['stage' => 'ready', 'portal_id' => $this->portal]);

        $this->organization = (string) Str::uuid7();
        DB::table('business_identities')->insert(['id' => $this->organization, 'kind' => 'Organization', 'professional_name' => 'Org', 'operational_state' => 'Active']);
        $this->shop = (string) Str::uuid7();
        DB::table('business_identities')->insert(['id' => $this->shop, 'kind' => 'Shop', 'professional_name' => 'Shop', 'parent_id' => $this->organization]);
        $this->tenant = (string) Str::uuid7();
        DB::table('customer_tenants')->insert(['id' => $this->tenant, 'organization_id' => $this->organization, 'provider_id' => $this->portal]);

        $this->staffId = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $this->staffId, 'code' => 'SE0001', 'email' => 'se1@test.invalid', 'password' => 'unused']);
        DB::table('portal_grants')->insert(['user_id' => $this->staffId, 'business_id' => $this->portal, 'permission' => 'organization_users.manage']);
        DB::table('entity_user_scopes')->insert(['user_id' => $this->staffId, 'business_id' => $this->portal]);

        $this->targetId = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $this->targetId, 'code' => 'SE0002', 'email' => 'se2@test.invalid', 'password' => 'unused']);
        DB::table('customer_accounts')->insert(['user_id' => $this->targetId, 'tenant_id' => $this->tenant, 'state' => 'Active']);
        DB::table('customer_business_associations')->insert(['user_id' => $this->targetId, 'business_id' => $this->shop, 'active' => true]);
        DB::table('customer_business_scopes')->insert(['user_id' => $this->targetId, 'business_id' => $this->shop]);
    }

    private function lifecycle(): string
    {
        return "/api/v1/tenants/{$this->tenant}/organization-users/SE0002/lifecycle";
    }

    public function test_suspending_an_account_ends_its_prior_authenticated_session(): void
    {
        $sessionVersion = (int) DB::table('customer_accounts')->where('user_id', $this->targetId)->value('session_version');

        $sessionKey = Auth::guard('web')->getName();

        $this->actingAs(User::findOrFail($this->targetId))
            ->withSession([$sessionKey => $this->targetId, ValidateOrganizationSession::VERSION => $sessionVersion]);
        $this->getJson('/api/v1/organization-access-delegations')->assertOk();

        $this->actingAs(User::findOrFail($this->staffId));

        $this->postJson($this->lifecycle(), ['state' => 'Suspended', 'expected_state' => 'Active', 'reason' => 'Compromised account'])
            ->assertOk()->assertJsonPath('state', 'Suspended');
        $this->assertNotSame($sessionVersion, DB::table('customer_accounts')->where('user_id', $this->targetId)->value('session_version'));

        $this->actingAs(User::findOrFail($this->targetId))
            ->withSession([$sessionKey => $this->targetId, ValidateOrganizationSession::VERSION => $sessionVersion]);
        $this->getJson('/api/v1/organization-access-delegations')->assertUnauthorized();
    }
}
