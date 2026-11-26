<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The number-presentation family (negative_amount) shares the same organization jurisdiction
 * as the time and calendar families: a delegated editor may change only the organization it
 * was granted, and its scope must cover that organization before the editor is exercisable.
 */
final class OrganizationNumberPresentationTest extends TestCase
{
    use RefreshDatabase;

    private function business(string $kind, ?string $parent = null): string
    {
        $id = Str::uuid7()->toString();
        DB::table('business_identities')->insert([
            'id' => $id, 'kind' => $kind, 'professional_name' => $kind, 'parent_id' => $parent,
        ]);

        return $id;
    }

    public function test_delegated_editor_can_change_only_the_authorized_organization_number_format(): void
    {
        $portal = $this->business('Main Portal');
        $organization = $this->business('Organization');
        $other = $this->business('Organization');
        $tenant = Str::uuid7()->toString();
        $mainUser = Str::uuid7()->toString();
        $editor = Str::uuid7()->toString();
        DB::table('business_identities')->where('id', $organization)->update(['operational_state' => 'Active']);
        DB::table('portal_installation')->where('id', 1)->update(['stage' => 'ready', 'portal_id' => $portal]);
        DB::table('customer_tenants')->insert(['id' => $tenant, 'organization_id' => $organization, 'provider_id' => $portal]);
        foreach ([$mainUser => 'AA8896', $editor => 'AA8897'] as $id => $code) {
            DB::table('users')->insert(['id' => $id, 'email' => $code.'@example.test', 'code' => $code, 'password' => 'unused']);
        }
        DB::table('portal_grants')->insert(['user_id' => $mainUser, 'business_id' => $portal, 'permission' => 'global_business_settings.manage']);
        DB::table('entity_user_scopes')->insertOrIgnore(['user_id' => $mainUser, 'business_id' => $portal]);
        DB::table('customer_accounts')->insert(['user_id' => $editor, 'tenant_id' => $tenant, 'state' => 'Active']);
        $binding = ['user_id' => $editor, 'business_id' => $organization];
        DB::table('customer_business_associations')->insert([...$binding, 'active' => true]);

        $base = '/api/v1/global-business-settings/number-presentation';
        $organizationNumber = '/api/v1/organization-number-presentation/negative_amount';
        $access = $base.'/negative_amount/'.$organization.'/access';
        $grant = ['code' => 'AA8897', 'enabled' => true];

        $this->actingAs(User::findOrFail($editor));
        $this->getJson($organizationNumber)->assertForbidden();
        $this->postJson($access, $grant)->assertForbidden();

        $this->actingAs(User::findOrFail($mainUser));
        $this->postJson($base.'/negative_amount/'.$other.'/access', $grant)->assertNotFound();
        $this->postJson($access, $grant)->assertOk()->assertJsonPath('enabled', true);
        $this->postJson($base.'/negative_amount/'.$organization, [
            'negative_amount' => null, 'override_allowed' => true, 'locked' => false, 'expected_version' => 0,
        ])->assertOk();

        $this->actingAs(User::findOrFail($editor));
        $this->getJson($organizationNumber)->assertForbidden();
        DB::table('customer_business_scopes')->insert($binding);
        $this->getJson($organizationNumber)->assertOk()
            ->assertJsonPath('business_id', $organization)->assertJsonPath('can_manage', true);
        $this->getJson($base.'/negative_amount/'.$other)->assertForbidden();

        $this->postJson($organizationNumber, ['negative_amount' => 'minus', 'expected_version' => 1])
            ->assertOk()->assertJsonPath('effective.negative_amount', 'minus')->assertJsonPath('effective.source', 'organization');
        $this->assertDatabaseMissing('business_time_presentation', ['business_id' => $other]);

        $this->actingAs(User::findOrFail($mainUser));
        $this->postJson($access, [...$grant, 'enabled' => false, 'reason' => 'Revoke number editor'])
            ->assertOk()->assertJsonPath('enabled', false);
        $this->actingAs(User::findOrFail($editor));
        $this->getJson($organizationNumber)->assertForbidden();
    }
}
