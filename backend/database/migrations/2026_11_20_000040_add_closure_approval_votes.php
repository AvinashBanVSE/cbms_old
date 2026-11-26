<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_closure_votes', function (Blueprint $table): void {
            $table->foreignUuid('approval_id')->constrained('business_closure_approvals');
            $table->foreignUuid('reviewer_id')->constrained('users');
            $table->unsignedTinyInteger('stage');
            $table->primary(['approval_id', 'stage', 'reviewer_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_closure_votes');
    }
};
