<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$connection = DB::connection();
if (! app()->environment('testing') || $connection->getDriverName() !== 'pgsql'
    || $connection->getDatabaseName() !== 'cbms_group_eb_fresh'
    || $connection->getConfig('host') !== '127.0.0.1' || (string) $connection->getConfig('port') !== '5432') {
    throw new RuntimeException('Only the exact disposable PostgreSQL testing database is permitted.');
}
$command = $argv[1] ?? '';
$input = json_decode($argv[2] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
$result = DB::transaction(function () use ($command, $input): array {
    if ($command === 'create') {
        $portal = DB::table('portal_installation')->where(['id' => 1, 'stage' => 'ready'])->value('portal_id');
        if (! is_string($portal)) {
            throw new RuntimeException('Ready foundation installation required; no reset or installation is performed.');
        }
        $ids = [];
        foreach (['source' => 'Sub-Portal', 'destination' => 'Sub-Portal', 'organization' => 'Organization', 'siblingOrganization' => 'Organization', 'shop' => 'Shop'] as $name => $kind) {
            $ids[$name] = (string) Str::uuid7();
            DB::table('business_identities')->insert(['id' => $ids[$name], 'kind' => $kind,
                'parent_id' => $name === 'shop' ? $ids['organization'] : null,
                'professional_name' => 'AUTH25 Accounts '.substr($ids[$name], -12), 'operational_state' => 'Active']);
        }
        foreach (['tenant' => 'organization', 'siblingTenant' => 'siblingOrganization'] as $name => $organization) {
            $ids[$name] = (string) Str::uuid7();
            DB::table('customer_tenants')->insert(['id' => $ids[$name], 'organization_id' => $ids[$organization], 'provider_id' => $ids['source']]);
        }
        foreach ([$ids['source'], $ids['destination']] as $provider) {
            DB::table('provider_credential_defaults')->insert(['provider_id' => $provider, 'mode' => 'otp']);
        }
        $users = [];
        foreach (['administrator', 'reviewer', 'customer', 'provider'] as $name) {
            do {
                $code = 'AC'.random_int(1000, 9999);
            } while (DB::table('users')->where('code', $code)->exists());
            $id = (string) Str::uuid7();
            $email = strtolower($code).'@accounts.example.test';
            DB::table('users')->insert(['id' => $id, 'code' => $code, 'email' => $email, 'password' => Hash::make('Auth25-Account-Password-879!')]);
            if (in_array($name, ['administrator', 'reviewer'], true)) {
                DB::table('entity_user_scopes')->insert(['user_id' => $id, 'business_id' => $portal]);
                $actions = $name === 'administrator' ? ['organization_users.manage', 'provider_users.manage', 'service_provider.migrate']
                    : ['approval_operations.review_account_restore', 'approval_operations.review_account_provision', 'approval_operations.review_account_recovery'];
                foreach ($actions as $permission) {
                    DB::table('portal_grants')->insert(['user_id' => $id, 'business_id' => $portal, 'permission' => $permission]);
                }
            } elseif ($name === 'customer') {
                DB::table('customer_accounts')->insert(['user_id' => $id, 'tenant_id' => $ids['tenant'], 'state' => 'Active']);
                DB::table('customer_business_associations')->insert(['user_id' => $id, 'business_id' => $ids['shop'], 'active' => true]);
                DB::table('customer_business_scopes')->insert(['user_id' => $id, 'business_id' => $ids['shop']]);
                DB::table('customer_permissions')->insert(['user_id' => $id, 'business_id' => $ids['shop'], 'action' => 'mapping.initiate']);
            } else {
                DB::table('provider_accounts')->insert(['user_id' => $id, 'provider_id' => $ids['source'], 'state' => 'Active']);
                DB::table('entity_user_scopes')->insert(['user_id' => $id, 'business_id' => $ids['source']]);
                DB::table('provider_account_permissions')->insert(['user_id' => $id, 'permission' => 'provider.organizations.view']);
            }
            $users[$name] = compact('id', 'code', 'email');
        }
        foreach ([$ids['organization'], $ids['source'], $ids['shop']] as $business) {
            foreach (['account_restore', 'account_provision', 'account_recovery'] as $operation) {
                DB::table('role_approval_policies')->insert(['business_id' => $business, 'operation' => $operation,
                    'stages' => json_encode([['reviewers' => [$users['reviewer']['id']], 'required' => 1]], JSON_THROW_ON_ERROR)]);
            }
        }

        return $ids + compact('portal', 'users');
    }
    if ($command === 'state') {
        $user = $input['user'] ?? null;

        return ['customer' => DB::table('customer_accounts')->where('user_id', $user)->first(),
            'provider' => DB::table('provider_accounts')->where('user_id', $user)->first(),
            'permissions' => DB::table('customer_permissions')->where('user_id', $user)->get(),
            'providerPermissions' => DB::table('provider_account_permissions')->where('user_id', $user)->get(),
            'association' => DB::table('customer_business_associations')->where('user_id', $user)->first(),
            'setup' => DB::table('organization_user_setups')->where('user_id', $user)->first(),
            'user' => DB::table('users')->where('email', $input['email'] ?? '')->first(['id', 'code', 'email']),
            'tenants' => DB::table('customer_tenants')->whereIn('id', $input['tenants'] ?? [])->get(),
            'migrations' => DB::table('service_provider_migrations')->where('source_id', $input['source'] ?? null)->get(),
            'events' => DB::table('portal_events')->where('subject_id', $user)->orderBy('recorded_at')->pluck('action')];
    }
    throw new RuntimeException('Unknown account fixture command.');
});
echo json_encode($result, JSON_THROW_ON_ERROR);
