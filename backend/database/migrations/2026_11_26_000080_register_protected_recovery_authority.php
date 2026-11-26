<?php

declare(strict_types=1);

use App\Authorization\AccountRecoveryAccess;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $code = AccountRecoveryAccess::PROTECTED_RECOVERY;
        foreach (['portal_grants' => 'permission', 'provider_account_permissions' => 'permission', 'customer_permissions' => 'action', 'organization_role_permissions' => 'action', 'entity_role_grant_limits' => 'action'] as $table => $column) {
            if (DB::table($table)->where($column, $code)->exists()) {
                throw new RuntimeException('Stored protected recovery authority requires reviewed reconciliation.');
            }
        }
        $id = (string) Str::uuid7();
        DB::table('permission_definitions')->insert(['id' => $id, 'code' => $code, 'name' => 'Recover Protected Accounts',
            'domain' => 'authorization', 'resource' => 'organization_users', 'action' => 'recover_protected']);
        DB::table('permission_applicability')->insert(['permission_id' => $id, 'entity_kind' => 'Organization']);
    }

    public function down(): void
    {
        throw new RuntimeException('Protected recovery grants require reviewed forward reconciliation.');
    }
};
