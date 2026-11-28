<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A mobile number is not verified ownership. Channel eligibility for SMS/WhatsApp
        // requires an authoritative verification instant; until then the number is contact
        // data only and must never receive an OTP. Existing stored numbers stay unverified
        // (fail closed) until an explicitly authorized verification flow sets the instant.
        Schema::table('users', static function (Blueprint $table): void {
            $table->timestamp('mobile_verified_at')->nullable()->after('mobile_number');
        });
    }

    public function down(): void
    {
        Schema::table('users', static function (Blueprint $table): void {
            $table->dropColumn('mobile_verified_at');
        });
    }
};
