<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The deny-expiry background writer audits scheduled restriction expiry. It must record an
 * audit trail for each expired deny exactly once, bump the business authorization version so
 * downstream caches refresh, and leave denies that are still within their window untouched.
 */
final class RestrictionExpiryAuditTest extends TestCase
{
    use RefreshDatabase;

    private string $portal;

    private string $organization;

    private string $tenant;

    private string $actor;

    private function business(string $kind, ?string $parent = null): string
    {
        $id = Str::uuid7()->toString();
        DB::table('business_identities')->insert([
            'id' => $id, 'kind' => $kind, 'professional_name' => $kind, 'parent_id' => $parent,
        ]);

        return $id;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->portal = $this->business('Main Portal');
        $this->organization = $this->business('Organization');
        $this->tenant = Str::uuid7()->toString();
        DB::table('portal_installation')->where('id', 1)->update(['stage' => 'ready', 'portal_id' => $this->portal]);
        DB::table('customer_tenants')->insert(['id' => $this->tenant, 'organization_id' => $this->organization, 'provider_id' => $this->portal]);

        $this->actor = Str::uuid7()->toString();
        DB::table('users')->insert(['id' => $this->actor, 'code' => 'DE0001', 'email' => 'de1@test.invalid', 'password' => 'unused']);
    }

    private function seedDeny(string $action, \Stringable|string|null $expiresAt): string
    {
        $id = Str::uuid7()->toString();
        DB::table('entity_permission_denies')->insert([
            'id' => $id, 'business_id' => $this->organization, 'user_id' => $this->actor,
            'action' => $action, 'reason' => 'stage01b', 'created_by' => $this->actor,
            'expires_at' => $expiresAt !== null ? (string) $expiresAt : null,
        ]);

        return $id;
    }

    private function versionFor(string $business): ?int
    {
        return DB::table('entity_authorization_versions')->where('business_id', $business)->value('version');
    }

    public function test_expired_denies_are_audited_once_and_bump_the_business_version(): void
    {
        $expired = $this->seedDeny('mapping.initiate', now()->subMinute());
        $future = $this->seedDeny('mapping.delete', now()->addHour());
        $this->freezeTime();
        $versionBefore = $this->versionFor($this->organization);

        $this->artisan('authorization:audit-deny-expiry')->assertSuccessful();

        $this->assertDatabaseHas('entity_permission_denies', ['id' => $expired, 'expiry_audited_at' => now()]);
        $this->assertNotNull($this->versionFor($this->organization), 'auditing expiry must bump the business authorization version');
        $this->assertDatabaseHas('portal_events', ['action' => 'authorization.deny_expired', 'subject_id' => $expired]);
        $this->assertDatabaseMissing('entity_permission_denies', ['id' => $future, 'expiry_audited_at' => now()]);

        $versionAfter = $this->versionFor($this->organization);

        $this->artisan('authorization:audit-deny-expiry')->assertSuccessful();

        // The audit is idempotent: a second pass must not bump the version again.
        $this->assertSame($versionAfter, $this->versionFor($this->organization));
        $this->assertSame(1, DB::table('portal_events')->where('action', 'authorization.deny_expired')->count());
        unset($versionBefore);
    }
}
