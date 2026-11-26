<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

final class CredentialSerializationTest extends TestCase
{
    public function test_user_serialization_does_not_expose_password_or_future_credential_columns(): void
    {
        $user = new User;
        $user->forceFill(['id' => 'user', 'code' => 'AA0000', 'email' => 'test@example.test', 'password' => 'test-hash', 'otp_hash' => 'test-otp', 'remember_token' => 'test-token', 'future_secret' => 'test-secret']);
        self::assertSame(['id' => 'user', 'code' => 'AA0000', 'email' => 'test@example.test'], $user->toArray());
        self::assertSame('test-hash', $user->getAuthPassword());
    }
}
