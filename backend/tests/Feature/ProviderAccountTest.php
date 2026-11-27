<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Accounts\BusinessOwnerAccounts;
use App\Accounts\SetupDelivery;
use App\Approval\ApprovalPolicyChanges;
use App\Approval\ApprovalPolicySources;
use App\Authorization\ProviderAccess;
use App\Http\Middleware\ValidateOrganizationSession;
use App\Models\User;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class ProviderAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_sub_portal_setup_directory_scope_and_revocation(): void
    {
        $main = $this->business('Main Portal', 'CBM');
        $provider = $this->business('Sub-Portal', 'Provider A');
        $other = $this->business('Sub-Portal', 'Provider B');
        $served = $this->business('Organization', 'Served');
        $outside = $this->business('Organization', 'Outside');
        DB::table('portal_installation')->where('id', 1)->update(['portal_id' => $main, 'stage' => 'ready']);
        foreach ([$served => $provider, $outside => $other] as $organization => $serviceProvider) {
            DB::table('customer_tenants')->insert(['id' => Str::uuid7()->toString(), 'organization_id' => $organization, 'provider_id' => $serviceProvider]);
        }
        $operator = Str::uuid7()->toString();
        DB::table('users')->insert(['id' => $operator, 'code' => 'AA9971', 'email' => 'operator@example.test', 'password' => 'unused']);
        $staff = "/api/v1/providers/{$provider}/users";
        $directory = '/api/v1/provider-organizations';
        $email = 'staff@example.test';
        $input = ['email' => $email, 'permission' => ProviderAccess::DIRECTORY];
        $this->postJson($staff, $input)->assertUnauthorized();
        $operatorUser = User::findOrFail($operator);
        $this->actingAs($operatorUser);
        $this->postJson($staff, $input)->assertForbidden();
        DB::table('portal_grants')->insert(['business_id' => $main, 'user_id' => $operator, 'permission' => 'provider_users.manage']);
        DB::table('entity_user_scopes')->insertOrIgnore(['user_id' => $operator, 'business_id' => $main]);
        $this->getJson($directory)->assertForbidden();
        $this->postJson($staff, $input)->assertServiceUnavailable();
        $transport = new ArrayTransport;
        Mail::extend('memory-test', static fn () => $transport);
        config(['mail.default' => 'memory-test', 'mail.mailers.memory-test.transport' => 'memory-test']);
        $this->postJson("/api/v1/providers/{$served}/users", $input)->assertNotFound();
        $this->freezeTime();
        $otpPolicy = '/api/v1/credential-settings/setup-otp';
        $this->postJson($otpPolicy, ['validity_minutes' => 1])->assertForbidden();
        DB::table('portal_grants')->insert(['business_id' => $main, 'user_id' => $operator, 'permission' => 'organization_users.manage']);
        DB::table('entity_user_scopes')->insertOrIgnore(['user_id' => $operator, 'business_id' => $main]);
        $this->postJson($otpPolicy, ['validity_minutes' => 1])->assertOk();
        // An explicitly configured but ineligible reviewer must block provisioning.
        $policy = ['business_id' => $provider, 'operation' => ApprovalPolicySources::PROVISION];
        DB::table('role_approval_policies')->insert([...$policy, 'stages' => json_encode([['reviewers' => [$operator], 'required' => 1]], JSON_THROW_ON_ERROR)]);
        $this->postJson($staff, [...$input, 'reason' => 'Provider directory onboarding'])->assertUnprocessable();
        $this->assertDatabaseMissing('users', ['email' => $email]);
        $reviewer = Str::uuid7()->toString();
        DB::table('users')->insert(['id' => $reviewer, 'code' => 'AA9972', 'email' => 'reviewer@example.test', 'password' => 'unused']);
        DB::table('entity_user_scopes')->insert(['user_id' => $reviewer, 'business_id' => $main]);
        DB::table('portal_grants')->insert(['business_id' => $main, 'user_id' => $reviewer,
            'permission' => ApprovalPolicyChanges::ACTION_REVIEW_PERMISSIONS[ApprovalPolicySources::PROVISION]]);
        DB::table('role_approval_policies')->where($policy)->update(['version' => 2, 'stages' => json_encode([['reviewers' => [$reviewer], 'required' => 1]], JSON_THROW_ON_ERROR)]);
        $pending = $this->postJson($staff, [...$input, 'reason' => 'Provider directory onboarding'])->assertAccepted()->json('id');
        $this->assertDatabaseMissing('users', ['email' => $email]);
        $this->assertCount(0, $transport->messages());
        $approval = $staff.'/provisioning-approvals/'.$pending.'/decision';
        $this->postJson($approval, ['decision' => 'approve'])->assertForbidden();
        $this->actingAs(User::findOrFail($reviewer));
        $this->postJson($staff, [...$input, 'reason' => 'Review is not execution authority'])->assertForbidden();
        $this->getJson($staff.'/provisioning-approvals')->assertOk()->assertJsonPath('0.id', $pending)->assertJsonPath('0.can_decide', true);
        $this->postJson("/api/v1/providers/{$other}/users/provisioning-approvals/{$pending}/decision", ['decision' => 'approve'])->assertNotFound();
        $code = $this->postJson($approval, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved')->assertJsonPath('delivery', 'sent')->json('user_code');
        $this->postJson($approval, ['decision' => 'approve'])->assertConflict();
        $this->actingAs($operatorUser);
        $userId = User::where('code', $code)->value('id');
        $this->assertSame(now()->addMinute()->toDateTimeString(), Carbon::parse(DB::table('provider_user_setups')->where('user_id', $userId)->value('otp_expires_at'))->toDateTimeString());
        preg_match('/One-time code: (\d{6})/', $transport->messages()->last()->getOriginalMessage()->getTextBody(), $expiredOtp);
        $this->postJson($staff, $input)->assertUnprocessable();
        $this->postJson($staff.'/reissue', ['code' => $code])->assertTooManyRequests();
        $this->assertFalse(SetupDelivery::send($other, $code, null, $expiredOtp[1], provider: true));
        $this->travel(1)->minute();
        $this->artisan('accounts:purge-expired-setup-proofs')->assertSuccessful();
        // Fresh builder per read: a reused where() builder accumulates bindings across
        // value() calls, which can return a stale row on some drivers.
        $this->assertNull(DB::table('provider_user_setups')->where('user_id', $userId)->value('otp_hash'));
        $this->assertNotNull(DB::table('provider_user_setups')->where('user_id', $userId)->value('otp_expires_at'));
        $this->assertFalse(SetupDelivery::send($provider, $code, null, $expiredOtp[1], provider: true));
        $this->assertCount(1, $transport->messages());
        $this->postJson('/api/v1/logout')->assertNoContent();
        $this->postJson('/api/v1/organization-setup/verify', ['code' => $code, 'otp' => $expiredOtp[1]])->assertUnprocessable();
        $this->actingAs($operatorUser);
        $this->postJson("/api/v1/providers/{$other}/users/reissue", ['code' => $code])->assertNotFound();
        $this->postJson($staff.'/reissue', ['code' => $code])->assertOk()->assertJsonPath('delivery', 'sent');
        $body = $transport->messages()->last()->getOriginalMessage()->getTextBody();
        $this->assertStringNotContainsString('://', $body);
        $this->assertStringContainsString($code, $body);
        preg_match('/One-time code: (\d{6})/', $body, $otp);
        $this->postJson('/api/v1/logout')->assertNoContent();
        $proof = ['code' => $code, 'otp' => $otp[1]];
        $this->postJson('/api/v1/organization-setup/verify', $proof)->assertOk();
        $this->postJson('/api/v1/organization-setup/verify', $proof)->assertUnprocessable();
        $this->getJson($directory)->assertUnauthorized();
        $this->mock(UncompromisedVerifier::class)->shouldReceive('verify')->andReturn(true);
        $password = 'test-only-provider-user-password';
        $this->postJson('/api/v1/organization-setup/complete', ['password' => $password, 'password_confirmation' => $password])->assertOk();
        $login = ['email' => $email, 'password' => $password, 'code' => $code];
        $this->postJson('/api/v1/login', $login)->assertNoContent();
        $this->getJson('/api/v1/workspace-access')->assertOk()->assertJsonPath('administration', [])
            ->assertJsonPath('provider_directory.id', $provider);
        $this->getJson($directory.'?provider_id='.$other)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $served)->assertJsonMissing(['id' => $outside]);
        DB::table('customer_tenants')->where('organization_id', $served)->update(['provider_id' => $other]);
        $this->getJson($directory)->assertJsonCount(0, 'data');
        $user = User::where('code', $code)->firstOrFail();
        $this->assertDatabaseMissing('customer_accounts', ['user_id' => $user->id]);
        DB::table('portal_grants')->insert(['business_id' => $main, 'user_id' => $user->id, 'permission' => 'provider_users.manage']);
        DB::table('entity_user_scopes')->insertOrIgnore(['user_id' => $user->id, 'business_id' => $main]);
        $this->postJson($staff, $input)->assertForbidden();

        $this->actingAs($operatorUser)->withSession([Auth::guard('web')->getName() => $operator, ValidateOrganizationSession::VERSION => null]);
        $recovery = ['code' => $code, 'reason' => 'Verified account recovery'];
        $this->postJson("/api/v1/providers/{$other}/users/recover", $recovery)->assertNotFound();
        $this->postJson($staff.'/recover', $recovery)->assertOk()->assertJsonPath('delivery', 'sent');
        $recoveryBody = $transport->messages()->last()->getOriginalMessage()->getTextBody();
        $this->assertStringNotContainsString('://', $recoveryBody);
        $this->assertStringContainsString($code, $recoveryBody);
        preg_match('/Temporary password: (\w+)/', $recoveryBody, $temporary);
        $this->postJson('/api/v1/logout')->assertNoContent();
        $this->postJson('/api/v1/login', $login)->assertUnauthorized();
        $this->postJson('/api/v1/organization-setup/verify', ['code' => $code, 'temporary_password' => $temporary[1]])->assertOk();
        $replacement = 'new-test-only-provider-password';
        $this->postJson('/api/v1/organization-setup/complete', ['password' => $replacement, 'password_confirmation' => $replacement])->assertOk();
        $login['password'] = $replacement;
        $this->postJson('/api/v1/login', $login)->assertNoContent();
        $this->getJson($directory)->assertOk();

        $this->actingAs($operatorUser)->withSession([Auth::guard('web')->getName() => $operator, ValidateOrganizationSession::VERSION => null]);
        $lifecycle = $staff.'/'.$code.'/lifecycle';
        $this->getJson($lifecycle)->assertOk()->assertJsonPath('state', 'Active');
        $this->postJson($lifecycle, ['state' => 'Suspended', 'expected_state' => 'Active', 'reason' => 'Compromised account'])->assertOk()->assertJsonPath('state', 'Suspended');
        $this->assertDatabaseHas('provider_account_permissions', ['user_id' => $user->id, 'permission' => ProviderAccess::DIRECTORY]);
        $restore = ['state' => 'Active', 'expected_state' => 'Suspended', 'reason' => 'Restore after review'];
        DB::table('portal_grants')->insert(['business_id' => $main, 'user_id' => $reviewer,
            'permission' => ApprovalPolicyChanges::ACTION_REVIEW_PERMISSIONS[ApprovalPolicySources::RESTORE_ACCOUNT]]);
        DB::table('role_approval_policies')->insert(['business_id' => $provider, 'operation' => ApprovalPolicySources::RESTORE_ACCOUNT,
            'stages' => json_encode([['reviewers' => [$reviewer], 'required' => 1]], JSON_THROW_ON_ERROR)]);
        $restoreId = $this->postJson($lifecycle, $restore)->assertAccepted()->json('id');
        $this->assertDatabaseHas('provider_accounts', ['user_id' => $user->id, 'state' => 'Suspended']);
        $this->actingAs(User::findOrFail($reviewer));
        $this->postJson($lifecycle, $restore)->assertForbidden();
        $this->getJson($lifecycle.'/approvals')->assertOk()->assertJsonPath('0.id', $restoreId);
        $this->postJson("/api/v1/providers/{$other}/users/{$code}/lifecycle/approvals/{$restoreId}/decision", ['decision' => 'approve'])->assertNotFound();
        $decision = $lifecycle.'/approvals/'.$restoreId.'/decision';
        $this->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('state', 'Active');
        $this->postJson($decision, ['decision' => 'approve'])->assertConflict();
        $this->actingAs($operatorUser);
        $this->postJson($lifecycle, ['state' => 'Deactivated', 'expected_state' => 'Active', 'reason' => 'Administrative restriction'])->assertOk()->assertJsonPath('state', 'Deactivated');
        DB::table('role_approval_policies')->where(['business_id' => $provider, 'operation' => ApprovalPolicySources::RESTORE_ACCOUNT])->delete();
        $this->postJson($lifecycle, [...$restore, 'expected_state' => 'Deactivated'])->assertOk()->assertJsonPath('state', 'Active');
        $revoke = ['state' => 'Terminated', 'expected_state' => 'Active', 'reason' => 'Provider authorization withdrawn'];
        $this->postJson("/api/v1/providers/{$other}/users/{$code}/lifecycle", $revoke)->assertNotFound();
        $epoch = (int) DB::table('entity_authorization_versions')->where('business_id', $provider)->value('version');
        // Termination is restrictive and must also remain available when the provider is inactive.
        DB::table('business_identities')->where('id', $provider)->update(['operational_state' => 'Suspended']);
        DB::table('permission_definitions')->where('code', ProviderAccess::DIRECTORY)->update(['active' => false]);
        $this->postJson($lifecycle, $revoke)->assertOk()->assertJsonPath('state', 'Terminated');
        $this->assertDatabaseHas('provider_account_permissions', ['user_id' => $user->id, 'permission' => ProviderAccess::DIRECTORY]);
        DB::table('permission_definitions')->where('code', ProviderAccess::DIRECTORY)->update(['active' => true]);
        $this->assertSame($epoch + 1, (int) DB::table('entity_authorization_versions')->where('business_id', $provider)->value('version'));
        $this->postJson($lifecycle, $revoke)->assertConflict();
        DB::table('business_identities')->where('id', $provider)->update(['operational_state' => 'Active']);
        $this->actingAs($user)->withSession([Auth::guard('web')->getName() => $user->id, ValidateOrganizationSession::VERSION => 1]);
        $this->getJson($directory)->assertUnauthorized();
        $this->postJson('/api/v1/login', $login)->assertUnauthorized();
        $this->assertDatabaseHas('portal_events', ['subject_id' => $user->id, 'action' => 'provider_user.state_changed']);
    }

    public function test_designated_owner_can_be_suspended_but_not_terminated_before_replacement(): void
    {
        $main = $this->business('Main Portal', 'CBM');
        $provider = $this->business('Sub-Portal', 'Provider');
        $organization = $this->business('Organization', 'Organization');
        DB::table('portal_installation')->where('id', 1)->update(['portal_id' => $main, 'stage' => 'ready']);
        $tenant = (string) Str::uuid7();
        DB::table('customer_tenants')->insert(['id' => $tenant, 'organization_id' => $organization, 'provider_id' => $provider]);
        $operator = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $operator, 'code' => 'AA9901', 'email' => 'manager@example.test', 'password' => 'unused']);
        DB::table('entity_user_scopes')->insert(['user_id' => $operator, 'business_id' => $main]);
        foreach (['provider_users.manage', 'organization_users.manage'] as $permission) {
            DB::table('portal_grants')->insert(['business_id' => $main, 'user_id' => $operator, 'permission' => $permission]);
        }
        $this->actingAs(User::findOrFail($operator));
        foreach ([$provider => 'AA9902', $organization => 'AA9903'] as $business => $code) {
            $user = (string) Str::uuid7();
            $holder = (string) Str::uuid7();
            $link = (string) Str::uuid7();
            DB::table('users')->insert(['id' => $user, 'code' => $code, 'email' => $code.'@example.test', 'password' => 'unused']);
            if ($business === $provider) {
                DB::table('provider_accounts')->insert(['user_id' => $user, 'provider_id' => $provider, 'state' => 'Active']);
                $path = "/api/v1/providers/{$provider}/users/{$code}/lifecycle";
            } else {
                DB::table('customer_accounts')->insert(['user_id' => $user, 'tenant_id' => $tenant, 'state' => 'Active']);
                DB::table('customer_business_associations')->insert(['user_id' => $user, 'business_id' => $organization, 'active' => true]);
                $path = "/api/v1/tenants/{$tenant}/organization-users/{$code}/lifecycle";
            }
            DB::table('ownership_holders')->insert(['id' => $holder, 'name' => 'Legal owner']);
            DB::table('ownership_links')->insert(['id' => $link, 'business_id' => $business, 'owner_id' => $holder]);
            app(BusinessOwnerAccounts::class)->bind($business, $link, $code, null);
            $this->getJson($path)->assertOk()->assertJsonPath('allowed_transitions', ['Suspended', 'Deactivated']);
            $this->postJson($path, ['state' => 'Terminated', 'expected_state' => 'Active', 'reason' => 'End account'])->assertConflict();
            $this->postJson($path, ['state' => 'Suspended', 'expected_state' => 'Active', 'reason' => 'Compromised owner'])->assertOk()->assertJsonPath('state', 'Suspended');
            $this->assertDatabaseHas('business_owner_accounts', ['ownership_link_id' => $link, 'user_id' => $user]);
            $this->postJson($path, ['state' => 'Active', 'expected_state' => 'Suspended', 'reason' => 'Authorized restoration'])->assertOk()->assertJsonPath('state', 'Active');

            $replacement = (string) Str::uuid7();
            $replacementCode = $business === $provider ? 'AA9904' : 'AA9905';
            DB::table('users')->insert(['id' => $replacement, 'code' => $replacementCode, 'email' => $replacementCode.'@example.test', 'password' => 'unused']);
            $table = $business === $provider ? 'provider_accounts' : 'customer_accounts';
            DB::table($table)->insert(['user_id' => $replacement, ...($business === $provider ? ['provider_id' => $provider] : ['tenant_id' => $tenant]), 'state' => 'Pending Verification']);
            if ($business === $organization) {
                DB::table('customer_business_associations')->insert(['user_id' => $replacement, 'business_id' => $organization, 'active' => true]);
            }
            $bindings = app(BusinessOwnerAccounts::class);
            $assertRejected = function (string $newCode, ?string $previous, int $status) use ($bindings, $business, $link, $user): void {
                try {
                    $bindings->bind($business, $link, $newCode, $previous);
                    $this->fail('Invalid Owner replacement was accepted.');
                } catch (HttpExceptionInterface $exception) {
                    $this->assertSame($status, $exception->getStatusCode());
                }
                $this->assertDatabaseHas('business_owner_accounts', ['ownership_link_id' => $link, 'user_id' => $user]);
            };
            $assertRejected($replacementCode, $code, 422);
            DB::table($table)->where('user_id', $replacement)->update(['state' => 'Active']);
            $assertRejected($replacementCode, 'AA9901', 409);
            $assertRejected($code, $code, 409);
            $epoch = DB::table('entity_authorization_versions')->where('business_id', $business)->value('version');
            $bindings->bind($business, $link, $replacementCode, $code);
            $this->assertDatabaseHas('business_owner_accounts', ['ownership_link_id' => $link, 'user_id' => $replacement]);
            $this->assertDatabaseHas('ownership_links', ['id' => $link, 'business_id' => $business, 'owner_id' => $holder]);
            $this->assertSame((int) $epoch + 1, (int) DB::table('entity_authorization_versions')->where('business_id', $business)->value('version'));
            $this->assertDatabaseMissing($business === $provider ? 'provider_account_permissions' : 'customer_permissions', ['user_id' => $replacement]);
            $this->assertDatabaseHas('portal_events', ['action' => 'account.owner_binding_changed', 'subject_id' => $replacement, 'actor_id' => null]);
            $this->postJson($path, ['state' => 'Terminated', 'expected_state' => 'Active', 'reason' => 'Replaced owner'])->assertOk()->assertJsonPath('state', 'Terminated');
            $replacementPath = str_replace($code, $replacementCode, $path);
            $this->postJson($replacementPath, ['state' => 'Terminated', 'expected_state' => 'Active', 'reason' => 'End current owner'])->assertConflict();
        }
    }

    private function business(string $kind, string $name): string
    {
        $id = Str::uuid7()->toString();
        DB::table('business_identities')->insert(['id' => $id, 'kind' => $kind, 'professional_name' => $name]);

        return $id;
    }
}
