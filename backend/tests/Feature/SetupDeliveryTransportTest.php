<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Accounts\SetupDelivery;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class SetupDeliveryTransportTest extends TestCase
{
    public static function unsafeConfigurations(): array
    {
        return [
            'log' => [['transport' => 'log'], null],
            'array' => [['transport' => 'array'], null],
            'failover' => [['transport' => 'failover'], null],
            'round robin' => [['transport' => 'roundrobin'], null],
            'unknown' => [['transport' => 'custom'], null],
            'missing' => [[], null],
            'url override' => [['transport' => 'smtp', 'url' => 'smtp://example.test'], null],
            'mailer recipient override' => [['transport' => 'smtp', 'to' => ['address' => 'other@example.test']], null],
            'recipient override' => [['transport' => 'smtp'], ['address' => 'other@example.test']],
        ];
    }

    #[DataProvider('unsafeConfigurations')]
    public function test_unsafe_delivery_is_rejected_at_preflight_and_at_send(array $settings, ?array $recipient): void
    {
        config(['mail.default' => 'unsafe', 'mail.mailers.unsafe' => $settings, 'mail.to' => $recipient]);
        // No database fixture is necessary: unsafe configuration must stop before lookup.
        $this->assertFalse(SetupDelivery::send('unused', 'AA0000', null, '123456'));
        try {
            SetupDelivery::requireMailer();
            $this->fail('Unsafe credential transport was accepted.');
        } catch (HttpException $exception) {
            $this->assertSame(503, $exception->getStatusCode());
        }
    }

    public static function copyOverrides(): array
    {
        return [
            'global cc' => ['cc', false],
            'global bcc' => ['bcc', false],
            'mailer cc' => ['cc', true],
            'mailer bcc' => ['bcc', true],
        ];
    }

    #[DataProvider('copyOverrides')]
    public function test_credential_delivery_rejects_additional_recipient_configuration(string $key, bool $perMailer): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.url' => null]);
        config([($perMailer ? 'mail.mailers.smtp.' : 'mail.').$key => ['address' => 'copy@example.test']]);
        $this->assertFalse(SetupDelivery::send('unused', 'AA0000', null, '123456'));
        try {
            SetupDelivery::requireMailer();
            $this->fail('Additional credential recipient was accepted.');
        } catch (HttpException $exception) {
            $this->assertSame(503, $exception->getStatusCode());
        }
    }

    public function test_delivery_rechecks_configuration_after_successful_preflight(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.url' => null, 'mail.to' => null]);
        SetupDelivery::requireMailer();
        config(['mail.default' => 'log']);
        $this->assertFalse(SetupDelivery::send('unused', 'AA0000', null, '123456'));
    }
}
