<?php

declare(strict_types=1);

namespace App\Accounts;

use App\Communication\ApprovedEmail;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class SetupDelivery
{
    public static function requireMailer(): void
    {
        abort_if(ApprovedEmail::deliveryMailer() === null, 503);
    }

    public static function send(string $scope, string $code, ?string $temporary, ?string $otp, bool $provider = false): bool
    {
        if (ApprovedEmail::deliveryMailer() === null) {
            return false;
        }

        $account = self::recipient($scope, $code, $provider);
        if ($account === null || ($temporary === null && $otp === null)
            || ! self::matches($temporary, $account->temporary_hash, $account->temporary_expires_at)
            || ! self::matches($otp, $account->otp_hash, $account->otp_expires_at)) {
            return false;
        }
        $body = ["Your CBM User Code is {$code}. Open the CBM Portal and select Set up account."];
        if ($temporary !== null) {
            $body[] = "Temporary password: {$temporary}";
        }
        if ($otp !== null) {
            $body[] = "One-time code: {$otp}";
        }

        return ApprovedEmail::send($account->email, 'CBM account setup', implode("\n", $body));
    }

    private static function recipient(string $scope, string $code, bool $provider): ?object
    {
        $accounts = $provider ? 'provider_accounts' : 'customer_accounts';
        $setups = $provider ? 'provider_user_setups' : 'organization_user_setups';
        $column = $provider ? 'provider_id' : 'tenant_id';
        $query = DB::table($accounts.' as account')
            ->join($setups.' as setup', 'setup.user_id', '=', 'account.user_id')
            ->join('users', 'users.id', '=', 'account.user_id')
            ->where('account.'.$column, $scope)->where('users.code', $code)
            ->where(fn (Builder $eligible) => AccountRecovery::eligibleSetup($eligible, $provider));

        return $query->first(['users.email', 'setup.temporary_hash', 'setup.temporary_expires_at', 'setup.otp_hash', 'setup.otp_expires_at']);
    }

    private static function matches(?string $proof, ?string $hash, ?string $expiresAt): bool
    {
        if ($proof === null) {
            return $hash === null && $expiresAt === null;
        }

        return $hash !== null && $expiresAt !== null && now()->lt($expiresAt) && Hash::check($proof, $hash);
    }
}
