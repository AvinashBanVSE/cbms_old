<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Communication\ChannelTransport;
use App\Communication\DeliveryOutcome;
use App\Communication\OutboundMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MobileVerificationTransport implements ChannelTransport
{
    public static ?OutboundMessage $message = null;

    public function send(OutboundMessage $message, string $recipient): DeliveryOutcome
    {
        self::$message = $message;

        return DeliveryOutcome::Sent;
    }
}

final class FailedMobileVerificationTransport implements ChannelTransport
{
    public function send(OutboundMessage $message, string $recipient): DeliveryOutcome
    {
        return DeliveryOutcome::Rejected;
    }
}

final class MobileVerificationTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'test-only-strong-password-123';

    protected function setUp(): void
    {
        parent::setUp();
        MobileVerificationTransport::$message = null;
        Config::set('communication.channels.sms.enabled', true);
        Config::set('communication.channels.sms.provider', 'isolated-test-sms');
        Config::set('communication.transports.sms', MobileVerificationTransport::class);
        Config::set('communication.max_attempts', 1);
    }

    public function test_successful_code_verification_marks_the_exact_mobile_verified(): void
    {
        $id = $this->user('MV1234', 'mobile@example.test', '9876543210');
        $this->actingAs(User::findOrFail($id));

        $this->postJson('/api/v1/me/mobile-verification/prepare', [
            'password' => self::PASSWORD,
            'channel' => 'sms',
        ])->assertOk()->assertJson(['status' => 'sent']);

        $message = MobileVerificationTransport::$message;
        self::assertNotNull($message);
        self::assertSame(OutboundMessage::PURPOSE_MOBILE_VERIFICATION, $message->purpose);
        self::assertSame('+919876543210', $message->recipient());
        preg_match('/\b([0-9]{6})\b/', $message->body, $matches);

        $this->postJson('/api/v1/me/mobile-verification/confirm', [
            'password' => self::PASSWORD,
            'code' => $matches[1],
        ])->assertOk()->assertJson(['status' => 'verified']);

        self::assertNotNull(DB::table('users')->where('id', $id)->value('mobile_verified_at'));
        $this->assertDatabaseHas('portal_events', ['subject_id' => $id, 'action' => 'account.mobile_verified']);
    }

    public function test_verification_code_is_single_use(): void
    {
        $id = $this->user('MV1235', 'mobile2@example.test', '9876543211');
        $this->actingAs(User::findOrFail($id));
        $this->postJson('/api/v1/me/mobile-verification/prepare', [
            'password' => self::PASSWORD, 'channel' => 'sms',
        ])->assertOk();
        preg_match('/\b([0-9]{6})\b/', MobileVerificationTransport::$message?->body ?? '', $matches);
        $payload = ['password' => self::PASSWORD, 'code' => $matches[1]];

        $this->postJson('/api/v1/me/mobile-verification/confirm', $payload)->assertOk();
        $this->postJson('/api/v1/me/mobile-verification/confirm', $payload)->assertConflict();
    }

    public function test_number_change_makes_pending_code_stale(): void
    {
        $id = $this->user('MV1236', 'mobile3@example.test', '9876543212');
        $this->actingAs(User::findOrFail($id));
        $this->postJson('/api/v1/me/mobile-verification/prepare', [
            'password' => self::PASSWORD, 'channel' => 'sms',
        ])->assertOk();
        preg_match('/\b([0-9]{6})\b/', MobileVerificationTransport::$message?->body ?? '', $matches);

        $this->putJson('/api/v1/me/login-identifiers', [
            'password' => self::PASSWORD, 'mobile_number' => '9876543213',
        ])->assertOk();
        $this->postJson('/api/v1/me/mobile-verification/confirm', [
            'password' => self::PASSWORD, 'code' => $matches[1],
        ])->assertConflict();
        self::assertNull(DB::table('users')->where('id', $id)->value('mobile_verified_at'));
    }

    public function test_expired_code_is_rejected_without_verifying_the_mobile(): void
    {
        $id = $this->user('MV1238', 'mobile5@example.test', '9876543215');
        $this->actingAs(User::findOrFail($id));
        $this->postJson('/api/v1/me/mobile-verification/prepare', [
            'password' => self::PASSWORD, 'channel' => 'sms',
        ])->assertOk();
        preg_match('/\b([0-9]{6})\b/', MobileVerificationTransport::$message?->body ?? '', $matches);
        $pending = session('pending_mobile_verification');
        session(['pending_mobile_verification' => [...$pending, 'expires_at' => now()->subSecond()->timestamp]]);

        $this->postJson('/api/v1/me/mobile-verification/confirm', [
            'password' => self::PASSWORD, 'code' => $matches[1],
        ])->assertConflict();
        self::assertNull(DB::table('users')->where('id', $id)->value('mobile_verified_at'));
    }

    public function test_failed_delivery_does_not_create_a_pending_verification_proof(): void
    {
        $id = $this->user('MV1239', 'mobile6@example.test', '9876543216');
        Config::set('communication.transports.sms', FailedMobileVerificationTransport::class);
        $this->actingAs(User::findOrFail($id));

        $this->postJson('/api/v1/me/mobile-verification/prepare', [
            'password' => self::PASSWORD, 'channel' => 'sms',
        ])->assertServiceUnavailable();

        $this->postJson('/api/v1/me/mobile-verification/confirm', [
            'password' => self::PASSWORD, 'code' => '123456',
        ])->assertConflict();
        self::assertNull(DB::table('users')->where('id', $id)->value('mobile_verified_at'));
    }

    public function test_existing_verified_number_cannot_start_a_new_verification(): void
    {
        $id = $this->user('MV1237', 'mobile4@example.test', '9876543214');
        DB::table('users')->where('id', $id)->update(['mobile_verified_at' => now()]);
        $this->actingAs(User::findOrFail($id));

        $this->postJson('/api/v1/me/mobile-verification/prepare', [
            'password' => self::PASSWORD, 'channel' => 'sms',
        ])->assertConflict();
        self::assertNull(MobileVerificationTransport::$message);
    }

    private function user(string $code, string $email, string $mobile): string
    {
        $id = Str::uuid7()->toString();
        DB::table('users')->insert([
            'id' => $id,
            'code' => $code,
            'email' => $email,
            'mobile_number' => $mobile,
            'password' => Hash::make(self::PASSWORD),
        ]);

        return $id;
    }
}
