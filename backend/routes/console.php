<?php

declare(strict_types=1);

use App\Accounts\ExpiredSetupProofs;
use App\Authorization\RestrictionChanges;
use App\Commercial\SubscriptionRenewal;
use App\Communication\BusinessNotifications;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('commercial:renew-subscriptions', function (): void {
    app(SubscriptionRenewal::class)->runAutomatic();
})->purpose('Prepare and activate explicitly authorized automatic Subscription renewals');

Schedule::command('commercial:renew-subscriptions')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('authorization:audit-deny-expiry', function (): void {
    app(RestrictionChanges::class)->auditExpired();
})->purpose('Audit scheduled restriction expiry without changing its effective time');

Schedule::command('authorization:audit-deny-expiry')->everyMinute()->withoutOverlapping();

Artisan::command('accounts:purge-expired-setup-proofs', function (): void {
    ExpiredSetupProofs::purge();
})->purpose('Remove expired setup and recovery proof material without changing account state');

Schedule::command('accounts:purge-expired-setup-proofs')->everyMinute()->withoutOverlapping();

Artisan::command('notifications:deliver', function (): void {
    BusinessNotifications::deliverPending();
})->purpose('Deliver configured business event notifications');

Schedule::command('notifications:deliver')->everyMinute()->withoutOverlapping();
