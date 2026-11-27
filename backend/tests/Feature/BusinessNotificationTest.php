<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Approval\ApprovalPolicyChanges;
use App\Approval\ApprovalPolicySources;
use App\Authorization\AuthorizationAudit;
use App\Communication\BusinessNotifications;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

final class BusinessNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_independent_settings_risk_confirmation_and_delivery_cancellation(): void
    {
        $portal = $this->business('Main Portal');
        $provider = $this->business('Sub-Portal');
        $one = $this->business('Organization');
        $two = $this->business('Organization');
        DB::table('portal_installation')->where('id', 1)->update(['portal_id' => $portal, 'stage' => 'ready']);
        $manager = $this->customer($one, $provider, 'AA9001', [BusinessNotifications::MANAGE]);
        $recipient = $this->customer($one, $provider, 'AA9002', [BusinessNotifications::RECEIVE]);
        $outsider = $this->customer($two, $provider, 'AA9003', [BusinessNotifications::MANAGE, BusinessNotifications::RECEIVE]);
        $base = '/api/v1/entities/'.$one.'/notifications';
        $event = 'account.recovery_started';
        $path = $base.'/'.$event;
        $input = ['enabled' => true, 'channel' => 'email', 'expected_version' => 0, 'user_ids' => [$recipient->id], 'role_ids' => []];
        $this->getJson($base)->assertUnauthorized();
        $this->actingAs($outsider)->getJson($base)->assertForbidden();
        $this->actingAs($recipient)->putJson($path, $input)->assertForbidden();
        $this->actingAs($manager)->getJson($base)->assertOk();
        $this->getJson($base.'/candidates?type=user')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $recipient->id);
        $this->putJson($path, [...$input, 'user_ids' => [$outsider->id]])->assertUnprocessable();
        $this->putJson($path, [...$input, 'channel' => 'sms'])->assertUnprocessable();
        $this->putJson($path, $input)->assertOk()->assertJsonPath('version', 1);
        $this->putJson($path, $input)->assertConflict();
        $eventId = (string) Str::uuid7();
        DB::transaction(function () use ($one, $two, $event, $eventId): void {
            BusinessNotifications::record($one, $event, $eventId);
            BusinessNotifications::record($one, $event, $eventId);
            BusinessNotifications::record($two, $event, (string) Str::uuid7());
        });
        $this->assertDatabaseCount('business_notification_deliveries', 1);
        $disabled = [...$input, 'enabled' => false, 'expected_version' => 1];
        $this->putJson($path, $disabled)->assertUnprocessable();
        $this->putJson($path, [...$disabled, 'confirm_risk' => true])->assertOk()->assertJsonPath('enabled', false);
        BusinessNotifications::deliverPending();
        $this->assertDatabaseHas('business_notification_deliveries', ['event_id' => $eventId, 'status' => 'cancelled']);
        $this->assertDatabaseHas('portal_events', ['action' => 'notifications.policy_saved', 'actor_id' => $manager->id]);
        $this->getJson($base.'/deliveries')->assertOk()->assertJsonPath('data.0.status', 'cancelled')->assertJsonMissingPath('data.0.recipient_id');
    }

    public function test_role_recipients_recheck_effective_scope_and_delivery_never_replays(): void
    {
        $portal = $this->business('Main Portal');
        $provider = $this->business('Sub-Portal');
        $organization = $this->business('Organization');
        DB::table('portal_installation')->where('id', 1)->update(['portal_id' => $portal, 'stage' => 'ready']);
        $manager = $this->customer($organization, $provider, 'AA9011', [BusinessNotifications::MANAGE]);
        $recipient = $this->customer($organization, $provider, 'AA9012', [BusinessNotifications::RECEIVE]);
        $role = (string) Str::uuid7();
        DB::table('organization_business_roles')->insert(['id' => $role, 'business_id' => $organization, 'name' => 'Notification team']);
        DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $recipient->id]);
        $event = 'role.assigned';
        $path = '/api/v1/entities/'.$organization.'/notifications/'.$event;
        $this->actingAs($manager)->putJson($path, ['enabled' => true, 'channel' => 'email', 'expected_version' => 0, 'user_ids' => [$recipient->id], 'role_ids' => [$role]])->assertOk();
        $id = (string) Str::uuid7();
        DB::transaction(fn () => BusinessNotifications::record($organization, $event, $id));
        $this->assertDatabaseCount('business_notification_deliveries', 1);
        DB::table('customer_business_scopes')->where(['user_id' => $recipient->id, 'business_id' => $organization])->delete();
        BusinessNotifications::deliverPending();
        $this->assertDatabaseHas('business_notification_deliveries', ['event_id' => $id, 'status' => 'cancelled']);
        DB::table('customer_business_scopes')->insert(['user_id' => $recipient->id, 'business_id' => $organization]);
        $second = (string) Str::uuid7();
        DB::transaction(fn () => BusinessNotifications::record($organization, $event, $second));
        config(['mail.default' => 'log']); // Unapproved delivery transport must fail safely without replay.
        BusinessNotifications::deliverPending();
        BusinessNotifications::deliverPending();
        $this->assertDatabaseHas('business_notification_deliveries', ['event_id' => $second, 'status' => 'failed']);
        $this->assertDatabaseCount('business_notification_deliveries', 2);
        $transport = new ArrayTransport;
        Mail::extend('memory-test', static fn () => $transport);
        config(['mail.default' => 'memory-test', 'mail.mailers.memory-test.transport' => 'memory-test']);
        $third = (string) Str::uuid7();
        DB::transaction(fn () => BusinessNotifications::record($organization, $event, $third));
        BusinessNotifications::deliverPending();
        BusinessNotifications::deliverPending();
        $this->assertDatabaseHas('business_notification_deliveries', ['event_id' => $third, 'status' => 'sent']);
        $this->assertCount(1, $transport->messages());
        $body = $transport->messages()->last()->getOriginalMessage()->getTextBody();
        $this->assertStringNotContainsString('://', $body);
        $this->assertStringNotContainsString($recipient->code, $body);
    }

    public function test_every_registered_event_has_contextual_applicability_and_safe_email_delivery(): void
    {
        $businesses = [];
        foreach (['Main Portal', 'Sub-Portal', 'Organization', 'Distributor', 'Shop'] as $kind) {
            $businesses[$kind] = $this->business($kind);
        }
        $portal = $businesses['Main Portal'];
        DB::table('portal_installation')->where('id', 1)->update(['portal_id' => $portal, 'stage' => 'ready']);
        $recipient = $this->customer($businesses['Organization'], $businesses['Sub-Portal'], 'AA9061', [BusinessNotifications::RECEIVE]);
        $manager = $this->customer($businesses['Organization'], $businesses['Sub-Portal'], 'AA9062', [BusinessNotifications::MANAGE]);
        $events = BusinessNotifications::EVENTS;
        $this->assertCount(21, $events);
        foreach ($events as $event => $label) {
            $available = [];
            foreach ($businesses as $kind => $business) {
                if (array_key_exists($event, BusinessNotifications::eventsFor($business))) {
                    $available[] = $kind;
                }
            }
            $this->assertNotSame([], $available, 'No applicable entity for '.$event);
            $this->assertNotSame($event, $label);
        }

        $path = '/api/v1/entities/'.$businesses['Organization'].'/notifications/account.recovery_started';
        $this->actingAs($manager)->putJson($path, ['enabled' => true, 'channel' => 'email', 'expected_version' => 0,
            'user_ids' => [$recipient->id], 'role_ids' => []])->assertOk();
        $eventId = (string) Str::uuid7();
        DB::transaction(fn () => BusinessNotifications::record($businesses['Organization'], 'account.recovery_started', $eventId));
        $this->assertDatabaseHas('business_notification_deliveries', ['business_id' => $businesses['Organization'], 'event' => 'account.recovery_started', 'recipient_id' => $recipient->id, 'status' => 'pending']);
        $transport = new ArrayTransport;
        Mail::extend('memory-test', static fn () => $transport);
        config(['mail.default' => 'memory-test', 'mail.mailers.memory-test.transport' => 'memory-test']);
        BusinessNotifications::deliverPending();
        $this->assertDatabaseHas('business_notification_deliveries', ['event_id' => $eventId, 'status' => 'sent']);
        $message = $transport->messages()->last()->getOriginalMessage();
        $this->assertSame($recipient->email, $message->getTo()[0]->getAddress());
        $this->assertStringNotContainsString('://', $message->getTextBody());
        $this->assertStringNotContainsString($recipient->id, $message->getTextBody());
        $this->assertStringNotContainsString($businesses['Organization'], $message->getTextBody());
        BusinessNotifications::deliverPending();
        $this->assertCount(1, $transport->messages());
    }

    public function test_configured_notification_changes_require_the_exact_independent_reviewer_and_current_version(): void
    {
        $portal = $this->business('Main Portal');
        $provider = $this->business('Sub-Portal');
        $organization = $this->business('Organization');
        $other = $this->business('Organization');
        DB::table('portal_installation')->where('id', 1)->update(['portal_id' => $portal, 'stage' => 'ready']);
        $operation = ApprovalPolicySources::NOTIFICATION_CHANGE;
        $manager = $this->customer($organization, $provider, 'AA9021', [BusinessNotifications::MANAGE, ApprovalPolicyChanges::MANAGE]);
        $reviewer = $this->customer($organization, $provider, 'AA9022', [ApprovalPolicyChanges::CONFIGURATION_REVIEW_PERMISSIONS[$operation]]);
        $recipient = $this->customer($organization, $provider, 'AA9023', [BusinessNotifications::RECEIVE]);
        $outsider = $this->customer($other, $provider, 'AA9024', [ApprovalPolicyChanges::CONFIGURATION_REVIEW_PERMISSIONS[$operation]]);
        $policyPath = '/api/v1/authorization/operation-policies/'.$organization.'/'.$operation;
        $this->actingAs($manager)->putJson($policyPath, ['expected_version' => 0, 'reason' => 'Independent configuration review',
            'expiry_minutes' => null, 'stages' => [['reviewers' => [$reviewer->id], 'required' => 1]]])->assertOk();
        $path = '/api/v1/entities/'.$organization.'/notifications/account.state_changed';
        $input = ['enabled' => true, 'channel' => 'email', 'expected_version' => 0, 'user_ids' => [$recipient->id], 'role_ids' => []];
        $id = $this->putJson($path, $input)->assertStatus(202)->assertJsonPath('status', 'pending')->json('id');
        $this->assertDatabaseMissing('business_notification_policies', ['business_id' => $organization, 'event' => 'account.state_changed']);
        $queue = '/api/v1/authorization/configuration-requests/'.$organization.'/'.$operation;
        $decision = $queue.'/'.$id.'/decision';
        $this->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($outsider)->getJson($queue)->assertForbidden();
        $this->actingAs($reviewer)->getJson($queue)->assertOk()->assertJsonPath('0.id', $id)->assertJsonPath('0.can_decide', true);
        $this->putJson($path, $input)->assertForbidden();
        $this->postJson($decision, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('business_notification_policies', ['business_id' => $organization, 'event' => 'account.state_changed', 'enabled' => true, 'version' => 1]);
        $this->postJson($decision, ['decision' => 'approve'])->assertConflict();
        $disable = [...$input, 'enabled' => false, 'expected_version' => 1, 'confirm_risk' => true];
        $pending = $this->actingAs($manager)->putJson($path, $disable)->assertStatus(202)->json('id');
        DB::table('business_notification_policies')->where(['business_id' => $organization, 'event' => 'account.state_changed'])->increment('version');
        $this->actingAs($reviewer)->postJson($queue.'/'.$pending.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseHas('business_notification_policies', ['business_id' => $organization, 'event' => 'account.state_changed', 'enabled' => true, 'version' => 2]);
    }

    public function test_authorization_audit_routes_committed_changes_to_exact_business_only(): void
    {
        $portal = $this->business('Main Portal');
        $provider = $this->business('Sub-Portal');
        $one = $this->business('Organization');
        $two = $this->business('Organization');
        DB::table('portal_installation')->where('id', 1)->update(['portal_id' => $portal, 'stage' => 'ready']);
        $manager = $this->customer($one, $provider, 'AA9031', [BusinessNotifications::MANAGE]);
        $recipient = $this->customer($one, $provider, 'AA9032', [BusinessNotifications::RECEIVE]);
        $this->actingAs($manager);
        $events = [
            'entity_role.edited' => 'role.changed',
            'entity_role.denied' => 'restriction.changed',
            'authorization_scope.changed' => 'scope.changed',
            'authorization.clearance_granted' => 'clearance.changed',
            'organization_user.access_changed' => 'access.changed',
        ];
        foreach ($events as $action => $event) {
            $this->putJson('/api/v1/entities/'.$one.'/notifications/'.$event, [
                'enabled' => true, 'channel' => 'email', 'expected_version' => 0,
                'user_ids' => [$recipient->id], 'role_ids' => [],
            ])->assertOk();
            $key = $action === 'authorization_scope.changed' ? 'anchor_id' : 'business_id';
            $subject = (string) Str::uuid7();
            DB::transaction(function () use ($action, $subject, $manager, $key, $one, $two): void {
                $audit = app(AuthorizationAudit::class);
                $audit->audit($action, $subject, $manager->id, [$key => $one]);
                $audit->audit($action, $subject, $manager->id, [$key => $two]);
            });
            $id = DB::table('portal_events')->where(['action' => $action, 'subject_id' => $subject])
                ->pluck('id')->all();
            $this->assertSame(1, DB::table('business_notification_deliveries')->whereIn('event_id', $id)->count());
            $this->assertDatabaseHas('business_notification_deliveries', ['business_id' => $one, 'event' => $event, 'recipient_id' => $recipient->id]);
        }
        DB::beginTransaction();
        try {
            app(AuthorizationAudit::class)->audit('authorization.clearance_revoked', (string) Str::uuid7(), $manager->id, ['business_id' => $one]);
            $this->assertDatabaseCount('business_notification_deliveries', count($events) + 1);
        } finally {
            DB::rollBack();
        }
        $this->assertDatabaseCount('business_notification_deliveries', count($events));
        $this->assertDatabaseMissing('business_notification_deliveries', ['business_id' => $two]);
    }

    public function test_committed_policy_and_settings_changes_route_only_to_exact_business(): void
    {
        $portal = $this->business('Main Portal');
        $provider = $this->business('Sub-Portal');
        $one = $this->business('Organization');
        $two = $this->business('Organization');
        DB::table('portal_installation')->where('id', 1)->update(['portal_id' => $portal, 'stage' => 'ready']);
        $manager = $this->customer($one, $provider, 'AA9041', [BusinessNotifications::MANAGE, ApprovalPolicyChanges::MANAGE]);
        $recipient = $this->customer($one, $provider, 'AA9042', [BusinessNotifications::RECEIVE]);
        $other = $this->customer($two, $provider, 'AA9043', [BusinessNotifications::MANAGE, BusinessNotifications::RECEIVE]);
        $base = '/api/v1/entities/'.$one.'/notifications/';
        $settings = ['enabled' => true, 'channel' => 'email', 'expected_version' => 0, 'user_ids' => [$recipient->id], 'role_ids' => []];
        $this->actingAs($manager)->putJson($base.'approval.policy_changed', $settings)->assertOk();
        $this->putJson($base.'notification.settings_changed', $settings)->assertOk();
        $this->assertDatabaseHas('business_notification_deliveries', ['business_id' => $one, 'event' => 'notification.settings_changed', 'recipient_id' => $recipient->id]);
        $this->putJson($base.'permission.catalogue_changed', $settings)->assertNotFound();
        $this->putJson('/api/v1/authorization/operation-policies/'.$one.'/assign', ['expected_version' => 0,
            'reason' => 'Configure assignment policy', 'expiry_minutes' => null, 'stages' => []])->assertOk();
        $this->assertDatabaseHas('business_notification_deliveries', ['business_id' => $one, 'event' => 'approval.policy_changed', 'recipient_id' => $recipient->id]);
        $this->actingAs($other)->putJson('/api/v1/entities/'.$two.'/notifications/approval.policy_changed', $settings)->assertUnprocessable();
        $this->assertDatabaseMissing('business_notification_deliveries', ['business_id' => $two]);
        $this->assertSame(1, DB::table('business_notification_deliveries')->where('event', 'approval.policy_changed')->count());
    }

    public function test_business_lifecycle_notifications_use_post_transition_effective_authority_and_do_not_replay(): void
    {
        $portal = $this->business('Main Portal');
        $provider = $this->business('Sub-Portal');
        $one = $this->business('Organization');
        $two = $this->business('Organization');
        DB::table('portal_installation')->where('id', 1)->update(['portal_id' => $portal, 'stage' => 'ready']);
        $manager = $this->customer($one, $provider, 'AA9051', [BusinessNotifications::MANAGE]);
        $recipient = $this->customer($one, $provider, 'AA9052', [BusinessNotifications::RECEIVE]);
        $admin = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $admin, 'code' => 'AA9053', 'email' => 'lifecycle-admin@example.test', 'password' => 'unused']);
        DB::table('portal_grants')->insert(['user_id' => $admin, 'business_id' => $portal, 'permission' => 'business_structure.lifecycle']);
        DB::table('entity_user_scopes')->insertOrIgnore(['user_id' => $admin, 'business_id' => $portal]);
        $this->actingAs($manager)->putJson('/api/v1/entities/'.$one.'/notifications/business.lifecycle_changed', [
            'enabled' => true, 'channel' => 'email', 'expected_version' => 0, 'user_ids' => [$recipient->id], 'role_ids' => [],
        ])->assertOk();
        $path = '/api/v1/businesses/'.$one.'/lifecycle';
        $suspend = ['state' => 'Suspended', 'expected_version' => 0, 'operation_id' => (string) Str::uuid7(), 'reason' => 'Authorized suspension'];
        $this->actingAs(User::findOrFail($admin))->postJson($path, $suspend)->assertOk();
        $this->assertDatabaseCount('business_notification_deliveries', 0);
        $restore = ['state' => 'Active', 'expected_version' => 1, 'operation_id' => (string) Str::uuid7(), 'reason' => 'Authorized restoration'];
        $this->postJson($path, $restore)->assertOk();
        $this->postJson($path, $restore)->assertOk();
        $this->assertDatabaseCount('business_notification_deliveries', 1);
        $this->assertDatabaseHas('business_notification_deliveries', ['business_id' => $one, 'event' => 'business.lifecycle_changed', 'recipient_id' => $recipient->id]);
        $this->assertDatabaseMissing('business_notification_deliveries', ['business_id' => $two]);
    }

    public function test_event_availability_matches_actual_producer_context(): void
    {
        $portal = BusinessNotifications::eventsFor($this->business('Main Portal'));
        $provider = BusinessNotifications::eventsFor($this->business('Sub-Portal'));
        $organization = BusinessNotifications::eventsFor($this->business('Organization'));
        $shop = BusinessNotifications::eventsFor($this->business('Shop'));
        $this->assertArrayHasKey('permission.catalogue_changed', $portal);
        $this->assertArrayHasKey('account.owner_recovered', $portal);
        $this->assertArrayNotHasKey('permission.catalogue_changed', $provider);
        $this->assertArrayHasKey('account.owner_changed', $provider);
        $this->assertArrayHasKey('business.lifecycle_changed', $organization);
        $this->assertArrayHasKey('business.provider_changed', $shop);
        $this->assertArrayNotHasKey('scope.changed', $shop);
        $this->assertArrayNotHasKey('account.owner_changed', $shop);
        $this->assertArrayNotHasKey('business.lifecycle_changed', $portal);
        $this->assertArrayNotHasKey('module.override_changed', $provider);
    }

    private function business(string $kind): string
    {
        $id = (string) Str::uuid7();
        DB::table('business_identities')->insert(['id' => $id, 'kind' => $kind, 'professional_name' => $kind]);

        return $id;
    }

    private function customer(string $business, string $provider, string $code, array $actions): User
    {
        $tenant = DB::table('customer_tenants')->where('organization_id', $business)->value('id');
        if ($tenant === null) {
            $tenant = (string) Str::uuid7();
            DB::table('customer_tenants')->insert(['id' => $tenant, 'organization_id' => $business, 'provider_id' => $provider]);
        }
        $user = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $user, 'code' => $code, 'email' => $code.'@example.test', 'password' => 'unused']);
        DB::table('customer_accounts')->insert(['user_id' => $user, 'tenant_id' => $tenant, 'state' => 'Active']);
        $binding = ['user_id' => $user, 'business_id' => $business];
        DB::table('customer_business_associations')->insert([...$binding, 'active' => true]);
        DB::table('customer_business_scopes')->insert($binding);
        foreach ($actions as $action) {
            DB::table('customer_permissions')->insert([...$binding, 'action' => $action]);
        }

        return User::findOrFail($user);
    }
}
