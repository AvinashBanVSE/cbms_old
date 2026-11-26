<?php

declare(strict_types=1);

use App\Approval\ApprovalPolicySources;
use App\Authorization\EntityRoleAccess;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        foreach (EntityRoleAccess::RESTRICTION_REVIEW_PERMISSIONS as $operation => $code) {
            $id = (string) Str::uuid7();
            DB::table('permission_definitions')->insert([
                'id' => $id, 'code' => $code, 'name' => match ($operation) {
                    ApprovalPolicySources::DENY_REMOVE => 'Review Deny Removal',
                    ApprovalPolicySources::DENY_EXPIRY => 'Review Deny Expiry',
                    ApprovalPolicySources::DENY_EXCEPTION => 'Review Deny Exceptions',
                }, 'domain' => 'authorization', 'resource' => 'authorization_restrictions',
                'action' => substr($code, strrpos($code, '.') + 1),
            ]);
            foreach (['Main Portal', 'Sub-Portal', 'Organization', 'Distributor', 'Shop'] as $kind) {
                DB::table('permission_applicability')->insert(['permission_id' => $id, 'entity_kind' => $kind]);
            }
        }
        Schema::create('authorization_restriction_changes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('business_identities');
            $table->foreignUuid('user_id')->constrained('users');
            $table->foreignUuid('requester_id')->constrained('users');
            $table->uuid('deny_id');
            $table->string('operation');
            $table->json('payload');
            $table->json('stages');
            $table->json('votes');
            $table->string('fingerprint', 64);
            $table->string('status')->default('pending');
            $table->unsignedInteger('stage')->default(0);
            $table->timestampTz('expires_at')->nullable();
            $table->timestampsTz();
            $table->index(['business_id', 'status']);
        });
        Schema::table('entity_permission_denies', function (Blueprint $table): void {
            $table->timestampTz('expiry_audited_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('entity_permission_denies', function (Blueprint $table): void {
            $table->dropColumn('expiry_audited_at');
        });
        Schema::dropIfExists('authorization_restriction_changes');
        $ids = DB::table('permission_definitions')->whereIn('code', array_values(EntityRoleAccess::RESTRICTION_REVIEW_PERMISSIONS))->pluck('id');
        DB::table('permission_applicability')->whereIn('permission_id', $ids)->delete();
        DB::table('permission_definitions')->whereIn('id', $ids)->delete();
    }
};
