<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Stringable;
use Tests\TestCase;

/**
 * The delegation writer applies a temporal ceiling: a stored delegation is exercisable only
 * while its own `ends_at` is in the future. An expired delegation must not keep authority
 * alive through the effective-authority gate, on the listing gate or on the direct-access
 * approval route that accepts a delegated actor.
 */
final class DelegationExpiryTest extends TestCase
{
    use RefreshDatabase;

    private string $portal;

    private string $organization;

    private string $shop;

    private string $tenant;

    private string $issuerId;

    private string $recipientId;

    private string $grantId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->portal = (string) Str::uuid7();
        DB::table('business_identities')->insert(['id' => $this->portal, 'kind' => 'Main Portal', 'professional_name' => 'MP']);
        DB::table('portal_installation')->where('id', 1)->update(['stage' => 'ready', 'portal_id' => $this->portal]);

        $this->organization = (string) Str::uuid7();
        DB::table('business_identities')->insert(['id' => $this->organization, 'kind' => 'Organization', 'professional_name' => 'Org']);
        $this->shop = (string) Str::uuid7();
        DB::table('business_identities')->insert(['id' => $this->shop, 'kind' => 'Shop', 'professional_name' => 'Shop', 'parent_id' => $this->organization]);
        $this->tenant = (string) Str::uuid7();
        DB::table('customer_tenants')->insert(['id' => $this->tenant, 'organization_id' => $this->organization, 'provider_id' => $this->portal]);

        $this->issuerId = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $this->issuerId, 'code' => 'DC0001', 'email' => 'dc1@test.invalid', 'password' => 'unused']);
        DB::table('portal_grants')->insert(['user_id' => $this->issuerId, 'business_id' => $this->portal, 'permission' => 'organization_users.manage']);
        DB::table('entity_user_scopes')->insert(['user_id' => $this->issuerId, 'business_id' => $this->portal]);

        $this->recipientId = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $this->recipientId, 'code' => 'DC0002', 'email' => 'dc2@test.invalid', 'password' => 'unused']);
        DB::table('customer_accounts')->insert(['user_id' => $this->recipientId, 'tenant_id' => $this->tenant, 'state' => 'Active']);
        DB::table('customer_business_associations')->insert(['user_id' => $this->recipientId, 'business_id' => $this->shop, 'active' => true]);
        DB::table('customer_business_scopes')->insert(['user_id' => $this->recipientId, 'business_id' => $this->shop]);

        $this->grantId = (string) Str::uuid7();
    }

    private function seedGrant(Stringable|string|null $endsAt = null, Stringable|string|null $startsAt = null, bool $revoked = false): void
    {
        DB::table('organization_access_delegations')->insert([
            'id' => $this->grantId, 'tenant_id' => $this->tenant, 'business_id' => $this->shop,
            'recipient_id' => $this->recipientId, 'granted_by' => $this->issuerId,
            'allowed_actions' => json_encode(['mapping.initiate'], JSON_THROW_ON_ERROR),
            'starts_at' => $startsAt !== null ? (string) $startsAt : now()->subMinute()->toDateTimeString(),
            'ends_at' => $endsAt !== null ? (string) $endsAt : now()->addHour()->toDateTimeString(),
            'revoked_at' => $revoked ? now()->subMinute()->toDateTimeString() : null,
        ]);
    }

    private function recipientSeesDelegation(): bool
    {
        $this->actingAs(User::findOrFail($this->recipientId));

        return $this->getJson('/api/v1/organization-access-delegations')->assertOk()->json('0.id') === $this->grantId;
    }

    public function test_live_delegation_remains_exercisable_until_its_end(): void
    {
        $this->seedGrant();
        $this->freezeTime();

        $this->assertTrue($this->recipientSeesDelegation(), 'a live delegation must be exercisable');

        $this->travel(59)->minutes();
        $this->assertTrue($this->recipientSeesDelegation(), 'a delegation must stay exercisable just before it ends');

        $this->travel(2)->minutes();
        $this->assertFalse($this->recipientSeesDelegation(), 'a delegation past its ends_at must stop conferring authority');
    }

    public function test_an_already_expired_delegation_confers_no_authority(): void
    {
        $this->seedGrant(now()->subMinute());

        $this->assertFalse($this->recipientSeesDelegation());
    }

    public function test_a_delegation_that_has_not_started_confers_no_authority_yet(): void
    {
        $this->freezeTime();
        $this->seedGrant(now()->addHour()->addMinute(), now()->addMinute());

        $this->assertFalse($this->recipientSeesDelegation(), 'a delegation must not confer authority before its starts_at');

        $this->travel(1)->minutes();
        $this->assertTrue($this->recipientSeesDelegation(), 'a delegation becomes exercisable at its starts_at');
    }

    public function test_a_revoked_delegation_confers_no_authority(): void
    {
        $this->seedGrant(revoked: true);

        $this->assertFalse($this->recipientSeesDelegation(), 'a revoked delegation must stop conferring authority even while its window is live');
    }
}
