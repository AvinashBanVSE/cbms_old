<?php

declare(strict_types=1);

namespace App\Accounts;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PortalUserAccount
{
    public static function binding(): Builder
    {
        return DB::table('portal_user_accounts');
    }

    public static function sessionAccount(string $user): ?object
    {
        return self::binding()->where('user_id', $user)->first(['state', 'session_version']);
    }

    public static function incrementSessionVersion(string $user): void
    {
        self::binding()->where('user_id', $user)->increment('session_version');
    }
}
