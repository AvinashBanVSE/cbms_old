<?php

declare(strict_types=1);

namespace App\Accounts;

use Illuminate\Support\Facades\DB;

final class ExpiredSetupProofs
{
    public static function purge(): int
    {
        $cutoff = now();
        $removed = 0;
        foreach (['organization_user_setups', 'provider_user_setups', 'portal_user_setups'] as $table) {
            foreach (['temporary_hash' => 'temporary_expires_at', 'otp_hash' => 'otp_expires_at', 'session_digest' => 'session_expires_at'] as $secret => $expiry) {
                // Match expiry in the UPDATE itself so a concurrent reissue is not erased.
                // Preserve issuance/expiry metadata, lockouts and pending recovery state.
                $removed += DB::table($table)->whereNotNull($secret)
                    ->whereNotNull($expiry)->where($expiry, '<=', $cutoff)
                    ->update([$secret => null]);
            }
        }

        return $removed;
    }
}
