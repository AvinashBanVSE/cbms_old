<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Authorization\AuthorizationBoundary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class UserLoginIdentifierController
{
    private const FIELDS = [
        'username', 'mobile_number', 'email_login_enabled',
        'username_login_enabled', 'mobile_login_enabled',
    ];

    /** Columns, plus the derived verified-mobile instant when the number changes. */
    private const SELECT = [
        'id', 'username', 'mobile_number', 'mobile_verified_at', 'email_login_enabled',
        'username_login_enabled', 'mobile_login_enabled', 'password',
    ];

    public function show(): JsonResponse
    {
        $id = Auth::id();
        abort_if($id === null, 401);

        $current = DB::table('users')->where('id', $id)->first(self::FIELDS);
        abort_if($current === null, 401);

        $values = (array) $current;
        foreach (['email_login_enabled', 'username_login_enabled', 'mobile_login_enabled'] as $flag) {
            $values[$flag] = (bool) $values[$flag];
        }

        return response()->json($values)->header('Cache-Control', 'no-store');
    }

    public function update(Request $request): JsonResponse
    {
        $id = Auth::id();
        abort_if($id === null, 401);
        $input = $request->validate([
            'password' => 'required|string|max:72',
            'username' => ['sometimes', 'nullable', 'string', 'regex:/^[a-z][a-z0-9._-]{2,31}$/iD'],
            'mobile_number' => ['sometimes', 'nullable', 'string', 'regex:/^[6-9][0-9]{9}$/D'],
            'email_login_enabled' => 'sometimes|boolean',
            'username_login_enabled' => 'sometimes|boolean',
            'mobile_login_enabled' => 'sometimes|boolean',
        ]);

        $updated = DB::transaction(static function () use ($id, $input): object {
            AuthorizationBoundary::lockAuthorityInputs();
            // Serialize username reservations and user alias changes.
            DB::table('portal_installation')->where('id', 1)->lockForUpdate()->first();
            $current = DB::table('users')->where('id', $id)->lockForUpdate()->first(self::SELECT);
            abort_if($current === null, 401);
            abort_unless(Hash::check($input['password'], $current->password), 403);

            $values = [
                'username' => $current->username,
                'mobile_number' => $current->mobile_number,
                'email_login_enabled' => (bool) $current->email_login_enabled,
                'username_login_enabled' => (bool) $current->username_login_enabled,
                'mobile_login_enabled' => (bool) $current->mobile_login_enabled,
            ];
            foreach (self::FIELDS as $field) {
                if (array_key_exists($field, $input)) {
                    $values[$field] = $input[$field];
                }
            }
            // Changing the mobile number revokes verified ownership of it: a new number is
            // unverified contact data until an authorized verification flow confirms it.
            $mobileVerifiedAt = $current->mobile_verified_at;
            if ($values['mobile_number'] !== $current->mobile_number) {
                $mobileVerifiedAt = null;
            }
            if (is_string($values['username'])) {
                $values['username'] = Str::lower($values['username']);
            }
            if ($values['username'] !== null
                && DB::table('reserved_usernames')->where('username', $values['username'])->exists()) {
                throw ValidationException::withMessages([
                    'username' => 'This username is reserved.',
                ]);
            }
            if (($values['username_login_enabled'] && $values['username'] === null)
                || ($values['mobile_login_enabled'] && $values['mobile_number'] === null)
                || ! ($values['email_login_enabled'] || $values['username_login_enabled'] || $values['mobile_login_enabled'])) {
                throw ValidationException::withMessages([
                    'identifier' => 'Keep at least one login method enabled and set its identifier first.',
                ]);
            }

            DB::table('users')->where('id', $id)->update($values + ['mobile_verified_at' => $mobileVerifiedAt]);
            DB::table('portal_events')->insert([
                'id' => Str::uuid7()->toString(),
                'actor_id' => $id,
                'subject_id' => $id,
                'action' => 'account.login_identifiers_changed',
                'recorded_at' => now(),
            ]);

            return (object) $values;
        }, attempts: 3);

        return response()->json($updated)->header('Cache-Control', 'no-store');
    }
}
