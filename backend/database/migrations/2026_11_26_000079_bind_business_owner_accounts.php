<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $definitions = [
            'provider.organizations.recover_owner' => ['Recover Organization Owner', 'provider.organizations', 'recover_owner', ['Sub-Portal']],
            'approval_operations.review_account_recovery' => ['Review Account Recovery', 'approval_operations', 'review_account_recovery', ['Main Portal', 'Sub-Portal', 'Organization']],
        ];
        foreach (['portal_grants' => 'permission', 'provider_account_permissions' => 'permission', 'customer_permissions' => 'action', 'organization_role_permissions' => 'action', 'entity_role_grant_limits' => 'action'] as $table => $column) {
            if (DB::table($table)->whereIn($column, array_keys($definitions))->exists()) {
                throw new RuntimeException('Stored Owner recovery authority requires reviewed reconciliation.');
            }
        }
        Schema::create('business_owner_accounts', function (Blueprint $table): void {
            $table->foreignUuid('ownership_link_id')->primary()->constrained('ownership_links');
            $table->foreignUuid('user_id')->unique()->constrained('users');
        });
        foreach ($definitions as $code => [$name, $resource, $action, $kinds]) {
            $id = (string) Str::uuid7();
            DB::table('permission_definitions')->insert(['id' => $id, 'code' => $code, 'name' => $name, 'domain' => 'authorization', 'resource' => $resource, 'action' => $action]);
            foreach ($kinds as $kind) {
                DB::table('permission_applicability')->insert(['permission_id' => $id, 'entity_kind' => $kind]);
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Owner account designations require reviewed forward reconciliation.');
    }
};
