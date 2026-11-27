<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Accounts\AccountLifecycle;
use App\Accounts\BusinessOwnerAccounts;
use App\Accounts\SetupDelivery;
use App\Approval\ApprovalPolicyChanges;
use App\Approval\ApprovalPolicySources;
use App\Authorization\AccountRecoveryAccess;
use App\Authorization\AuthorizationEvaluator;
use App\Authorization\EffectiveGrants;
use App\Authorization\EntityRoleAccess;
use App\Authorization\EntityRoles;
use App\Http\Middleware\ValidateOrganizationSession;
use App\Models\User;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class OrganizationUserSetupTest extends TestCase
{
    use RefreshDatabase;

    public static function modes(): array
    {
        return [['temporary_password'], ['otp'], ['both']];
    }

    #[DataProvider('modes')]
    public function test_authorized_users_can_establish_a_permanent_password(string $mode): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $url = "/api/v1/tenants/{$tenant}";
        $this->postJson("{$url}/organization-users")->assertUnauthorized();
        $this->actingAs($administrator);
        $this->postJson("{$url}/credential-policy", ['mode' => $mode])->assertOk();

        $user = ['email' => 'authorized@example.test', 'business_id' => $shop, 'actions' => ['mapping.initiate']];
        $this->postJson("{$url}/organization-users", [...$user, 'actions' => ['mapping.delete']])->assertUnprocessable();
        $this->postJson("{$url}/organization-users", $user)->assertServiceUnavailable();

        $transport = new ArrayTransport;
        Mail::extend('memory-test', static fn () => $transport);
        config(['mail.default' => 'memory-test', 'mail.mailers.memory-test.transport' => 'memory-test']);
        $this->freezeTime();
        $created = $this->postJson("{$url}/organization-users", $user)->assertCreated()->assertJsonPath('delivery', 'sent');
        $code = $created->json('user_code');
        $userId = User::where('code', $code)->value('id');
        // Read through a fresh builder each time: a reused where() builder accumulates
        // bindings across value() calls, which returns a stale row on some drivers.
        $setupExpiry = fn (): mixed => DB::table('organization_user_setups')->where('user_id', $userId)->value('otp_expires_at');
        $this->assertSame($mode === 'temporary_password' ? null : now()->addMinutes(5)->toDateTimeString(), $mode === 'temporary_password' ? null : Carbon::parse($setupExpiry())->toDateTimeString());
        $this->postJson('/api/v1/credential-settings/setup-otp', ['validity_minutes' => 2])->assertOk();
        $this->assertSame($mode === 'temporary_password' ? null : now()->addMinutes(5)->toDateTimeString(), $mode === 'temporary_password' ? null : Carbon::parse($setupExpiry())->toDateTimeString());
        $this->postJson("{$url}/organization-users", $user)->assertUnprocessable();
        $this->postJson("{$url}/organization-users/reissue", ['code' => $code])->assertTooManyRequests();
        $this->travel(1)->minutes();
        $this->postJson("{$url}/credential-policy", ['mode' => 'inherit'])->assertOk();
        $this->assertDatabaseHas('organization_user_setups', ['mode' => $mode]);
        $this->postJson("{$url}/organization-users/reissue", ['code' => $code])->assertOk()->assertJsonPath('delivery', 'sent');
        $this->assertSame($mode === 'temporary_password' ? null : now()->addMinutes(2)->toDateTimeString(), $mode === 'temporary_password' ? null : Carbon::parse($setupExpiry())->toDateTimeString());
        $body = $transport->messages()->last()->getOriginalMessage()->getTextBody();
        $this->assertStringNotContainsString('://', $body);
        $this->assertStringContainsString($code, $body);
        $this->assertCount(2, $transport->messages());

        preg_match('/Temporary password: (\w+)/', $body, $temporary);
        preg_match('/One-time code: (\d{6})/', $body, $otp);
        $proof = ['code' => $code, 'temporary_password' => $temporary[1] ?? null, 'otp' => $otp[1] ?? null];
        [$otherTenant] = $this->fixtureForOtherOrganization();
        $this->assertFalse(SetupDelivery::send($otherTenant, $code, $proof['temporary_password'], $proof['otp']));
        $invalidTemporary = $proof['temporary_password'] === null ? null : 'unissued-temporary-password';
        $invalidOtp = $proof['otp'] === null ? null : ($proof['otp'] === '000000' ? '000001' : '000000');
        $this->assertFalse(SetupDelivery::send($tenant, $code, $invalidTemporary, $invalidOtp));
        $this->assertCount(2, $transport->messages());
        $this->postJson('/api/v1/logout')->assertNoContent();
        $this->postJson('/api/v1/organization-setup/complete')->assertForbidden();
        $this->postJson('/api/v1/organization-setup/verify', ['code' => $code])->assertUnprocessable();
        $this->postJson('/api/v1/organization-setup/verify', $proof)->assertOk();
        $this->postJson('/api/v1/organization-setup/verify', $proof)->assertUnprocessable();
        $this->assertDatabaseHas('organization_user_setups', [
            'mode' => $mode, 'temporary_hash' => null, 'temporary_expires_at' => null,
            'otp_hash' => null, 'otp_expires_at' => null,
        ]);
        $this->getJson('/api/v1/mapping-contexts')->assertUnauthorized();
        $this->postJson('/api/v1/organization-setup/complete', ['password' => 'short'])->assertUnprocessable();
        $this->mock(UncompromisedVerifier::class)->shouldReceive('verify')->andReturn(true);
        $password = 'new-test-only-password-that-is-long-enough';
        $this->postJson('/api/v1/organization-setup/complete', ['password' => $password, 'password_confirmation' => $password])->assertOk();
        $this->assertDatabaseCount('organization_user_setups', 0);
        $this->postJson('/api/v1/login', ['code' => $code, 'email' => $user['email'], 'password' => $password])->assertNoContent();
        $this->getJson('/api/v1/mapping-contexts')->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $shop);
        DB::table('portal_grants')->insert([
            'user_id' => DB::table('users')->where('code', $code)->value('id'),
            'business_id' => DB::table('portal_installation')->where('id', 1)->value('portal_id'),
            'permission' => 'organization_users.manage',
        ]);
        DB::table('entity_user_scopes')->insertOrIgnore([
            'user_id' => DB::table('users')->where('code', $code)->value('id'),
            'business_id' => DB::table('portal_installation')->where('id', 1)->value('portal_id'),
        ]);
        $this->postJson("{$url}/credential-policy", ['mode' => 'otp'])->assertForbidden();
    }

    public function test_provider_defaults_follow_the_authorized_hierarchy(): void
    {
        [$tenant, , $administrator] = $this->fixture();
        $policy = "/api/v1/tenants/{$tenant}/credential-policy";
        $this->getJson($policy)->assertUnauthorized();
        $this->actingAs($administrator);
        $this->getJson($policy)->assertOk()->assertExactJson(['mode' => null, 'source' => null]);

        $main = DB::table('portal_installation')->value('portal_id');
        $organization = DB::table('customer_tenants')->where('id', $tenant)->value('organization_id');
        $mainDefault = "/api/v1/providers/{$main}/credential-default";
        $this->postJson("/api/v1/providers/{$organization}/credential-default", ['mode' => 'otp'])->assertNotFound();
        $this->postJson($mainDefault, ['mode' => 'invalid'])->assertUnprocessable();
        $this->postJson($mainDefault, ['mode' => 'temporary_password'])->assertOk();
        $this->getJson($policy)->assertExactJson(['mode' => 'temporary_password', 'source' => 'main_portal']);

        $provider = Str::uuid7()->toString();
        $otherOrganization = Str::uuid7()->toString();
        $otherTenant = Str::uuid7()->toString();
        DB::table('business_identities')->insert([
            ['id' => $provider, 'kind' => 'Sub-Portal', 'professional_name' => 'Provider'],
            ['id' => $otherOrganization, 'kind' => 'Organization', 'professional_name' => 'Other Organization'],
        ]);
        DB::table('customer_tenants')->insert(['id' => $otherTenant, 'organization_id' => $otherOrganization, 'provider_id' => $main]);
        DB::table('customer_tenants')->where('id', $tenant)->update(['provider_id' => $provider]);
        $this->getJson($policy)->assertExactJson(['mode' => 'temporary_password', 'source' => 'main_portal']);
        $this->postJson("/api/v1/providers/{$provider}/credential-default", ['mode' => 'otp'])->assertOk();
        $this->getJson($policy)->assertExactJson(['mode' => 'otp', 'source' => 'sub_portal']);
        $this->postJson($policy, ['mode' => 'both'])->assertExactJson(['mode' => 'both', 'source' => 'organization']);
        $this->getJson("/api/v1/tenants/{$otherTenant}/credential-policy")
            ->assertExactJson(['mode' => 'temporary_password', 'source' => 'main_portal']);
        $this->postJson($policy, ['mode' => 'inherit'])->assertExactJson(['mode' => 'otp', 'source' => 'sub_portal']);
        $this->assertDatabaseHas('portal_events', ['subject_id' => $provider, 'action' => 'organization_user.provider_default_changed']);
        $this->getJson('/api/v1/tenants/'.Str::uuid7().'/credential-policy')->assertNotFound();
    }

    public function test_access_changes_keep_scope_association_and_actions_separate(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $this->configureOperationApproval($shop, ApprovalPolicySources::DIRECT_ACCESS);
        $id = Str::uuid7()->toString();
        DB::table('users')->insert(['id' => $id, 'code' => 'AA2000', 'email' => 'operator@example.test', 'password' => 'unused']);
        DB::table('customer_accounts')->insert(['user_id' => $id, 'tenant_id' => $tenant, 'state' => 'Active']);
        $endpoint = "/api/v1/tenants/{$tenant}/organization-users/AA2000/business-access/{$shop}";
        $full = ['associated' => true, 'in_scope' => true, 'actions' => ['mapping.initiate']];
        $this->getJson($endpoint)->assertUnauthorized();
        $this->actingAs($administrator);
        $this->getJson($endpoint)->assertExactJson(['associated' => false, 'in_scope' => false, 'actions' => []]);
        $this->postJson($endpoint, [...$full, 'actions' => ['mapping.delete']])->assertUnprocessable();
        $this->approveAccessChange($endpoint, $full, $administrator)->assertJsonFragment($full);
        $this->postJson($endpoint, $full)->assertExactJson($full);
        $this->assertSame(1, DB::table('portal_events')->where('action', 'organization_user.access_changed')->count());

        $operator = User::findOrFail($id);
        $this->actingAs($operator);
        $this->getJson('/api/v1/mapping-contexts')->assertJsonCount(1);
        $this->postJson($endpoint, $full)->assertForbidden();
        foreach ([
            ['associated' => false, 'in_scope' => true, 'actions' => ['mapping.initiate']],
            ['associated' => true, 'in_scope' => false, 'actions' => ['mapping.initiate']],
            ['associated' => true, 'in_scope' => true, 'actions' => []],
        ] as $index => $restriction) {
            $this->actingAs($administrator);
            if ($index === 0) {
                $this->postJson($endpoint, $restriction)->assertUnprocessable();
                $this->getJson($endpoint)->assertExactJson($full);
                $this->postJson($endpoint, [...$restriction, 'reason' => 'Restrict access'])->assertExactJson($restriction);
                $audit = DB::table('portal_events')->where('action', 'organization_user.access_changed')->get()->map(fn ($event) => json_decode($event->details, true, flags: JSON_THROW_ON_ERROR))->pluck('reason')->all();
                $this->assertContains('Restrict access', $audit);
            } else {
                $this->approveAccessChange($endpoint, $restriction, $administrator)->assertJsonFragment($restriction);
            }
            $this->actingAs($operator);
            $this->getJson('/api/v1/mapping-contexts')->assertJsonCount(0);
        }
        $this->assertDatabaseHas('customer_accounts', ['user_id' => $id, 'state' => 'Active']);
        $events = DB::table('portal_events')->where('action', 'organization_user.access_changed')->get();
        $this->assertCount(4, $events);
        $audit = json_decode($events->last()->details, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($tenant, $audit['tenant_id']);
        $this->assertFalse($audit['before']['in_scope']);
        $this->assertSame([], $audit['after']['actions']);

        $this->actingAs($administrator);
        $this->postJson(str_replace($tenant, Str::uuid7()->toString(), $endpoint), $full)->assertNotFound();
        $this->getJson(str_replace($shop, Str::uuid7()->toString(), $endpoint))->assertNotFound();
    }

    public function test_authorized_direct_mapping_without_configured_approval_executes_directly(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $user = Str::uuid7()->toString();
        DB::table('users')->insert(['id' => $user, 'code' => 'AA7010', 'email' => 'unconfigured-access@example.test', 'password' => 'unused']);
        DB::table('customer_accounts')->insert(['user_id' => $user, 'tenant_id' => $tenant, 'state' => 'Active']);
        $path = "/api/v1/tenants/{$tenant}/organization-users/AA7010/business-access/{$shop}";
        $state = ['associated' => true, 'in_scope' => true, 'actions' => ['mapping.initiate']];
        $this->actingAs($administrator)->postJson($path, $state)->assertOk()->assertExactJson($state);
        $this->assertDatabaseHas('customer_permissions', ['user_id' => $user, 'business_id' => $shop, 'action' => 'mapping.initiate']);
        $this->assertDatabaseCount('approval_policy_changes', 0);
    }

    public function test_ambiguous_identity_cannot_receive_grants_lifecycle_changes_or_credentials(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $provider = Str::uuid7()->toString();
        DB::table('business_identities')->insert(['id' => $provider, 'kind' => 'Sub-Portal', 'professional_name' => 'Provider']);
        DB::table('portal_grants')->insert(['business_id' => DB::table('portal_installation')->where('id', 1)->value('portal_id'),
            'user_id' => $administrator->id, 'permission' => 'provider_users.manage']);
        $user = Str::uuid7()->toString();
        $code = 'AA7011';
        DB::table('users')->insert(['id' => $user, 'code' => $code, 'email' => 'ambiguous@example.test', 'password' => 'unused']);
        DB::table('customer_accounts')->insert(['user_id' => $user, 'tenant_id' => $tenant, 'state' => 'Active']);
        DB::table('provider_accounts')->insert(['user_id' => $user, 'provider_id' => $provider, 'state' => 'Active']);
        $transport = new ArrayTransport;
        Mail::extend('memory-test', static fn () => $transport);
        config(['mail.default' => 'memory-test', 'mail.mailers.memory-test.transport' => 'memory-test']);
        $root = "/api/v1/tenants/{$tenant}/organization-users";
        $providerRoot = "/api/v1/providers/{$provider}/users";
        $this->actingAs($administrator)->postJson("{$root}/{$code}/business-access/{$shop}", [
            'associated' => true, 'in_scope' => true, 'actions' => ['mapping.initiate'],
        ])->assertNotFound();
        foreach ([$root, $providerRoot] as $path) {
            $this->postJson("{$path}/{$code}/lifecycle", ['state' => 'Suspended', 'expected_state' => 'Active', 'reason' => 'Restriction'])->assertNotFound();
            $this->postJson("{$path}/recover", ['code' => $code, 'reason' => 'Credential recovery'])->assertNotFound();
        }
        $this->assertDatabaseMissing('customer_permissions', ['user_id' => $user]);
        $this->assertDatabaseMissing('customer_business_associations', ['user_id' => $user]);
        $this->assertDatabaseHas('customer_accounts', ['user_id' => $user, 'state' => 'Active', 'session_version' => 0]);
        $this->assertDatabaseHas('provider_accounts', ['user_id' => $user, 'state' => 'Active', 'session_version' => 0]);
        $this->assertDatabaseMissing('organization_user_setups', ['user_id' => $user]);
        $this->assertDatabaseMissing('provider_user_setups', ['user_id' => $user]);

        $hash = Hash::make('123456');
        foreach (['customer_accounts' => 'organization_user_setups', 'provider_accounts' => 'provider_user_setups'] as $accounts => $setups) {
            DB::table($accounts)->where('user_id', $user)->update(['state' => 'Pending Verification']);
            DB::table($setups)->insert(['user_id' => $user, 'purpose' => 'setup', 'mode' => 'otp', 'issue_count' => 1,
                'last_issued_at' => now()->subMinutes(2), 'otp_hash' => $hash, 'otp_expires_at' => now()->addMinutes(5)]);
        }
        foreach ([$root, $providerRoot] as $path) {
            $this->postJson("{$path}/reissue", ['code' => $code])->assertNotFound();
        }
        $this->assertFalse(SetupDelivery::send($tenant, $code, null, '123456'));
        $this->assertFalse(SetupDelivery::send($provider, $code, null, '123456', provider: true));
        $this->assertCount(0, $transport->messages());
        $this->postJson('/api/v1/logout')->assertNoContent();
        $this->postJson('/api/v1/organization-setup/verify', ['code' => $code, 'otp' => '123456'])->assertUnprocessable();
        foreach (['organization_user_setups', 'provider_user_setups'] as $setups) {
            $this->assertDatabaseHas($setups, ['user_id' => $user, 'issue_count' => 1, 'otp_hash' => $hash, 'session_digest' => null]);
        }
    }

    public function test_ambiguous_reviewer_and_beneficiary_cannot_complete_frozen_direct_access_request(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $provider = Str::uuid7()->toString();
        DB::table('business_identities')->insert(['id' => $provider, 'kind' => 'Sub-Portal', 'professional_name' => 'Provider']);
        $reviewer = Str::uuid7()->toString();
        $target = Str::uuid7()->toString();
        foreach ([$reviewer => 'AA7013', $target => 'AA7014'] as $user => $code) {
            DB::table('users')->insert(['id' => $user, 'code' => $code, 'email' => $code.'@example.test', 'password' => 'unused']);
            DB::table('customer_accounts')->insert(['user_id' => $user, 'tenant_id' => $tenant, 'state' => 'Active']);
        }
        $binding = ['user_id' => $reviewer, 'business_id' => $shop];
        DB::table('customer_business_associations')->insert([...$binding, 'active' => true]);
        DB::table('customer_business_scopes')->insert($binding);
        DB::table('customer_permissions')->insert([...$binding, 'action' => ApprovalPolicyChanges::ACTION_REVIEW_PERMISSIONS[ApprovalPolicySources::DIRECT_ACCESS]]);
        $mainReviewer = $this->provisioningReviewer();
        DB::table('role_approval_policies')->insert(['business_id' => $shop, 'operation' => ApprovalPolicySources::DIRECT_ACCESS,
            'stages' => json_encode([['reviewers' => [$reviewer, $mainReviewer->id], 'required' => 1]], JSON_THROW_ON_ERROR)]);
        $path = "/api/v1/tenants/{$tenant}/organization-users/AA7014/business-access/{$shop}";
        $id = $this->actingAs($administrator)->postJson($path, ['associated' => true, 'in_scope' => true,
            'actions' => ['mapping.initiate'], 'reason' => 'Expand access'])->assertAccepted()->json('id');
        $decision = $path.'/approvals/'.$id.'/decision';
        DB::table('provider_accounts')->insert(['user_id' => $reviewer, 'provider_id' => $provider, 'state' => 'Active']);
        $this->actingAs(User::findOrFail($reviewer))->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        $this->assertDatabaseHas('approval_policy_changes', ['id' => $id, 'status' => 'pending']);
        $this->assertDatabaseHas('customer_permissions', [...$binding, 'action' => ApprovalPolicyChanges::ACTION_REVIEW_PERMISSIONS[ApprovalPolicySources::DIRECT_ACCESS]]);
        DB::table('provider_accounts')->insert(['user_id' => $target, 'provider_id' => $provider, 'state' => 'Active']);
        $this->actingAs($mainReviewer)->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseMissing('customer_permissions', ['user_id' => $target]);
        $this->assertDatabaseMissing('customer_business_associations', ['user_id' => $target]);
        $this->assertDatabaseMissing('customer_business_scopes', ['user_id' => $target]);
    }

    public function test_direct_mapping_grants_cannot_bypass_configured_approval(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $this->configureOperationApproval($shop, ApprovalPolicySources::DIRECT_ACCESS);
        $user = Str::uuid7()->toString();
        DB::table('users')->insert(['id' => $user, 'code' => 'AA7011', 'email' => 'direct@example.test', 'password' => 'unused']);
        DB::table('customer_accounts')->insert(['user_id' => $user, 'tenant_id' => $tenant, 'state' => 'Active']);
        $path = "/api/v1/tenants/{$tenant}/organization-users/AA7011/business-access/{$shop}";
        $binding = ['user_id' => $user, 'business_id' => $shop];
        $state = ['associated' => true, 'in_scope' => true, 'actions' => ['mapping.initiate']];
        $this->approveAccessChange($path, $state, $administrator);
        $this->postJson($path, $state)->assertOk(); // No new grant.
        $this->postJson($path, [...$state, 'in_scope' => false, 'reason' => 'Restrict scope'])->assertOk();
        $this->postJson($path, $state)->assertUnprocessable();
        $this->assertDatabaseMissing('customer_business_scopes', $binding);
        $this->postJson($path, [...$state, 'in_scope' => false, 'actions' => [], 'reason' => 'Remove permission'])->assertOk();
        $this->assertDatabaseMissing('customer_permissions', [...$binding, 'action' => 'mapping.initiate']);
        $this->postJson($path, $state)->assertUnprocessable();
        $this->assertDatabaseMissing('customer_permissions', [...$binding, 'action' => 'mapping.initiate']);
        $this->approveAccessChange($path, [...$state, 'actions' => ['mapping.end']], $administrator);
    }

    public function test_association_restore_requires_configured_approval_for_retained_role(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $this->configureOperationApproval($shop, ApprovalPolicySources::DIRECT_ACCESS);
        $user = Str::uuid7()->toString();
        $role = Str::uuid7()->toString();
        DB::table('users')->insert(['id' => $user, 'code' => 'AA7012', 'email' => 'retained@example.test', 'password' => 'unused']);
        DB::table('customer_accounts')->insert(['user_id' => $user, 'tenant_id' => $tenant, 'state' => 'Active']);
        $binding = ['user_id' => $user, 'business_id' => $shop];
        DB::table('customer_business_associations')->insert([...$binding, 'active' => false]);
        DB::table('customer_business_scopes')->insert($binding);
        DB::table('organization_business_roles')->insert(['id' => $role, 'business_id' => $shop, 'name' => 'Retained mapping role']);
        DB::table('organization_role_permissions')->insert(['role_id' => $role, 'action' => 'mapping.initiate']);
        DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $user]);
        $this->actingAs($administrator)->postJson("/api/v1/tenants/{$tenant}/organization-users/AA7012/business-access/{$shop}", [
            'associated' => true, 'in_scope' => true, 'actions' => [],
        ])->assertUnprocessable();
        $this->assertDatabaseHas('customer_business_associations', [...$binding, 'active' => false]);
    }

    public function test_mapping_provisioning_and_delegation_require_configured_approval(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $this->configureOperationApproval($shop, ApprovalPolicySources::DIRECT_ACCESS);
        $this->configureOperationApproval($shop, ApprovalPolicySources::DELEGATE_ACCESS);
        $this->configureOperationApproval($shop, ApprovalPolicySources::PROVISION);
        $delegate = Str::uuid7()->toString();
        DB::table('users')->insert(['id' => $delegate, 'code' => 'AA7013', 'email' => 'delegate@example.test', 'password' => 'unused']);
        DB::table('customer_accounts')->insert(['user_id' => $delegate, 'tenant_id' => $tenant, 'state' => 'Active']);
        $path = "/api/v1/tenants/{$tenant}";
        $grant = "{$path}/businesses/{$shop}/access-delegations";
        $this->approveAccessChange("{$path}/organization-users/AA7013/business-access/{$shop}", [
            'associated' => true, 'in_scope' => true, 'actions' => [],
        ], $administrator);
        $this->postJson($grant, ['code' => 'AA7013', 'minutes' => 10, 'actions' => ['mapping.initiate']])->assertUnprocessable();
        $this->assertDatabaseCount('organization_access_delegations', 0);
        $this->postJson("{$path}/credential-policy", ['mode' => 'otp'])->assertOk();
        Mail::extend('memory-test', static fn () => new ArrayTransport);
        config(['mail.default' => 'memory-test', 'mail.mailers.memory-test.transport' => 'memory-test']);
        $this->postJson("{$path}/organization-users", ['email' => 'blocked@example.test', 'business_id' => $shop, 'actions' => ['mapping.initiate']])->assertUnprocessable();
        $this->assertDatabaseMissing('users', ['email' => 'blocked@example.test']);
        $this->approveAccessChange($grant, ['code' => 'AA7013', 'minutes' => 10, 'actions' => ['mapping.end']], $administrator)->assertJsonStructure(['grant_id', 'ends_at']);
    }

    public function test_existing_delegation_cannot_bypass_configured_direct_access_approval(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $this->configureOperationApproval($shop, ApprovalPolicySources::DIRECT_ACCESS);
        $this->configureOperationApproval($shop, ApprovalPolicySources::DELEGATE_ACCESS);
        $path = "/api/v1/tenants/{$tenant}";
        foreach (['AA7014', 'AA7015'] as $code) {
            $user = Str::uuid7()->toString();
            DB::table('users')->insert(['id' => $user, 'code' => $code, 'email' => $code.'@example.test', 'password' => 'unused']);
            DB::table('customer_accounts')->insert(['user_id' => $user, 'tenant_id' => $tenant, 'state' => 'Active']);
            $this->approveAccessChange("{$path}/organization-users/{$code}/business-access/{$shop}", [
                'associated' => true, 'in_scope' => true, 'actions' => [],
            ], $administrator);
        }
        $this->approveAccessChange("{$path}/businesses/{$shop}/access-delegations", [
            'code' => 'AA7014', 'minutes' => 15, 'actions' => ['mapping.initiate'],
        ], $administrator);
        $this->actingAs(User::where('code', 'AA7014')->firstOrFail())->postJson("{$path}/organization-users/AA7015/business-access/{$shop}", [
            'associated' => true, 'in_scope' => true, 'actions' => ['mapping.initiate'],
        ])->assertUnprocessable();
        $this->assertDatabaseMissing('customer_permissions', ['user_id' => User::where('code', 'AA7015')->value('id'), 'business_id' => $shop, 'action' => 'mapping.initiate']);
    }

    public function test_delegation_allows_only_scoped_changes_before_expiry_or_revocation(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $this->configureOperationApproval($shop, ApprovalPolicySources::DIRECT_ACCESS);
        $this->configureOperationApproval($shop, ApprovalPolicySources::DELEGATE_ACCESS);
        foreach (['AA3011', 'AA3012'] as $code) {
            $id = Str::uuid7()->toString();
            DB::table('users')->insert(['id' => $id, 'code' => $code, 'email' => $code.'@example.test', 'password' => 'unused']);
            DB::table('customer_accounts')->insert(['user_id' => $id, 'tenant_id' => $tenant, 'state' => 'Active']);
        }
        $delegate = User::where('code', 'AA3011')->firstOrFail();
        $target = User::where('code', 'AA3012')->firstOrFail();
        $targetPath = "/api/v1/tenants/{$tenant}/organization-users/AA3012/business-access/{$shop}";
        $ownPath = "/api/v1/tenants/{$tenant}/organization-users/AA3011/business-access/{$shop}";
        $grantPath = "/api/v1/tenants/{$tenant}/businesses/{$shop}/access-delegations";
        $input = ['code' => 'AA3011', 'minutes' => 15, 'actions' => ['mapping.initiate']];
        $full = ['associated' => true, 'in_scope' => true, 'actions' => ['mapping.initiate']];
        $this->getJson('/api/v1/organization-access-delegations')->assertUnauthorized();
        $this->getJson($grantPath)->assertUnauthorized();
        $this->actingAs($administrator);
        $this->postJson($grantPath, $input)->assertUnprocessable();
        $this->approveAccessChange($ownPath, [...$full, 'actions' => []], $administrator);
        $beforeGrant = (int) DB::table('entity_authorization_versions')->where('business_id', $shop)->value('version');
        $grant = $this->approveAccessChange($grantPath, $input, $administrator)->json('grant_id');
        $this->assertSame($beforeGrant + 1, (int) DB::table('entity_authorization_versions')->where('business_id', $shop)->value('version'));
        $this->getJson($grantPath)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $grant)
            ->assertJsonPath('data.0.code', 'AA3011')->assertJsonPath('data.0.allowed_actions', ['mapping.initiate']);
        $wrongTenant = Str::uuid7()->toString();
        $this->getJson("/api/v1/tenants/{$wrongTenant}/businesses/{$shop}/access-delegations")->assertNotFound();
        $this->actingAs($delegate);
        $this->getJson($grantPath)->assertForbidden();
        $this->postJson("/api/v1/organization-access-delegations/{$grant}/revoke", ['reason' => 'Unauthorized attempt'])->assertForbidden();
        $this->getJson('/api/v1/organization-access-delegations')->assertJsonCount(1)->assertJsonPath('0.id', $grant);
        $this->getJson('/api/v1/workspace-access')->assertOk()->assertJsonPath('administration', [])
            ->assertJsonPath('delegations.0.id', $grant);
        $this->getJson($targetPath)->assertOk();
        $this->postJson($targetPath, [...$full, 'actions' => ['mapping.end']])->assertForbidden();
        $this->postJson($ownPath, $full)->assertForbidden();
        $this->postJson($grantPath, [...$input, 'code' => 'AA3012'])->assertForbidden();
        $this->approveAccessChange($targetPath, $full, $delegate)->assertJsonFragment($full);
        $this->assertDatabaseHas('portal_events', ['action' => 'organization_user.access_changed', 'actor_id' => $delegate->id, 'subject_id' => $target->id]);
        $this->travel(16)->minutes();
        $this->getJson('/api/v1/organization-access-delegations')->assertJsonCount(0);
        $this->postJson($targetPath, [...$full, 'associated' => false])->assertForbidden();

        $this->actingAs($administrator);
        $second = $this->approveAccessChange($grantPath, $input, $administrator)->json('grant_id');
        // A dormant but unexpired grant must still be discoverable for revocation.
        DB::table('customer_business_associations')->where(['user_id' => $delegate->id, 'business_id' => $shop])->update(['active' => false]);
        $this->getJson($grantPath)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $second);
        $revoke = "/api/v1/organization-access-delegations/{$second}/revoke";
        $beforeRevoke = (int) DB::table('entity_authorization_versions')->where('business_id', $shop)->value('version');
        $this->postJson($revoke)->assertUnprocessable();
        $this->assertNull(DB::table('organization_access_delegations')->where('id', $second)->value('revoked_at'));
        DB::table('permission_definitions')->where('code', 'mapping.initiate')->update(['active' => false]);
        $this->getJson($grantPath)->assertOk()->assertJsonPath('data.0.inactive_actions', ['mapping.initiate']);
        $this->postJson($revoke, ['reason' => 'End temporary administration'])->assertUnprocessable();
        $this->assertNull(DB::table('organization_access_delegations')->where('id', $second)->value('revoked_at'));
        DB::table('permission_definitions')->where('code', 'mapping.initiate')->update(['active' => true]);
        $this->postJson($revoke, ['reason' => 'End temporary administration'])->assertOk();
        $this->getJson($grantPath)->assertOk()->assertJsonCount(0, 'data');
        // Restore association to prove revocation, not only dormancy, blocks the recipient.
        DB::table('customer_business_associations')->where(['user_id' => $delegate->id, 'business_id' => $shop])->update(['active' => true]);
        $this->assertSame($beforeRevoke + 1, (int) DB::table('entity_authorization_versions')->where('business_id', $shop)->value('version'));
        $this->postJson($revoke, ['reason' => 'End temporary administration'])->assertNotFound();
        $this->assertSame($beforeRevoke + 1, (int) DB::table('entity_authorization_versions')->where('business_id', $shop)->value('version'));
        $this->actingAs($delegate);
        $this->getJson($targetPath)->assertForbidden();
        $this->assertDatabaseHas('portal_events', ['action' => 'organization_access.delegation_revoked', 'subject_id' => $second]);
        $details = DB::table('portal_events')->where(['action' => 'organization_access.delegation_revoked', 'subject_id' => $second])->value('details');
        $this->assertSame('End temporary administration', json_decode($details, true, flags: JSON_THROW_ON_ERROR)['reason']);
    }

    public function test_mapping_delegation_cannot_reactivate_retained_grant_limits_or_sensitive_clearance(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $this->configureOperationApproval($shop, ApprovalPolicySources::DIRECT_ACCESS);
        $this->configureOperationApproval($shop, ApprovalPolicySources::DELEGATE_ACCESS);
        $reviewer = $this->provisioningReviewer();
        foreach (['AA3021', 'AA3022'] as $code) {
            $id = Str::uuid7()->toString();
            DB::table('users')->insert(['id' => $id, 'code' => $code, 'email' => $code.'@example.test', 'password' => 'unused']);
            DB::table('customer_accounts')->insert(['user_id' => $id, 'tenant_id' => $tenant, 'state' => 'Active']);
        }
        $delegate = User::where('code', 'AA3021')->firstOrFail();
        $target = User::where('code', 'AA3022')->firstOrFail();
        $path = "/api/v1/tenants/{$tenant}/organization-users/AA3022/business-access/{$shop}";
        $input = ['associated' => true, 'in_scope' => true, 'actions' => [], 'reason' => 'Expand scope'];
        $this->approveAccessChange("/api/v1/tenants/{$tenant}/organization-users/AA3021/business-access/{$shop}", $input, $administrator);
        $this->approveAccessChange("/api/v1/tenants/{$tenant}/businesses/{$shop}/access-delegations", [
            'code' => 'AA3021', 'minutes' => 15, 'actions' => ['mapping.initiate'],
        ], $administrator);
        $role = Str::uuid7()->toString();
        DB::table('organization_business_roles')->insert(['id' => $role, 'business_id' => $shop, 'name' => 'Retained grant manager']);
        DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $target->id]);
        DB::table('entity_role_grant_limits')->insert(['role_id' => $role, 'action' => 'mapping.initiate']);
        $this->actingAs($delegate)->postJson($path, $input)->assertForbidden();
        DB::table('entity_role_grant_limits')->where('role_id', $role)->delete();
        $clearance = ['classification' => 'sensitive', 'granted_by' => $administrator->id, 'reason' => 'Previously approved', 'granted_at' => now()];
        DB::table('role_clearance_grants')->insert(['id' => Str::uuid7()->toString(), 'role_id' => $role, ...$clearance]);
        $this->postJson($path, $input)->assertForbidden();
        DB::table('role_clearance_grants')->where('role_id', $role)->delete();
        DB::table('user_clearance_grants')->insert(['id' => Str::uuid7()->toString(), 'business_id' => $shop, 'user_id' => $target->id, ...$clearance]);
        $this->postJson($path, $input)->assertForbidden();
        $this->assertDatabaseMissing('customer_business_associations', ['user_id' => $target->id, 'business_id' => $shop]);
        $this->assertDatabaseMissing('approval_policy_changes', ['requester_id' => $delegate->id, 'operation' => 'direct_access']);
        // The established governing administrator can still request independent expansion.
        $this->approveAccessChange($path, $input, $administrator)->assertJsonPath('associated', true);
        $this->actingAs($delegate)->postJson($path, [...$input, 'in_scope' => false])->assertForbidden();
        $this->assertDatabaseHas('customer_business_scopes', ['user_id' => $target->id, 'business_id' => $shop]);
    }

    public function test_roles_do_not_expand_association_scope_or_delegate_authority(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $this->configureOperationApproval($shop, ApprovalPolicySources::DIRECT_ACCESS);
        $this->configureOperationApproval($shop, ApprovalPolicySources::DELEGATE_ACCESS);
        $roles = "/api/v1/entities/{$shop}/roles";
        $access = "/api/v1/tenants/{$tenant}/organization-users/AA4011/business-access/{$shop}";
        $delegateAccess = "/api/v1/tenants/{$tenant}/organization-users/AA4012/business-access/{$shop}";
        $mapping = '/api/v1/mapping-contexts';
        $definition = ['name' => 'Shop liaison', 'actions' => ['mapping.end'], 'grant_actions' => []];
        $scope = ['associated' => true, 'in_scope' => true, 'actions' => []];

        foreach (['AA4011', 'AA4012'] as $code) {
            $uid = Str::uuid7()->toString();
            DB::table('users')->insert(['id' => $uid, 'code' => $code, 'email' => $code.'@example.test', 'password' => 'unused']);
            DB::table('customer_accounts')->insert(['user_id' => $uid, 'tenant_id' => $tenant, 'state' => 'Active']);
        }
        $operator = User::where('code', 'AA4011')->firstOrFail();
        $delegate = User::where('code', 'AA4012')->firstOrFail();
        $this->getJson($roles)->assertUnauthorized();
        $this->actingAs($administrator);
        $this->postJson($roles, [...$definition, 'actions' => ['mapping.delete']])->assertUnprocessable();
        $role = $this->postJson($roles, $definition)->assertCreated()->json('id');
        $this->postJson($roles, $definition)->assertConflict();
        $this->getJson($roles)->assertOk()->assertJsonPath('data.0.actions', ['mapping.end']);
        $assign = "{$roles}/{$role}/assign";
        $revoke = "{$roles}/{$role}/revoke";
        $this->postJson($assign, ['code' => 'AA9999', 'expected_version' => 1])->assertUnprocessable();
        $this->postJson($assign, ['code' => 'AA4011', 'expected_version' => 1])->assertUnprocessable();
        $this->assertDatabaseCount('organization_role_assignments', 0);
        $this->actingAs($operator);
        $this->getJson($mapping)->assertJsonCount(0);
        $this->postJson($assign, ['code' => 'AA4011', 'expected_version' => 1])->assertForbidden();

        $this->actingAs($administrator);
        $this->approveAccessChange($access, $scope, $administrator);
        $this->postJson($assign, ['code' => 'AA4011', 'expected_version' => 1])->assertExactJson(['assigned' => true]);
        $this->postJson($assign, ['code' => 'AA4011', 'expected_version' => 1])->assertOk();
        $this->assertSame(1, DB::table('portal_events')->where('action', 'entity_role.assigned')->count());
        $this->approveAccessChange($delegateAccess, $scope, $administrator);
        $this->approveAccessChange("/api/v1/tenants/{$tenant}/businesses/{$shop}/access-delegations", [
            'code' => 'AA4012', 'minutes' => 10, 'actions' => ['mapping.initiate'],
        ], $administrator);
        $this->actingAs($delegate);
        $this->postJson($access, [...$scope, 'in_scope' => false])->assertForbidden();

        $this->actingAs($operator);
        $this->getJson($mapping)->assertJsonCount(1)->assertJsonPath('0.action', 'mapping.end');
        $this->actingAs($administrator);
        $this->approveAccessChange($access, [...$scope, 'actions' => ['mapping.end']], $administrator);
        $this->actingAs($operator);
        $this->getJson($mapping)->assertJsonCount(1);
        $this->actingAs($administrator);
        $this->postJson($revoke, ['code' => 'AA4011', 'expected_version' => 1, 'reason' => 'Remove role'])->assertExactJson(['assigned' => false]);
        $this->actingAs($operator);
        $this->getJson($mapping)->assertJsonCount(1);
        $this->actingAs($administrator);
        $this->postJson($access, [...$scope, 'reason' => 'Remove direct grant'])->assertOk();
        $this->actingAs($operator);
        $this->getJson($mapping)->assertJsonCount(0);
    }

    public function test_role_assignment_obeys_configured_approval_and_invalidates_changed_role(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $main = DB::table('portal_installation')->value('portal_id');
        $reviewer = Str::uuid7()->toString();
        $target = Str::uuid7()->toString();
        DB::table('users')->insert([
            ['id' => $reviewer, 'code' => 'AA6211', 'email' => 'legacy-reviewer@example.test', 'password' => 'unused'],
            ['id' => $target, 'code' => 'AA6212', 'email' => 'legacy-target@example.test', 'password' => 'unused'],
        ]);
        DB::table('portal_grants')->insert([
            ['user_id' => $reviewer, 'business_id' => $main, 'permission' => EntityRoleAccess::ROLE_REVIEW_PERMISSIONS[ApprovalPolicySources::ASSIGN]],
            ['user_id' => $administrator->id, 'business_id' => $main, 'permission' => 'organization_roles.approval_policy'],
        ]);
        DB::table('entity_user_scopes')->insert(['user_id' => $reviewer, 'business_id' => $main]);
        DB::table('customer_accounts')->insert(['user_id' => $target, 'tenant_id' => $tenant, 'state' => 'Active']);
        $this->associateAndScope($target, $shop);
        $base = "/api/v1/tenants/{$tenant}/businesses/{$shop}";
        $this->actingAs($administrator);
        $role = $this->postJson("/api/v1/entities/{$shop}/roles", ['name' => 'Configured review', 'actions' => ['mapping.confirm'], 'grant_actions' => []])->assertCreated()->json('id');
        $assignment = "/api/v1/entities/{$shop}/roles/{$role}/assign";
        $approval = "/api/v1/authorization/operation-policies/{$shop}";
        $input = ['code' => 'AA6212', 'expected_version' => 1];
        // The configured assignment policy, not legacy catalogue metadata, governs this workflow.
        $this->assertDatabaseCount('organization_role_assignments', 0);
        $this->putJson("{$approval}/assign", ['expiry_minutes' => null, 'expected_version' => 0, 'reason' => 'Configure approval', 'stages' => [['reviewers' => [User::where('code', 'AA6211')->value('id')], 'required' => 1]]])->assertOk();
        $request = $this->postJson($assignment, $input)->assertAccepted()->json('id');
        DB::table('organization_role_permissions')->insert(['role_id' => $role, 'action' => 'mapping.end']);
        $this->actingAs(User::findOrFail($reviewer))->postJson("/api/v1/entities/{$shop}/roles/approvals/{$request}/decision", ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseCount('organization_role_assignments', 0);
        $this->assertDatabaseHas('entity_role_changes', ['id' => $request, 'status' => 'invalidated']);
        $request = $this->actingAs($administrator)->postJson($assignment, $input)->assertAccepted()->json('id');
        DB::table('permission_definitions')->where('code', 'mapping.confirm')->increment('version');
        $this->actingAs(User::findOrFail($reviewer))->postJson("/api/v1/entities/{$shop}/roles/approvals/{$request}/decision", ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseCount('organization_role_assignments', 0);
        $request = $this->actingAs($administrator)->postJson($assignment, $input)->assertAccepted()->json('id');
        $this->postJson("/api/v1/entities/{$shop}/roles/approvals/{$request}/decision", ['decision' => 'approve'])->assertForbidden();
        $this->actingAs(User::findOrFail($reviewer))->postJson("/api/v1/entities/{$shop}/roles/approvals/{$request}/decision", ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('organization_role_assignments', ['role_id' => $role, 'user_id' => $target]);
    }

    public function test_role_writer_requires_completed_approval_and_rechecks_target_account(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $main = DB::table('portal_installation')->value('portal_id');
        $reviewer = (string) Str::uuid7();
        $target = (string) Str::uuid7();
        DB::table('users')->insert([
            ['id' => $reviewer, 'code' => 'AA6211', 'email' => 'legacy-proof-reviewer@example.test', 'password' => 'unused'],
            ['id' => $target, 'code' => 'AA6212', 'email' => 'legacy-proof-target@example.test', 'password' => 'unused'],
        ]);
        DB::table('portal_grants')->insert(['user_id' => $reviewer, 'business_id' => $main, 'permission' => EntityRoleAccess::ROLE_REVIEW_PERMISSIONS[ApprovalPolicySources::ASSIGN]]);
        DB::table('entity_user_scopes')->insert(['user_id' => $reviewer, 'business_id' => $main]);
        DB::table('customer_accounts')->insert(['user_id' => $target, 'tenant_id' => $tenant, 'state' => 'Active']);
        $this->associateAndScope($target, $shop);
        $base = "/api/v1/tenants/{$tenant}/businesses/{$shop}";
        $role = $this->actingAs($administrator)->postJson("/api/v1/entities/{$shop}/roles", ['name' => 'Role proof', 'actions' => ['mapping.confirm'], 'grant_actions' => []])->assertCreated()->json('id');
        DB::table('role_approval_policies')->insert(['business_id' => $shop, 'operation' => 'assign', 'stages' => json_encode([['reviewers' => [$reviewer], 'required' => 1]], JSON_THROW_ON_ERROR)]);
        $id = $this->postJson("/api/v1/entities/{$shop}/roles/{$role}/assign", ['code' => 'AA6212', 'expected_version' => 1])->assertAccepted()->json('id');
        $binding = ['user_id' => $target, 'role_id' => $role];
        $this->assertTrue((new \ReflectionMethod(EntityRoles::class, 'apply'))->isPrivate());
        $this->postJson("/api/v1/entities/{$shop}/roles/approvals/{$id}/decision", ['decision' => 'approve'])->assertForbidden();
        $unknown = (string) Str::uuid7();
        $this->actingAs(User::findOrFail($reviewer))->postJson("/api/v1/entities/{$shop}/roles/approvals/{$unknown}/decision", ['decision' => 'approve'])->assertNotFound();
        $this->assertDatabaseMissing('organization_role_assignments', $binding);
        DB::table('entity_role_changes')->where('id', $id)->update(['expires_at' => now()->addHour()]);
        $this->actingAs(User::findOrFail($reviewer))->postJson("/api/v1/entities/{$shop}/roles/approvals/{$id}/decision", ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseMissing('organization_role_assignments', $binding);
        $this->assertDatabaseHas('entity_role_changes', ['id' => $id, 'status' => 'invalidated']);
        $id = $this->actingAs($administrator)->postJson("/api/v1/entities/{$shop}/roles/{$role}/assign", ['code' => 'AA6212', 'expected_version' => 1])->assertAccepted()->json('id');
        DB::table('customer_accounts')->where('user_id', $target)->increment('session_version');
        $this->actingAs(User::findOrFail($reviewer))->postJson("/api/v1/entities/{$shop}/roles/approvals/{$id}/decision", ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseMissing('organization_role_assignments', $binding);
        $this->assertDatabaseHas('entity_role_changes', ['id' => $id, 'status' => 'invalidated']);
        $id = $this->actingAs($administrator)->postJson("/api/v1/entities/{$shop}/roles/{$role}/assign", ['code' => 'AA6212', 'expected_version' => 1])->assertAccepted()->json('id');
        $parent = DB::table('business_identities')->where('id', $shop)->value('parent_id');
        DB::table('business_identities')->where('id', $parent)->increment('lifecycle_version');
        $this->actingAs(User::findOrFail($reviewer))->postJson("/api/v1/entities/{$shop}/roles/approvals/{$id}/decision", ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseMissing('organization_role_assignments', $binding);
        $id = $this->actingAs($administrator)->postJson("/api/v1/entities/{$shop}/roles/{$role}/assign", ['code' => 'AA6212', 'expected_version' => 1])->assertAccepted()->json('id');
        $this->actingAs(User::findOrFail($reviewer))->postJson("/api/v1/entities/{$shop}/roles/approvals/{$id}/decision", ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('organization_role_assignments', $binding);
    }

    public function test_role_request_service_rejects_unauthorized_and_cross_tenant_submission(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        [$otherTenant] = $this->fixtureForOtherOrganization();
        $target = (string) Str::uuid7();
        $outsider = (string) Str::uuid7();
        DB::table('users')->insert([
            ['id' => $target, 'code' => 'AA6212', 'email' => 'request-target@example.test', 'password' => 'unused'],
            ['id' => $outsider, 'code' => 'AA6213', 'email' => 'request-outsider@example.test', 'password' => 'unused'],
        ]);
        DB::table('customer_accounts')->insert([
            ['user_id' => $target, 'tenant_id' => $tenant, 'state' => 'Active'],
            ['user_id' => $outsider, 'tenant_id' => $otherTenant, 'state' => 'Active'],
        ]);
        $base = "/api/v1/entities/{$shop}/roles";
        $role = $this->actingAs($administrator)->postJson($base, ['name' => 'Role submission', 'actions' => ['mapping.confirm'], 'grant_actions' => []])->assertCreated()->json('id');
        DB::table('role_approval_policies')->insert(['business_id' => $shop, 'operation' => 'assign', 'stages' => json_encode([['reviewers' => [$administrator->id], 'required' => 1]], JSON_THROW_ON_ERROR)]);
        foreach ([[$target, $outsider, 403], [$outsider, $administrator->id, 422]] as [$beneficiary, $actor, $status]) {
            try {
                app(EntityRoles::class)->assign($actor, $shop, $role, $beneficiary, 1);
                $this->fail('An unauthorized role approval request was accepted.');
            } catch (HttpExceptionInterface $exception) {
                $this->assertSame($status, $exception->getStatusCode());
            }
        }
        $this->assertDatabaseCount('entity_role_changes', 0);
        $this->assertDatabaseCount('organization_role_assignments', 0);
    }

    public function test_role_assignment_cannot_grant_an_unavailable_catalogue_action(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $target = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $target, 'code' => 'AA6212', 'email' => 'legacy-disabled-target@example.test', 'password' => 'unused']);
        DB::table('customer_accounts')->insert(['user_id' => $target, 'tenant_id' => $tenant, 'state' => 'Active']);
        $this->associateAndScope($target, $shop);
        $base = "/api/v1/entities/{$shop}/roles";
        $role = $this->actingAs($administrator)->postJson($base, ['name' => 'Disabled role', 'actions' => ['mapping.confirm'], 'grant_actions' => []])->assertCreated()->json('id');
        DB::table('permission_definitions')->where('code', 'mapping.confirm')->update(['assignable' => false]);
        $this->postJson("{$base}/{$role}/assign", ['code' => 'AA6212', 'expected_version' => 1])->assertUnprocessable();
        $this->assertDatabaseMissing('organization_role_assignments', ['user_id' => $target, 'role_id' => $role]);
    }

    public function test_restricting_direct_access_can_retain_a_disabled_catalogue_action_without_regranting_it(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $target = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $target, 'code' => 'AA6212', 'email' => 'retained-disabled@example.test', 'password' => 'unused']);
        DB::table('customer_accounts')->insert(['user_id' => $target, 'tenant_id' => $tenant, 'state' => 'Active']);
        $binding = ['user_id' => $target, 'business_id' => $shop];
        DB::table('customer_business_associations')->insert([...$binding, 'active' => true]);
        DB::table('customer_business_scopes')->insert($binding);
        foreach (['mapping.initiate', 'mapping.confirm'] as $code) {
            DB::table('customer_permissions')->insert([...$binding, 'action' => $code]);
        }
        DB::table('permission_definitions')->where('code', 'mapping.initiate')->update(['active' => false]);
        $path = "/api/v1/tenants/{$tenant}/organization-users/AA6212/business-access/{$shop}";
        $this->actingAs($administrator)->postJson($path, ['associated' => true, 'in_scope' => true, 'actions' => ['mapping.initiate'], 'reason' => 'Remove other permission'])->assertOk();
        $this->assertDatabaseHas('customer_permissions', [...$binding, 'action' => 'mapping.initiate']);
        $this->assertDatabaseMissing('customer_permissions', [...$binding, 'action' => 'mapping.confirm']);
        $this->postJson($path, ['associated' => true, 'in_scope' => true, 'actions' => [], 'reason' => 'Remove retained permission'])->assertUnprocessable();
        $this->postJson($path, ['associated' => true, 'in_scope' => true, 'actions' => ['mapping.initiate']])->assertOk();
        $this->assertDatabaseHas('customer_permissions', [...$binding, 'action' => 'mapping.initiate']);
    }

    public function test_governed_scope_restore_preserves_retained_inactive_and_nonassignable_grants(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $user = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $user, 'code' => 'AA6214', 'email' => 'retained-scope@example.test', 'password' => 'unused']);
        DB::table('customer_accounts')->insert(['user_id' => $user, 'tenant_id' => $tenant, 'state' => 'Active']);
        $binding = ['user_id' => $user, 'business_id' => $shop];
        DB::table('customer_business_associations')->insert([...$binding, 'active' => true]);
        foreach (['mapping.initiate', 'mapping.confirm'] as $action) {
            DB::table('customer_permissions')->insert([...$binding, 'action' => $action]);
        }
        DB::table('permission_definitions')->where('code', 'mapping.initiate')->update(['assignable' => false]);
        DB::table('permission_definitions')->where('code', 'mapping.confirm')->update(['active' => false]);
        $this->configureOperationApproval($shop, ApprovalPolicySources::DIRECT_ACCESS);
        $path = "/api/v1/tenants/{$tenant}/organization-users/AA6214/business-access/{$shop}";
        $this->approveAccessChange($path, ['associated' => true, 'in_scope' => true,
            'actions' => ['mapping.initiate', 'mapping.confirm'], 'reason' => 'Restore independent scope'], $administrator);
        $this->assertDatabaseHas('customer_business_scopes', $binding);
        $this->assertDatabaseHas('customer_permissions', [...$binding, 'action' => 'mapping.initiate']);
        $this->assertDatabaseHas('customer_permissions', [...$binding, 'action' => 'mapping.confirm']);
        $access = app(EntityRoleAccess::class);
        $this->assertTrue($access->allows($user, $shop, 'mapping.initiate'));
        $this->assertFalse($access->allows($user, $shop, 'mapping.confirm'));
    }

    public function test_mapping_direct_writer_cannot_remove_retained_non_mapping_grants(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $user = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $user, 'code' => 'AA6213', 'email' => 'retained-domain@example.test', 'password' => 'unused']);
        DB::table('customer_accounts')->insert(['user_id' => $user, 'tenant_id' => $tenant, 'state' => 'Active']);
        $binding = ['user_id' => $user, 'business_id' => $shop];
        DB::table('customer_business_associations')->insert([...$binding, 'active' => true]);
        DB::table('customer_business_scopes')->insert($binding);
        foreach (['mapping.initiate', 'entity_roles.manage'] as $code) {
            DB::table('customer_permissions')->insert([...$binding, 'action' => $code]);
        }
        $path = "/api/v1/tenants/{$tenant}/organization-users/AA6213/business-access/{$shop}";
        $this->actingAs($administrator)->postJson($path, ['associated' => true, 'in_scope' => true, 'actions' => ['mapping.initiate'],
            'reason' => 'Attempt removal outside mapping domain'])->assertUnprocessable();
        $this->postJson($path, ['associated' => true, 'in_scope' => true, 'actions' => ['entity_roles.manage'], 'reason' => 'Remove mapping permission'])->assertOk();
        $this->assertDatabaseHas('customer_permissions', [...$binding, 'action' => 'entity_roles.manage']);
        $this->assertDatabaseMissing('customer_permissions', [...$binding, 'action' => 'mapping.initiate']);
    }

    public function test_role_approvals_enforce_parallel_and_sequential_stages(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $main = DB::table('portal_installation')->value('portal_id');
        foreach (['AA6111', 'AA6112', 'AA6113'] as $code) {
            $id = Str::uuid7()->toString();
            DB::table('users')->insert(['id' => $id, 'code' => $code, 'email' => $code.'@example.test', 'password' => 'unused']);
            foreach ([EntityRoleAccess::ROLE_REVIEW_PERMISSIONS[ApprovalPolicySources::ASSIGN], EntityRoleAccess::ROLE_REVIEW_PERMISSIONS[ApprovalPolicySources::REVOKE], ApprovalPolicyChanges::REVIEW_POLICY, 'organization_users.manage'] as $permission) {
                DB::table('portal_grants')->insert(['user_id' => $id, 'business_id' => $main, 'permission' => $permission]);
            }
            DB::table('entity_user_scopes')->insert(['user_id' => $id, 'business_id' => $main]);
        }
        $target = Str::uuid7()->toString();
        DB::table('users')->insert(['id' => $target, 'code' => 'AA6114', 'email' => 'target@example.test', 'password' => 'unused']);
        DB::table('customer_accounts')->insert(['user_id' => $target, 'tenant_id' => $tenant, 'state' => 'Active']);
        $this->associateAndScope($target, $shop);
        $base = "/api/v1/tenants/{$tenant}/businesses/{$shop}";
        $approval = "/api/v1/authorization/operation-policies/{$shop}";
        DB::table('portal_grants')->insert(['user_id' => $administrator->id, 'business_id' => $main, 'permission' => 'organization_roles.approval_policy']);
        // An explicitly selected requester still cannot vote, even when holding the exact review grant.
        DB::table('portal_grants')->insert(['user_id' => $administrator->id, 'business_id' => $main,
            'permission' => EntityRoleAccess::ROLE_REVIEW_PERMISSIONS[ApprovalPolicySources::ASSIGN]]);
        $this->actingAs($administrator);
        $role = $this->postJson("/api/v1/entities/{$shop}/roles", ['name' => 'Reviewer', 'actions' => ['mapping.confirm'], 'grant_actions' => []])->assertCreated()->json('id');
        $assignment = "/api/v1/entities/{$shop}/roles/{$role}";
        $policy = [
            'expiry_minutes' => null, 'expected_version' => 0, 'reason' => 'Configure approval',
            'stages' => [
                ['reviewers' => [User::where('code', 'AA6111')->value('id'), User::where('code', 'AA6112')->value('id'), User::where('code', 'AA4444')->value('id')], 'required' => 2],
                ['reviewers' => [User::where('code', 'AA6113')->value('id')], 'required' => 1],
            ],
        ];
        $this->putJson("{$approval}/assign", ['expiry_minutes' => null, 'expected_version' => 0, 'reason' => 'Configure approval', 'stages' => [['reviewers' => [User::where('code', 'AA6114')->value('id')], 'required' => 1]]])->assertUnprocessable();
        $this->putJson("{$approval}/assign", ['expiry_minutes' => null, 'expected_version' => 0, 'reason' => 'Configure approval', 'stages' => [['reviewers' => [User::where('code', 'AA6111')->value('id')], 'required' => 2]]])->assertUnprocessable();
        $this->putJson("{$approval}/assign", $policy)->assertExactJson(['stage_count' => 2, 'version' => 1]);
        $request = $this->postJson("{$assignment}/assign", ['code' => 'AA6114', 'expected_version' => 1])->assertAccepted()->assertJsonPath('status', 'pending')->json('id');
        $this->postJson("{$assignment}/assign", ['code' => 'AA6114', 'expected_version' => 1])->assertAccepted()->assertJsonPath('id', $request);
        $this->getJson("/api/v1/entities/{$shop}/roles/approvals")->assertOk()->assertJsonPath('data.0.id', $request);
        $otherShop = Str::uuid7()->toString();
        DB::table('business_identities')->insert([
            'id' => $otherShop, 'kind' => 'Shop', 'professional_name' => 'Other Shop',
            'parent_id' => DB::table('business_identities')->where('id', $shop)->value('parent_id'),
        ]);
        $this->associateAndScope($target, $otherShop);
        $otherBase = "/api/v1/tenants/{$tenant}/businesses/{$otherShop}";
        $otherRole = $this->postJson("/api/v1/entities/{$otherShop}/roles", ['name' => 'Reviewer', 'actions' => ['mapping.confirm'], 'grant_actions' => []])->assertCreated()->json('id');
        $this->putJson("/api/v1/authorization/operation-policies/{$otherShop}/assign", $policy)->assertOk();
        $otherRequest = $this->postJson("/api/v1/entities/{$otherShop}/roles/{$otherRole}/assign", ['code' => 'AA6114', 'expected_version' => 1])->assertAccepted()->json('id');
        $decision = "/api/v1/entities/{$shop}/roles/approvals/{$request}/decision";
        $this->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        $this->assertDatabaseCount('organization_role_assignments', 0);
        $this->putJson("{$approval}/revoke", ['expiry_minutes' => null, 'expected_version' => 0, 'reason' => 'Configure revocation', 'stages' => [], 'cancel_pending' => true, 'risk_confirmed' => true])
            ->assertExactJson(['stage_count' => 0, 'version' => 1, 'cancelled_requests' => 0]);
        $this->getJson("/api/v1/entities/{$shop}/roles/approvals")->assertOk()->assertJsonPath('data.0.id', $request);
        $this->putJson("{$approval}/assign", [...$policy, 'expected_version' => 1, 'cancel_pending' => true])
            ->assertExactJson(['stage_count' => 2, 'version' => 2, 'cancelled_requests' => 1]);
        $this->getJson("/api/v1/entities/{$shop}/roles/approvals")->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/entities/{$otherShop}/roles/approvals")->assertOk()->assertJsonPath('data.0.id', $otherRequest);
        $this->assertDatabaseHas('portal_events', [
            'subject_id' => $request, 'action' => 'entity_role.approval_finished', 'actor_id' => $administrator->id,
        ]);
        $this->actingAs(User::where('code', 'AA6111')->firstOrFail());
        $this->postJson($decision, ['decision' => 'approve'])->assertConflict();
        $this->actingAs($administrator);
        $replacement = $this->postJson("{$assignment}/assign", ['code' => 'AA6114', 'expected_version' => 1])->assertAccepted()->json('id');
        $this->assertNotSame($request, $replacement);
        $decision = "/api/v1/entities/{$shop}/roles/approvals/{$replacement}/decision";
        // Configuration review is independent of the assignment policy. Set its own stages for this scenario.
        $policyReviewBinding = ['business_id' => $shop, 'operation' => ApprovalPolicySources::POLICY_CHANGE];
        $policyReviewers = DB::table('users')->whereIn('code', ['AA6111', 'AA6112', 'AA6113'])->pluck('id', 'code');
        DB::table('role_approval_policies')->insert([...$policyReviewBinding, 'stages' => json_encode([
            ['reviewers' => [$policyReviewers['AA6111'], $policyReviewers['AA6112']], 'required' => 2],
            ['reviewers' => [$policyReviewers['AA6113']], 'required' => 1],
        ], JSON_THROW_ON_ERROR)]);
        $change = $this->putJson("{$approval}/assign", ['expiry_minutes' => null, 'expected_version' => 2, 'reason' => 'Remove stages', 'stages' => [], 'risk_confirmed' => true])->assertAccepted()->json('id');
        $this->assertDatabaseHas('role_approval_policies', ['business_id' => $shop, 'operation' => 'assign', 'version' => 2]);
        $changeDecision = "{$approval}/assign/approvals/{$change}/decision";
        $this->postJson($changeDecision, ['decision' => 'approve'])->assertForbidden();
        foreach (['AA6111', 'AA6112', 'AA6113'] as $reviewerCode) {
            $this->actingAs(User::where('code', $reviewerCode)->firstOrFail());
            $this->postJson($changeDecision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', $reviewerCode === 'AA6113' ? 'approved' : 'pending');
        }
        $this->actingAs(User::where('code', 'AA6111')->firstOrFail());
        $this->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseHas('entity_role_changes', ['id' => $replacement, 'status' => 'invalidated']);
        $this->assertDatabaseCount('organization_role_assignments', 0);
        // Start the next action-policy scenario with configuration review explicitly disabled.
        DB::table('role_approval_policies')->where($policyReviewBinding)->update(['stages' => '[]', 'version' => 2]);
        $this->actingAs($administrator);
        $this->putJson("{$approval}/assign", [...$policy, 'expected_version' => 3])->assertOk();
        $replacement = $this->postJson("{$assignment}/assign", ['code' => 'AA6114', 'expected_version' => 1])->assertAccepted()->json('id');
        $decision = "/api/v1/entities/{$shop}/roles/approvals/{$replacement}/decision";

        $vote = ['decision' => 'approve'];
        $this->actingAs(User::where('code', 'AA6113')->firstOrFail());
        $this->putJson("{$approval}/assign", $policy)->assertForbidden();
        $this->postJson($decision, $vote)->assertForbidden();
        $this->actingAs(User::where('code', 'AA6111')->firstOrFail());
        $this->postJson($decision, $vote)->assertOk()->assertJsonPath('stage', 0);
        $this->postJson($decision, $vote)->assertConflict();
        $this->actingAs(User::where('code', 'AA6112')->firstOrFail());
        $this->postJson($decision, $vote)->assertOk()->assertJsonPath('stage', 1);
        $this->assertDatabaseCount('organization_role_assignments', 0);
        $this->actingAs(User::where('code', 'AA6113')->firstOrFail());
        $earlierGrant = [
            'user_id' => User::where('code', 'AA6111')->value('id'),
            'business_id' => $main, 'permission' => EntityRoleAccess::ROLE_REVIEW_PERMISSIONS[ApprovalPolicySources::ASSIGN],
        ];
        DB::table('portal_grants')->where($earlierGrant)->delete();
        $this->postJson($decision, $vote)->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseCount('organization_role_assignments', 0);
        $this->assertDatabaseMissing('entity_role_votes', ['change_id' => $replacement, 'stage' => 1]);
        $this->assertDatabaseHas('entity_role_changes', ['id' => $replacement, 'status' => 'invalidated']);
        DB::table('portal_grants')->insert($earlierGrant);
        $this->postJson($decision, $vote)->assertConflict();
        $this->actingAs($administrator);
        $replacement = $this->postJson("{$assignment}/assign", ['code' => 'AA6114', 'expected_version' => 1])->assertAccepted()->json('id');
        $decision = "/api/v1/entities/{$shop}/roles/approvals/{$replacement}/decision";
        foreach (['AA6111', 'AA6112', 'AA6113'] as $reviewerCode) {
            $this->actingAs(User::where('code', $reviewerCode)->firstOrFail());
            $this->postJson($decision, $vote)->assertOk()->assertJsonPath('status', $reviewerCode === 'AA6113' ? 'approved' : 'pending');
        }
        $this->postJson($decision, $vote)->assertConflict();
        $this->assertDatabaseHas('organization_role_assignments', ['user_id' => $target, 'role_id' => $role]);

        $this->actingAs($administrator);
        $this->putJson("{$approval}/revoke", ['expiry_minutes' => null, 'expected_version' => 1, 'reason' => 'Require review', 'stages' => [['reviewers' => [User::where('code', 'AA6111')->value('id')], 'required' => 1]]])->assertOk();
        $request = $this->postJson("{$assignment}/revoke", ['code' => 'AA6114', 'expected_version' => 1, 'reason' => 'Remove role'])->assertAccepted()->json('id');
        $revoker = User::where('code', 'AA6111')->firstOrFail();
        $reviewGrant = ['user_id' => $revoker->id, 'business_id' => $main,
            'permission' => EntityRoleAccess::ROLE_REVIEW_PERMISSIONS[ApprovalPolicySources::REVOKE]];
        DB::table('portal_grants')->where($reviewGrant)->delete();
        $this->actingAs($revoker)->postJson("/api/v1/entities/{$shop}/roles/approvals/{$request}/decision", ['decision' => 'approve'])->assertForbidden();
        $this->assertDatabaseHas('organization_role_assignments', ['user_id' => $target, 'role_id' => $role]);
        DB::table('portal_grants')->insert($reviewGrant);
        $this->postJson("/api/v1/entities/{$shop}/roles/approvals/{$request}/decision", ['decision' => 'reject'])->assertOk()->assertJsonPath('status', 'rejected');
        $this->postJson("/api/v1/entities/{$shop}/roles/approvals/{$request}/decision", $vote)->assertConflict();
        $this->assertDatabaseCount('organization_role_assignments', 1);
        $this->assertDatabaseHas('portal_events', ['action' => 'entity_role.approval_decided', 'subject_id' => $request]);

        $this->freezeSecond();
        $this->actingAs($administrator);
        $expiry = ['expected_version' => 2, 'reason' => 'Configure expiry', 'stages' => [['reviewers' => [User::where('code', 'AA6111')->value('id')], 'required' => 1]], 'expiry_minutes' => 1];
        $this->putJson("{$approval}/revoke", [...$expiry, 'expiry_minutes' => 0])->assertUnprocessable();
        $this->putJson("{$approval}/revoke", $expiry)->assertOk();
        $expired = $this->postJson("{$assignment}/revoke", ['code' => 'AA6114', 'expected_version' => 1, 'reason' => 'Remove role'])->assertAccepted()->json('id');
        $this->assertDatabaseHas('entity_role_changes', ['id' => $expired, 'expires_at' => now()->addMinute()->toDateTimeString()]);
        DB::table('role_approval_policies')->where($policyReviewBinding)->update(['version' => 3,
            'stages' => json_encode([['reviewers' => [$policyReviewers['AA6111']], 'required' => 1]], JSON_THROW_ON_ERROR)]);
        $change = $this->putJson("{$approval}/revoke", [...$expiry, 'expected_version' => 3, 'expiry_minutes' => 10, 'risk_confirmed' => true])->assertAccepted()->json('id');
        $this->actingAs(User::where('code', 'AA6111')->firstOrFail());
        $this->postJson("{$approval}/revoke/approvals/{$change}/decision", ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->actingAs($administrator);
        $this->travel(1)->minute();
        $this->getJson("/api/v1/entities/{$shop}/roles/approvals")->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs(User::where('code', 'AA6111')->firstOrFail());
        $this->postJson("/api/v1/entities/{$shop}/roles/approvals/{$expired}/decision", $vote)->assertOk()->assertJsonPath('status', 'expired');
        $this->assertDatabaseHas('entity_role_changes', ['id' => $expired, 'status' => 'expired']);
        $this->assertDatabaseHas('portal_events', ['action' => 'entity_role.approval_finished', 'subject_id' => $expired]);
        $this->assertDatabaseHas('organization_role_assignments', ['user_id' => $target, 'role_id' => $role]);

        $this->actingAs($administrator);
        $replacement = $this->postJson("{$assignment}/revoke", ['code' => 'AA6114', 'expected_version' => 1, 'reason' => 'Remove role'])->assertAccepted()->json('id');
        $this->assertDatabaseHas('entity_role_changes', ['id' => $replacement, 'expires_at' => now()->addMinutes(10)->toDateTimeString()]);
    }

    public function test_account_lifecycle_revokes_sessions_and_preserves_business_records(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $this->configureOperationApproval(DB::table('customer_tenants')->where('id', $tenant)->value('organization_id'), ApprovalPolicySources::RESTORE_ACCOUNT);
        $operator = Str::uuid7()->toString();
        $code = 'AA7111';
        $email = 'lifecycle@example.test';
        $password = 'test-only-organization-user-password';
        DB::table('users')->insert(['id' => $operator, 'code' => $code, 'email' => $email, 'password' => Hash::make($password)]);
        DB::table('customer_accounts')->insert(['user_id' => $operator, 'tenant_id' => $tenant, 'state' => 'Active']);
        DB::table('customer_business_associations')->insert(['user_id' => $operator, 'business_id' => $shop, 'active' => true]);
        $path = "/api/v1/tenants/{$tenant}/organization-users/{$code}/lifecycle";
        $sessionKey = Auth::guard('web')->getName();
        $credentials = ['code' => $code, 'email' => $email, 'password' => $password];
        $this->postJson('/api/v1/login', $credentials)->assertNoContent()->assertSessionHas(ValidateOrganizationSession::VERSION, 0);
        $this->getJson('/api/v1/mapping-contexts')->assertOk();
        $this->getJson($path)->assertForbidden();
        $this->postJson('/api/v1/logout')->assertNoContent();

        $this->actingAs($administrator);
        $this->getJson($path)->assertOk()->assertJsonPath('state', 'Active');
        $this->getJson(str_replace($tenant, Str::uuid7()->toString(), $path))->assertNotFound();
        $change = ['state' => 'Suspended', 'expected_state' => 'Active', 'reason' => 'Authorization withdrawn temporarily'];
        try {
            DB::transaction(fn () => app(AccountLifecycle::class)->restrict($administrator->id, $tenant, $code, [...$change, 'reason' => '   ']));
            $this->fail('An account restriction requires a reason at the writer boundary.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }
        $this->postJson($path, $change)->assertOk()->assertJsonPath('state', 'Suspended');
        $this->postJson($path, $change)->assertConflict();

        $this->actingAs(User::findOrFail($operator))->withSession([$sessionKey => $operator, ValidateOrganizationSession::VERSION => 0]);
        $this->getJson('/api/v1/mapping-contexts')->assertUnauthorized();
        $this->postJson('/api/v1/login', $credentials)->assertUnauthorized();

        $this->actingAs($administrator);
        $this->approveAccessChange($path, ['state' => 'Active', 'expected_state' => 'Suspended', 'reason' => 'Authorization restored'], $administrator)->assertJsonPath('state', 'Active');
        $this->actingAs(User::findOrFail($operator))->withSession([$sessionKey => $operator, ValidateOrganizationSession::VERSION => 0]);
        $this->getJson('/api/v1/mapping-contexts')->assertUnauthorized();
        $this->postJson('/api/v1/login', $credentials)->assertNoContent()->assertSessionHas(ValidateOrganizationSession::VERSION, 2);
        $this->postJson('/api/v1/logout')->assertNoContent();

        $this->actingAs($administrator);
        $this->postJson($path, ['state' => 'Deactivated', 'expected_state' => 'Active', 'reason' => 'Contract ended'])->assertOk();
        $this->postJson($path, ['state' => 'Terminated', 'expected_state' => 'Deactivated', 'reason' => 'Account closure confirmed'])
            ->assertExactJson(['state' => 'Terminated', 'allowed_transitions' => []]);
        $this->postJson($path, ['state' => 'Active', 'expected_state' => 'Terminated', 'reason' => 'Invalid recovery'])->assertConflict();
        $this->assertDatabaseHas('users', ['id' => $operator, 'code' => $code]);
        $this->assertFalse(Hash::check($password, DB::table('users')->where('id', $operator)->value('password')));
        $this->assertDatabaseHas('customer_business_associations', ['user_id' => $operator, 'business_id' => $shop, 'active' => false]);
        $this->assertDatabaseHas('business_identities', ['id' => $shop, 'kind' => 'Shop']);
        $this->assertDatabaseHas('portal_events', ['action' => 'organization_user.state_changed', 'subject_id' => $operator]);
    }

    public function test_organization_onboarding_requires_root_scope_and_cannot_cross_tenants_or_create_peers(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        [$otherTenant, $otherShop] = $this->fixtureForOtherOrganization();
        $organization = DB::table('customer_tenants')->where('id', $tenant)->value('organization_id');
        $path = "/api/v1/tenants/{$tenant}";
        $transport = new ArrayTransport;
        Mail::extend('memory-test', static fn () => $transport);
        config(['mail.default' => 'memory-test', 'mail.mailers.memory-test.transport' => 'memory-test']);
        $this->actingAs($administrator);
        $this->postJson($path.'/credential-policy', ['mode' => 'otp'])->assertOk();
        $root = ['email' => 'root@example.test', 'business_id' => $organization, 'actions' => ['organization_users.provision']];
        $reviewer = $this->provisioningReviewer();
        $this->configureOperationApproval($organization, ApprovalPolicySources::PROVISION);
        $this->postJson($path.'/organization-users', $root)->assertUnprocessable();
        $code = $this->approveProvisioning($path, $root, $administrator, $reviewer);
        preg_match('/One-time code: (\d{6})/', $transport->messages()->last()->getOriginalMessage()->getTextBody(), $otp);
        $peer = $this->approveProvisioning($path, [...$root, 'email' => 'peer@example.test'], $administrator, $reviewer);
        $this->postJson('/api/v1/logout')->assertNoContent();
        $this->postJson('/api/v1/organization-setup/verify', ['code' => $code, 'otp' => $otp[1]])->assertOk();
        $this->mock(UncompromisedVerifier::class)->shouldReceive('verify')->andReturn(true);
        $password = 'new-test-only-organization-admin-password';
        $this->postJson('/api/v1/organization-setup/complete', ['password' => $password, 'password_confirmation' => $password])->assertOk();
        $this->postJson('/api/v1/login', ['code' => $code, 'email' => $root['email'], 'password' => $password])->assertNoContent();
        $this->getJson('/api/v1/workspace-access')->assertOk()->assertJsonPath('administration', [])
            ->assertJsonPath('organization_onboarding.tenant_id', $tenant);
        $this->getJson($path.'/credential-policy')->assertOk()->assertJsonPath('mode', 'otp');
        $this->postJson($path.'/credential-policy', ['mode' => 'both'])->assertForbidden();
        $this->getJson("/api/v1/tenants/{$otherTenant}/credential-policy")->assertForbidden();
        $this->postJson($path.'/organization-users', [...$root, 'email' => 'peer2@example.test'])->assertForbidden();
        $this->postJson($path.'/organization-users/reissue', ['code' => $peer])->assertForbidden();
        $employee = ['email' => 'staff@example.test', 'actions' => ['mapping.initiate']];
        $this->postJson("/api/v1/tenants/{$otherTenant}/organization-users", [...$employee, 'business_id' => $otherShop])->assertForbidden();
        $this->postJson($path.'/organization-users', [...$employee, 'business_id' => $otherShop])->assertUnprocessable();
        $staff = $this->postJson($path.'/organization-users', [...$employee, 'business_id' => $shop])->assertCreated()->json('user_code');
        $this->travel(1)->minute();
        // Retained role authority is not effective until activation, but must still prevent local issuance.
        $staffId = DB::table('users')->where('code', $staff)->value('id');
        $role = Str::uuid7()->toString();
        DB::table('organization_business_roles')->insert(['id' => $role, 'business_id' => $organization, 'name' => 'Retained setup authority']);
        DB::table('organization_role_permissions')->insert(['role_id' => $role, 'action' => 'organization_users.recover']);
        DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $staffId]);
        $setup = DB::table('organization_user_setups')->where('user_id', $staffId);
        $previous = (array) $setup->first();
        $mailCount = count($transport->messages());
        $this->postJson($path.'/organization-users/reissue', ['code' => $staff])->assertForbidden();
        $this->assertSame($previous, (array) $setup->first());
        $this->assertCount($mailCount, $transport->messages());
        DB::table('organization_role_assignments')->where(['role_id' => $role, 'user_id' => $staffId])->delete();
        $this->postJson($path.'/organization-users/reissue', ['code' => $staff])->assertOk();
        $user = DB::table('users')->where('code', $code)->value('id');
        DB::table('customer_business_scopes')->where(['user_id' => $user, 'business_id' => $organization])->delete();
        $this->getJson('/api/v1/workspace-access')->assertOk()->assertJsonMissingPath('organization_onboarding');
        $this->postJson($path.'/organization-users/reissue', ['code' => $staff])->assertForbidden();
        $this->postJson($path.'/organization-users/revoke-onboarding', ['code' => $code, 'reason' => 'Revoke onboarding authority'])->assertForbidden();
        DB::table('customer_business_scopes')->insert(['user_id' => $user, 'business_id' => $organization]);
        $this->actingAs($administrator);
        $this->postJson("/api/v1/tenants/{$otherTenant}/organization-users/revoke-onboarding", ['code' => $code, 'reason' => 'Revoke onboarding authority'])->assertNotFound();
        $this->postJson($path.'/organization-users/revoke-onboarding', ['code' => $code, 'reason' => 'Revoke onboarding authority'])->assertOk()->assertJsonPath('status', 'revoked');
        $this->assertDatabaseHas('portal_events', ['action' => 'organization_user.onboarding_authority_revoked', 'subject_id' => $user]);
        $this->assertDatabaseHas('customer_accounts', ['user_id' => $user, 'state' => 'Active']);
        $this->actingAs(User::findOrFail($user));
        $this->getJson($path.'/credential-policy')->assertForbidden();
    }

    public function test_scoped_recovery_invalidates_sessions_and_requires_a_new_password(): void
    {
        config(['portal.password_history_count' => 5]);
        [$tenant, , $administrator] = $this->fixture();
        [$otherTenant] = $this->fixtureForOtherOrganization();
        $transport = new ArrayTransport;
        Mail::extend('memory-test', static fn () => $transport);
        config(['mail.default' => 'memory-test', 'mail.mailers.memory-test.transport' => 'memory-test']);
        $organization = DB::table('customer_tenants')->where('id', $tenant)->value('organization_id');
        $manager = Str::uuid7()->toString();
        $employee = Str::uuid7()->toString();
        $old = 'previous-test-only-account-password';
        foreach ([$manager => 'AA8811', $employee => 'AA8812'] as $id => $code) {
            DB::table('users')->insert(['id' => $id, 'code' => $code, 'email' => $code.'@example.test', 'password' => Hash::make($old)]);
            DB::table('customer_accounts')->insert(['user_id' => $id, 'tenant_id' => $tenant, 'state' => 'Active']);
        }
        $binding = ['user_id' => $manager, 'business_id' => $organization];
        DB::table('customer_business_associations')->insert([...$binding, 'active' => true]);
        DB::table('customer_business_scopes')->insert($binding);
        DB::table('customer_permissions')->insert([...$binding, 'action' => 'organization_users.provision']);
        $managerUser = User::findOrFail($manager);
        $this->actingAs($managerUser);
        $route = "/api/v1/tenants/{$tenant}/organization-users/recover";
        $request = ['code' => 'AA8812', 'reason' => 'User verified by the Organization'];
        $this->postJson($route, $request)->assertForbidden();
        DB::table('customer_permissions')->insert([...$binding, 'action' => 'organization_users.recover']);
        $this->getJson('/api/v1/workspace-access')->assertJsonPath('organization_recovery.tenant_id', $tenant);
        $this->postJson(str_replace($tenant, $otherTenant, $route), $request)->assertForbidden();
        $this->postJson($route, [...$request, 'code' => 'AA8811'])->assertForbidden();
        $this->postJson($route, [...$request, 'replace_authenticator' => true])->assertForbidden();
        $role = Str::uuid7()->toString();
        DB::table('organization_business_roles')->insert(['id' => $role, 'business_id' => $organization, 'name' => 'Retained recovery authority']);
        DB::table('organization_role_permissions')->insert(['role_id' => $role, 'action' => 'organization_users.recover']);
        DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $employee]);
        $this->postJson($route, $request)->assertForbidden();
        $this->assertDatabaseMissing('organization_user_setups', ['user_id' => $employee]);
        DB::table('organization_role_assignments')->where('role_id', $role)->where('user_id', $employee)->delete();
        $this->postJson($route, $request)->assertOk()->assertExactJson(['delivery' => 'sent']);
        $this->postJson($route, $request)->assertTooManyRequests();
        $this->assertDatabaseHas('customer_accounts', ['user_id' => $employee, 'state' => 'Active', 'session_version' => 1]);
        $body = $transport->messages()->last()->getOriginalMessage()->getTextBody();
        $this->assertStringNotContainsString('://', $body);
        preg_match('/Temporary password: (\w+)/', $body, $secret);
        $this->actingAs(User::findOrFail($employee))->withSession([
            Auth::guard('web')->getName() => $employee, ValidateOrganizationSession::VERSION => 0,
        ]);
        $this->getJson('/api/v1/workspace-access')->assertUnauthorized();
        $credentials = ['code' => 'AA8812', 'email' => 'AA8812@example.test'];
        $this->postJson('/api/v1/login', [...$credentials, 'password' => $old])->assertUnauthorized();
        $this->postJson('/api/v1/login', [...$credentials, 'password' => $secret[1]])->assertUnauthorized();
        $expiredProof = ['code' => 'AA8812', 'temporary_password' => $secret[1]];
        $this->travel(16)->minutes();
        $this->artisan('accounts:purge-expired-setup-proofs')->assertSuccessful();
        $recovery = DB::table('organization_user_setups')->where('user_id', $employee)->first();
        $this->assertSame('recovery', $recovery->purpose);
        $this->assertNull($recovery->temporary_hash);
        $this->assertTrue(Hash::check($old, $recovery->prior_password_hash));
        $this->postJson('/api/v1/organization-setup/verify', $expiredProof)->assertUnprocessable();
        $this->actingAs($managerUser);
        $this->postJson($route, $request)->assertOk()->assertExactJson(['delivery' => 'sent']);
        preg_match('/Temporary password: (\w+)/', $transport->messages()->last()->getOriginalMessage()->getTextBody(), $renewed);
        $this->postJson('/api/v1/logout')->assertNoContent();
        $proof = ['code' => 'AA8812', 'temporary_password' => $renewed[1]];
        $this->postJson('/api/v1/organization-setup/verify', $proof)->assertOk();
        $this->postJson('/api/v1/organization-setup/verify', $proof)->assertUnprocessable();
        $this->mock(UncompromisedVerifier::class)->shouldReceive('verify')->andReturn(true);
        $this->postJson('/api/v1/organization-setup/complete', ['password' => $old, 'password_confirmation' => $old])->assertUnprocessable();
        for ($sequence = 1; $sequence <= 10; $sequence++) {
            DB::table('user_password_history')->insert([
                'user_id' => $employee, 'sequence' => $sequence,
                'password_hash' => Hash::make("previous-test-only-password-{$sequence}"),
            ]);
        }
        $recent = 'previous-test-only-password-7';
        $this->postJson('/api/v1/organization-setup/complete', ['password' => $recent, 'password_confirmation' => $recent])
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        config(['portal.password_history_count' => 10]);
        $older = 'previous-test-only-password-2';
        $this->postJson('/api/v1/organization-setup/complete', ['password' => $older, 'password_confirmation' => $older])
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $replacement = 'new-test-only-recovered-password';
        DB::table('user_password_history')->insert(['user_id' => $manager, 'sequence' => 1, 'password_hash' => Hash::make($replacement)]);
        $this->postJson('/api/v1/organization-setup/complete', ['password' => $replacement, 'password_confirmation' => $replacement])->assertOk();
        $history = DB::table('user_password_history')->where('user_id', $employee);
        $this->assertSame(10, $history->count());
        $this->assertDatabaseMissing('user_password_history', ['user_id' => $employee, 'sequence' => 1]);
        $this->assertTrue(Hash::check($old, $history->where('sequence', 11)->value('password_hash')));
        $this->postJson('/api/v1/login', [...$credentials, 'password' => $replacement])->assertNoContent();
        $this->assertDatabaseHas('portal_events', ['action' => 'account.password_recovery_completed', 'subject_id' => $employee]);
        $this->assertDatabaseHas('portal_events', ['action' => 'account.password_recovery_started', 'subject_id' => $employee, 'actor_id' => $manager]);
        $this->actingAs($administrator);
        $this->postJson("/api/v1/tenants/{$tenant}/organization-users/revoke-onboarding", [
            'code' => 'AA8811', 'permission' => 'organization_users.recover', 'reason' => 'Revoke recovery authority',
        ])->assertOk();
        $this->actingAs($managerUser);
        $this->postJson($route, $request)->assertForbidden();
        $this->getJson('/api/v1/workspace-access')->assertJsonMissingPath('organization_recovery')
            ->assertJsonPath('organization_onboarding.tenant_id', $tenant);
    }

    public function test_password_history_policy_is_audited_and_controlled_by_main_portal(): void
    {
        [, , $administrator] = $this->fixture();
        $path = '/api/v1/credential-settings';
        $this->getJson($path)->assertUnauthorized();
        $this->actingAs($administrator);
        config(['portal.password_history_count' => 3]);
        $this->getJson($path)->assertOk()->assertExactJson(['password_history_count' => 5]);
        $this->postJson($path, ['password_history_count' => 11])->assertUnprocessable();
        $this->postJson($path, ['password_history_count' => 8])->assertOk()->assertExactJson(['password_history_count' => 8]);
        $this->postJson($path, ['password_history_count' => 8])->assertOk();
        $this->assertSame(1, DB::table('portal_events')->where('action', 'credential_policy.password_history_changed')->count());
        config(['portal.password_history_count' => 10]);
        $this->getJson($path)->assertOk()->assertExactJson(['password_history_count' => 8]);
        DB::table('portal_grants')->where('user_id', $administrator->id)->delete();
        $this->postJson($path, ['password_history_count' => 5])->assertForbidden();
    }

    public function test_setup_otp_policy_requires_main_portal_permission_and_audits_changes(): void
    {
        [, , $administrator] = $this->fixture();
        $path = '/api/v1/credential-settings/setup-otp';
        $this->getJson($path)->assertUnauthorized();
        $this->actingAs($administrator);
        $this->getJson($path)->assertOk()->assertExactJson(['validity_minutes' => 5]);
        foreach ([0, 16, 1.5] as $invalid) {
            $this->postJson($path, ['validity_minutes' => $invalid])->assertUnprocessable();
        }
        $this->postJson($path, ['validity_minutes' => 1])->assertOk()->assertExactJson(['validity_minutes' => 1]);
        $this->postJson($path, ['validity_minutes' => 1])->assertOk();
        $events = DB::table('portal_events')->where('action', 'credential_policy.setup_otp_validity_changed')->get();
        $this->assertCount(1, $events);
        $this->assertSame($administrator->id, $events->first()->actor_id);
        $this->assertJsonStringEqualsJsonString('{"previous_minutes":5,"new_minutes":1}', $events->first()->details);
        DB::table('portal_grants')->where('user_id', $administrator->id)->delete();
        $this->getJson($path)->assertForbidden();
        $this->postJson($path, ['validity_minutes' => 5])->assertForbidden();
    }

    public function test_third_setup_failure_blocks_verification_for_a_full_hour_even_after_reissue(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $transport = new ArrayTransport;
        Mail::extend('otp-block-test', static fn () => $transport);
        config(['mail.default' => 'otp-block-test', 'mail.mailers.otp-block-test.transport' => 'otp-block-test']);
        $this->freezeSecond();
        $this->actingAs($administrator);
        $base = "/api/v1/tenants/{$tenant}";
        $this->postJson($base.'/credential-policy', ['mode' => 'otp'])->assertOk();
        $code = $this->postJson($base.'/organization-users', [
            'email' => 'rate-limit@example.test', 'business_id' => $shop, 'actions' => ['mapping.initiate'],
        ])->assertCreated()->json('user_code');
        preg_match('/One-time code: (\d{6})/', $transport->messages()->last()->getOriginalMessage()->getTextBody(), $issued);
        $wrong = $issued[1] === '000000' ? '000001' : '000000';
        $this->postJson('/api/v1/logout')->assertNoContent();
        $path = '/api/v1/organization-setup/verify';
        $this->postJson($path, ['code' => $code, 'otp' => $wrong])->assertUnprocessable();
        $this->travel(1)->minute();
        $this->postJson($path, ['code' => $code, 'otp' => $wrong])->assertUnprocessable();
        $this->travel(1)->minute();
        $this->postJson($path, ['code' => $code, 'otp' => $wrong])->assertUnprocessable();
        $this->assertDatabaseHas('organization_user_setups', [
            'user_id' => User::where('code', $code)->value('id'),
            'verification_failures' => 3, 'verification_blocked_until' => now()->addHour()->toDateTimeString(),
        ]);

        $this->travel(59)->minutes();
        $this->actingAs($administrator);
        $this->postJson($base.'/organization-users/reissue', ['code' => $code])->assertOk();
        preg_match('/One-time code: (\d{6})/', $transport->messages()->last()->getOriginalMessage()->getTextBody(), $reissued);
        $this->postJson('/api/v1/logout')->assertNoContent();
        $this->travel(59)->seconds();
        $proof = ['code' => $code, 'otp' => $reissued[1]];
        $this->postJson($path, $proof)->assertTooManyRequests();
        $this->travel(1)->second();
        $this->postJson($path, $proof)->assertOk();
        $this->postJson($path, $proof)->assertUnprocessable();
    }

    public function test_closed_organization_rejects_issued_setup_credentials_and_verified_sessions(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $url = "/api/v1/tenants/{$tenant}";
        $organization = DB::table('customer_tenants')->where('id', $tenant)->value('organization_id');
        $transport = new ArrayTransport;
        Mail::extend('memory-test', static fn () => $transport);
        config(['mail.default' => 'memory-test', 'mail.mailers.memory-test.transport' => 'memory-test']);
        $this->freezeTime();
        $this->actingAs($administrator)->postJson("{$url}/credential-policy", ['mode' => 'otp'])->assertOk();
        $proofs = [];
        foreach (['first', 'second'] as $name) {
            $created = $this->postJson("{$url}/organization-users", [
                'email' => "{$name}@example.test", 'business_id' => $shop, 'actions' => ['mapping.initiate'],
            ])->assertCreated()->assertJsonPath('delivery', 'sent');
            $this->assertSame(1, preg_match('/One-time code: (\d{6})/', $transport->messages()->last()->getOriginalMessage()->getTextBody(), $otp));
            $proofs[] = ['code' => $created->json('user_code'), 'otp' => $otp[1]];
        }
        $this->postJson('/api/v1/logout')->assertNoContent();
        $this->postJson('/api/v1/organization-setup/verify', $proofs[1])->assertOk();
        DB::table('business_identities')->where('id', $organization)->update(['operational_state' => 'Closed']);
        $this->assertFalse(SetupDelivery::send($tenant, $proofs[0]['code'], null, $proofs[0]['otp']));
        $this->postJson('/api/v1/organization-setup/verify', $proofs[0])->assertUnprocessable();
        $password = 'test-only-permanent-password-after-closure';
        $this->postJson('/api/v1/organization-setup/complete', ['password' => $password, 'password_confirmation' => $password])->assertForbidden();
        $this->actingAs($administrator)->postJson("{$url}/organization-users/reissue", ['code' => $proofs[0]['code']])->assertNotFound();
        $this->assertCount(2, $transport->messages());
        foreach ($proofs as $proof) {
            $user = User::where('code', $proof['code'])->value('id');
            $this->assertDatabaseHas('customer_accounts', ['user_id' => $user, 'state' => 'Pending Verification']);
            $this->assertDatabaseHas('organization_user_setups', ['user_id' => $user, 'purpose' => 'setup']);
        }
    }

    public function test_expired_setup_proofs_are_purged_without_resetting_recovery_or_lockout(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $transport = new ArrayTransport;
        Mail::extend('memory-test', static fn () => $transport);
        config(['mail.default' => 'memory-test', 'mail.mailers.memory-test.transport' => 'memory-test']);
        $this->freezeSecond();
        $this->actingAs($administrator);
        $base = "/api/v1/tenants/{$tenant}";
        $this->postJson($base.'/credential-policy', ['mode' => 'both'])->assertOk();
        $code = $this->postJson($base.'/organization-users', [
            'email' => 'retention@example.test', 'business_id' => $shop, 'actions' => ['mapping.initiate'],
        ])->assertCreated()->json('user_code');
        $user = User::where('code', $code)->value('id');
        $setup = DB::table('organization_user_setups')->where('user_id', $user);
        $original = $setup->first();
        $setup->update([
            'otp_expires_at' => now(), 'session_digest' => hash('sha256', 'test-expired-session'),
            'session_expires_at' => now(), 'verification_failures' => 2,
        ]);
        $this->artisan('accounts:purge-expired-setup-proofs')->assertSuccessful();
        $this->artisan('accounts:purge-expired-setup-proofs')->assertSuccessful();
        // Re-read with a fresh builder: reusing $setup after update() carries stale bindings.
        $row = fn (): object => DB::table('organization_user_setups')->where('user_id', $user)->first();
        $this->assertNull($row()->otp_hash);
        $this->assertNull($row()->session_digest);
        $this->assertSame($original->temporary_hash, $row()->temporary_hash);
        $this->assertEquals($original->issue_count, $row()->issue_count);
        $this->assertNotNull($row()->otp_expires_at);
        $this->assertEquals(2, $row()->verification_failures);
        $this->postJson('/api/v1/logout')->assertNoContent();
        $this->postJson('/api/v1/organization-setup/verify', ['code' => $code, 'otp' => '000000'])->assertUnprocessable();
        $this->assertEquals(3, $row()->verification_failures);
        $this->assertNotNull($row()->verification_blocked_until);
        $this->assertDatabaseHas('customer_accounts', ['user_id' => $user, 'state' => 'Pending Verification']);
        $this->travel(15)->minutes();
        $this->artisan('accounts:purge-expired-setup-proofs')->assertSuccessful();
        $this->assertNull($row()->temporary_hash);
        $this->assertNotNull($row()->verification_blocked_until);
    }

    public function test_configured_mapping_provisioning_executes_only_after_independent_approval_and_rejects_stale_requests(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $this->configureOperationApproval($shop, ApprovalPolicySources::PROVISION);
        $reviewer = $this->provisioningReviewer();
        $transport = new ArrayTransport;
        Mail::extend('memory-test', static fn () => $transport);
        config(['mail.default' => 'memory-test', 'mail.mailers.memory-test.transport' => 'memory-test']);
        $path = "/api/v1/tenants/{$tenant}";
        $this->actingAs($administrator)->postJson($path.'/credential-policy', ['mode' => 'otp'])->assertOk();
        $input = ['email' => 'stale-mapping@example.test', 'business_id' => $shop, 'actions' => ['mapping.initiate'], 'reason' => 'Required access'];
        $request = $this->postJson($path.'/organization-users', $input)->assertAccepted()->json('id');
        $this->assertDatabaseMissing('users', ['email' => $input['email']]);
        $this->assertCount(0, $transport->messages());
        $approval = $path.'/organization-users/provisioning-approvals/'.$shop.'/'.$request.'/decision';
        $this->postJson($approval, ['decision' => 'approve'])->assertForbidden();
        $this->postJson($path.'/credential-policy', ['mode' => 'both'])->assertOk();
        $this->actingAs($reviewer)->postJson($approval, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseMissing('users', ['email' => $input['email']]);
        $this->actingAs($administrator);
        $stale = $this->postJson($path.'/organization-users', $input)->assertAccepted()->json('id');
        $parent = DB::table('business_identities')->where('id', $shop)->value('parent_id');
        DB::table('business_identities')->where('id', $parent)->increment('lifecycle_version');
        $this->actingAs($reviewer)->postJson($path.'/organization-users/provisioning-approvals/'.$shop.'/'.$stale.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseMissing('users', ['email' => $input['email']]);
        $code = $this->approveProvisioning($path, $input, $administrator, $reviewer);
        $user = User::where('code', $code)->firstOrFail();
        $this->assertDatabaseHas('customer_permissions', ['user_id' => $user->id, 'business_id' => $shop, 'action' => 'mapping.initiate']);
        $this->assertCount(1, $transport->messages());
    }

    public function test_configured_provisioning_policy_cannot_be_replaced_by_caller_reviewers(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $reviewer = $this->provisioningReviewer();
        Mail::extend('memory-test', static fn () => new ArrayTransport);
        config(['mail.default' => 'memory-test', 'mail.mailers.memory-test.transport' => 'memory-test']);
        $path = "/api/v1/tenants/{$tenant}";
        $this->actingAs($administrator)->postJson($path.'/credential-policy', ['mode' => 'otp'])->assertOk();
        DB::table('role_approval_policies')->insert(['business_id' => $shop, 'operation' => 'account_provision', 'stages' => json_encode([['reviewers' => [$reviewer->id], 'required' => 1]], JSON_THROW_ON_ERROR)]);
        $input = ['email' => 'configured@example.test', 'business_id' => $shop, 'actions' => ['mapping.initiate'], 'reason' => 'Configured policy'];
        $this->postJson($path.'/organization-users', [...$input, 'independent_reviewers' => [$administrator->id]])->assertUnprocessable()->assertJsonValidationErrors('independent_reviewers');
        $id = $this->postJson($path.'/organization-users', $input)->assertAccepted()->json('id');
        $approval = $path.'/organization-users/provisioning-approvals/'.$shop.'/'.$id.'/decision';
        $this->postJson($approval, ['decision' => 'approve'])->assertForbidden();
        DB::table('portal_grants')->insert(['business_id' => DB::table('portal_installation')->where('id', 1)->value('portal_id'), 'user_id' => $reviewer->id, 'permission' => ApprovalPolicyChanges::REVIEW_POLICY]);
        $policyPath = '/api/v1/authorization/operation-policies/'.$shop.'/assign/approvals';
        $this->actingAs($reviewer)->getJson($policyPath)->assertOk()->assertExactJson([]);
        $this->postJson($policyPath.'/'.$id.'/decision', ['decision' => 'approve'])->assertNotFound();
        $this->postJson($approval, ['decision' => 'reject'])->assertOk()->assertJsonPath('status', 'rejected');
        $this->assertDatabaseMissing('users', ['email' => $input['email']]);
    }

    private function configureOperationApproval(string $business, string $operation): void
    {
        $reviewer = $this->provisioningReviewer();
        DB::table('role_approval_policies')->insert([
            'business_id' => $business, 'operation' => $operation,
            'stages' => json_encode([['reviewers' => [$reviewer->id], 'required' => 1]], JSON_THROW_ON_ERROR),
        ]);
    }

    private function approveAccessChange(string $path, array $input, User $requester): TestResponse
    {
        $reviewer = $this->provisioningReviewer();
        $this->actingAs($requester);
        $id = $this->postJson($path, [...$input, 'reason' => $input['reason'] ?? 'Authorized change'])->assertAccepted()->json('id');
        $this->assertDatabaseHas('approval_policy_changes', ['id' => $id, 'status' => 'pending']);
        $inbox = $path.'/approvals';
        $this->actingAs($reviewer)->getJson($inbox)->assertOk()->assertJsonFragment(['id' => $id, 'can_decide' => true]);
        $response = $this->postJson($inbox.'/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->postJson($inbox.'/'.$id.'/decision', ['decision' => 'approve'])->assertConflict();
        $this->actingAs($requester);

        return $response;
    }

    public function test_direct_grant_executes_only_after_independent_approval_and_invalidates_changed_grants(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $this->configureOperationApproval($shop, ApprovalPolicySources::DIRECT_ACCESS);
        $reviewer = $this->provisioningReviewer();
        $user = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $user, 'code' => 'AA7040', 'email' => 'direct-approval@example.test', 'password' => 'unused']);
        DB::table('customer_accounts')->insert(['user_id' => $user, 'tenant_id' => $tenant, 'state' => 'Active']);
        $binding = ['user_id' => $user, 'business_id' => $shop];
        $path = "/api/v1/tenants/{$tenant}/organization-users/AA7040/business-access/{$shop}";
        $input = ['associated' => true, 'in_scope' => true, 'actions' => ['mapping.initiate'], 'reason' => 'Expand access'];
        $this->actingAs($administrator);
        $this->postJson($path, [...$input, 'independent_reviewers' => [$administrator->id]])->assertUnprocessable()->assertJsonValidationErrors('independent_reviewers');
        $id = $this->postJson($path, $input)->assertAccepted()->json('id');
        $decision = $path.'/approvals/'.$id.'/decision';
        $this->assertDatabaseMissing('customer_permissions', [...$binding, 'action' => 'mapping.initiate']);
        $this->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($reviewer)->postJson(str_replace('/AA7040/', '/AA7041/', $decision), ['decision' => 'approve'])->assertNotFound();
        $parent = DB::table('business_identities')->where('id', $shop)->value('parent_id');
        DB::table('business_identities')->where('id', $parent)->increment('lifecycle_version');
        $this->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseMissing('customer_permissions', [...$binding, 'action' => 'mapping.initiate']);
        $this->approveAccessChange($path, $input, $administrator)->assertJsonPath('associated', true);
        $this->assertDatabaseHas('customer_permissions', [...$binding, 'action' => 'mapping.initiate']);
        $this->actingAs($administrator);
        $id = $this->postJson($path, [...$input, 'actions' => ['mapping.initiate', 'mapping.end']])->assertAccepted()->json('id');
        $this->postJson($path, [...$input, 'actions' => []])->assertOk();
        $this->actingAs($reviewer)->postJson($path.'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseMissing('customer_permissions', [...$binding, 'action' => 'mapping.end']);
    }

    public function test_delegation_approval_requires_current_recipient_boundary_and_exact_request_type(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $this->configureOperationApproval($shop, ApprovalPolicySources::DIRECT_ACCESS);
        $this->configureOperationApproval($shop, ApprovalPolicySources::DELEGATE_ACCESS);
        $reviewer = $this->provisioningReviewer();
        $user = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $user, 'code' => 'AA7041', 'email' => 'delegation-approval@example.test', 'password' => 'unused']);
        DB::table('customer_accounts')->insert(['user_id' => $user, 'tenant_id' => $tenant, 'state' => 'Active']);
        $access = "/api/v1/tenants/{$tenant}/organization-users/AA7041/business-access/{$shop}";
        $this->approveAccessChange($access, ['associated' => true, 'in_scope' => true, 'actions' => []], $administrator);
        $path = "/api/v1/tenants/{$tenant}/businesses/{$shop}/access-delegations";
        $input = ['code' => 'AA7041', 'minutes' => 10, 'actions' => ['mapping.initiate'], 'reason' => 'Delegate access'];
        $id = $this->postJson($path, $input)->assertAccepted()->json('id');
        $this->getJson($path.'/approvals')->assertOk()->assertJsonPath('0.id', $id)->assertJsonPath('0.can_decide', false);
        $this->assertDatabaseCount('organization_access_delegations', 0);
        $this->actingAs($reviewer)->postJson($access.'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertNotFound();
        $this->actingAs($administrator)->postJson($access, ['associated' => false, 'in_scope' => true, 'actions' => [], 'reason' => 'Remove association'])->assertOk();
        $this->actingAs($reviewer)->postJson($path.'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseCount('organization_access_delegations', 0);
    }

    public function test_restoration_approval_invalidates_on_session_epoch_or_retained_authority_change(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $this->configureOperationApproval(DB::table('customer_tenants')->where('id', $tenant)->value('organization_id'), ApprovalPolicySources::RESTORE_ACCOUNT);
        $reviewer = $this->provisioningReviewer();
        $user = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $user, 'code' => 'AA7042', 'email' => 'restoration@example.test', 'password' => 'unused']);
        DB::table('customer_accounts')->insert(['user_id' => $user, 'tenant_id' => $tenant, 'state' => 'Suspended']);
        $path = "/api/v1/tenants/{$tenant}/organization-users/AA7042/lifecycle";
        $input = ['state' => 'Active', 'expected_state' => 'Suspended', 'reason' => 'Restore account'];
        $this->actingAs($administrator);
        $this->postJson($path, [...$input, 'independent_reviewers' => []])->assertUnprocessable()->assertJsonValidationErrors('independent_reviewers');
        $id = $this->postJson($path, $input)->assertAccepted()->json('id');
        $this->getJson($path.'/approvals')->assertOk()->assertJsonPath('0.id', $id)->assertJsonPath('0.can_decide', false);
        $this->assertDatabaseHas('customer_accounts', ['user_id' => $user, 'state' => 'Suspended']);
        $this->postJson($path.'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertForbidden();
        DB::table('customer_accounts')->where('user_id', $user)->increment('session_version');
        $this->actingAs($reviewer)->postJson($path.'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseHas('customer_accounts', ['user_id' => $user, 'state' => 'Suspended']);
        $this->actingAs($administrator);
        $id = $this->postJson($path, $input)->assertAccepted()->json('id');
        $role = Str::uuid7()->toString();
        DB::table('organization_business_roles')->insert(['id' => $role, 'business_id' => $shop, 'name' => 'Retained limit only']);
        DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $user]);
        DB::table('entity_role_grant_limits')->insert(['role_id' => $role, 'action' => 'mapping.initiate']);
        $this->actingAs($reviewer)->postJson($path.'/approvals/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseHas('customer_accounts', ['user_id' => $user, 'state' => 'Suspended']);
        $this->approveAccessChange($path, $input, $administrator)->assertJsonPath('state', 'Active');
        $this->assertDatabaseHas('customer_accounts', ['user_id' => $user, 'state' => 'Active', 'session_version' => 2]);
    }

    private function provisioningReviewer(): User
    {
        $existing = User::where('code', 'AA9944')->first();
        if ($existing !== null) {
            return $existing;
        }
        $id = Str::uuid7()->toString();
        $portal = DB::table('portal_installation')->where('id', 1)->value('portal_id');
        DB::table('users')->insert(['id' => $id, 'code' => 'AA9944', 'email' => 'provisioning-reviewer@example.test', 'password' => 'unused']);
        foreach (['organization_users.manage', ...array_values(ApprovalPolicyChanges::ACTION_REVIEW_PERMISSIONS)] as $permission) {
            DB::table('portal_grants')->insert(['user_id' => $id, 'business_id' => $portal, 'permission' => $permission]);
        }
        DB::table('entity_user_scopes')->insert(['user_id' => $id, 'business_id' => $portal]);

        return User::findOrFail($id);
    }

    private function approveProvisioning(string $path, array $input, User $requester, User $reviewer): string
    {
        $this->actingAs($requester);
        $id = $this->postJson($path.'/organization-users', [...$input, 'reason' => 'Authorized provisioning'])->assertAccepted()->json('id');
        $this->assertDatabaseMissing('users', ['email' => $input['email']]);
        $inbox = $path.'/organization-users/provisioning-approvals/'.$input['business_id'];
        $this->actingAs($reviewer)->getJson($inbox)->assertOk()->assertJsonFragment(['id' => $id, 'can_decide' => true]);
        $code = $this->postJson($inbox.'/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved')->assertJsonPath('delivery', 'sent')->json('user_code');
        $this->postJson($inbox.'/'.$id.'/decision', ['decision' => 'approve'])->assertConflict();
        $this->actingAs($requester);

        return $code;
    }

    public function test_explicit_owner_binding_limits_provider_recovery_and_preserves_independent_review(): void
    {
        [$tenant, , $administrator] = $this->fixture();
        $id = static fn (): string => Str::uuid7()->toString();
        $organization = DB::table('customer_tenants')->where('id', $tenant)->value('organization_id');
        [$provider, $staff, $owner, $employee, $reviewer, $holder, $link] = [$id(), $id(), $id(), $id(), $id(), $id(), $id()];
        DB::table('business_identities')->insert(['id' => $provider, 'kind' => 'Sub-Portal', 'professional_name' => 'Associated provider']);
        DB::table('customer_tenants')->where('id', $tenant)->update(['provider_id' => $provider]);
        foreach ([$staff => 'BB1000', $owner => 'BB1001', $employee => 'BB1002', $reviewer => 'BB1003'] as $user => $code) {
            DB::table('users')->insert(['id' => $user, 'code' => $code, 'email' => $code.'@example.test', 'password' => Hash::make('test-only-original-password')]);
            if ($user === $staff) {
                DB::table('provider_accounts')->insert(['user_id' => $user, 'provider_id' => $provider, 'state' => 'Active']);
                DB::table('entity_user_scopes')->insert(['user_id' => $user, 'business_id' => $provider]);
                DB::table('provider_account_permissions')->insert(['user_id' => $user, 'permission' => 'provider.organizations.recover_owner']);
            } else {
                DB::table('customer_accounts')->insert(['user_id' => $user, 'tenant_id' => $tenant, 'state' => 'Active']);
                DB::table('customer_business_associations')->insert(['user_id' => $user, 'business_id' => $organization, 'active' => true]);
                DB::table('customer_business_scopes')->insert(['user_id' => $user, 'business_id' => $organization]);
            }
        }
        DB::table('customer_permissions')->insert(['user_id' => $reviewer, 'business_id' => $organization, 'action' => 'approval_operations.review_account_recovery']);
        DB::table('ownership_holders')->insert(['id' => $holder, 'name' => 'Legal owner']);
        DB::table('ownership_links')->insert(['id' => $link, 'owner_id' => $holder, 'business_id' => $organization]);
        app(BusinessOwnerAccounts::class)->bind($organization, $link, 'BB1001', null);
        $this->assertDatabaseMissing('customer_permissions', ['user_id' => $owner, 'action' => 'organization_users.recover']);
        $transport = new ArrayTransport;
        Mail::extend('memory-test', static fn () => $transport);
        config(['mail.default' => 'memory-test', 'mail.mailers.memory-test.transport' => 'memory-test']);
        $route = "/api/v1/tenants/{$tenant}/organization-users/recover";
        $input = ['code' => 'BB1001', 'reason' => 'Owner recovery'];
        $this->actingAs(User::findOrFail($staff));
        $this->postJson($route, [...$input, 'code' => 'BB1002'])->assertNotFound();
        DB::table('role_approval_policies')->insert(['business_id' => $organization, 'operation' => 'account_recovery', 'stages' => json_encode([['reviewers' => [$reviewer], 'required' => 1]], JSON_THROW_ON_ERROR)]);
        $pending = $this->postJson($route, $input)->assertAccepted()->assertJsonPath('status', 'pending')->json('id');
        $this->assertDatabaseMissing('organization_user_setups', ['user_id' => $owner]);
        $this->assertCount(0, $transport->messages());
        $decision = "/api/v1/authorization/configuration-requests/{$organization}/account_recovery/{$pending}/decision";
        $this->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        $this->actingAs(User::findOrFail($reviewer));
        $this->postJson($route, $input)->assertForbidden();
        $this->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved')->assertJsonPath('delivery', 'sent')->assertJsonMissingPath('_recovery_delivery');
        $this->postJson($decision, ['decision' => 'approve'])->assertConflict();
        $this->assertCount(1, $transport->messages());
        $this->assertDatabaseHas('customer_accounts', ['user_id' => $owner, 'session_version' => 1]);
        $this->assertDatabaseHas('portal_events', ['actor_id' => $staff, 'subject_id' => $owner, 'action' => 'account.password_recovery_started']);
        $this->assertDatabaseHas('portal_events', ['actor_id' => $staff, 'subject_id' => $owner, 'action' => 'account.recovery_delivery']);
        $this->actingAs($administrator);
        DB::table('role_approval_policies')->where(['business_id' => $organization, 'operation' => 'account_recovery'])->delete();
        $this->travel(2)->minutes();
        $this->postJson($route, $input)->assertOk()->assertExactJson(['delivery' => 'sent']);
        $this->assertCount(2, $transport->messages());
    }

    public static function recoverableAccountStates(): array
    {
        return [['Active'], ['Locked'], ['Suspended'], ['Deactivated']];
    }

    #[DataProvider('recoverableAccountStates')]
    public function test_recovery_proof_never_changes_account_lifecycle_and_blocks_effective_authority(string $state): void
    {
        [$tenant, , $administrator] = $this->fixture();
        $organization = DB::table('customer_tenants')->where('id', $tenant)->value('organization_id');
        $user = (string) Str::uuid7();
        $code = 'BC1000';
        $old = 'test-only-compromised-password';
        DB::table('users')->insert(['id' => $user, 'code' => $code, 'email' => 'recovery@example.test', 'password' => Hash::make($old)]);
        DB::table('customer_accounts')->insert(['user_id' => $user, 'tenant_id' => $tenant, 'state' => $state]);
        $binding = ['user_id' => $user, 'business_id' => $organization];
        DB::table('customer_business_associations')->insert([...$binding, 'active' => true]);
        DB::table('customer_business_scopes')->insert($binding);
        DB::table('customer_permissions')->insert([...$binding, 'action' => 'organization_users.recover']);
        $evaluator = app(AuthorizationEvaluator::class);
        $this->assertSame($state === 'Active', $evaluator->decide($user, $organization)->allows('organization_users.recover'));
        $transport = new ArrayTransport;
        Mail::extend('memory-test', static fn () => $transport);
        config(['mail.default' => 'memory-test', 'mail.mailers.memory-test.transport' => 'memory-test']);
        $this->actingAs($administrator)->postJson("/api/v1/tenants/{$tenant}/organization-users/recover", ['code' => $code, 'reason' => 'Credential recovery without activation'])->assertOk()->assertJsonPath('delivery', 'sent');
        $this->assertDatabaseHas('customer_accounts', ['user_id' => $user, 'state' => $state, 'session_version' => 1]);
        $this->assertFalse($evaluator->decide($user, $organization)->allows('organization_users.recover'));
        $this->assertFalse(EffectiveGrants::forPrincipals(null, $organization)->where('grant.user_id', $user)->exists());
        preg_match('/Temporary password: (\w+)/', $transport->messages()->last()->getOriginalMessage()->getTextBody(), $secret);
        $this->postJson('/api/v1/logout')->assertNoContent();
        $this->postJson('/api/v1/organization-setup/verify', ['code' => $code, 'temporary_password' => $secret[1]])->assertOk();
        $this->mock(UncompromisedVerifier::class)->shouldReceive('verify')->andReturn(true);
        $replacement = 'test-only-recovered-permanent-password';
        $this->postJson('/api/v1/organization-setup/complete', ['password' => $replacement, 'password_confirmation' => $replacement])->assertOk();
        $this->assertDatabaseHas('customer_accounts', ['user_id' => $user, 'state' => $state]);
        $this->assertDatabaseMissing('organization_user_setups', ['user_id' => $user]);
        $this->assertSame($state === 'Active', $evaluator->decide($user, $organization)->allows('organization_users.recover'));
        if ($state !== 'Active') {
            $this->postJson('/api/v1/login', ['code' => $code, 'email' => 'recovery@example.test', 'password' => $replacement])->assertUnauthorized();
            $this->actingAs($administrator)->postJson("/api/v1/tenants/{$tenant}/organization-users/{$code}/lifecycle", [
                'expected_state' => $state, 'state' => 'Active', 'reason' => 'Separate authorized restoration',
            ])->assertOk()->assertJsonPath('state', 'Active');
        }
        $this->assertDatabaseHas('user_password_history', ['user_id' => $user]);
    }

    public function test_protected_recovery_requires_explicit_scoped_permission_and_never_recovers_owner_or_terminal_accounts(): void
    {
        [$tenant, , $administrator] = $this->fixture();
        $organization = DB::table('customer_tenants')->where('id', $tenant)->value('organization_id');
        $id = static fn (): string => (string) Str::uuid7();
        [$delegate, $manager, $owner, $terminated, $pending, $holder, $link] = [$id(), $id(), $id(), $id(), $id(), $id(), $id()];
        foreach ([$delegate => ['BC2000', 'Active'], $manager => ['BC2001', 'Active'], $owner => ['BC2002', 'Active'], $terminated => ['BC2003', 'Terminated'], $pending => ['BC2004', 'Pending Verification']] as $user => [$code, $state]) {
            DB::table('users')->insert(['id' => $user, 'code' => $code, 'email' => $code.'@example.test', 'password' => Hash::make('test-only-original-password')]);
            DB::table('customer_accounts')->insert(['user_id' => $user, 'tenant_id' => $tenant, 'state' => $state]);
            DB::table('customer_business_associations')->insert(['user_id' => $user, 'business_id' => $organization, 'active' => true]);
            DB::table('customer_business_scopes')->insert(['user_id' => $user, 'business_id' => $organization]);
        }
        foreach ([$delegate, $manager] as $user) {
            DB::table('customer_permissions')->insert(['user_id' => $user, 'business_id' => $organization, 'action' => 'organization_users.recover']);
        }
        DB::table('ownership_holders')->insert(['id' => $holder, 'name' => 'Legal Owner']);
        DB::table('ownership_links')->insert(['id' => $link, 'owner_id' => $holder, 'business_id' => $organization]);
        app(BusinessOwnerAccounts::class)->bind($organization, $link, 'BC2002', null);
        $transport = new ArrayTransport;
        Mail::extend('memory-test', static fn () => $transport);
        config(['mail.default' => 'memory-test', 'mail.mailers.memory-test.transport' => 'memory-test']);
        $route = "/api/v1/tenants/{$tenant}/organization-users/recover";
        $input = ['code' => 'BC2001', 'reason' => 'Protected recovery'];
        $this->actingAs(User::findOrFail($delegate))->postJson($route, $input)->assertForbidden();
        // The governed role grant is explicit and separately revocable, not inferred from a title.
        $role = $id();
        DB::table('organization_business_roles')->insert(['id' => $role, 'business_id' => $organization, 'name' => 'Delegated recovery']);
        $permission = AccountRecoveryAccess::PROTECTED_RECOVERY;
        DB::table('organization_role_permissions')->insert(['role_id' => $role, 'action' => $permission]);
        DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $delegate]);
        $this->postJson($route, [...$input, 'code' => 'BC2002'])->assertForbidden();
        $this->postJson($route, [...$input, 'code' => 'BC2003'])->assertNotFound();
        $this->postJson($route, [...$input, 'code' => 'BC2004'])->assertNotFound();
        DB::table('permission_definitions')->where('code', $permission)->update(['active' => false]);
        $this->postJson($route, $input)->assertForbidden();
        DB::table('permission_definitions')->where('code', $permission)->update(['active' => true]);
        $this->postJson($route, $input)->assertOk()->assertJsonPath('delivery', 'sent');
        $this->assertCount(1, $transport->messages());
        $this->assertDatabaseHas('organization_user_setups', ['user_id' => $manager, 'purpose' => 'recovery']);
        $this->assertDatabaseMissing('organization_user_setups', ['user_id' => $owner]);
    }

    public function test_inactive_permission_freezes_existing_delegation_revocation(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $user = (string) Str::uuid7();
        $grant = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $user, 'code' => 'BC3000', 'email' => 'freeze@example.test', 'password' => 'unused']);
        DB::table('customer_accounts')->insert(['user_id' => $user, 'tenant_id' => $tenant, 'state' => 'Active']);
        DB::table('organization_access_delegations')->insert([
            'id' => $grant, 'tenant_id' => $tenant, 'business_id' => $shop, 'recipient_id' => $user,
            'granted_by' => $administrator->id, 'allowed_actions' => json_encode(['mapping.initiate'], JSON_THROW_ON_ERROR),
            'starts_at' => now(), 'ends_at' => now()->addHour(),
        ]);
        $path = "/api/v1/tenants/{$tenant}/businesses/{$shop}/access-delegations";
        $revoke = "/api/v1/organization-access-delegations/{$grant}/revoke";
        $this->actingAs($administrator);
        DB::table('permission_definitions')->where('code', 'mapping.initiate')->update(['active' => false]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.0.inactive_actions', ['mapping.initiate']);
        $this->postJson($revoke, ['reason' => 'End delegated access'])->assertUnprocessable();
        $this->assertDatabaseHas('organization_access_delegations', ['id' => $grant, 'revoked_at' => null]);
        DB::table('permission_definitions')->where('code', 'mapping.initiate')->update(['active' => true]);
        $this->postJson($revoke, ['reason' => 'End delegated access'])->assertOk();
        $this->assertNotNull(DB::table('organization_access_delegations')->where('id', $grant)->value('revoked_at'));
    }

    public function test_delegation_uses_only_current_active_and_not_denied_actions(): void
    {
        [$tenant, $shop, $administrator] = $this->fixture();
        $delegate = Str::uuid7()->toString();
        $target = Str::uuid7()->toString();
        foreach ([$delegate => 'BC3001', $target => 'BC3002'] as $user => $code) {
            DB::table('users')->insert(['id' => $user, 'code' => $code, 'email' => $code.'@example.test', 'password' => 'unused']);
            DB::table('customer_accounts')->insert(['user_id' => $user, 'tenant_id' => $tenant, 'state' => 'Active']);
            $this->associateAndScope($user, $shop);
        }
        $grant = Str::uuid7()->toString();
        DB::table('organization_access_delegations')->insert([
            'id' => $grant, 'tenant_id' => $tenant, 'business_id' => $shop, 'recipient_id' => $delegate,
            'granted_by' => $administrator->id, 'allowed_actions' => json_encode(['mapping.initiate', 'mapping.confirm'], JSON_THROW_ON_ERROR),
            'starts_at' => now()->subMinute(), 'ends_at' => now()->addHour(),
        ]);
        $path = "/api/v1/tenants/{$tenant}/organization-users/BC3002/business-access/{$shop}";
        $list = '/api/v1/organization-access-delegations';
        $binding = ['user_id' => $target, 'business_id' => $shop];
        $state = ['associated' => true, 'in_scope' => true, 'actions' => ['mapping.initiate']];
        $this->actingAs(User::findOrFail($delegate))->getJson($list)->assertOk()->assertJsonCount(1);
        DB::table('permission_definitions')->where('code', 'mapping.initiate')->update(['active' => false]);
        $this->getJson($list)->assertOk()->assertJsonCount(1); // The other action remains usable.
        $this->postJson($path, $state)->assertForbidden();
        $this->postJson($path, [...$state, 'actions' => ['mapping.confirm']])->assertOk();
        $this->assertDatabaseHas('customer_permissions', [...$binding, 'action' => 'mapping.confirm']);
        DB::table('permission_definitions')->where('code', 'mapping.confirm')->update(['active' => false]);
        $this->getJson($list)->assertOk()->assertJsonCount(0);
        $this->getJson($path)->assertForbidden();
        DB::table('permission_definitions')->whereIn('code', ['mapping.initiate', 'mapping.confirm'])->update(['active' => true]);
        $this->getJson($list)->assertOk()->assertJsonCount(1);
        foreach (['mapping.initiate', 'mapping.confirm'] as $action) {
            DB::table('entity_permission_denies')->insert([
                'id' => Str::uuid7()->toString(), 'business_id' => $shop, 'user_id' => $delegate,
                'action' => $action, 'reason' => 'Restrict delegated administration', 'created_by' => $administrator->id,
            ]);
        }
        $this->getJson($list)->assertOk()->assertJsonCount(0);
        $this->postJson($path, [...$state, 'actions' => ['mapping.initiate', 'mapping.confirm']])->assertForbidden();
        $this->assertDatabaseMissing('customer_permissions', [...$binding, 'action' => 'mapping.initiate']);
        $this->assertDatabaseHas('organization_access_delegations', ['id' => $grant, 'revoked_at' => null]);
        DB::table('entity_permission_denies')->where(['business_id' => $shop, 'user_id' => $delegate])->delete();
        $this->getJson($list)->assertOk()->assertJsonCount(1);
    }

    private function fixtureForOtherOrganization(): array
    {
        $organization = Str::uuid7()->toString();
        $shop = Str::uuid7()->toString();
        $tenant = Str::uuid7()->toString();
        DB::table('business_identities')->insert(['id' => $organization, 'kind' => 'Organization', 'professional_name' => 'Other Organization']);
        DB::table('business_identities')->insert(['id' => $shop, 'kind' => 'Shop', 'professional_name' => 'Other Shop', 'parent_id' => $organization]);
        DB::table('customer_tenants')->insert([
            'id' => $tenant, 'organization_id' => $organization,
            'provider_id' => DB::table('portal_installation')->where('id', 1)->value('portal_id'),
        ]);

        return [$tenant, $shop];
    }

    private function associateAndScope(string $user, string $business): void
    {
        DB::table('customer_business_associations')->insert(['user_id' => $user, 'business_id' => $business, 'active' => true]);
        DB::table('customer_business_scopes')->insert(['user_id' => $user, 'business_id' => $business]);
    }

    private function fixture(): array
    {
        $id = static fn (): string => Str::uuid7()->toString();
        [$main, $organization, $shop, $tenant, $admin] = [$id(), $id(), $id(), $id(), $id()];
        foreach ([$main => 'Main Portal', $organization => 'Organization', $shop => 'Shop'] as $business => $kind) {
            DB::table('business_identities')->insert([
                'id' => $business, 'kind' => $kind, 'professional_name' => $kind,
                'parent_id' => $business === $shop ? $organization : null,
            ]);
        }
        DB::table('portal_installation')->where('id', 1)->update(['stage' => 'ready', 'portal_id' => $main]);
        DB::table('customer_tenants')->insert(['id' => $tenant, 'organization_id' => $organization, 'provider_id' => $main]);
        DB::table('users')->insert(['id' => $admin, 'code' => 'AA4444', 'email' => 'administrator@example.test', 'password' => 'unused']);
        DB::table('portal_grants')->insert(['user_id' => $admin, 'business_id' => $main, 'permission' => 'organization_users.manage']);
        DB::table('entity_user_scopes')->insert(['user_id' => $admin, 'business_id' => $main]);

        return [$tenant, $shop, User::findOrFail($admin)];
    }
}
