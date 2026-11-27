<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

require __DIR__.'/../../backend/vendor/autoload.php';
$app = require __DIR__.'/../../backend/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'pgsql' || DB::connection()->getDatabaseName() !== 'cbms_group_eb_fresh') {
    throw new RuntimeException('AUTH25 accounts fixture requires cbms_group_eb_fresh PostgreSQL.');
}
$command = $argv[1] ?? '';
$input = json_decode($argv[2] ?? '{}', true, flags: JSON_THROW_ON_ERROR);

function code(): string
{
    do { $value = 'AQ'.str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT); }
    while (DB::table('users')->where('code', $value)->exists());
    return $value;
}

$result = DB::transaction(function () use ($command, $input): array {
    if ($command === 'create') {
        $portal = DB::table('portal_installation')->where(['id' => 1, 'stage' => 'ready'])->value('portal_id');
        if (! is_string($portal)) throw new RuntimeException('Installed ready portal required.');
        $provider = (string) Str::uuid7();
        $organization = (string) Str::uuid7();
        $shop = (string) Str::uuid7();
        $tenant = (string) Str::uuid7();
        DB::table('business_identities')->insert([
            ['id' => $provider, 'kind' => 'Sub-Portal', 'professional_name' => 'AUTH25 Accounts Provider '.substr($provider, -8), 'operational_state' => 'Active'],
            ['id' => $organization, 'kind' => 'Organization', 'professional_name' => 'AUTH25 Accounts Organization '.substr($organization, -8), 'operational_state' => 'Active'],
            ['id' => $shop, 'kind' => 'Shop', 'professional_name' => 'AUTH25 Accounts Shop '.substr($shop, -8), 'parent_id' => $organization, 'operational_state' => 'Active'],
        ]);
        DB::table('customer_tenants')->insert(['id' => $tenant, 'organization_id' => $organization, 'provider_id' => $provider]);
        DB::table('provider_credential_defaults')->insert(['provider_id' => $provider, 'mode' => 'otp']);
        $users = [];
        foreach (['admin', 'reviewer', 'outsider'] as $name) {
            $id = (string) Str::uuid7(); $userCode = code(); $email = strtolower($userCode).'@auth25.example.test';
            DB::table('users')->insert(['id' => $id, 'code' => $userCode, 'email' => $email, 'password' => Hash::make('Auth25-Accounts-Password-879!')]);
            DB::table('entity_user_scopes')->insert(['user_id' => $id, 'business_id' => $portal]);
            $permissions = $name === 'admin' ? ['organization_users.manage', 'provider_users.manage', 'service_provider.migrate'] : [];
            foreach ($permissions as $permission) DB::table('portal_grants')->insert(['user_id' => $id, 'business_id' => $portal, 'permission' => $permission]);
            $users[$name] = ['id' => $id, 'code' => $userCode, 'email' => $email];
        }
        // A second provider gives migration and cross-provider binding checks a real target.
        $destination = (string) Str::uuid7();
        DB::table('business_identities')->insert(['id' => $destination, 'kind' => 'Sub-Portal', 'professional_name' => 'AUTH25 Accounts Destination '.substr($destination, -8), 'operational_state' => 'Active']);
        DB::table('provider_credential_defaults')->insert(['provider_id' => $destination, 'mode' => 'otp']);
        return compact('portal', 'provider', 'destination', 'organization', 'shop', 'tenant', 'users');
    }
    $f = $input['fixture'] ?? [];
    if (! isset($f['organization']) || ! str_starts_with((string) DB::table('business_identities')->where('id', $f['organization'])->value('professional_name'), 'AUTH25 Accounts ')) {
        throw new RuntimeException('Refusing an unscoped accounts fixture.');
    }
    if ($command === 'state') {
        $userIds = DB::table('users')->whereIn('code', array_column($f['users'], 'code'))->pluck('id');
        return [
            'users' => DB::table('users')->whereIn('id', $userIds)->get()->all(),
            'customer_accounts' => DB::table('customer_accounts')->whereIn('user_id', $userIds)->get()->all(),
            'provider_accounts' => DB::table('provider_accounts')->whereIn('user_id', $userIds)->get()->all(),
            'organization_setups' => DB::table('organization_user_setups')->whereIn('user_id', $userIds)->get()->all(),
            'provider_setups' => DB::table('provider_user_setups')->whereIn('user_id', $userIds)->get()->all(),
            'events' => DB::table('portal_events')->whereIn('subject_id', $userIds)->orderBy('recorded_at')->get()->all(),
        ];
    }
    if ($command === 'assert-boundary') {
        $foreign = $f['foreign'] ?? $f['tenant'];
        return ['foreign_accounts' => DB::table('customer_accounts')->where('tenant_id', $foreign)->count(), 'foreign_provider_accounts' => DB::table('provider_accounts')->where('provider_id', $f['destination'])->count()];
    }
    throw new RuntimeException('Unknown accounts fixture command.');
});
echo json_encode($result, JSON_THROW_ON_ERROR);
