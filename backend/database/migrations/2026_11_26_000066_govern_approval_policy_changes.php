<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('role_approval_policies', function (Blueprint $table): void {
            $table->unsignedInteger('version')->default(1);
        });
        Schema::create('approval_policy_changes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('business_identities');
            $table->foreignUuid('requester_id')->constrained('users');
            $table->string('operation');
            $table->json('payload');
            $table->string('fingerprint', 64);
            $table->json('stages');
            $table->json('votes');
            $table->unsignedInteger('stage')->default(0);
            $table->string('status')->default('pending');
            $table->timestampTz('expires_at')->nullable();
            $table->timestampsTz();
            $table->index(['business_id', 'operation', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_policy_changes');
        Schema::table('role_approval_policies', function (Blueprint $table): void {
            $table->dropColumn('version');
        });
    }
};
