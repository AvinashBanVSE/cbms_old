<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Accounts\SetupOtpPolicy;
use App\Authorization\AuthorizationBoundary;
use App\Communication\MessageDispatcher;
use App\Communication\OutboundMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final class MobileVerificationController
{
    private const SESSION_KEY = 'pending_mobile_verification';

    public function prepare(Request $request): JsonResponse
    {
        $user = $this->user();
        $data = $request->validate([
            'password' => 'required|string|max:72',
            'channel' => 'required|in:sms,whatsapp',
        ]);

        $issued = DB::transaction(function () use ($user, $data): array {
            AuthorizationBoundary::lockAuthorityInputs();
            $account = DB::table('users')->where('id', $user)->lockForUpdate()->first([
                'mobile_number', 'mobile_verified_at', 'password',
            ]);
            abort_if($account === null, 401);
            $this->requirePassword($data['password'], $account->password);
            abort_if($account->mobile_number === null, 422, 'Set a mobile number before verifying it.');
            abort_if($account->mobile_verified_at !== null, 409, 'The mobile number is already verified.');
            abort_unless(preg_match('/^[6-9][0-9]{9}$/D', $account->mobile_number) === 1, 422);

            $otp = sprintf('%06d', random_int(0, 999999));

            return [
                'user' => $user,
                'mobile' => $account->mobile_number,
                'channel' => $data['channel'],
                'otp_hash' => Hash::make($otp),
                'otp' => $otp,
                'expires_at' => now()->addMinutes(SetupOtpPolicy::minutes())->timestamp,
            ];
        }, attempts: 3);

        $handle = '+91'.$issued['mobile'];
        $message = new OutboundMessage(
            $issued['channel'],
            OutboundMessage::PURPOSE_MOBILE_VERIFICATION,
            [$issued['channel'] => $handle],
            'CBM mobile verification',
            "Your CBM mobile verification code is {$issued['otp']}. It expires soon.",
        );
        abort_unless(MessageDispatcher::dispatch($message), 503, 'The selected mobile channel is unavailable.');
        unset($issued['otp']);
        $request->session()->put(self::SESSION_KEY, $issued);

        return response()->json(['status' => 'sent'])->header('Cache-Control', 'no-store');
    }

    public function confirm(Request $request): JsonResponse
    {
        $user = $this->user();
        $data = $request->validate([
            'password' => 'required|string|max:72',
            'code' => 'required|regex:/^[0-9]{6}$/D',
        ]);
        $pending = $request->session()->get(self::SESSION_KEY);
        abort_unless(is_array($pending)
            && ($pending['user'] ?? null) === $user
            && is_int($pending['expires_at'] ?? null)
            && $pending['expires_at'] > now()->timestamp, 409);

        $result = DB::transaction(function () use ($user, $data, $pending): bool {
            AuthorizationBoundary::lockAuthorityInputs();
            $account = DB::table('users')->where('id', $user)->lockForUpdate()->first([
                'mobile_number', 'mobile_verified_at', 'password',
            ]);
            abort_if($account === null, 401);
            $this->requirePassword($data['password'], $account->password);
            abort_unless($account->mobile_number === ($pending['mobile'] ?? null), 409, 'The mobile number changed; request a new code.');
            abort_if($account->mobile_verified_at !== null, 409, 'The mobile number is already verified.');
            abort_unless(Hash::check($data['code'], (string) ($pending['otp_hash'] ?? '')), 422, 'Enter the current verification code.');

            DB::table('users')->where('id', $user)->update(['mobile_verified_at' => now()]);
            DB::table('portal_events')->insert([
                'id' => Str::uuid7()->toString(),
                'actor_id' => $user,
                'subject_id' => $user,
                'action' => 'account.mobile_verified',
                'recorded_at' => now(),
                'details' => json_encode(['channel' => $pending['channel'] ?? null], JSON_THROW_ON_ERROR),
            ]);

            return true;
        }, attempts: 3);

        abort_unless($result, 422);
        $request->session()->forget(self::SESSION_KEY);
        $request->session()->regenerate();

        return response()->json(['status' => 'verified'])->header('Cache-Control', 'no-store');
    }

    private function user(): string
    {
        $user = Auth::id();
        abort_if($user === null, 401);

        return (string) $user;
    }

    private function requirePassword(string $password, string $hash): void
    {
        abort_unless(strlen($password) <= 72 && ! str_contains($password, "\0") && Hash::check($password, $hash), 403);
    }
}
