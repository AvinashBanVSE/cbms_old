<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Accounts\AccountRecovery;
use App\Accounts\PasswordHistory;
use App\Authorization\AuthorizationBoundary;
use App\Validation\PermanentPassword;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final class OrganizationCredentialController
{
    public function verify(Request $request): JsonResponse
    {
        abort_if(Auth::check(), 409);
        $data = $request->validate([
            'code' => 'required|regex:/^[A-Z]{2}[0-9]{4}$/',
            'temporary_password' => 'nullable|string|size:32',
            'otp' => 'nullable|string|regex:/^[0-9]{6}$/',
        ]);

        $session = DB::transaction(function () use ($data): ?array {
            AuthorizationBoundary::lockAuthorityInputs();
            $setup = $this->pendingSetup(false)->join('users', 'users.id', '=', 'setup.user_id')
                ->where('users.code', $data['code'])->lockForUpdate()->first(['setup.*', DB::raw("'organization' as account_type")]);
            $provider = $setup === null;
            $portal = false;
            if ($provider) {
                $setup = $this->pendingSetup(true)->join('users', 'users.id', '=', 'setup.user_id')
                    ->where('users.code', $data['code'])->lockForUpdate()->first(['setup.*', DB::raw("'provider' as account_type")]);
            }
            if ($setup === null) {
                $setup = $this->pendingPortalSetup()->join('users', 'users.id', '=', 'setup.user_id')
                    ->where('users.code', $data['code'])->lockForUpdate()->first(['setup.*', DB::raw("'portal' as account_type")]);
                $portal = $setup !== null;
                $provider = false;
            }
            abort_if($setup === null, 422);
            $issued = DB::table($portal ? 'portal_user_setups' : ($provider ? 'provider_user_setups' : 'organization_user_setups'))->where('user_id', $setup->user_id);
            $blockedUntil = $setup->verification_blocked_until;
            abort_if($blockedUntil !== null && now()->lt($blockedUntil), 429);
            $temporaryValid = $setup->mode === 'otp'
                || $this->validProof($data['temporary_password'] ?? '', $setup->temporary_hash, $setup->temporary_expires_at);
            $otpValid = $setup->mode === 'temporary_password'
                || $this->validProof($data['otp'] ?? '', $setup->otp_hash, $setup->otp_expires_at);
            if (! $temporaryValid || ! $otpValid) {
                if ($setup->temporary_hash !== null || $setup->otp_hash !== null
                    || $setup->temporary_expires_at !== null || $setup->otp_expires_at !== null) {
                    $failures = $blockedUntil !== null ? 1 : (int) $setup->verification_failures + 1;
                    $issued->update([
                        'verification_failures' => $failures,
                        'verification_blocked_until' => $failures >= 3 ? now()->addHour() : null,
                    ]);
                }

                return null;
            }

            $token = Str::random(64);
            $issued->update([
                'temporary_hash' => null, 'temporary_expires_at' => null,
                'otp_hash' => null, 'otp_expires_at' => null, 'session_digest' => hash('sha256', $token),
                'session_started_at' => now(), 'session_expires_at' => now()->addMinutes(5), 'verification_failures' => 0,
                'verification_blocked_until' => null,
            ]);

            return ['user_id' => $setup->user_id, 'token' => $token, 'provider' => $provider, 'portal' => $portal];
        }, attempts: 3);
        abort_if($session === null, 422);
        $request->session()->regenerate();
        $request->session()->put('organization_setup', $session);

        return response()->json(['stage' => 'set_password'])->header('Cache-Control', 'no-store');
    }

    public function complete(Request $request): JsonResponse
    {
        abort_if(Auth::check(), 409);
        $session = $request->session()->get('organization_setup');
        abort_unless(is_array($session), 403);
        $provider = ($session['provider'] ?? false) === true;
        $portal = ($session['portal'] ?? false) === true;
        $proof = $portal ? $this->pendingPortalSetup() : $this->pendingSetup($provider);
        $proof = $proof->where('setup.user_id', $session['user_id'])
            ->where('setup.session_digest', hash('sha256', $session['token']))
            ->where('setup.session_expires_at', '>', now());
        abort_unless($proof->exists(), 403);
        $input = $request->validate(['password' => [...PermanentPassword::rules(), 'confirmed']]);

        DB::transaction(function () use ($session, $input, $provider): void {
            AuthorizationBoundary::lockAuthorityInputs();
            $account = ($session['portal'] ?? false) ? $this->pendingPortalSetup()->where('setup.user_id', $session['user_id']) : $this->pendingSetup($provider)->where('setup.user_id', $session['user_id']);
            $account = $account->lockForUpdate()->first(['setup.user_id', 'setup.purpose', 'setup.prior_password_hash', 'account.state']);
            abort_if($account === null, 403);
            $setup = DB::table(($session['portal'] ?? false) ? 'portal_user_setups' : ($provider ? 'provider_user_setups' : 'organization_user_setups'))->where('user_id', $account->user_id)
                ->where('session_digest', hash('sha256', $session['token']))->where('session_expires_at', '>', now());
            abort_unless($setup->delete() === 1, 403);
            if ($account->prior_password_hash !== null) {
                PasswordHistory::retire($account->user_id, $account->prior_password_hash, $input['password']);
            }
            DB::table('users')->where('id', $account->user_id)->update(['password' => Hash::make($input['password'])]);
            if ($account->purpose === 'setup') {
                DB::table(($session['portal'] ?? false) ? 'portal_user_accounts' : ($provider ? 'provider_accounts' : 'customer_accounts'))->where('user_id', $account->user_id)->update(['state' => 'Active']);
            }
            DB::table('portal_events')->insert([
                'id' => Str::uuid7()->toString(),
                'action' => $account->purpose === 'recovery' ? 'account.password_recovery_completed' : (($session['portal'] ?? false) ? 'portal_user.activated' : ($provider ? 'provider_user.activated' : 'organization_user.activated')),
                'actor_id' => $account->user_id, 'subject_id' => $account->user_id, 'recorded_at' => now(),
                'details' => json_encode(['account_state_before' => $account->state,
                    'account_state_after' => $account->purpose === 'setup' ? 'Active' : $account->state, 'result' => 'success'], JSON_THROW_ON_ERROR),
            ]);
        }, attempts: 3);
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['stage' => 'ready'])->header('Cache-Control', 'no-store');
    }

    private function pendingSetup(bool $provider): Builder
    {
        $setups = $provider ? 'provider_user_setups' : 'organization_user_setups';
        $accounts = $provider ? 'provider_accounts' : 'customer_accounts';
        $query = DB::table($setups.' as setup')->join($accounts.' as account', 'account.user_id', '=', 'setup.user_id')
            ->where(fn (Builder $eligible) => AccountRecovery::eligibleSetup($eligible, $provider));

        return $query;
    }

    private function pendingPortalSetup(): Builder
    {
        return DB::table('portal_user_setups as setup')->join('portal_user_accounts as account', 'account.user_id', '=', 'setup.user_id')
            ->where('setup.purpose', 'setup')->where('account.state', 'Pending Verification');
    }

    private function validProof(string $secret, ?string $hash, ?string $expiry): bool
    {
        return $hash !== null && $expiry !== null && now()->lt($expiry) && Hash::check($secret, $hash);
    }
}
