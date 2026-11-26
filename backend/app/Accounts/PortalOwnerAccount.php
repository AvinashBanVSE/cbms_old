<?php

declare(strict_types=1);

namespace App\Accounts;

use App\Authorization\AuthorizationBoundary;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Installation-bound account identity and state; independent of positive grants and audit history. */
final class PortalOwnerAccount
{
    public static function binding(): Builder
    {
        return DB::table('portal_installation')->where('id', 1)->whereNotNull('owner_user_id');
    }

    /** Same persisted state for login/session and the relational authorization boundary. */
    public static function sessionAccount(string $user): ?object
    {
        $installation = self::binding()->where('owner_user_id', $user)->first(['stage', 'owner_account_state', 'owner_session_version']);
        if ($installation === null) {
            return null;
        }
        if ($installation->stage !== 'ready' || ! AuthorizationBoundary::hasUnambiguousAccount($user)) {
            return (object) ['state' => 'Suspended', 'session_version' => -1];
        }

        return (object) ['state' => $installation->owner_account_state, 'session_version' => (int) $installation->owner_session_version];
    }

    public static function suspendedPrincipal(Builder $query, string $principal): Builder
    {
        return $query->selectRaw('1')->from('portal_installation as owner_installation')
            ->where('owner_installation.id', 1)->whereColumn('owner_installation.owner_user_id', $principal)
            ->where(function (Builder $invalid): void {
                $invalid->where('owner_installation.stage', '!=', 'ready')
                    ->orWhere('owner_installation.owner_account_state', '!=', 'Active');
            });
    }
}
