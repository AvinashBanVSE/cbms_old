<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_policy_sources', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('business_identities');
            $table->foreignUuid('governing_business_id')->constrained('business_identities');
            $table->string('operation');
            $table->enum('source', ['inherited', 'user', 'role']);
            $table->foreignUuid('user_id')->nullable()->constrained('users');
            $table->foreignUuid('role_id')->nullable()->constrained('organization_business_roles');
            $table->json('stages');
            $table->unsignedInteger('expiry_minutes')->nullable();
            $table->boolean('explicit_no_approval')->default(false);
            $table->unsignedInteger('version')->default(1);
            $table->index(['business_id', 'operation', 'source']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_policy_sources');
    }
};
