<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        // A profile replaces the assigned-scope selection for one account. Existing explicit
        // scope rows remain the materialized membership for self/selected/snapshot selectors.
        // Future selectors alone are relational and are never enabled by migration.
        Schema::create('authorization_scope_profiles', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->primary()->constrained('users');
            $table->foreignUuid('anchor_id')->constrained('business_identities');
            $table->string('selector', 16);
            $table->unsignedInteger('version');
            $table->foreignUuid('assigned_by')->constrained('users');
            $table->timestampsTz();
        });
        Schema::create('authorization_scope_kinds', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->constrained('authorization_scope_profiles', 'user_id')->cascadeOnDelete();
            $table->string('entity_kind');
            $table->primary(['user_id', 'entity_kind']);
        });
        Schema::create('authorization_scope_exclusions', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->constrained('authorization_scope_profiles', 'user_id')->cascadeOnDelete();
            $table->foreignUuid('business_id')->constrained('business_identities');
            $table->primary(['user_id', 'business_id']);
        });
        Schema::create('authorization_scope_changes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users');
            $table->foreignUuid('anchor_id')->constrained('business_identities');
            $table->foreignUuid('requester_id')->constrained('users');
            $table->json('payload');
            $table->json('stages');
            $table->string('fingerprint', 64);
            $table->unsignedInteger('stage')->default(0);
            $table->string('status', 16)->default('pending');
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('created_at');
            $table->index(['anchor_id', 'status']);
            $table->index(['user_id', 'status']);
        });
        Schema::create('authorization_scope_reviewers', function (Blueprint $table): void {
            $table->foreignUuid('change_id')->constrained('authorization_scope_changes');
            $table->foreignUuid('user_id')->constrained('users');
            $table->unsignedInteger('stage');
            $table->primary(['change_id', 'user_id', 'stage']);
        });
        Schema::create('authorization_scope_votes', function (Blueprint $table): void {
            $table->foreignUuid('change_id')->constrained('authorization_scope_changes');
            $table->foreignUuid('user_id')->constrained('users');
            $table->unsignedInteger('stage');
            $table->primary(['change_id', 'user_id', 'stage']);
        });
        foreach (['manage', 'approve', 'future'] as $action) {
            $id = (string) Str::uuid7();
            DB::table('permission_definitions')->insert([
                'id' => $id, 'code' => 'authorization_scope.'.$action, 'name' => 'Scope '.$action,
                'domain' => 'authorization', 'resource' => 'authorization_scope', 'action' => $action,
            ]);
            foreach (['Main Portal', 'Sub-Portal', 'Organization', 'Distributor', 'Shop'] as $kind) {
                DB::table('permission_applicability')->insert(['permission_id' => $id, 'entity_kind' => $kind]);
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Scope selectors require a reviewed forward correction; rollback must not restore revoked authority.');
    }
};
