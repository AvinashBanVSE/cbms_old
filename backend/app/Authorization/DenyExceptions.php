<?php

declare(strict_types=1);

namespace App\Authorization;

use Illuminate\Support\Facades\DB;

/** D1: exception requests use the restriction writer and its configured approval policy. */
final class DenyExceptions
{
    public const RECORD = 'record';

    public const SELECTOR = 'selector';

    public const SUPPORTED_SCOPES = [self::RECORD, self::SELECTOR];

    /** Only explicit, frozen record selections; never a wildcard or future-record grant. */
    public static function rules(): array
    {
        return [
            'action' => 'required|string',
            'scope' => 'required|in:record,selector',
            'target_id' => 'required_if:scope,record|prohibited_if:scope,selector|uuid',
            'selector' => 'required_if:scope,selector|prohibited_if:scope,record|in:selected',
            'target_ids' => 'required_if:scope,selector|prohibited_if:scope,record|array|list|min:1|max:100',
            'target_ids.*' => 'required|uuid|distinct:ignore_case',
            'reason' => 'required|string|max:1000',
            'expected_version' => 'required|integer|min:0',
            'expires_at' => 'nullable|date|after:now',
        ];
    }

    /** @return array{id: ?string, status: 'pending'|'executed'} */
    public function save(string $actor, string $business, string $user, array $data): array
    {
        $data = validator($data, self::rules())->validate();
        abort_unless((new EntityRoleAccess)->manages($actor, $business) && $actor !== $user, 403);
        $deny = DB::table('entity_permission_denies')->where([
            'business_id' => $business, 'user_id' => $user, 'action' => $data['action'],
        ])->first();
        abort_if($deny === null, 422, 'An exception requires an existing restriction.');

        return app(RestrictionChanges::class)->request($actor, $business, $deny->id, 'exception_save', $data);
    }

    public function remove(string $actor, string $business, string $id, string $reason): void
    {
        app(RestrictionChanges::class)->revokeException($actor, $business, $id, $reason);
    }
}
