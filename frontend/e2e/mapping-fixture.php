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
    throw new RuntimeException('Mapping acceptance requires the disposable cbms_group_eb_fresh PostgreSQL database.');
}

$command = $argv[1] ?? '';
$input = json_decode($argv[2] ?? '{}', true, flags: JSON_THROW_ON_ERROR);

$result = DB::transaction(function () use ($command, $input): array {
    if ($command === 'create') {
        $portal = DB::table('portal_installation')->where(['id' => 1, 'stage' => 'ready'])->value('portal_id');
        if (! is_string($portal)) {
            throw new RuntimeException('An installed portal is required; this fixture never installs or resets it.');
        }

        $organization = (string) Str::uuid7();
        $otherOrganization = (string) Str::uuid7();
        $shop = (string) Str::uuid7();
        $distributor = (string) Str::uuid7();
        $sibling = (string) Str::uuid7();
        foreach ([
            $organization => ['Organization', null],
            $shop => ['Shop', $organization],
            $distributor => ['Distributor', $organization],
            $sibling => ['Distributor', $organization],
            $otherOrganization => ['Organization', null],
        ] as $id => [$kind, $parent]) {
            DB::table('business_identities')->insert([
                'id' => $id, 'kind' => $kind, 'parent_id' => $parent,
                'professional_name' => 'AUTH25 Mapping '.substr($id, -8),
                'operational_state' => 'Active',
            ]);
        }
        $tenant = (string) Str::uuid7();
        DB::table('customer_tenants')->insert(['id' => $tenant, 'organization_id' => $organization, 'provider_id' => $portal]);

        $users = [];
        $permissions = [
            'shop' => [$shop, ['mapping.initiate', 'mapping.confirm', 'mapping.end', 'mapping.withdraw', 'mapping.history.view']],
            'distributor' => [$distributor, ['mapping.verify', 'mapping.reject']],
            'sibling' => [$sibling, ['mapping.verify']],
        ];
        foreach ($permissions as $name => [$business, $actions]) {
            do {
                $code = 'MP'.random_int(0, 9999);
                $code = 'MP'.str_pad(substr($code, 2), 4, '0', STR_PAD_LEFT);
            } while (DB::table('users')->where('code', $code)->exists());
            $id = (string) Str::uuid7();
            $email = strtolower($code).'@mapping.example.test';
            DB::table('users')->insert(['id' => $id, 'code' => $code, 'email' => $email, 'password' => Hash::make('Auth25-Mapping-Password-879!')]);
            DB::table('customer_accounts')->insert(['user_id' => $id, 'tenant_id' => $tenant, 'state' => 'Active']);
            DB::table('customer_business_associations')->insert(['user_id' => $id, 'business_id' => $business, 'active' => true]);
            DB::table('customer_business_scopes')->insert(['user_id' => $id, 'business_id' => $business]);
            foreach ($actions as $action) {
                DB::table('customer_permissions')->insert(['user_id' => $id, 'business_id' => $business, 'action' => $action]);
            }
            $users[$name] = compact('id', 'code', 'email');
        }

        return compact('portal', 'organization', 'otherOrganization', 'shop', 'distributor', 'sibling', 'users');
    }

    if ($command === 'state') {
        $fixture = $input['fixture'] ?? [];
        $ids = [$fixture['mapping'] ?? ''];
        $mapping = DB::table('distributor_shop_mappings')->whereIn('id', $ids)->first();
        return [
            'mapping' => $mapping,
            'history' => DB::table('distributor_shop_mapping_history')->whereIn('mapping_id', $ids)->orderByDesc('recorded_at')->get()->all(),
            'events' => DB::table('portal_events')->whereIn('subject_id', $ids)->orderBy('recorded_at')->get(['action'])->all(),
        ];
    }

    throw new RuntimeException('Unknown fixture operation.');
});

echo json_encode($result, JSON_THROW_ON_ERROR);
