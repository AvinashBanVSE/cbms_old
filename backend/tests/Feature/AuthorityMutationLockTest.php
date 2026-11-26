<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Authorization\AuthorizationBoundary;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AuthorityMutationLockTest extends TestCase
{
    use RefreshDatabase;

    public function test_structural_writer_serializes_cross_business_authority_inputs_on_postgresql(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL table lock semantics require PostgreSQL.');
        }

        $business = (string) Str::uuid7();
        DB::table('business_identities')->insert(['id' => $business, 'kind' => 'Organization', 'professional_name' => 'Lock probe']);
        AuthorizationBoundary::lockStructuralBusiness($business);
        config(['database.connections.authority_lock_probe' => DB::connection()->getConfig()]);
        DB::purge('authority_lock_probe');
        $probe = DB::connection('authority_lock_probe');
        try {
            $this->assertNotSame(DB::connection()->getPdo(), $probe->getPdo());
            $this->assertNotNull($probe->selectOne('SELECT 1 AS present FROM permission_definitions LIMIT 1'));
            foreach ([
                'portal_grants' => 'permission',
                'customer_permissions' => 'action',
                'entity_user_scopes' => 'business_id',
                'permission_definitions' => 'active',
                'role_approval_policies' => 'version',
                'provider_accounts' => 'state',
                'customer_tenants' => 'provider_id',
                'organization_credential_policies' => 'mode',
                'organization_mfa_policies' => 'tenant_id',
                'provider_credential_defaults' => 'mode',
                'business_owner_accounts' => 'user_id',
            ] as $table => $column) {
                $probe->beginTransaction();
                try {
                    $probe->statement("SET LOCAL lock_timeout = '250ms'");
                    // Even a zero-row update requires a conflicting RowExclusive table lock.
                    $probe->statement("UPDATE {$table} SET {$column} = {$column} WHERE 1 = 0");
                    $this->fail("Authority input {$table} was not locked by the structural writer.");
                } catch (QueryException $exception) {
                    $this->assertSame('55P03', (string) $exception->getCode(), $table);
                } finally {
                    $probe->rollBack();
                }
            }
        } finally {
            DB::purge('authority_lock_probe');
        }
    }
}
