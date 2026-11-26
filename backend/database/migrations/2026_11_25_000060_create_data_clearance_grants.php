<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_clearance_grants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users');
            $table->foreignUuid('business_id')->constrained('business_identities');
            $table->enum('classification', ['normal', 'sensitive']);
            $table->foreignUuid('granted_by')->constrained('users');
            $table->text('reason');
            $table->timestampTz('granted_at');
            $table->unique(['user_id', 'business_id']);
        });
        Schema::create('role_clearance_grants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('role_id')->unique()->constrained('organization_business_roles');
            $table->enum('classification', ['normal', 'sensitive']);
            $table->foreignUuid('granted_by')->constrained('users');
            $table->text('reason');
            $table->timestampTz('granted_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('role_clearance_grants');
        Schema::dropIfExists('user_clearance_grants');
    }
};
