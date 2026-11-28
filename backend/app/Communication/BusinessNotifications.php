<?php

declare(strict_types=1);

namespace App\Communication;

use App\Approval\ApprovalPolicyChanges;
use App\Approval\ApprovalPolicySources;
use App\Authorization\AuthorizationBoundary;
use App\Authorization\EffectiveGrants;
use App\Authorization\EntityRoleAccess;
use App\Authorization\OrganizationBusinessRoles;
use App\Domain\BusinessLifecycle;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** Optional, exact-business event routing. Credential delivery never goes through this service. */
final class BusinessNotifications
{
    public const MANAGE = 'notifications.manage';

    public const RECEIVE = 'notifications.receive';

    // Only events with an implemented producer and a fixed, non-sensitive message are selectable.
    public const EVENTS = [
        'account.provisioned' => 'Account provisioned',
        'account.recovery_started' => 'Account recovery initiated',
        'role.assigned' => 'Role assigned',
        'role.revoked' => 'Role assignment removed',
        'role.changed' => 'Role definition changed',
        'restriction.changed' => 'Access restriction changed',
        'scope.changed' => 'Assigned scope changed',
        'clearance.changed' => 'Sensitive clearance changed',
        'account.state_changed' => 'Account state changed',
        'access.changed' => 'Direct access changed',
        'access.delegated' => 'Access delegated',
        'access.delegation_revoked' => 'Access delegation removed',
        'account.owner_changed' => 'Owner account designation changed',
        'account.owner_recovered' => 'Main Portal Owner recovery completed',
        'approval.policy_changed' => 'Approval policy changed',
        'permission.catalogue_changed' => 'Permission catalogue changed',
        'business.lifecycle_changed' => 'Business status changed',
        'business.provider_changed' => 'Service provider relationship changed',
        'module.availability_changed' => 'Module availability changed',
        'module.override_changed' => 'Business module override changed',
        'notification.settings_changed' => 'Notification settings changed',
    ];

    public static function eventsFor(string $business): array
    {
        $kind = DB::table('business_identities')->where('id', $business)->value('kind');
        abort_unless(in_array($kind, ['Main Portal', 'Sub-Portal', ...AuthorizationBoundary::CUSTOMER_KINDS], true), 404);
        $events = self::EVENTS;
        if ($kind === 'Main Portal') {
            unset($events['account.provisioned']);
        }
        if (! in_array($kind, ['Sub-Portal', 'Organization'], true)) {
            unset($events['account.recovery_started']);
        }

        if (! in_array($kind, ['Sub-Portal', 'Organization'], true)) {
            unset($events['account.state_changed']);
        }
        if (! in_array($kind, ['Distributor', 'Shop'], true)) {
            unset($events['access.delegated'], $events['access.delegation_revoked']);
        }
        if (! in_array($kind, ['Organization', 'Distributor', 'Shop'], true)) {
            unset($events['access.changed']);
        }

        if (! in_array($kind, ['Sub-Portal', 'Organization'], true)) {
            unset($events['account.owner_changed']);
        }
        if ($kind !== 'Main Portal') {
            unset($events['account.owner_recovered'], $events['permission.catalogue_changed'], $events['module.availability_changed']);
        }
        if (! in_array($kind, BusinessLifecycle::KINDS, true)) {
            unset($events['business.lifecycle_changed'], $events['module.override_changed']);
        }
        if (! in_array($kind, ['Main Portal', 'Sub-Portal', 'Organization'], true)) {
            unset($events['scope.changed']);
        }

        return $events;
    }

    public static function manageable(string $actor): Builder
    {
        $local = EffectiveGrants::for($actor, null)->where('grant.action', self::MANAGE)->select('grant.business_id');
        $parent = AuthorizationBoundary::structuralAuthority($actor, self::MANAGE, [EntityRoleAccess::MANAGE_CHILD_PERMISSIONS]);

        return DB::table('business_identities')->where(fn (Builder $query) => $query->whereIn('id', $local)->orWhereIn('id', $parent));
    }

    public static function requireManagement(string $actor, string $business): void
    {
        abort_unless(self::manageable($actor)->where('id', $business)->exists(), 403);
    }

    public static function recipients(string $business): Builder
    {
        return DB::table('users')->whereIn('id', EffectiveGrants::forPrincipals(null, $business)->where('grant.action', self::RECEIVE)->select('grant.user_id'));
    }

