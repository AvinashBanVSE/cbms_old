<?php

declare(strict_types=1);

use App\Communication\BusinessNotifications;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $permissions = [BusinessNotifications::MANAGE => 'Manage Notification Settings', BusinessNotifications::RECEIVE => 'Receive Business Notifications'];
        foreach (['portal_grants' => 'permission', 'provider_account_permissions' => 'permission', 'customer_permissions' => 'action', 'organization_role_permissions' => 'action', 'entity_role_grant_limits' => 'action'] as $table => $column) {
            if (DB::table($table)->whereIn($column, array_keys($permissions))->exists()) {
                throw new RuntimeException('Stored notification authority requires reviewed reconciliation.');
            }
        }
        foreach ($permissions as $code => $name) {
            $id = (string) Str::uuid7();
            DB::table('permission_definitions')->insert(['id' => $id, 'code' => $code, 'name' => $name, 'domain' => 'notifications', 'resource' => 'notifications', 'action' => substr($code, strlen('notifications.'))]);
            foreach (['Main Portal', 'Sub-Portal', 'Organization', 'Distributor', 'Shop'] as $kind) {
                DB::table('permission_applicability')->insert(['permission_id' => $id, 'entity_kind' => $kind]);
            }
        }
        Schema::create('business_notification_policies', function (Blueprint $table): void {
            $table->foreignUuid('business_id')->constrained('business_identities');
            $table->string('event');
            $table->boolean('enabled');
            $table->json('user_ids');
            $table->json('role_ids');
            $table->unsignedInteger('version');
            $table->primary(['business_id', 'event']);
        });
        Schema::create('business_notification_deliveries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('business_identities');
            $table->string('event');
            $table->uuid('event_id');
            $table->foreignUuid('recipient_id')->constrained('users');
            $table->unsignedInteger('policy_version');
            $table->string('status');
            $table->timestampTz('created_at');
            $table->timestampTz('completed_at')->nullable();
            $table->unique(['event_id', 'business_id', 'recipient_id']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Notification history and authority require reviewed forward reconciliation.');
    }
};
