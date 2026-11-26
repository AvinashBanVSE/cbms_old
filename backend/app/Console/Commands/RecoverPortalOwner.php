<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Accounts\PortalOwnerAccount;
use App\Accounts\PortalOwnerRecovery;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class RecoverPortalOwner extends Command
{
    protected $signature = 'portal:recover-owner {code : Existing Owner User Code} {operation : password, mfa, authority, suspend or restore}';

    protected $description = 'Recover only the existing Main Portal Owner from an authorized interactive server console';

    public function handle(PortalOwnerRecovery $recovery): int
    {
        $code = (string) $this->argument('code');
        $operation = (string) $this->argument('operation');
        if (! $this->input->isInteractive() || preg_match('/^[A-Z]{2}[0-9]{4}$/D', $code) !== 1 || ! in_array($operation, PortalOwnerRecovery::OPERATIONS, true)) {
            $this->error('An interactive console, valid Owner User Code and supported operation are required.');

            return self::FAILURE;
        }
        $this->warn('This operation invalidates the Owner’s sessions and user-bound tokens. Restore does not change credentials; recover compromised credentials before restoring access. Authority recovery restores the administrative entry point and portal scope, which may also restore retained scoped rights.');
        if ($this->ask('Type the Owner User Code again to confirm') !== $code || ! $this->confirm('Execute '.$operation.' for the existing Owner?')) {
            return self::FAILURE;
        }
        $password = null;
        if ($operation === 'password') {
            $password = $this->secret('New password', false);
            if (! is_string($password) || $password !== $this->secret('Confirm new password', false)) {
                $this->error('The passwords do not match.');

                return self::FAILURE;
            }
        }
        $target = null;
        $business = null;
        try {
            $installation = PortalOwnerAccount::binding()->first(['owner_user_id', 'portal_id']);
            $business = $installation?->portal_id;
            $target = $installation === null ? null : DB::table('users')->where(['id' => $installation->owner_user_id, 'code' => $code])->value('id');
            $recovery->execute($code, $operation, $password);
        } catch (Throwable) {
            // Do not render SQL bindings, validation input or any credential to the terminal/log.
            try {
                DB::table('portal_events')->insert([
                    'id' => Str::uuid7()->toString(), 'actor_id' => null, 'subject_id' => $target,
                    'action' => 'portal_owner.recovery_failed', 'recorded_at' => now(),
                    'details' => json_encode(['operation' => $operation, 'source' => 'console', 'business_id' => $business, 'target_code' => $code, 'result' => 'failure'], JSON_THROW_ON_ERROR),
                ]);
            } catch (Throwable) {
                $this->error('Recovery failure audit is unavailable. Inspect the database from the authorized console.');
            }
            $this->error('Recovery failed. No recovery changes were committed. Check the account, catalogue state and password policy.');

            return self::FAILURE;
        }
        $this->info('Owner recovery operation completed. Existing credentials and authority outside the selected operation were retained.');

        return self::SUCCESS;
    }
}
