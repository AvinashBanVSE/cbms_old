<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('role_approval_policies', function (Blueprint $table): void {
            $table->foreignUuid('business_id')->constrained('business_identities');
            $table->string('operation');
            $table->json('stages');
            $table->primary(['business_id', 'operation']);
        });

        $portal = DB::table('portal_installation')->where('id', 1)->where('stage', 'ready')->value('portal_id');
        $owner = DB::table('portal_events')->where('action', 'installation.owner_created')->value('actor_id');
        if ($portal && $owner && DB::table('portal_grants')->where([
            'user_id' => $owner, 'business_id' => $portal, 'permission' => 'organization_users.manage',
        ])->exists()) {
            DB::table('portal_grants')->insert([
                'user_id' => $owner, 'business_id' => $portal, 'permission' => 'organization_roles.approval_policy',
            ]);
        }
    }

    public function down(): void
    {
        DB::table('portal_grants')->where('permission', 'organization_roles.approval_policy')->delete();
        foreach (['role_approval_policies'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
