<?php

declare(strict_types=1);

namespace App\Authorization;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Restrictive clearance changes only. Elevation must use a separate approved workflow. */
final class ClearanceAdministration
{
    public const MANAGE = 'data_clearance.manage';

    public function __construct(private readonly EntityRoleAccess $access, private readonly AuthorizationAudit $audit) {}

    public static function sensitiveRole(string $role): bool
    {
        return DB::table('role_clearance_grants')->where('role_id', $role)
            ->where('classification', DataClassification::Sensitive->value)->exists();
    }

    /** Existing grants remain visible to the exact authorized manager even when the target is restricted. */
    public function grants(string $actor, string $business, bool $role): mixed
    {
        abort_unless($this->access->allows($actor, $business, self::MANAGE), 403);
        $query = $role
            ? DB::table('role_clearance_grants as grant')->join('organization_business_roles as target', 'target.id', '=', 'grant.role_id')->where('target.business_id', $business)
            : DB::table('user_clearance_grants as grant')->join('users as target', 'target.id', '=', 'grant.user_id')->where('grant.business_id', $business);
        $label = $role ? 'target.name' : 'target.code';

        return $query->orderBy($label)->orderBy('grant.id')->simplePaginate(25, ['grant.id', $label.' as label', 'grant.classification']);
    }

    public function revoke(string $actor, string $business, string $source, string $grant, string $reason): bool
    {
        abort_unless(Str::isUuid($business) && Str::isUuid($grant) && in_array($source, ['user', 'role'], true), 422);
        abort_if(trim($reason) === '' || mb_strlen($reason) > 1000, 422, 'A reason is required.');

        return DB::transaction(function () use ($actor, $business, $source, $grant, $reason): bool {
            AuthorizationBoundary::lockStructuralBusiness($business);
            // No general manager or Main Portal shortcut: dedicated effective authority is required.
            abort_unless($this->access->allows($actor, $business, self::MANAGE), 403);
            $table = $source === 'user' ? 'user_clearance_grants' : 'role_clearance_grants';
            $query = DB::table($table)->where('id', $grant);
            if ($source === 'user') {
                $query->where('business_id', $business);
            } else {
                $query->whereIn('role_id', DB::table('organization_business_roles')->where('business_id', $business)->select('id'));
            }
            $row = $query->lockForUpdate()->first();
            abort_if($row === null, 404);
            $query->delete();
            AuthorizationVersion::bump($business);
            $this->audit->audit('authorization.clearance_revoked', $grant, $actor, [
                'business_id' => $business, 'source' => $source, 'reason' => $reason, 'before' => (array) $row,
            ]);

            return true;
        }, attempts: 3);
    }
}
