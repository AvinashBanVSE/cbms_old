<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Authorization\AuthorizationBoundary;
use App\Authorization\AuthorizationEvaluator;
use App\Authorization\EffectiveGrants;
use App\Authorization\EntityRoleAccess;
use App\Authorization\TrustedOwnership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class TrustedOwnershipTest extends TestCase
{
    use RefreshDatabase;

    public function test_shared_owner_is_a_live_id_relationship_not_a_name_match(): void
    {
        $first = $this->business('Organization');
        $second = $this->business('Organization');
        $owner = $this->owner();
        $other = $this->owner();
        $this->link($first, $owner);
        $this->link($second, $other);
        $this->assertFalse(TrustedOwnership::sharesOwner($first, $second));
        $this->link($second, $owner);
        $this->assertTrue(TrustedOwnership::sharesOwner($first, $second));
        $this->assertFalse(TrustedOwnership::identicalNonEmptySets(TrustedOwnership::ownerIds($first), TrustedOwnership::ownerIds($second)));
        DB::table('ownership_links')->where(['business_id' => $second, 'owner_id' => $owner])->delete();
        $this->assertFalse(TrustedOwnership::sharesOwner($first, $second));
    }

    public function test_common_owner_does_not_create_customer_membership_or_scope(): void
    {
        $portal = $this->business('Main Portal');
        $first = $this->business('Organization');
        $second = $this->business('Organization');
        $owner = $this->owner();
        $this->link($first, $owner);
        $this->link($second, $owner);
        $tenant = (string) Str::uuid7();
        $user = (string) Str::uuid7();
        DB::table('customer_tenants')->insert(['id' => $tenant, 'organization_id' => $first, 'provider_id' => $portal]);
        DB::table('users')->insert(['id' => $user, 'code' => 'OW0001', 'email' => 'owner-test@example.invalid', 'password' => 'unused']);
        DB::table('customer_accounts')->insert(['user_id' => $user, 'tenant_id' => $tenant, 'state' => 'Active']);
        DB::table('customer_business_associations')->insert(['user_id' => $user, 'business_id' => $first, 'active' => true]);
        DB::table('customer_business_scopes')->insert(['user_id' => $user, 'business_id' => $first]);
        $this->assertTrue(TrustedOwnership::sharesOwner($first, $second));
        $this->assertTrue(AuthorizationBoundary::allows($user, $first));
        $this->assertFalse(AuthorizationBoundary::allows($user, $second));

        // Even invalid cross-tenant provisioning rows cannot convert ownership into authority.
        DB::table('customer_business_associations')->insert(['user_id' => $user, 'business_id' => $second, 'active' => true]);
        DB::table('customer_business_scopes')->insert(['user_id' => $user, 'business_id' => $second]);
        foreach ([$first, $second] as $business) {
            DB::table('customer_permissions')->insert(['user_id' => $user, 'business_id' => $business, 'action' => 'clients.activate']);
        }
        $access = app(EntityRoleAccess::class);
        $this->assertTrue($access->allows($user, $first, 'clients.activate'));
        $this->assertFalse($access->allows($user, $second, 'clients.activate'));
        $this->assertFalse(EffectiveGrants::for($user, $second)->where('grant.action', 'clients.activate')->exists());
    }

    public function test_live_mapped_owner_candidate_requires_both_relationships(): void
    {
        $first = $this->business('Organization');
        $second = $this->business('Organization');
        $distributor = $this->business('Distributor', $first);
        $shop = $this->business('Shop', $second);
        $owner = $this->owner();
        $other = $this->owner();
        $this->link($first, $owner);
        $this->link($distributor, $owner);
        $this->link($second, $other);
        $this->link($shop, $other);
        $mapping = (string) Str::uuid7();
        DB::table('distributor_shop_mappings')->insert([
            'id' => $mapping, 'distributor_id' => $distributor, 'shop_id' => $shop, 'state' => 'Active',
        ]);
        $this->assertFalse(TrustedOwnership::mappedDistributorShopSharesOwner($distributor, $shop));
        $this->link($second, $owner);
        $this->link($shop, $owner);
        $this->assertTrue(TrustedOwnership::mappedDistributorShopSharesOwner($distributor, $shop));
        // A live mapping and common owner still cannot create cross-Organization authority.
        $portal = $this->business('Main Portal');
        $tenant = (string) Str::uuid7();
        $user = (string) Str::uuid7();
        DB::table('customer_tenants')->insert(['id' => $tenant, 'organization_id' => $first, 'provider_id' => $portal]);
        DB::table('users')->insert(['id' => $user, 'code' => 'OW0002', 'email' => 'mapped-owner@example.invalid', 'password' => 'unused']);
        DB::table('customer_accounts')->insert(['user_id' => $user, 'tenant_id' => $tenant, 'state' => 'Active']);
        foreach ([$distributor, $shop] as $business) {
            DB::table('customer_business_associations')->insert(['user_id' => $user, 'business_id' => $business, 'active' => true]);
            DB::table('customer_business_scopes')->insert(['user_id' => $user, 'business_id' => $business]);
            DB::table('customer_permissions')->insert(['user_id' => $user, 'business_id' => $business, 'action' => 'mapping.history.view']);
        }
        $access = app(EntityRoleAccess::class);
        $this->assertTrue($access->allows($user, $distributor, 'mapping.history.view', $mapping));
        $this->assertFalse($access->allows($user, $shop, 'mapping.history.view', $mapping));
        $this->assertFalse(EffectiveGrants::for($user, $shop, $mapping)->where('grant.action', 'mapping.history.view')->exists());
        $evaluator = app(AuthorizationEvaluator::class);
        $this->assertNotNull($evaluator->mappingCatalogue($user, $distributor, $mapping));
        $this->assertNull($evaluator->mappingCatalogue($user, $shop, $mapping));
        $this->assertFalse(TrustedOwnership::mappedDistributorShopSharesOwner($shop, $distributor));
        DB::table('business_identities')->where('id', $second)->update(['operational_state' => 'Suspended']);
        $this->assertFalse(TrustedOwnership::mappedDistributorShopSharesOwner($distributor, $shop));
        DB::table('business_identities')->where('id', $second)->update(['operational_state' => 'Active']);
        DB::table('distributor_shop_mappings')->where('id', $mapping)->update(['state' => 'Terminated']);
        $this->assertFalse(TrustedOwnership::mappedDistributorShopSharesOwner($distributor, $shop));
        $this->assertTrue(TrustedOwnership::sharesOwner($distributor, $shop));
    }

    public function test_exact_owner_sets_reject_empty_duplicate_and_invalid_ids(): void
    {
        $a = (string) Str::uuid7();
        $b = (string) Str::uuid7();
        $this->assertTrue(TrustedOwnership::identicalNonEmptySets([$a, $b], [$b, $a]));
        $this->assertFalse(TrustedOwnership::identicalNonEmptySets([], []));
        $this->assertFalse(TrustedOwnership::identicalNonEmptySets([$a, $a], [$a, $a]));
        $this->assertFalse(TrustedOwnership::identicalNonEmptySets(['invalid'], ['invalid']));
        $this->assertFalse(TrustedOwnership::identicalNonEmptySets([$a], [$b]));
        $this->assertFalse(TrustedOwnership::sharesOwner('invalid', $a));
    }

    private function business(string $kind, ?string $parent = null): string
    {
        $id = (string) Str::uuid7();
        DB::table('business_identities')->insert(['id' => $id, 'kind' => $kind, 'professional_name' => $kind, 'parent_id' => $parent, 'operational_state' => 'Active']);

        return $id;
    }

    private function owner(): string
    {
        $id = (string) Str::uuid7();
        DB::table('ownership_holders')->insert(['id' => $id, 'name' => 'Same display name']);

        return $id;
    }

    private function link(string $business, string $owner): void
    {
        DB::table('ownership_links')->insert(['id' => (string) Str::uuid7(), 'business_id' => $business, 'owner_id' => $owner]);
    }
}
