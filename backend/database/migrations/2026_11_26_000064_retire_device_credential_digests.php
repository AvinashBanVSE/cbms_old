<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_instances', function (Blueprint $table): void {
            $table->string('token_hash')->nullable()->change();
        });
        Schema::table('client_activation_codes', function (Blueprint $table): void {
            $table->string('code_digest')->nullable()->change();
        });

        // Older codes were not explicitly retired on regeneration. Never revive them.
        DB::table('client_activation_codes')->where('state', 'available')
            ->where('scope', 'desktop')->whereNotNull('tenant_id')
            ->whereExists(function ($query): void {
                $query->selectRaw('1')->from('client_activation_codes as newer')
                    ->whereColumn('newer.client_id', 'client_activation_codes.client_id')
                    ->whereColumn('newer.scope', 'client_activation_codes.scope')
                    ->whereColumn('newer.tenant_id', 'client_activation_codes.tenant_id')
                    ->whereColumn('newer.code_version', '>', 'client_activation_codes.code_version');
            })->update(['state' => 'revoked', 'revoked_at' => now(), 'code_digest' => null]);
        DB::table('client_activation_codes')->where(function ($query): void {
            $query->where('state', '!=', 'available')->orWhereNotNull('consumed_at')->orWhereNotNull('revoked_at');
        })->update(['code_digest' => null]);
        DB::table('client_instances')->where('state', '!=', 'Active')->update(['token_hash' => null]);
    }

    public function down(): void
    {
        // Retired material is intentionally irrecoverable. Empty placeholders do not restore authority.
        DB::table('client_activation_codes')->whereNull('code_digest')->update(['code_digest' => '']);
        DB::table('client_instances')->whereNull('token_hash')->update(['token_hash' => '']);
        Schema::table('client_activation_codes', function (Blueprint $table): void {
            $table->string('code_digest')->nullable(false)->change();
        });
        Schema::table('client_instances', function (Blueprint $table): void {
            $table->string('token_hash')->nullable(false)->change();
        });
    }
};