    public static function roles(string $business): Builder
    {
        return DB::table('organization_business_roles')->where(['business_id' => $business, 'archived' => false]);
    }

    public static function policy(string $business, string $event): array
    {
        abort_unless(isset(self::eventsFor($business)[$event]), 404);
        $row = DB::table('business_notification_policies')->where(['business_id' => $business, 'event' => $event])->first();

        return ['event' => $event, 'enabled' => (bool) ($row?->enabled ?? false), 'channel' => 'email', 'version' => (int) ($row?->version ?? 0),
            'user_ids' => $row === null ? [] : json_decode($row->user_ids, true, flags: JSON_THROW_ON_ERROR),
            'role_ids' => $row === null ? [] : json_decode($row->role_ids, true, flags: JSON_THROW_ON_ERROR)];
    }

    public static function save(string $actor, string $business, string $event, array $input): array
    {
        return app(ApprovalPolicyChanges::class)->submitConfiguration($actor, $business, ApprovalPolicySources::NOTIFICATION_CHANGE, [...$input, 'event' => $event]);
    }

    /** Canonical settings validation; also used at approval execution, under the structural lock. */
    public static function plan(string $actor, string $business, array $input): array
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        $input = validator($input, ['event' => 'required|string|max:100', 'enabled' => 'required|boolean', 'channel' => 'required|in:email', 'expected_version' => 'required|integer|min:0',
            'user_ids' => 'present|array|list|max:100', 'user_ids.*' => 'required|uuid|distinct:ignore_case',
            'role_ids' => 'present|array|list|max:100', 'role_ids.*' => 'required|uuid|distinct:ignore_case', 'confirm_risk' => 'sometimes|boolean', 'reviewers' => 'missing', 'independent_reviewers' => 'missing'])->validate();
        AuthorizationBoundary::lockStructuralBusiness($business);
        self::requireManagement($actor, $business);
        $current = self::policy($business, $input['event']);
        abort_unless($current['version'] === (int) $input['expected_version'], 409, 'Reload the current notification settings.');
        $users = array_values($input['user_ids']);
        $roles = array_values($input['role_ids']);
        sort($users, SORT_STRING);
        sort($roles, SORT_STRING);
        // A disabled policy may retain stale selectors, but new selectors must still be authorized.
        $validateUsers = $input['enabled'] ? $users : array_values(array_diff($users, $current['user_ids']));
        $validateRoles = $input['enabled'] ? $roles : array_values(array_diff($roles, $current['role_ids']));
        abort_unless(self::recipients($business)->whereIn('id', $validateUsers)->count() === count($validateUsers)
            && self::roles($business)->whereIn('id', $validateRoles)->count() === count($validateRoles), 422, 'Select authorized recipients in this business.');
        abort_if($input['enabled'] && $users === [] && $roles === [], 422, 'Select at least one recipient or role.');
        abort_if($current['enabled'] && (! $input['enabled'] || array_diff($current['user_ids'], $users) !== [] || array_diff($current['role_ids'], $roles) !== [])
            && ! ($input['confirm_risk'] ?? false), 422, 'Confirm the risk of reducing notification coverage.');

