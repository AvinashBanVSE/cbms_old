<?php

declare(strict_types=1);

namespace App\Authorization;

use App\Communication\BusinessNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Shared authorization event and transactional optional-notification writer. */
final class AuthorizationAudit
{
    public function audit(string $action, string $subject, ?string $actor, array $details): void
    {
        $eventId = Str::uuid7()->toString();
        DB::table('portal_events')->insert([
            'id' => $eventId, 'action' => $action, 'actor_id' => $actor,
            'subject_id' => $subject, 'recorded_at' => now(), 'details' => json_encode($details, JSON_THROW_ON_ERROR),
        ]);
        $notification = match ($action) {
            'provider_user.provisioned', 'organization_user.provisioned' => 'account.provisioned',
            'provider_user.state_changed', 'organization_user.state_changed' => 'account.state_changed',
            'entity_role.assigned' => 'role.assigned',
            'entity_role.revoked' => 'role.revoked',
            'entity_role.saved', 'entity_role.edited' => 'role.changed',
            'entity_role.denied', 'authorization.restriction_changed', 'authorization.deny_exception_removed', 'authorization.deny_expired' => 'restriction.changed',
            'authorization_scope.changed' => 'scope.changed',
            'authorization.clearance_granted', 'authorization.clearance_revoked' => 'clearance.changed',
            'organization_access.delegated' => 'access.delegated',
            'organization_user.access_changed' => 'access.changed',
            'organization_access.delegation_revoked' => 'access.delegation_revoked',
            'account.owner_binding_changed' => 'account.owner_changed',
            'portal_owner.recovered' => 'account.owner_recovered',
            'approval_policy.governing_source_changed', 'organization_role.approval_policy_changed',
            'business.closure_policy_changed' => 'approval.policy_changed',
            'authorization.catalogue_changed' => 'permission.catalogue_changed',
            default => null,
        };
        if ($notification !== null) {
            $business = $action === 'authorization_scope.changed' ? ($details['anchor_id'] ?? null) : ($details['business_id'] ?? null);
            if ($business !== null) {
                BusinessNotifications::record($business, $notification, $eventId);
            }
        }
    }
}
