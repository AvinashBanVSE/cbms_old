<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $definitions = [
            'review_catalogue_expansion' => ['Review Permission Catalogue Expansion', ['Main Portal']],
            'review_notification_configuration' => ['Review Notification Configuration', ['Main Portal', 'Sub-Portal', 'Organization', 'Distributor', 'Shop']],
            'review_module_availability' => ['Review Module Availability', ['Main Portal']],
            'review_module_override' => ['Review Module Entitlement Overrides', ['Main Portal']],
        ];
        $codes = array_map(fn (string $action): string => 'approval_operations.'.$action, array_keys($definitions));
        foreach (['portal_grants' => 'permission', 'provider_account_permissions' => 'permission',
            'customer_permissions' => 'action', 'organization_role_permissions' => 'action', 'entity_role_grant_limits' => 'action'] as $table => $column) {
            if (DB::table($table)->whereIn($column, $codes)->exists()) {
                throw new RuntimeException('Stored configuration review authority requires reviewed reconciliation.');
            }
        }
        foreach ($definitions as $action => [$name, $kinds]) {
            $id = (string) Str::uuid7();
            DB::table('permission_definitions')->insert(['id' => $id, 'code' => 'approval_operations.'.$action, 'name' => $name,
                'domain' => 'authorization', 'resource' => 'approval_operations', 'action' => $action]);
            foreach ($kinds as $kind) {
                DB::table('permission_applicability')->insert(['permission_id' => $id, 'entity_kind' => $kind]);
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Configuration review authority requires reviewed forward reconciliation.');
    }
};
