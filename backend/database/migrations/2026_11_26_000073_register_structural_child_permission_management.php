<?php

declare(strict_types=1);

use App\Authorization\EntityRoleAccess;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $code = EntityRoleAccess::MANAGE_CHILD_PERMISSIONS;
        foreach (['portal_grants' => 'permission', 'provider_account_permissions' => 'permission', 'customer_permissions' => 'action', 'organization_role_permissions' => 'action', 'entity_role_grant_limits' => 'action'] as $table => $column) {
            if (DB::table($table)->where($column, $code)->exists()) {
                throw new RuntimeException('Unexpected stored child management authority requires reviewed reconciliation.');
            }
        }
        $id = (string) Str::uuid7();
        DB::table('permission_definitions')->insert([
            'id' => $id, 'code' => EntityRoleAccess::MANAGE_CHILD_PERMISSIONS,
            'name' => 'Manage Child Business Permissions', 'domain' => 'authorization',
            'resource' => 'entity_roles', 'action' => 'manage_child_permissions',
        ]);
        DB::table('permission_applicability')->insert([
            'permission_id' => $id, 'entity_kind' => 'Organization',
        ]);
        // No users or roles receive governing authority implicitly.
    }

    public function down(): void
    {
        throw new RuntimeException('Child governing authority requires reviewed forward reconciliation.');
    }
};
