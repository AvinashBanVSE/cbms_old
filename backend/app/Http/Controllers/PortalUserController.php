<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Accounts\SetupDelivery;
use App\Accounts\UserCode;
use App\Authorization\AuthorizationBoundary;
use App\Authorization\MainPortalAccess;
use App\Authorization\PermissionCatalogue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class PortalUserController
{
    public function index(MainPortalAccess $access): JsonResponse
    {
        $access->requirePermission(MainPortalAccess::ADMINISTRATION_PERMISSION);
        $portal = DB::table('portal_installation')->where('id', 1)->where('stage', 'ready')->value('portal_id');
        abort_unless(is_string($portal), 409);

        $rows = DB::table('portal_user_accounts as account')
            ->join('users', 'users.id', '=', 'account.user_id')
            ->where('account.portal_id', $portal)
            ->orderBy('users.code')
            ->get(['users.id', 'users.code', 'users.email', 'account.state', 'account.session_version']);

        return response()->json(['data' => $rows, 'portal_id' => $portal, 'permissions' => PermissionCatalogue::mainPortal()])->header('Cache-Control', 'no-store');
    }

    public function resend(Request $request, string $code, MainPortalAccess $access): JsonResponse
    {
        $access->requirePermission(MainPortalAccess::ADMINISTRATION_PERMISSION);
        $input = $request->validate(['reason' => 'required|string|max:500']);
        $portal = DB::table('portal_installation')->where('id', 1)->where('stage', 'ready')->value('portal_id');
        abort_unless(is_string($portal), 409);
        $temporary = Str::random(32);
        $user = DB::transaction(function () use ($access, $portal, $code, $input, &$temporary): string {
            AuthorizationBoundary::lockAuthorityInputs();
            $access->requirePermission(MainPortalAccess::ADMINISTRATION_PERMISSION);
            $account = DB::table('portal_user_accounts as account')->join('users', 'users.id', '=', 'account.user_id')
                ->where(['account.portal_id' => $portal, 'users.code' => $code, 'account.state' => 'Pending Verification'])
                ->lockForUpdate()->first(['account.user_id']);
            abort_if($account === null, 404);
            $issued = DB::table('portal_user_setups')->where(['user_id' => $account->user_id, 'purpose' => 'setup'])->lockForUpdate()->first();
            abort_if($issued === null, 409);
            abort_if($issued->issue_count >= 4 || ($issued->last_issued_at !== null && now()->subMinute()->lt($issued->last_issued_at)), 429);
            DB::table('portal_user_setups')->where('user_id', $account->user_id)->update(['temporary_hash' => Hash::make($temporary), 'temporary_expires_at' => now()->addMinutes(60), 'issue_count' => (int) $issued->issue_count + 1, 'last_issued_at' => now(), 'session_digest' => null, 'session_expires_at' => null]);
            DB::table('portal_events')->insert(['id' => (string) Str::uuid7(), 'action' => 'portal_user.credentials_reissued', 'actor_id' => Auth::id(), 'subject_id' => $account->user_id, 'recorded_at' => now(), 'details' => json_encode(['portal_id' => $portal, 'reason' => $input['reason']], JSON_THROW_ON_ERROR)]);

            return $account->user_id;
        }, attempts: 3);
        $sent = SetupDelivery::send($portal, $code, $temporary, null, portal: true);

        return response()->json(['delivery' => $sent ? 'sent' : 'failed'])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, MainPortalAccess $access): JsonResponse
    {
        $access->requirePermission(MainPortalAccess::ADMINISTRATION_PERMISSION);
        $input = $request->validate([
            'email' => 'required|email|max:254',
            'permissions' => 'required|array|list|min:1',
            'permissions.*' => 'string|distinct',
            'reason' => 'required|string|max:500',
        ]);
        $portal = DB::table('portal_installation')->where('id', 1)->where('stage', 'ready')->value('portal_id');
        abort_unless(is_string($portal), 409);
        $allowed = array_keys(PermissionCatalogue::mainPortal());
        $permissions = array_values(array_unique($input['permissions']));
        if (array_diff($permissions, $allowed) !== []) {
            throw ValidationException::withMessages(['permissions' => 'Select permissions applicable to the Main Portal.']);
        }

        $email = Str::lower($input['email']);
        $temporary = null;
        $code = DB::transaction(function () use ($access, $portal, $email, $permissions, $input, &$temporary): string {
            AuthorizationBoundary::lockAuthorityInputs();
            $access->requirePermission(MainPortalAccess::ADMINISTRATION_PERMISSION);
            abort_if(DB::table('users')->whereRaw('LOWER(email) = ?', [$email])->exists(), 422, 'This email is unavailable.');
            $user = (string) Str::uuid7();
            $code = UserCode::allocate();
            DB::table('users')->insert(['id' => $user, 'code' => $code, 'email' => $email, 'password' => Hash::make(Str::random(64))]);
            DB::table('portal_user_accounts')->insert(['user_id' => $user, 'portal_id' => $portal, 'state' => 'Pending Verification']);
            $temporary = Str::random(32);
            DB::table('portal_user_setups')->insert([
                'user_id' => $user, 'mode' => 'temporary_password', 'temporary_hash' => Hash::make($temporary),
                'temporary_expires_at' => now()->addMinutes(60), 'issue_count' => 1, 'last_issued_at' => now(),
            ]);
            foreach ($permissions as $permission) {
                DB::table('portal_grants')->insert(['user_id' => $user, 'business_id' => $portal, 'permission' => $permission]);
            }
            DB::table('portal_events')->insert([
                'id' => (string) Str::uuid7(), 'action' => 'portal_user.provisioned', 'actor_id' => Auth::id(), 'subject_id' => $user,
                'recorded_at' => now(), 'details' => json_encode(['portal_id' => $portal, 'permissions' => $permissions, 'reason' => $input['reason']], JSON_THROW_ON_ERROR),
            ]);

            return $code;
        }, attempts: 3);

        $delivery = SetupDelivery::send($portal, $code, $temporary, null, portal: true) ? 'sent' : 'failed';

        return response()->json(['user_code' => $code, 'delivery' => $delivery], 201)->header('Cache-Control', 'no-store');
    }
}
