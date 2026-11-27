<?php

declare(strict_types=1);

use App\Approval\ApprovalPolicyChanges;
use App\Authorization\EntityRoleAccess;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

require __DIR__.'/../../backend/vendor/autoload.php';
$app = require __DIR__.'/../../backend/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'pgsql' || DB::connection()->getDatabaseName() !== 'cbms_group_eb_fresh') {
    throw new RuntimeException('Authority acceptance requires the disposable cbms_group_eb_fresh PostgreSQL database.');
}
$command = $argv[1] ?? '';
$input = json_decode($argv[2] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
$result = DB::transaction(function () use ($command, $input): array {
    if ($command === 'create') {
        $portal = DB::table('portal_installation')->where(['id' => 1, 'stage' => 'ready'])->value('portal_id');
        if ($portal === null) {
            throw new RuntimeException('An installed portal is required; this fixture never installs or resets it.');
        }
        $organization = (string) Str::uuid7();
        $business = (string) Str::uuid7();
        $sibling = (string) Str::uuid7();
        $label = 'AUTH25 Authority '.substr($business, -12);
        foreach ([$organization => 'Organization', $business => 'Shop', $sibling => 'Distributor'] as $id => $kind) {
            DB::table('business_identities')->insert(['id' => $id, 'kind' => $kind, 'professional_name' => $label.' '.$kind,
                'parent_id' => $kind === 'Organization' ? null : $organization, 'operational_state' => 'Active']);
        }
        $tenant = (string) Str::uuid7();
        DB::table('customer_tenants')->insert(['id' => $tenant, 'organization_id' => $organization, 'provider_id' => $portal]);
        $users = [];
        foreach (['manager', 'reviewer', 'second', 'target', 'clearer', 'clearReviewer', 'outsider'] as $name) {
            do {
                $code = 'AT'.random_int(0, 9999);
                $code = 'AT'.str_pad(substr($code, 2), 4, '0', STR_PAD_LEFT);
            } while (DB::table('users')->where('code', $code)->exists());
            $id = (string) Str::uuid7();
            $email = strtolower($code).'@authority.example.test';
            DB::table('users')->insert(['id' => $id, 'code' => $code, 'email' => $email, 'password' => Hash::make('Auth25-Authority-Password-879!')]);
            $users[$name] = compact('id', 'code', 'email');
            if (in_array($name, ['target', 'clearer', 'clearReviewer'], true)) {
                DB::table('customer_accounts')->insert(['user_id' => $id, 'tenant_id' => $tenant, 'state' => 'Active']);
                foreach ([$organization, $business, $sibling] as $entity) {
                    DB::table('customer_business_associations')->insert(['user_id' => $id, 'business_id' => $entity, 'active' => true]);
                    if ($name !== 'target' || $entity !== $sibling) {
                        DB::table('customer_business_scopes')->insert(['user_id' => $id, 'business_id' => $entity]);
                    }
                }
                $actions = match ($name) {
                    'clearer' => ['data_clearance.manage'],
                    'clearReviewer' => array_values(EntityRoleAccess::CLEARANCE_REVIEW_PERMISSIONS),
                    default => [],
                };
                foreach ($actions as $action) {
                    DB::table('customer_permissions')->insert(['user_id' => $id, 'business_id' => $business, 'action' => $action]);
                }
            } else {
                DB::table('entity_user_scopes')->insert(['user_id' => $id, 'business_id' => $portal]);
                $permissions = match ($name) {
                    'manager' => ['organization_users.manage', 'organization_roles.approval_policy', 'authorization_scope.manage', 'authorization_scope.future'],
                    'reviewer', 'second' => [...array_values(EntityRoleAccess::ROLE_REVIEW_PERMISSIONS), ...array_values(EntityRoleAccess::RESTRICTION_REVIEW_PERMISSIONS), 'authorization_scope.approve', ApprovalPolicyChanges::ACTION_REVIEW_PERMISSIONS['direct_access']],
                    default => [],
                };
                foreach ($permissions as $permission) {
                    DB::table('portal_grants')->insert(['user_id' => $id, 'business_id' => $portal, 'permission' => $permission]);
                }
            }
        }
        foreach (['assign', 'edit', 'revoke', 'deny_remove', 'deny_expiry', 'deny_exception', 'scope', 'user_clearance', 'role_clearance', 'direct_access'] as $operation) {
            $anchor = $operation === 'scope' ? $organization : $business;
            $reviewer = str_contains($operation, 'clearance') ? $users['clearReviewer']['id'] : $users['reviewer']['id'];
            $reviewers = $operation === 'assign' ? [$reviewer, $users['second']['id']] : [$reviewer];
            DB::table('role_approval_policies')->insert(['business_id' => $anchor, 'operation' => $operation,
                'stages' => json_encode([['reviewers' => $reviewers, 'required' => $operation === 'assign' ? 2 : 1]], JSON_THROW_ON_ERROR)]);
        }
        $role = (string) Str::uuid7();
        $roleName = 'Authority worker '.substr($role, -8);
        DB::table('organization_business_roles')->insert(['id' => $role, 'business_id' => $business, 'name' => $roleName, 'version' => 1]);
        DB::table('organization_role_permissions')->insert(['role_id' => $role, 'action' => 'mapping.history.view']);
        if ($input['assigned'] ?? false) {
            DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $users['target']['id']]);
        }
        $records = [];
        foreach (range(1, 2) as $_) {
            $participant = (string) Str::uuid7();
            DB::table('business_identities')->insert(['id' => $participant, 'kind' => 'Distributor', 'professional_name' => $label.' Record participant', 'parent_id' => $organization, 'operational_state' => 'Active']);
            $id = (string) Str::uuid7();
            DB::table('distributor_shop_mappings')->insert(['id' => $id, 'shop_id' => $business, 'distributor_id' => $participant, 'state' => 'Active', 'mapping_type' => 'distributor_shop']);
            $records[] = $id;
        }
        return compact('portal', 'organization', 'business', 'sibling', 'label', 'tenant', 'users', 'role', 'roleName', 'records');
    }
    $f = $input['fixture'];
    if (! str_starts_with((string) DB::table('business_identities')->where('id', $f['business'])->value('professional_name'), 'AUTH25 Authority ')) {
        throw new RuntimeException('Refusing access outside authority fixture.');
    }
    if ($command === 'state') {
        $result = [];
        foreach (['organization_business_roles', 'entity_permission_denies', 'authorization_restriction_changes', 'entity_deny_exceptions', 'user_clearance_grants', 'authorization_clearance_changes', 'authorization_role_clearance_changes'] as $table) {
            $result[$table] = DB::table($table)->where('business_id', $f['business'])->get()->all();
        }
        foreach (['entity_role_changes', 'organization_role_assignments', 'organization_role_permissions', 'entity_role_grant_limits', 'role_clearance_grants'] as $table) {
            $result[$table] = DB::table($table)->where('role_id', $f['role'])->get()->all();
        }
        foreach (['authorization_scope_profiles', 'customer_business_scopes', 'authorization_scope_exclusions', 'customer_permissions', 'authorization_scope_changes'] as $table) {
            $result[$table] = DB::table($table)->where('user_id', $f['users']['target']['id'])->get()->all();
        }
        $changes = DB::table('entity_role_changes')->where('role_id', $f['role'])->pluck('id');
        $result['entity_role_votes'] = DB::table('entity_role_votes')->whereIn('change_id', $changes)->get()->all();
        return $result;
    }
    if ($command === 'mutate') {
        switch ($input['mutation']) {
            case 'reviewer-permission':
            case 'recorded-reviewer-permission':
                $name = $input['mutation'] === 'reviewer-permission' ? 'second' : 'reviewer';
                DB::table('portal_grants')->where(['user_id' => $f['users'][$name]['id'], 'business_id' => $f['portal'], 'permission' => 'entity_roles.review_assignment'])->delete();
                break;
            case 'requester-authority':
                DB::table('portal_grants')->where(['user_id' => $f['users']['manager']['id'], 'business_id' => $f['portal'], 'permission' => 'organization_users.manage'])->delete();
                break;
            case 'policy':
                DB::table('role_approval_policies')->where(['business_id' => $f['business'], 'operation' => 'assign'])->increment('version');
                break;
            case 'request':
                DB::table('entity_role_changes')->where(['role_id' => $f['role'], 'status' => 'pending'])->update(['reason' => 'Tampered frozen request']);
                break;
            case 'beneficiary-scope':
                DB::table('customer_business_scopes')->where(['business_id' => $f['business'], 'user_id' => $f['users']['target']['id']])->delete();
                break;
            case 'clearance-epoch':
                DB::table('customer_accounts')->where('user_id', $f['users']['target']['id'])->increment('session_version');
                break;
            default:
                throw new RuntimeException('Unknown mutation');
        }
        return [];
    }
    throw new RuntimeException('Unknown fixture operation');
});
echo json_encode($result, JSON_THROW_ON_ERROR);
