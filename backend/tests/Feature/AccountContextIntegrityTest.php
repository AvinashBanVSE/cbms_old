<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AccountContextIntegrityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Account context integrity is enforced by PostgreSQL triggers.');
        }
    }

    public function test_setup_tables_share_the_common_proof_and_session_contract(): void
    {
        $common = [
            'user_id', 'mode', 'issue_count', 'last_issued_at', 'otp_hash', 'otp_expires_at',
            'session_digest', 'session_started_at', 'session_expires_at', 'verification_failures',
            'verification_blocked_until', 'purpose',
        ];

        foreach (['organization_user_setups', 'provider_user_setups', 'portal_user_setups'] as $table) {
            $columns = DB::getSchemaBuilder()->getColumnListing($table);
            foreach ($common as $column) {
                $this->assertContains($column, $columns, "$table is missing shared setup column $column");
            }
        }
    }

    public function test_a_user_cannot_receive_provider_and_customer_bindings(): void
    {
        [$user, $organization, $provider, $tenant] = $this->context();

        DB::table('customer_accounts')->insert(['user_id' => $user, 'tenant_id' => $tenant, 'state' => 'Active']);

        $this->expectException(\Throwable::class);
        DB::table('provider_accounts')->insert(['user_id' => $user, 'provider_id' => $provider, 'state' => 'Active']);
    }

    public function test_provider_binding_requires_a_sub_portal(): void
    {
        [$user, $organization, $provider] = $this->context();
        $this->expectException(\Throwable::class);

        DB::table('provider_accounts')->insert(['user_id' => $user, 'provider_id' => $organization, 'state' => 'Active']);
    }

    public function test_ready_installation_requires_an_owner_binding(): void
    {
        DB::statement('SAVEPOINT invalid_owner_installation');
        $rejected = false;
        try {
            DB::table('portal_installation')->where('id', 1)->update(['stage' => 'ready']);
        } catch (\Throwable) {
            $rejected = true;
        }
        DB::statement('ROLLBACK TO SAVEPOINT invalid_owner_installation');

        $this->assertTrue($rejected, 'A ready installation without an Owner Account was accepted.');
        $this->assertDatabaseMissing('portal_installation', ['stage' => 'ready']);
    }

    public function test_customer_tenant_requires_an_organization_and_eligible_provider(): void
    {
        $organization = $this->identity('Organization');
        $shop = $this->identity('Shop');
        $tenant = (string) Str::uuid7();
        DB::statement('SAVEPOINT invalid_tenant_context');
        $rejected = false;
        try {
            DB::table('customer_tenants')->insert([
                'id' => $tenant, 'organization_id' => $shop, 'provider_id' => $organization,
            ]);
        } catch (\Throwable) {
            $rejected = true;
        }
        DB::statement('ROLLBACK TO SAVEPOINT invalid_tenant_context');
        $this->assertTrue($rejected, 'The invalid tenant relationship was committed.');
        $this->assertDatabaseMissing('customer_tenants', ['id' => $tenant]);
        $this->assertDatabaseHas('business_identities', ['id' => $shop, 'kind' => 'Shop']);
        $this->assertDatabaseHas('business_identities', ['id' => $organization, 'kind' => 'Organization']);
    }

    /** @return array{0:string,1:string,2:string,3:string} */
    private function context(): array
    {
        $user = $this->user();
        $organization = $this->identity('Organization');
        $provider = $this->identity('Sub-Portal');
        $tenant = (string) Str::uuid7();
        DB::table('customer_tenants')->insert(['id' => $tenant, 'organization_id' => $organization, 'provider_id' => $provider]);

        return [$user, $organization, $provider, $tenant];
    }

    private function user(): string
    {
        $id = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $id, 'code' => 'AA'.random_int(1000, 9999), 'email' => $id.'@example.test', 'password' => 'unused']);

        return $id;
    }

    private function identity(string $kind): string
    {
        $id = (string) Str::uuid7();
        DB::table('business_identities')->insert([
            'id' => $id, 'kind' => $kind, 'professional_name' => $kind.' Test', 'operational_state' => 'Active',
        ]);

        return $id;
    }
}