        return ['before' => $current, 'input' => ['event' => $input['event'], 'enabled' => (bool) $input['enabled'], 'channel' => 'email',
            'expected_version' => (int) $input['expected_version'], 'user_ids' => $users, 'role_ids' => $roles, 'confirm_risk' => (bool) ($input['confirm_risk'] ?? false)]];
    }

    public static function apply(string $actor, array $plan, ?string $approval): array
    {
        app(ApprovalPolicyChanges::class)->requireConfigurationExecution($actor, ApprovalPolicySources::NOTIFICATION_CHANGE, $plan, $approval);
        $business = $plan['business_id'];
        $input = $plan['input'];
        $event = $input['event'];
        $current = self::policy($business, $event);
        DB::table('business_notification_policies')->upsert(['business_id' => $business, 'event' => $event, 'enabled' => $input['enabled'],
            'user_ids' => json_encode($input['user_ids'], JSON_THROW_ON_ERROR), 'role_ids' => json_encode($input['role_ids'], JSON_THROW_ON_ERROR), 'version' => $current['version'] + 1], ['business_id', 'event']);
        $eventId = (string) Str::uuid7();
        DB::table('portal_events')->insert(['id' => $eventId, 'actor_id' => $actor, 'subject_id' => $business, 'action' => 'notifications.policy_saved', 'recorded_at' => now(),
            'details' => json_encode(['business_id' => $business, 'event' => $event, 'before' => $current, 'after' => self::policy($business, $event),
                'risk_confirmed' => $input['confirm_risk'], 'approval_id' => $approval], JSON_THROW_ON_ERROR)]);
        self::record($business, 'notification.settings_changed', $eventId);

        return self::policy($business, $event);
    }

    /** Only minimal approved configuration data, never event payloads or addresses. */
    public static function reviewSummary(string $business, array $input): array
    {
        return ['Notification' => self::EVENTS[$input['event']] ?? 'Unknown event', 'Enabled' => $input['enabled'] ? 'Yes' : 'No',
            'Channel' => 'Email', 'Users' => self::recipients($business)->whereIn('id', $input['user_ids'])->orderBy('code')->pluck('code')->all(),
            'Roles' => self::roles($business)->whereIn('id', $input['role_ids'])->orderBy('name')->pluck('name')->all(),
            'Expected version' => $input['expected_version'], 'Risk confirmed' => $input['confirm_risk'] ? 'Yes' : 'No'];
    }

    private static function selected(string $business, array $policy): Builder
    {
        return self::recipients($business)->where(function (Builder $query) use ($business, $policy): void {
            $query->whereIn('id', $policy['user_ids'])->orWhereIn('id', OrganizationBusinessRoles::assignedRoles(null)
                ->where('role.business_id', $business)->whereIn('role.id', $policy['role_ids'])->select('assignment.user_id'));
        });
    }

    /** Freeze only recipients and policy version in the authoritative domain transaction. No event details or secrets. */
    public static function record(string $business, string $event, string $eventId): void
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        $policy = self::policy($business, $event);
        if (! $policy['enabled']) {
            return;
        }
        foreach (self::selected($business, $policy)->orderBy('id')->pluck('id') as $recipient) {
            DB::table('business_notification_deliveries')->insertOrIgnore(['id' => (string) Str::uuid7(), 'business_id' => $business,
                'event' => $event, 'event_id' => $eventId, 'recipient_id' => $recipient, 'policy_version' => $policy['version'], 'status' => 'pending', 'created_at' => now()]);
        }
    }

    /** Claim before sending. Never automatically replay an ambiguous external send after worker failure. */
    public static function deliverPending(): void
    {
        foreach (DB::table('business_notification_deliveries')->where('status', 'pending')->orderBy('created_at')->orderBy('id')->limit(100)->pluck('id') as $id) {
            $item = DB::transaction(function () use ($id): ?object {
                $row = DB::table('business_notification_deliveries')->where(['id' => $id, 'status' => 'pending'])->lockForUpdate()->first();
                if ($row === null) {
                    return null;
                }
                // A removed producer or unsupported kind must cancel, not permanently block the queue.
                $policy = isset(self::eventsFor($row->business_id)[$row->event]) ? self::policy($row->business_id, $row->event) : null;
                $email = $policy !== null && $policy['enabled'] && $policy['version'] === (int) $row->policy_version
                    ? self::selected($row->business_id, $policy)->where('id', $row->recipient_id)->value('email') : null;
                if ($email === null) {
                    DB::table('business_notification_deliveries')->where('id', $id)->update(['status' => 'cancelled', 'completed_at' => now()]);

                    return null;
                }
                DB::table('business_notification_deliveries')->where('id', $id)->update(['status' => 'sending']);
                $row->email = $email;

                return $row;
            });
            if ($item === null) {
                continue;
            }
            $status = 'failed';
            try {
                // Fixed generic text, no target identity, links, credentials or untrusted content.
                // Routing through the dispatcher keeps the no-URL/link ban centrally enforced.
                $sent = MessageDispatcher::dispatch(new OutboundMessage(
                    OutboundMessage::CHANNEL_EMAIL,
                    OutboundMessage::PURPOSE_NOTIFICATION,
                    [OutboundMessage::CHANNEL_EMAIL => $item->email],
                    'CBM business notification',
                    self::EVENTS[$item->event].'. Open the CBM Portal to review information available to your account.',
                ));
                $status = $sent ? 'sent' : 'failed';
            } catch (Throwable) {
                // No transport exception text (may contain recipient or transport secrets).
            }
            DB::table('business_notification_deliveries')->where(['id' => $id, 'status' => 'sending'])->update(['status' => $status, 'completed_at' => now()]);
        }
    }
}
