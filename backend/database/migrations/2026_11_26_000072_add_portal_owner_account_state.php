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
        // The original installation event is evidence for the one-time backfill only.
        // Never guess the Owner from the presence of a role or an administrative grant.
        $installation = DB::table('portal_installation')->where('id', 1)->first();
        $owner = null;
        if ($installation?->stage === 'ready') {
            $owners = DB::table('portal_events')->where('action', 'installation.owner_created')->pluck('actor_id');
            if ($owners->count() !== 1 || $owners->first() === null
                || ! DB::table('users')->where('id', $owners->first())->exists()
                || ! DB::table('business_identities')->where(['id' => $installation->portal_id, 'kind' => 'Main Portal'])->exists()
                || DB::table('customer_accounts')->where('user_id', $owners->first())->exists()
                || DB::table('provider_accounts')->where('user_id', $owners->first())->exists()) {
                throw new RuntimeException('The installed Owner cannot be uniquely bound. Review existing installation records before migrating.');
            }
            $owner = $owners->first();
        }
        Schema::table('portal_installation', function (Blueprint $table): void {
            $table->foreignUuid('owner_user_id')->nullable()->constrained('users');
            $table->string('owner_account_state')->default('Active');
            $table->unsignedBigInteger('owner_session_version')->default(0);
        });
        if ($owner !== null) {
            DB::table('portal_installation')->where('id', 1)->update(['owner_user_id' => $owner]);
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Portal Owner account restrictions and session invalidation require a reviewed forward migration.');
    }
};
