<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Accounts\BusinessOwnerAccounts;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

final class BindBusinessOwnerAccount extends Command
{
    protected $signature = 'accounts:bind-business-owner {business : Existing Organization or Sub-Portal UUID} {ownership : Existing ownership link UUID} {code : Existing account User Code} {--replace= : Exact previous account User Code}';

    protected $description = 'Explicitly designate an existing business Owner account without assigning permissions';

    public function handle(BusinessOwnerAccounts $accounts): int
    {
        $business = (string) $this->argument('business');
        $ownership = (string) $this->argument('ownership');
        $code = (string) $this->argument('code');
        $previous = $this->option('replace');
        if (! $this->input->isInteractive() || ! Str::isUuid($business) || ! Str::isUuid($ownership)
            || preg_match('/^[A-Z]{2}[0-9]{4}$/D', $code) !== 1 || ($previous !== null && preg_match('/^[A-Z]{2}[0-9]{4}$/D', (string) $previous) !== 1)) {
            $this->error('An interactive console and exact existing identifiers are required.');

            return self::FAILURE;
        }
        $this->warn('This designation changes hierarchical recovery jurisdiction, not legal ownership, permissions, credentials or sessions.');
        if ($this->ask('Type the new Owner User Code again') !== $code || ! $this->confirm('Apply the exact Owner account designation?')) {
            return self::FAILURE;
        }
        try {
            $accounts->bind($business, $ownership, $code, $previous === null ? null : (string) $previous);
        } catch (Throwable) {
            $this->error('Owner designation failed. Check the exact business, ownership link, account relationship and previous designation.');

            return self::FAILURE;
        }
        $this->info('Owner account designation saved. No permissions or credentials changed.');

        return self::SUCCESS;
    }
}
