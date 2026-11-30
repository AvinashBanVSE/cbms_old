<?php

declare(strict_types=1);

namespace App\Authorization;

use App\Accounts\PortalOwnerAccount;
use Illuminate\Support\Facades\DB;

/** Entity authority version for approval invalidation and diagnostic evidence; not a decision cache. */
final class AuthorizationVersion
{
    /** Non-secret account binding and lifecycle/session epochs for frozen authority-impact evidence. */
    public static function accountEpochs(array $users): array
    {
        $owners = PortalOwnerAccount::binding()->whereIn('owner_user_id', $users)->pluck('owner_user_id');

        return [
            DB::table('customer_accounts')->whereIn('user_id', $users)->orderBy('user_id')
                ->get(['user_id', 'tenant_id', 'state', 'session_version'])->all(),
            DB::table('provider_accounts')->whereIn('user_id', $users)->orderBy('user_id')
                ->get(['user_id', 'provider_id', 'state', 'session_version'])->all(),
            DB::table('portal_user_accounts')->whereIn('user_id', $users)->orderBy('user_id')
                ->get(['user_id', 'portal_id', 'state', 'session_version'])->all(),
            $owners->map(fn (string $owner): array => ['user_id' => $owner, 'account' => PortalOwnerAccount::sessionAccount($owner)])->all(),
        ];
    }

    /** Freeze the target and its structural parent, including lifecycle changes that return to Active. */
    public static function businessEpochs(array $businesses): array
    {
        return DB::table('business_identities as entity')
            ->leftJoin('entity_authorization_versions as authority', 'authority.business_id', '=', 'entity.id')
            ->leftJoin('business_identities as parent', 'parent.id', '=', 'entity.parent_id')
            ->leftJoin('entity_authorization_versions as parent_authority', 'parent_authority.business_id', '=', 'parent.id')
            ->whereIn('entity.id', $businesses)->orderBy('entity.id')
            ->get([
                'entity.id', 'entity.parent_id', 'entity.operational_state', 'entity.lifecycle_version',
                'authority.version', 'parent_authority.version as parent_authorization_version', 'parent.operational_state as parent_state', 'parent.lifecycle_version as parent_lifecycle_version',
            ])->all();
    }

    public static function bump(string $business): void
    {
        DB::table('entity_authorization_versions')->insertOrIgnore(['business_id' => $business, 'version' => 0]);
        DB::table('entity_authorization_versions')->where('business_id', $business)->increment('version');
    }
}
