<?php

declare(strict_types=1);

namespace App\Authorization;

use App\Accounts\PortalOwnerRecovery;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class MainPortalAccess
{
    public const ADMINISTRATION_PERMISSION = 'organization_users.manage';

    /** Shared effective principal query for the installed portal's administration action. */
    public function administrativePrincipals(): Builder
    {
        $portal = $this->portalId();

        return EffectiveGrants::forPrincipals(null, $portal)
            ->where('entity.kind', 'Main Portal')
            ->where('grant.action', self::ADMINISTRATION_PERMISSION)
            ->when($portal === null, fn (Builder $query) => $query->whereRaw('1 = 0'));
    }

    /** Existing administrative authority, not a recovery credential or a new grant. */
    public function hasAdministrativePath(?string $excludingUser = null): bool
    {
        return $this->administrativePrincipals()
            ->when($excludingUser !== null, fn (Builder $query) => $query->where('grant.user_id', '!=', $excludingUser))
            ->exists();
    }

    /** A console recovery path satisfies lockout protection, never an effective access check. */
    public function hasAdministrativeOrRecoveryPath(?string $excludingUser = null): bool
    {
        return $this->hasAdministrativePath($excludingUser)
            || app(PortalOwnerRecovery::class)->hasRecoverableAdministrativePath();
    }

    public function requireAdministrativePath(?string $excludingUser = null): void
    {
        abort_unless($this->hasAdministrativeOrRecoveryPath($excludingUser), 409, 'Preserve an independently viable Main Portal administrative or recovery path.');
    }

    public function requirePermission(string $permission): void
    {
        abort_unless(Auth::check(), 401);

        abort_unless($this->allows((string) Auth::id(), $permission), 403);
    }

    /**
     * Delegates the action-level decision to the central evaluator, so Main Portal authority is a
     * presentation of one authoritative policy rather than an independent check. The evaluator
     * resolves every grant source through `EffectiveGrants` (including the portal grant bound here)
     * and fails closed on eligibility and prohibitions.
     */
    public function allows(string $user, string $permission): bool
    {
        $portal = $this->portalId();
        if ($portal === null) {
            return false;
        }

        $decision = app(AuthorizationEvaluator::class)->decide($user, $portal);

        return $decision->kind === 'Main Portal' && $decision->allows($permission);
    }

    /**
     * Discovery/query list of this user's Main Portal grants: entity role grants
     * plus direct `portal_grants`, bound to the installed portal, the active Main Portal catalogue,
     * and overlaid with explicit prohibitions. It is the presentation counterpart of the action-level
     * decision above and reuses the one deny predicate, so a restriction cannot be honoured by the
     * decision but dropped from the list. Menu visibility is only a presentation of effective access.
     */
    public function grantsFor(string $user): Builder
    {
        $portal = EffectiveGrants::for($user, null)->where('entity.kind', 'Main Portal')
            ->select('grant.business_id', 'grant.action as permission');

        return DB::query()->fromSub($portal, 'portal_grant')->select('portal_grant.business_id', 'portal_grant.permission');
    }

    /** The installed Main Portal business id, or null when installation is not ready. */
    private function portalId(): ?string
    {
        return DB::table('portal_installation')->where('id', 1)->where('stage', 'ready')->value('portal_id');
    }
}
