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
    throw new RuntimeException('Catalogue acceptance requires disposable PostgreSQL cbms_group_eb_fresh.');
}
$input = json_decode($argv[2] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
$result = DB::transaction(function () use ($argv, $input): array {
    if (($argv[1] ?? '') === 'create') {
        $portal = DB::table('portal_installation')->where(['id' => 1, 'stage' => 'ready'])->value('portal_id');
        if (! is_string($portal)) {
            throw new RuntimeException('Run installation foundation before populated catalogue acceptance.');
        }
        $users = [];
        foreach (['manager', 'outsider'] as $name) {
            do {
                $code = 'CT'.str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
            } while (DB::table('users')->where('code', $code)->exists());
            $id = (string) Str::uuid7();
            $email = strtolower($code).'@catalogue.example.test';
            DB::table('users')->insert(['id' => $id, 'code' => $code, 'email' => $email, 'password' => Hash::make('Auth25-Catalogue-Password-879!')]);
            DB::table('entity_user_scopes')->insert(['user_id' => $id, 'business_id' => $portal]);
            if ($name === 'manager') {
                foreach (['organization_users.manage', 'service_catalogue.view'] as $permission) {
                    DB::table('portal_grants')->insert(['user_id' => $id, 'business_id' => $portal, 'permission' => $permission]);
                }
            }
            $users[$name] = compact('id', 'code', 'email');
        }

        return compact('portal', 'users');
    }
    if (($argv[1] ?? '') !== 'state' || ! in_array($input['code'] ?? '', ['mapping.initiate', 'mapping.history.view', 'service_catalogue.view'], true)) {
        throw new RuntimeException('Unsupported catalogue fixture inspection.');
    }
    $definition = DB::table('permission_definitions')->where('code', $input['code'])->first();

    return ['definition' => $definition,
        'applicability' => DB::table('permission_applicability')->where('permission_id', $definition->id)->orderBy('entity_kind')->get()->all(),
        'grants' => DB::table('customer_permissions')->where('action', $input['code'])->orderBy('user_id')->orderBy('business_id')->get()->all(),
        'portal_grants' => DB::table('portal_grants')->where('permission', $input['code'])->orderBy('user_id')->orderBy('business_id')->get()->all()];
});
echo json_encode($result, JSON_THROW_ON_ERROR);
