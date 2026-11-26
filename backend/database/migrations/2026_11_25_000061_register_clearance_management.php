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
        $definitions = ['data_clearance.manage' => 'Manage Data Clearance',
            EntityRoleAccess::CLEARANCE_REVIEW_PERMISSIONS['user_clearance'] => 'Review User Clearance',
            EntityRoleAccess::CLEARANCE_REVIEW_PERMISSIONS['role_clearance'] => 'Review Role Clearance'];
        foreach ($definitions as $code => $name) {
            $id = (string) Str::uuid7();
            DB::table('permission_definitions')->insert([
                'id' => $id, 'code' => $code, 'name' => $name,
                'domain' => 'authorization', 'resource' => 'data_clearance', 'action' => substr($code, strrpos($code, '.') + 1),
            ]);
            foreach (['Main Portal', 'Sub-Portal', 'Organization', 'Distributor', 'Shop'] as $kind) {
                DB::table('permission_applicability')->insert(['permission_id' => $id, 'entity_kind' => $kind]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permission_definitions')->whereIn('code', ['data_clearance.manage', ...array_values(EntityRoleAccess::CLEARANCE_REVIEW_PERMISSIONS)])->pluck('id');
        DB::table('permission_applicability')->whereIn('permission_id', $ids)->delete();
        DB::table('permission_definitions')->whereIn('id', $ids)->delete();
    }
};
