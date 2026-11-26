<?php

declare(strict_types=1);

use App\Approval\ApprovalPolicyChanges;
use App\Approval\ApprovalPolicySources;
use App\Authorization\EntityRoleAccess;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $codes = [...array_values(ApprovalPolicyChanges::ACTION_REVIEW_PERMISSIONS), EntityRoleAccess::MANAGE_DIRECT_PERMISSIONS];
        // New definitions must not activate previously unrecognized stored grants or grant ceilings.
        foreach (['portal_grants' => 'permission', 'provider_account_permissions' => 'permission',
            'customer_permissions' => 'action', 'organization_role_permissions' => 'action', 'entity_role_grant_limits' => 'action'] as $table => $column) {
            if (DB::table($table)->whereIn($column, $codes)->exists()) {
                throw new RuntimeException('Stored operation review authority requires reviewed reconciliation.');
            }
        }
        $names = [
            ApprovalPolicySources::PROVISION => 'Review Account Provisioning',
            ApprovalPolicySources::RESTORE_ACCOUNT => 'Review Account Restoration',
            ApprovalPolicySources::DIRECT_ACCESS => 'Review Direct Permission Changes',
            ApprovalPolicySources::DELEGATE_ACCESS => 'Review Access Delegation',
        ];
        foreach (ApprovalPolicyChanges::ACTION_REVIEW_PERMISSIONS as $operation => $code) {
            $id = (string) Str::uuid7();
            DB::table('permission_definitions')->insert([
                'id' => $id, 'code' => $code, 'name' => $names[$operation],
                'domain' => 'authorization', 'resource' => 'approval_operations',
                'action' => 'review_'.$operation,
            ]);
            foreach (['Main Portal', 'Sub-Portal', 'Organization', 'Distributor', 'Shop'] as $kind) {
                // Main Portal reviews its governing targets, not provisioning or restoring Main Portal accounts.
                // Organization reviewers may also be explicitly scoped to a structural child.
                if ($kind === 'Main Portal' || ApprovalPolicySources::supportsKind($operation, $kind)
                    || ($kind === 'Organization' && in_array($operation, ApprovalPolicySources::MAPPING_ACCESS_OPERATIONS, true))) {
                    DB::table('permission_applicability')->insert(['permission_id' => $id, 'entity_kind' => $kind]);
                }
            }
        }
        $direct = (string) Str::uuid7();
        DB::table('permission_definitions')->insert([
            'id' => $direct, 'code' => EntityRoleAccess::MANAGE_DIRECT_PERMISSIONS,
            'name' => 'Manage Direct Permissions', 'domain' => 'authorization',
            'resource' => 'entity_roles', 'action' => 'manage_direct_permissions',
        ]);
        foreach (['Organization', 'Distributor', 'Shop'] as $kind) {
            DB::table('permission_applicability')->insert(['permission_id' => $direct, 'entity_kind' => $kind]);
        }

    }

    public function down(): void
    {
        throw new RuntimeException('Operation review authority requires reviewed forward reconciliation.');
    }
};
