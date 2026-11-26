<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Accounts\CredentialProjection;
use PHPUnit\Framework\TestCase;

final class CredentialProjectionTest extends TestCase
{
    public function test_protocol_receipts_expose_only_the_intended_issued_secret(): void
    {
        $row = ['client_id' => 'client', 'tenant_id' => 'tenant', 'instance_id' => 'instance', 'code' => 'issued-code', 'activation_token' => 'issued-token', 'token_hash' => 'private', 'password' => 'private', 'otp_hash' => 'private'];
        self::assertSame(['client_id' => 'client', 'tenant_id' => 'tenant', 'code' => 'issued-code'], CredentialProjection::desktopCode($row));
        self::assertSame(['instance_id' => 'instance', 'tenant_id' => 'tenant', 'activation_token' => 'issued-token'], CredentialProjection::desktopActivation($row));
        self::assertSame(['instance_id' => 'instance', 'activation_token' => 'issued-token'], CredentialProjection::mobileActivation($row));
    }

    public function test_device_projection_never_includes_credentials_or_unknown_fields(): void
    {
        self::assertSame(['id' => 'instance', 'user_id' => null, 'state' => 'Active'], CredentialProjection::device([
            'id' => 'instance', 'user_id' => null, 'state' => 'Active', 'activation_token' => 'private',
            'token_hash' => 'private', 'code_digest' => 'private', 'future' => 'private', 'device_label' => ['secret' => 'private'],
        ]));
    }

    public function test_malformed_receipt_fails_closed(): void
    {
        $this->expectException(\LogicException::class);
        CredentialProjection::mobileActivation(['instance_id' => 'instance', 'activation_token' => ['private']]);
    }
}
