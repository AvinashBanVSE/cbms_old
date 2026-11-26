<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Development migrations alone register implemented modules and supported kinds.
        // The foundation has no commercial business module to register yet.
        Schema::create('business_module_definitions', function (Blueprint $table): void {
            $table->string('code', 80)->primary();
            $table->string('name', 150);
            $table->string('feature_code', 80)->unique();
            $table->foreign('feature_code')->references('code')->on('commercial_entitlement_definitions');
        });
        Schema::create('business_module_applicability', function (Blueprint $table): void {
            $table->string('module_code', 80);
            $table->foreign('module_code')->references('code')->on('business_module_definitions');
            $table->string('entity_kind');
            $table->boolean('available')->default(false);
            $table->unsignedInteger('version')->default(1);
            $table->primary(['module_code', 'entity_kind']);
        });
        Schema::create('business_module_overrides', function (Blueprint $table): void {
            $table->string('module_code', 80);
            $table->foreign('module_code')->references('code')->on('business_module_definitions');
            $table->foreignUuid('business_id')->constrained('business_identities');
            $table->string('decision');
            $table->unsignedInteger('version');
            $table->primary(['module_code', 'business_id']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Module availability and entitlement overrides require reviewed forward reconciliation.');
    }
};
