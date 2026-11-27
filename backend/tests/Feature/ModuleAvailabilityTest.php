<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Approval\ApprovalPolicyChanges;
use App\Approval\ApprovalPolicySources;
use App\Commercial\EffectiveEntitlements;
use App\Commercial\ModuleAvailability;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class ModuleAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_registered_types_and_authorized_overrides_affect_module_entitlements(): void
    {
        $portal = $this->business('Main Portal');
        $organization = $this->business('Organization');
        $shop = $this->business('Shop', $organization);
        $another = $this->business('Shop', $organization);
        DB::table('portal_installation')->where('id', 1)->update(['portal_id' => $portal, 'stage' => 'ready']);
        $actor = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $actor, 'code' => 'AA9101', 'email' => 'modules@example.test', 'password' => 'unused']);
        DB::table('entity_user_scopes')->insert(['business_id' => $portal, 'user_id' => $actor]);
        $base = '/api/v1/commercial';
        $module = 'test_module';
        // Fixture models development-time registration; no runtime registration endpoint exists.
        DB::table('commercial_entitlement_definitions')->insert(['code' => 'test.module', 'name' => 'Test feature', 'type' => 'feature', 'composition' => 'any']);
        DB::table('business_module_definitions')->insert(['code' => $module, 'name' => 'Test module', 'feature_code' => 'test.module']);
        DB::table('business_module_applicability')->insert(['module_code' => $module, 'entity_kind' => 'Shop', 'available' => false]);
        $this->getJson($base.'/modules')->assertUnauthorized();
        $this->actingAs(User::findOrFail($actor))->getJson($base.'/modules')->assertForbidden();
        DB::table('portal_grants')->insert(['business_id' => $portal, 'user_id' => $actor, 'permission' => 'commercial.manage']);
        $this->getJson($base.'/modules')->assertOk()->assertJsonCount(1, 'data');
        $availability = $base.'/modules/'.$module.'/availability/';
        $enable = ['available' => true, 'expected_version' => 1, 'reason' => 'Enable supported type'];
        $this->putJson($availability.'Organization', $enable)->assertUnprocessable();
        $path = $base.'/businesses/'.$shop.'/modules/'.$module;
        $grant = ['decision' => 'grant', 'expected_version' => 0, 'reason' => 'Complimentary access'];
        $this->putJson($path, $grant)->assertUnprocessable();
        $this->putJson($availability.'Shop', $enable)->assertOk()->assertJsonPath('version', 2);
        $this->putJson($availability.'Shop', $enable)->assertConflict();
        $this->putJson($base.'/businesses/'.$organization.'/modules/'.$module, $grant)->assertUnprocessable();
        $this->putJson($path, $grant)->assertOk()->assertJsonPath('version', 1);
        $resolver = app(EffectiveEntitlements::class);
        $this->assertContains('test.module', $resolver->forBusiness($shop)['feature_codes']);
        $this->assertNotContains('test.module', $resolver->forBusiness($another)['feature_codes']);
        $resolver->requireModule($shop, $module);
        $this->getJson($base.'/businesses/'.$shop.'/modules')->assertOk()->assertJsonPath('data.0.effective', true);
        $this->putJson($availability.'Shop', [...$enable, 'available' => false, 'expected_version' => 2])->assertOk();
        $this->assertNotContains('test.module', $resolver->forBusiness($shop)['feature_codes']);
        try {
            $resolver->requireModule($shop, $module);
            $this->fail('The disabled module remained available.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->putJson($availability.'Shop', [...$enable, 'expected_version' => 3])->assertOk();
        $this->putJson($path, [...$grant, 'decision' => 'inherit', 'expected_version' => 1])->assertOk()->assertJsonPath('version', 2);
        $this->assertNotContains('test.module', $resolver->forBusiness($shop)['feature_codes']);
        $this->assertSame(['test.module' => true], ModuleAvailability::apply($shop, 'Shop', ['test.module' => true]));
        $this->putJson($path, [...$grant, 'decision' => 'restrict', 'expected_version' => 2])->assertOk()->assertJsonPath('version', 3);
        $this->assertSame(['unrelated.feature' => true], ModuleAvailability::apply($shop, 'Shop', ['test.module' => true, 'unrelated.feature' => true]));
        $this->putJson($path, $grant)->assertConflict();
        $this->assertDatabaseHas('portal_events', ['action' => 'commercial.module_override_changed', 'subject_id' => $shop, 'actor_id' => $actor]);
    }

    public function test_type_availability_and_individual_override_have_independent_approval_and_stale_protection(): void
    {
        $portal = $this->business('Main Portal');
        $organization = $this->business('Organization');
        $shop = $this->business('Shop', $organization);
        DB::table('portal_installation')->where('id', 1)->update(['portal_id' => $portal, 'stage' => 'ready']);
        $operations = [ApprovalPolicySources::MODULE_AVAILABILITY, ApprovalPolicySources::MODULE_OVERRIDE];
        $actor = $this->portalUser($portal, 'AA9111', ['commercial.manage', ApprovalPolicyChanges::MANAGE]);
        $reviewers = [
            $this->portalUser($portal, 'AA9112', [ApprovalPolicyChanges::CONFIGURATION_REVIEW_PERMISSIONS[$operations[0]]]),
            $this->portalUser($portal, 'AA9113', [ApprovalPolicyChanges::CONFIGURATION_REVIEW_PERMISSIONS[$operations[1]]]),
        ];
        DB::table('commercial_entitlement_definitions')->insert(['code' => 'test.config', 'name' => 'Test feature', 'type' => 'feature', 'composition' => 'any']);
        DB::table('business_module_definitions')->insert(['code' => 'test_config', 'name' => 'Test module', 'feature_code' => 'test.config']);
        DB::table('business_module_applicability')->insert(['module_code' => 'test_config', 'entity_kind' => 'Shop', 'available' => false]);
        $this->actingAs($actor);
        foreach ($operations as $i => $operation) {
            $this->putJson('/api/v1/authorization/operation-policies/'.$portal.'/'.$operation, ['expected_version' => 0,
                'reason' => 'Independent commercial approval', 'expiry_minutes' => null,
                'stages' => [['reviewers' => [$reviewers[$i]->id], 'required' => 1]]])->assertOk();
        }
        $base = '/api/v1/authorization/configuration-requests/'.$portal.'/';
        $availability = '/api/v1/commercial/modules/test_config/availability/Shop';
        $override = '/api/v1/commercial/businesses/'.$shop.'/modules/test_config';
        $id = $this->putJson($availability, ['available' => true, 'expected_version' => 1, 'reason' => 'Enable supported module'])->assertStatus(202)->json('id');
        $this->assertDatabaseHas('business_module_applicability', ['module_code' => 'test_config', 'available' => false, 'version' => 1]);
        $this->actingAs($reviewers[1])->postJson($base.$operations[0].'/'.$id.'/decision', ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($reviewers[0])->postJson($base.$operations[0].'/'.$id.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $grant = $this->actingAs($actor)->putJson($override, ['decision' => 'grant', 'expected_version' => 0, 'reason' => 'Complimentary entitlement'])->assertStatus(202)->json('id');
        $this->assertDatabaseMissing('business_module_overrides', ['business_id' => $shop, 'module_code' => 'test_config']);
        $disable = $this->putJson($availability, ['available' => false, 'expected_version' => 2, 'reason' => 'Disable supported type'])->assertStatus(202)->json('id');
        $this->actingAs($reviewers[0])->postJson($base.$operations[0].'/'.$disable.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->actingAs($reviewers[1])->postJson($base.$operations[1].'/'.$grant.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'invalidated');
        $this->assertDatabaseMissing('business_module_overrides', ['business_id' => $shop, 'module_code' => 'test_config']);
        $this->assertNotContains('test.config', app(EffectiveEntitlements::class)->forBusiness($shop)['feature_codes']);
    }

    private function portalUser(string $portal, string $code, array $permissions): User
    {
        $user = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $user, 'code' => $code, 'email' => $code.'@example.test', 'password' => 'unused']);
        DB::table('entity_user_scopes')->insert(['business_id' => $portal, 'user_id' => $user]);
        foreach ($permissions as $permission) {
            DB::table('portal_grants')->insert(['business_id' => $portal, 'user_id' => $user, 'permission' => $permission]);
        }

        return User::findOrFail($user);
    }

    private function business(string $kind, ?string $parent = null): string
    {
        $id = (string) Str::uuid7();
        DB::table('business_identities')->insert(['id' => $id, 'kind' => $kind, 'professional_name' => $kind, 'parent_id' => $parent]);

        return $id;
    }
}
