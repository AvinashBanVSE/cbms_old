<?php

declare(strict_types=1);

namespace App\Authorization;

use App\Approval\ApprovalPolicySources;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class EntityRoleAccess
{
    public const MANAGE_CHILD_PERMISSIONS = 'entity_roles.manage_child_permissions';

    public const MANAGE_DIRECT_PERMISSIONS = 'entity_roles.manage_direct_permissions';

    public const ROLE_REVIEW_PERMISSIONS = [
        ApprovalPolicySources::ASSIGN => 'entity_roles.review_assignment',
        ApprovalPolicySources::REVOKE => 'entity_roles.review_revocation',
        ApprovalPolicySources::EDIT => 'entity_roles.review_edit',
    ];

    public const SCOPE_REVIEW_PERMISSION = 'authorization_scope.approve';

    public const CLEARANCE_REVIEW_PERMISSIONS = [
        ApprovalPolicySources::USER_CLEARANCE => 'data_clearance.review_user',
        ApprovalPolicySources::ROLE_CLEARANCE => 'data_clearance.review_role',
    ];

    /** Scope review uses the existing governing portal or exact anchor authority. */
    public function scopeReviewAuthority(string $user, string $anchor): bool
    {
        return app(MainPortalAccess::class)->allows($user, self::SCOPE_REVIEW_PERMISSION)
            || $this->allows($user, $anchor, self::SCOPE_REVIEW_PERMISSION);
    }

    /** Clearance requires exact-entity authority; no global administrative shortcut. */
    public function clearanceReviewAuthority(string $user, string $business, string $operation): bool
    {
        $permission = self::CLEARANCE_REVIEW_PERMISSIONS[$operation] ?? null;

        return $permission !== null && $this->allows($user, $business, $permission);
    }

    public const RESTRICTION_REVIEW_PERMISSIONS = [
        ApprovalPolicySources::DENY_REMOVE => 'authorization_restrictions.review_removal',
        ApprovalPolicySources::DENY_EXPIRY => 'authorization_restrictions.review_expiry',
        ApprovalPolicySources::DENY_EXCEPTION => 'authorization_restrictions.review_exception',
    ];

    public function restrictionReviewAuthority(string $user, string $business, string $operation): bool
    {
        $permission = self::RESTRICTION_REVIEW_PERMISSIONS[$operation] ?? null;

        return $permission !== null && (app(MainPortalAccess::class)->allows($user, $permission)
            || $this->allows($user, $business, $permission)
            || $this->parentReviewAuthority($user, $permission)->where('entity.id', $business)->exists());
    }

    /** A reviewer needs the exact operation and the applicable grant ceiling, not management authority. */
    public function canReviewRestriction(string $user, string $business, string $operation, string $action): bool
    {
        if (! $this->restrictionReviewAuthority($user, $business, $operation)) {
            return false;
        }
        $kind = DB::table('business_identities')->where('id', $business)->value('kind');
        if (! is_string($kind) || ! in_array($action, PermissionCatalogue::actions($kind), true)) {
            return false;
        }

        return app(MainPortalAccess::class)->allows($user, self::RESTRICTION_REVIEW_PERMISSIONS[$operation])
            || $this->parentReviewAuthority($user, self::RESTRICTION_REVIEW_PERMISSIONS[$operation])->where('entity.id', $business)->exists()
            || $this->withinGrantLimits($user, $business, [$action], assignable: false);
    }

    /** Lifting a restriction restores retained authority; it is not a new permission assignment. */
    public function canRestoreRestrictedAction(string $user, string $business, string $action): bool
    {
        return $this->canRevokeRole($user, $business, [$action]);
    }

    /** Review authority is independent of execution authority, in the portal and each entity. */
    public function roleReviewAuthority(string $user, string $business, string $operation): bool
    {
        $permission = self::ROLE_REVIEW_PERMISSIONS[$operation] ?? null;

        return $permission !== null && (app(MainPortalAccess::class)->allows($user, $permission)
            || $this->allows($user, $business, $permission)
            || $this->parentReviewAuthority($user, $permission)->where('entity.id', $business)->exists());
    }

    public function parentReviewAuthority(string $user, string $permission): Builder
    {
        return AuthorizationBoundary::structuralAuthority($user, $permission);
    }

    /** Current review permission plus the applicable action ceiling, not role management. */
    public function canReviewRole(string $user, string $business, string $operation, array $additions, array $existing): bool
    {
        if (! $this->roleReviewAuthority($user, $business, $operation)) {
            return false;
        }
        $kind = DB::table('business_identities')->where('id', $business)->value('kind');
        if (! is_string($kind) || array_diff($additions, PermissionCatalogue::actions($kind, assignable: true)) !== []
            || array_diff($existing, PermissionCatalogue::actions($kind)) !== []) {
            return false;
        }

        // A dedicated Main Portal reviewer has governing review jurisdiction, not execution rights.
        return app(MainPortalAccess::class)->allows($user, self::ROLE_REVIEW_PERMISSIONS[$operation])
            || $this->parentReviewAuthority($user, self::ROLE_REVIEW_PERMISSIONS[$operation])->where('entity.id', $business)->exists()
            || ($this->withinGrantLimits($user, $business, $additions, true)
                && $this->withinGrantLimits($user, $business, $existing, false));
    }

    /** Explicit Organization authority over scoped structural children, not an ordinary action grant. */
    public function parentManagedChildren(string $user): Builder
    {
        return AuthorizationBoundary::structuralAuthority($user, 'entity_roles.manage', [self::MANAGE_CHILD_PERMISSIONS]);
    }

    public function parentManages(string $user, string $business): bool
    {
        return Str::isUuid($user) && Str::isUuid($business)
            && $this->parentManagedChildren($user)->where('entity.id', $business)->exists();
    }

    /** Only the existing governing portal path or explicitly authorized structural parent sets grant ceilings. */
    public function canSetGrantLimits(string $user, string $business): bool
    {
        return $this->portal($user) || $this->parentManages($user, $business);
    }

    /**
     * The carve-out predicate for one deny: an exception waives the deny ONLY inside its
     * authorized context. Only record-scoped exceptions are granted (finding 5.5): one applies
     * only when the caller is enforcing that exact target record. A caller with no target passes
     * null, which record scope deliberately does NOT satisfy — a waiver for Record A must never
     * unblock Record B or the action at large. A pre-existing selector-scoped exception is NOT
     * honoured here: its set could not be resolved, so honouring it would be an unapproved
     * whole-action waiver. Keeping this in one place is what stops the exception scope being
     * reinterpreted differently by each enforcement path.
     *
     * $denyRef is the SQL reference of the deny row's id in the enclosing query — "restriction.id"
     * inside `EffectiveGrants::forPrincipals`, the one deny predicate every enforcement path now
     * shares.
     */
    public static function carvesOut(string $denyRef, ?string $target): \Closure
    {
        return function (Builder $exception) use ($denyRef, $target): void {
            $exception->selectRaw('1')->from('entity_deny_exceptions as carve_out');
            // A missing/invalid target must never match a malformed record-scoped row with NULL.
            if ($target === null || ! Str::isUuid($target)) {
                $exception->whereRaw('1 = 0');

                return;
            }
            $exception
                ->whereColumn('carve_out.deny_id', $denyRef)
                ->whereColumn('carve_out.business_id', 'restriction.business_id')
                ->whereColumn('carve_out.user_id', 'restriction.user_id')
                ->whereColumn('carve_out.action', 'restriction.action')
                ->where('carve_out.active', true)
                ->where(function (Builder $scope) use ($target): void {
                    $scope->where(fn (Builder $record) => $record->where('carve_out.scope', DenyExceptions::RECORD)
                        ->whereNull('carve_out.selector')->where('carve_out.target_id', $target))
                        ->orWhere(fn (Builder $selected) => $selected->where('carve_out.scope', DenyExceptions::SELECTOR)
                            ->where('carve_out.selector', 'selected')->whereNull('carve_out.target_id')
                            ->whereExists(fn (Builder $member) => $member->selectRaw('1')->from('entity_deny_exception_targets as selected_target')
                                ->whereColumn('selected_target.exception_id', 'carve_out.id')->where('selected_target.target_id', $target)));
                })
                ->where(function (Builder $expiry): void {
                    $expiry->whereNull('carve_out.expires_at')->orWhere('carve_out.expires_at', '>', now());
                });
        };
    }

    /** The exact independent eligibility predicate used by the effective grant query. */
    public function eligible(string $user, string $business): bool
    {
        return AuthorizationBoundary::allows($user, $business);
    }

    /**
     * Action-level check, delegated to the central evaluator so it is the single authoritative
     * decision point. $target is the record being enforced when the caller knows it; a record-scoped
     * deny exception then applies only to that record. Without a target, a record-scoped exception
     * stays inert so it cannot unblock the action for every record.
     */
    public function allows(string $user, string $business, string $action, ?string $target = null): bool
    {
        return app(AuthorizationEvaluator::class)->decide($user, $business)->allows($action, $target);
    }

    public function manages(string $user, string $business): bool
    {
        return $this->portal($user) || $this->allows($user, $business, 'entity_roles.manage')
            || $this->parentManages($user, $business);
    }

    /** Established Main Portal jurisdiction requires current effective authority, not a raw grant. */
    public function portal(string $user): bool
    {
        return app(MainPortalAccess::class)->allows($user, 'organization_users.manage');
    }

    public function canGrant(string $user, string $business, array $actions): bool
    {
        if (! Str::isUuid($business)) {
            return false;
        }
        $kind = DB::table('business_identities')->where('id', $business)->value('kind');
        if ($kind === null || array_diff($actions, PermissionCatalogue::actions($kind, assignable: true)) !== []) {
            return false;
        }
        if ($this->canSetGrantLimits($user, $business)) {
            return true;
        }
        if (! $this->eligible($user, $business)) {
            return false;
        }

        return $this->withinGrantLimits($user, $business, $actions, assignable: true);
    }

    /** Ordinary removal is limited to active applicable permissions, including retained nonassignable ones. */
    public function canRevokeRole(string $user, string $business, array $actions): bool
    {
        $kind = DB::table('business_identities')->where('id', $business)->value('kind');

        return $this->manages($user, $business) && is_string($kind)
            && array_diff($actions, PermissionCatalogue::actions($kind)) === []
            && ($this->canSetGrantLimits($user, $business) || $this->withinGrantLimits($user, $business, $actions, false));
    }

    /** Direct mapping administration is an explicit capability, not a side effect of role administration. */
    public function directManagementAuthority(string $user, string $business): ?string
    {
        if (! Str::isUuid($user) || ! Str::isUuid($business)) {
            return null;
        }
        if (AuthorizationBoundary::structuralAuthority($user, self::MANAGE_DIRECT_PERMISSIONS, [self::MANAGE_CHILD_PERMISSIONS])
            ->where('entity.id', $business)->exists()) {
            return 'parent';
        }

        return $this->allows($user, $business, self::MANAGE_DIRECT_PERMISSIONS) ? 'local' : null;
    }

    /** Only a scoped governing parent may act without a locally assigned grant ceiling. */
    public function canManageDirectActions(string $user, string $business, array $additions, array $removals): bool
    {
        $authority = $this->directManagementAuthority($user, $business);
        $kind = DB::table('business_identities')->where('id', $business)->value('kind');
        if ($authority === null || ! in_array($kind, ['Shop', 'Distributor'], true)
            || array_diff($additions, PermissionCatalogue::actions($kind, 'mapping', assignable: true)) !== []
            || array_diff($removals, PermissionCatalogue::actions($kind, 'mapping')) !== []) {
            return false;
        }
        if ($authority === 'parent') {
            return true;
        }

        return $this->withinGrantLimits($user, $business, $additions, assignable: true)
            && $this->withinGrantLimits($user, $business, $removals, assignable: false);
    }

    /** Grant ceilings are shared by role and direct-permission administration. */
    private function withinGrantLimits(string $user, string $business, array $actions, bool $assignable): bool
    {
        $limits = DB::table('organization_role_assignments as assignment')
            ->join('organization_business_roles as role', 'role.id', '=', 'assignment.role_id')
            ->join('entity_role_grant_limits as limits', 'limits.role_id', '=', 'role.id')
            ->join('permission_definitions as definition', 'definition.code', '=', 'limits.action')
            ->where(['assignment.user_id' => $user, 'role.business_id' => $business, 'role.archived' => false])
            ->where('definition.active', true)
            ->when($assignable, fn (Builder $query) => $query->where('definition.assignable', true))->pluck('limits.action')->all();

        return array_diff($actions, $limits) === [];
    }
}
