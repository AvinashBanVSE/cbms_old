<?php

declare(strict_types=1);

namespace App\Accounts;

use App\Communication\ApprovedEmail;
use App\Communication\MessageDispatcher;
use App\Communication\OutboundMessage;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class SetupDelivery
{
    public static function requireMailer(): void
    {
        abort_if(ApprovedEmail::deliveryMailer() === null, 503);
    }

    public static function send(string $scope, string $code, ?string $temporary, ?string $otp, bool $provider = false, bool $portal = false): bool
    {
        if (ApprovedEmail::deliveryMailer() === null) {
            return false;
        }

        $account = self::recipient($scope, $code, $provider, $portal);
        if ($account === null || ($temporary === null && $otp === null)
            || ! self::matches($temporary, $account->temporary_hash, $account->temporary_expires_at)
            || ! self::matches($otp, $account->otp_hash, $account->otp_expires_at)) {
            return false;
        }

        // A Temporary Password is email-only (Master Decisions 3.15.4), so any delivery
        // that carries one — including the "both" mode — must stay on the email channel.
        if ($temporary !== null) {
            $body = ["Your CBM User Code is {$code}. Open the CBM Portal and select Set up account.", "Temporary password: {$temporary}"];
            if ($otp !== null) {
                $body[] = "One-time code: {$otp}";
            }

            return ApprovedEmail::send($account->email, 'CBM account setup', implode("\n", $body));
        }

        // OTP-only: deliver through any enabled+verified channel the account can receive.
        $handles = self::handles($account);
        $channel = MessageDispatcher::resolveChannel(OutboundMessage::PURPOSE_OTP, $handles);
        if ($channel === null) {
            return false;
        }

        return MessageDispatcher::dispatch(new OutboundMessage(
            $channel,
            OutboundMessage::PURPOSE_OTP,
            $handles,
            'CBM account setup',
            "Your CBM User Code is {$code}. Open the CBM Portal and select Set up account.\nOne-time code: {$otp}",
        ));
    }

    /** Recipient handles keyed by channel; only present, well-formed and verified values are offered. */
    private static function handles(object $account): array
    {
        $handles = [];
        if (is_string($account->email ?? null) && $account->email !== '') {
            $handles[OutboundMessage::CHANNEL_EMAIL] = $account->email;
        }
        $mobile = $account->mobile_number ?? null;
        // A well-formed Indian 10-digit number (and its E.164 normalization) is contact
        // data, NOT verified ownership (Master Decisions 320, 342, 3398). SMS/WhatsApp are
        // only eligible when the account carries an authoritative verified-mobile instant.
        // Fail closed: no verification state, no channel eligibility.
        if (is_string($mobile) && preg_match('/^\d{10}$/', $mobile) === 1
            && $account->mobile_verified_at !== null) {
            $e164 = '+91'.$mobile;
            $handles[OutboundMessage::CHANNEL_SMS] = $e164;
            $handles[OutboundMessage::CHANNEL_WHATSAPP] = $e164;
        }

        return $handles;
    }

    private static function recipient(string $scope, string $code, bool $provider, bool $portal): ?object
    {
        $accounts = $portal ? 'portal_user_accounts' : ($provider ? 'provider_accounts' : 'customer_accounts');
        $setups = $portal ? 'portal_user_setups' : ($provider ? 'provider_user_setups' : 'organization_user_setups');
        $column = $portal ? 'portal_id' : ($provider ? 'provider_id' : 'tenant_id');
        $query = DB::table($accounts.' as account')
            ->join($setups.' as setup', 'setup.user_id', '=', 'account.user_id')
            ->join('users', 'users.id', '=', 'account.user_id')
            ->where('account.'.$column, $scope)->where('users.code', $code)
            ->where(function (Builder $eligible) use ($portal, $provider): void {
                if ($portal) {
                    $eligible->where('setup.purpose', 'setup')->where('account.state', 'Pending Verification');

                    return;
                }
                AccountRecovery::eligibleSetup($eligible, $provider);
            });

        return $query->first(['users.email', 'users.mobile_number', 'users.mobile_verified_at', 'setup.temporary_hash', 'setup.temporary_expires_at', 'setup.otp_hash', 'setup.otp_expires_at']);
    }

    private static function matches(?string $proof, ?string $hash, ?string $expiresAt): bool
    {
        if ($proof === null) {
            return $hash === null && $expiresAt === null;
        }

        return $hash !== null && $expiresAt !== null && now()->lt($expiresAt) && Hash::check($proof, $hash);
    }
}
