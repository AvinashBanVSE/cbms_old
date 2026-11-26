<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('authorization_role_clearance_changes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('business_identities');
            $table->foreignUuid('role_id')->constrained('organization_business_roles');
            $table->foreignUuid('requester_id')->constrained('users');
            $table->text('reason');
            $table->text('beneficiaries');
            $table->text('stages');
            $table->text('votes');
            $table->unsignedInteger('stage')->default(0);
            $table->string('fingerprint', 64);
            $table->enum('status', ['pending', 'approved', 'rejected', 'invalidated', 'expired'])->default('pending');
            $table->timestampTz('expires_at')->nullable();
            $table->timestampsTz();
            $table->index(['business_id', 'role_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('authorization_role_clearance_changes');
    }
};
