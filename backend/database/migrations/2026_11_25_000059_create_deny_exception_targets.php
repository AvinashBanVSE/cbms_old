<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entity_deny_exception_targets', function (Blueprint $table): void {
            $table->foreignUuid('exception_id')->constrained('entity_deny_exceptions')->cascadeOnDelete();
            $table->uuid('target_id');
            $table->primary(['exception_id', 'target_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('entity_deny_exception_targets');
    }
};
