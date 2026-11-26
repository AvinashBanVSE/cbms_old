<?php

declare(strict_types=1);

use App\Approval\ApprovalPolicyChanges;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $manage = DB::table('permission_definitions')->where('code', ApprovalPolicyChanges::MANAGE)->value('id');
        if ($manage === null) {
            throw new RuntimeException('The existing policy management definition is required.');
        }
        // Never turn previously unsupported stored authority into a newly effective grant.
        foreach (['provider_account_permissions' => 'permission', 'customer_permissions' => 'action'] as $table => $column) {
            if (DB::table($table)->whereIn($column, [ApprovalPolicyChanges::MANAGE, ApprovalPolicyChanges::REVIEW_POLICY])->exists()) {
                throw new RuntimeException('Stored local policy authority requires reviewed reconciliation.');
            }
        }
        foreach (['organization_role_permissions', 'entity_role_grant_limits'] as $table) {
            if (DB::table($table.' as entry')->join('organization_business_roles as role', 'role.id', '=', 'entry.role_id')
                ->join('business_identities as business', 'business.id', '=', 'role.business_id')
                ->where(function ($query): void {
                    $query->where('entry.action', ApprovalPolicyChanges::REVIEW_POLICY)
                        ->orWhere(fn ($local) => $local->where('entry.action', ApprovalPolicyChanges::MANAGE)->where('business.kind', '!=', 'Main Portal'));
                })->exists()) {
                throw new RuntimeException('Stored policy role authority requires reviewed reconciliation.');
            }
        }
        $review = (string) Str::uuid7();
        DB::table('permission_definitions')->insert([
            'id' => $review, 'code' => ApprovalPolicyChanges::REVIEW_POLICY, 'name' => 'Review Approval Policy Changes',
            'domain' => 'authorization', 'resource' => 'organization_roles', 'action' => 'approval_policy_review',
        ]);
        foreach (['Sub-Portal', 'Organization', 'Distributor', 'Shop'] as $kind) {
            DB::table('permission_applicability')->insertOrIgnore(['permission_id' => $manage, 'entity_kind' => $kind]);
            DB::table('permission_applicability')->insert(['permission_id' => $review, 'entity_kind' => $kind]);
        }
        DB::table('permission_applicability')->insert(['permission_id' => $review, 'entity_kind' => 'Main Portal']);
        // Reviewer authority is independent in every supported context; never auto-assign it.
    }

    public function down(): void
    {
        throw new RuntimeException('Local policy authority requires reviewed forward reconciliation.');
    }
};
