<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_user_accounts', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->primary()->constrained('users');
            $table->foreignUuid('portal_id')->constrained('business_identities');
            $table->string('state');
            $table->unsignedBigInteger('session_version')->default(0);
            $table->unique(['user_id', 'portal_id']);
        });

        Schema::create('portal_user_setups', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->primary()->constrained('portal_user_accounts', 'user_id');
            $table->string('mode');
            $table->string('purpose')->default('setup');
            $table->string('prior_password_hash')->nullable();
            $table->unsignedTinyInteger('verification_failures')->default(0);
            $table->timestampTz('verification_blocked_until')->nullable();
            $table->unsignedTinyInteger('issue_count')->default(0);
            $table->timestampTz('last_issued_at')->nullable();
            $table->string('temporary_hash')->nullable();
            $table->string('otp_hash')->nullable();
            $table->string('session_digest', 64)->nullable();
            $table->timestampTz('session_started_at')->nullable();
            $table->timestampTz('temporary_expires_at')->nullable();
            $table->timestampTz('otp_expires_at')->nullable();
            $table->timestampTz('session_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_user_setups');
        Schema::dropIfExists('portal_user_accounts');
    }
};
