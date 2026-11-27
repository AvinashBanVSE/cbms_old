<?php

declare(strict_types=1);

use App\Communication\BusinessNotifications;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

require __DIR__.'/../../backend/vendor/autoload.php';
$app = require __DIR__.'/../../backend/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
abort_unless(app()->environment('testing') && DB::connection()->getDatabaseName() === 'cbms_group_eb_fresh', 403);
$command = $argv[1];
$input = json_decode($argv[2] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
$result = [];
if ($command === 'create') {
    $provider = (string) Str::uuid7();
    $business = (string) Str::uuid7();
    $other = (string) Str::uuid7();
    foreach ([$provider => 'Sub-Portal', $business => 'Organization', $other => 'Organization'] as $id => $kind) {
        DB::table('business_identities')->insert(['id' => $id, 'kind' => $kind, 'professional_name' => 'AUTH25 Notifications '.substr($id, -8), 'operational_state' => 'Active']);
    }
    $users = [];
    foreach (['manager' => ['notifications.manage', 'entity_roles.manage'], 'recipient' => ['notifications.receive'], 'outsider' => ['notifications.manage', 'notifications.receive']] as $name => $actions) {
        $entity = $name === 'outsider' ? $other : $business;
        $tenant = DB::table('customer_tenants')->where('organization_id', $entity)->value('id');
        if ($tenant === null) {
            $tenant = (string) Str::uuid7();
            DB::table('customer_tenants')->insert(['id' => $tenant, 'organization_id' => $entity, 'provider_id' => $provider]);
        }
        do {
            $code = 'NT'.random_int(1000, 9999);
        } while (DB::table('users')->where('code', $code)->exists());
        $id = (string) Str::uuid7();
        $email = strtolower($code).'@example.test';
        DB::table('users')->insert(['id' => $id, 'code' => $code, 'email' => $email, 'password' => Hash::make('Auth25-Notification-Password-879!')]);
        DB::table('customer_accounts')->insert(['user_id' => $id, 'tenant_id' => $tenant, 'state' => 'Active']);
        DB::table('customer_business_associations')->insert(['user_id' => $id, 'business_id' => $entity, 'active' => true]);
        DB::table('customer_business_scopes')->insert(['user_id' => $id, 'business_id' => $entity]);
        foreach ($actions as $action) {
            DB::table('customer_permissions')->insert(['user_id' => $id, 'business_id' => $entity, 'action' => $action]);
        }
        $users[$name] = compact('id', 'code', 'email');
    }
    $role = (string) Str::uuid7();
    DB::table('organization_business_roles')->insert(['id' => $role, 'business_id' => $business, 'name' => 'AUTH25 Notification recipients']);
    DB::table('organization_role_assignments')->insert(['role_id' => $role, 'user_id' => $users['recipient']['id']]);
    $result = compact('business', 'other', 'users', 'role');
} elseif ($command === 'state') {
    $result = ['policies' => DB::table('business_notification_policies')->where('business_id', $input['business'])->get(),
        'deliveries' => DB::table('business_notification_deliveries')->where('business_id', $input['business'])->get(),
        'roles' => DB::table('organization_business_roles')->where('business_id', $input['business'])->get()];
} elseif ($command === 'fail-delivery') {
    config(['mail.default' => 'log']);
    BusinessNotifications::deliverPending();
    BusinessNotifications::deliverPending();
} elseif ($command === 'deliver') {
    $transport = new ArrayTransport;
    Mail::extend('memory-test', static fn () => $transport);
    config(['mail.default' => 'memory-test', 'mail.mailers.memory-test.transport' => 'memory-test']);
    BusinessNotifications::deliverPending();
    BusinessNotifications::deliverPending();
    $messages = [];
    foreach ($transport->messages() as $message) {
        $mail = $message->getOriginalMessage();
        $messages[] = ['to' => $mail->getTo()[0]->getAddress(), 'body' => $mail->getTextBody()];
    }
    $result = ['messages' => $messages];
} elseif ($command === 'remove-recipient-scope') {
    DB::table('customer_business_scopes')->where(['business_id' => $input['business'], 'user_id' => $input['user']])->delete();
} elseif ($command === 'duplicate-event') {
    DB::transaction(fn () => BusinessNotifications::record($input['business'], 'role.changed', $input['event']));
} else {
    throw new RuntimeException('Unknown fixture operation');
}
echo json_encode($result, JSON_THROW_ON_ERROR);
