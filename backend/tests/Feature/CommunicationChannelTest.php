<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Accounts\SetupDelivery;
use App\Communication\ChannelTransport;
use App\Communication\DeliveryOutcome;
use App\Communication\MessageDispatcher;
use App\Communication\OutboundMessage;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Recording fake transport: simulates delivery without a live provider. */
final class RecordingTransport implements ChannelTransport
{
    public static ?string $lastRecipient = null;

    public function send(OutboundMessage $message, string $recipient): DeliveryOutcome
    {
        self::$lastRecipient = $recipient;

        return DeliveryOutcome::Sent;
    }
}

/** Flaky fake transport: returns a configured outcome, counting attempts. */
final class FlakyTransport implements ChannelTransport
{
    public static DeliveryOutcome $outcome = DeliveryOutcome::TransientFailure;

    public static int $attempts = 0;

    public static ?int $succeedOnAttempt = null;

    public function send(OutboundMessage $message, string $recipient): DeliveryOutcome
    {
        self::$attempts++;
        if (self::$succeedOnAttempt !== null && self::$attempts >= self::$succeedOnAttempt) {
            return DeliveryOutcome::Sent;
        }

        return self::$outcome;
    }
}

/** Approved multi-channel communication infrastructure (Master Decisions 3.15, 4.11 B1). */
final class CommunicationChannelTest extends TestCase
{
    public static function linkContent(): array
    {
        return [
            'https url' => ['Set your password at https://cbm.test/setup'],
            'http url' => ['Visit http://cbm.test'],
            'bare www' => ['Open www.cbm.test to continue'],
            'html anchor' => ['<a href="https://cbm.test">continue</a>'],
            'markdown link' => ['[continue](https://cbm.test)'],
        ];
    }

    #[DataProvider('linkContent')]
    public function test_dispatcher_rejects_url_or_link_content(string $content): void
    {
        $this->assertFalse(MessageDispatcher::contentAllowed($content));
    }

    public static function cleanContent(): array
    {
        return [
            'otp text' => ['Your CBM verification code is 123456.'],
            'code with digits' => ['One-time code: 987654. It expires in 5 minutes.'],
            'plain sentence' => ['Open the CBM application and select Set up account.'],
            'punctuation' => ['Your code is 123-456 (valid once).'],
        ];
    }

    #[DataProvider('cleanContent')]
    public function test_dispatcher_allows_link_free_content(string $content): void
    {
        $this->assertTrue(MessageDispatcher::contentAllowed($content));
    }

    public function test_temporary_password_is_email_only_even_when_sms_is_enabled(): void
    {
        $this->verifyEmail();
        $this->enableSms();
        $this->assertSame([OutboundMessage::CHANNEL_EMAIL], MessageDispatcher::allowedChannels(OutboundMessage::PURPOSE_TEMPORARY_PASSWORD));
    }

    public function test_mobile_verification_is_limited_to_mobile_channels(): void
    {
        $this->verifyEmail();
        $this->enableSms();
        $this->enableWhatsapp();

        $this->assertSame(
            [OutboundMessage::CHANNEL_SMS, OutboundMessage::CHANNEL_WHATSAPP],
            MessageDispatcher::allowedChannels(OutboundMessage::PURPOSE_MOBILE_VERIFICATION),
        );
    }

    public function test_otp_may_use_email_sms_and_whatsapp_when_enabled_and_verified(): void
    {
        $this->verifyEmail();
        $this->enableSms();
        $this->enableWhatsapp();
        $this->assertSame(
            [OutboundMessage::CHANNEL_EMAIL, OutboundMessage::CHANNEL_SMS, OutboundMessage::CHANNEL_WHATSAPP],
            MessageDispatcher::allowedChannels(OutboundMessage::PURPOSE_OTP),
        );
    }

    public function test_sms_is_not_available_without_a_verified_provider(): void
    {
        // Enabled in config, but no provider connected: must not be offered.
        Config::set('communication.channels.sms.enabled', true);
        Config::set('communication.channels.sms.provider', null);
        $this->assertNotContains(OutboundMessage::CHANNEL_SMS, MessageDispatcher::allowedChannels(OutboundMessage::PURPOSE_OTP));
    }

    public function test_disabled_otp_channel_is_not_offered(): void
    {
        Config::set('communication.channels.sms.enabled', false);
        Config::set('communication.channels.sms.provider', 'approved-sms');
        $this->assertNotContains(OutboundMessage::CHANNEL_SMS, MessageDispatcher::allowedChannels(OutboundMessage::PURPOSE_OTP));
    }

    public function test_resolve_channel_prefers_enabled_verified_channels_with_valid_handles(): void
    {
        $this->verifyEmail();
        $this->enableSms();
        $this->enableWhatsapp();
        $handles = [
            OutboundMessage::CHANNEL_EMAIL => 'user@example.test',
            OutboundMessage::CHANNEL_SMS => '+919876543210',
            OutboundMessage::CHANNEL_WHATSAPP => '+919876543210',
        ];
        $this->assertSame(OutboundMessage::CHANNEL_EMAIL, MessageDispatcher::resolveChannel(OutboundMessage::PURPOSE_OTP, $handles));
    }

    public function test_invalid_handle_does_not_select_a_channel(): void
    {
        $this->enableSms();
        // A malformed mobile number must not be able to select the SMS channel.
        $this->assertNull(MessageDispatcher::resolveChannel(OutboundMessage::PURPOSE_OTP, [
            OutboundMessage::CHANNEL_SMS => '98765',
        ]));
    }

    public function test_dispatch_fails_closed_when_no_channel_can_carry_the_purpose(): void
    {
        Config::set('communication.channels.sms.enabled', false);
        $sent = MessageDispatcher::dispatch(new OutboundMessage(
            OutboundMessage::CHANNEL_SMS,
            OutboundMessage::PURPOSE_OTP,
            [OutboundMessage::CHANNEL_SMS => '+919876543210'],
            'CBM verification',
            'Your code is 123456.',
        ));
        $this->assertFalse($sent);
    }

    public function test_dispatch_never_sends_link_content_even_on_a_verified_channel(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'smtp', 'url' => null]]);
        $sent = MessageDispatcher::dispatch(new OutboundMessage(
            OutboundMessage::CHANNEL_EMAIL,
            OutboundMessage::PURPOSE_OTP,
            [OutboundMessage::CHANNEL_EMAIL => 'user@example.test'],
            'CBM verification',
            'Set your password at https://cbm.test/setup',
        ));
        $this->assertFalse($sent);
    }

    public function test_dispatch_rejects_unsupported_channel_or_purpose(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new OutboundMessage('fax', OutboundMessage::PURPOSE_OTP, [], 's', 'b');
    }

    public function test_dispatch_rejects_unknown_purpose(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new OutboundMessage(OutboundMessage::CHANNEL_EMAIL, 'newsletter', [], 's', 'b');
    }

    /** Mobile verification is independent of format validity: an unverified number must not be offered. */
    public function test_unverified_mobile_number_is_never_offered_as_sms_or_whatsapp_handle(): void
    {
        $reflection = new \ReflectionMethod(SetupDelivery::class, 'handles');
        $reflection->setAccessible(true);

        $unverified = (object) ['email' => 'user@example.test', 'mobile_number' => '9876543210', 'mobile_verified_at' => null];
        $handles = $reflection->invoke(null, $unverified);
        $this->assertArrayHasKey(OutboundMessage::CHANNEL_EMAIL, $handles);
        $this->assertArrayNotHasKey(OutboundMessage::CHANNEL_SMS, $handles);
        $this->assertArrayNotHasKey(OutboundMessage::CHANNEL_WHATSAPP, $handles);

        // Normalization alone is not verification: only an authoritative instant makes it eligible.
        $verified = (object) ['email' => 'user@example.test', 'mobile_number' => '9876543210', 'mobile_verified_at' => now()];
        $verifiedHandles = $reflection->invoke(null, $verified);
        $this->assertSame('+919876543210', $verifiedHandles[OutboundMessage::CHANNEL_SMS]);
        $this->assertSame('+919876543210', $verifiedHandles[OutboundMessage::CHANNEL_WHATSAPP]);
    }

    /** A provider-independent fake transport proves executable dispatch without a live provider. */
    public function test_dispatch_carries_messages_through_a_bound_channel_transport(): void
    {
        $this->verifyEmail();
        Config::set('communication.transports.email', RecordingTransport::class);
        $sent = MessageDispatcher::dispatch(new OutboundMessage(
            OutboundMessage::CHANNEL_EMAIL,
            OutboundMessage::PURPOSE_OTP,
            [OutboundMessage::CHANNEL_EMAIL => 'user@example.test'],
            'CBM verification',
            'Your code is 123456.',
        ));
        $this->assertTrue($sent);
        $this->assertSame('user@example.test', RecordingTransport::$lastRecipient);
    }

    public function test_transient_failure_is_retried_within_a_bounded_budget(): void
    {
        $this->verifyEmail();
        Config::set('communication.transports.email', FlakyTransport::class);
        FlakyTransport::$outcome = DeliveryOutcome::TransientFailure;
        FlakyTransport::$attempts = 0;
        Config::set('communication.max_attempts', 3);

        $sent = MessageDispatcher::dispatch(new OutboundMessage(
            OutboundMessage::CHANNEL_EMAIL,
            OutboundMessage::PURPOSE_OTP,
            [OutboundMessage::CHANNEL_EMAIL => 'user@example.test'],
            'CBM verification',
            'Your code is 123456.',
        ));
        $this->assertFalse($sent);
        $this->assertSame(3, FlakyTransport::$attempts, 'Transient failure must be retried up to the budget only.');
    }

    public function test_transient_failure_recovers_within_the_budget(): void
    {
        $this->verifyEmail();
        Config::set('communication.transports.email', FlakyTransport::class);
        FlakyTransport::$outcome = DeliveryOutcome::TransientFailure;
        FlakyTransport::$succeedOnAttempt = 2;
        FlakyTransport::$attempts = 0;
        Config::set('communication.max_attempts', 3);

        $sent = MessageDispatcher::dispatch(new OutboundMessage(
            OutboundMessage::CHANNEL_EMAIL,
            OutboundMessage::PURPOSE_OTP,
            [OutboundMessage::CHANNEL_EMAIL => 'user@example.test'],
            'CBM verification',
            'Your code is 123456.',
        ));
        $this->assertTrue($sent);
        $this->assertSame(2, FlakyTransport::$attempts);
    }

    public function test_ambiguous_delivery_is_never_replayed(): void
    {
        $this->verifyEmail();
        Config::set('communication.transports.email', FlakyTransport::class);
        FlakyTransport::$outcome = DeliveryOutcome::Ambiguous;
        FlakyTransport::$attempts = 0;
        Config::set('communication.max_attempts', 3);

        $sent = MessageDispatcher::dispatch(new OutboundMessage(
            OutboundMessage::CHANNEL_EMAIL,
            OutboundMessage::PURPOSE_OTP,
            [OutboundMessage::CHANNEL_EMAIL => 'user@example.test'],
            'CBM verification',
            'Your code is 123456.',
        ));
        // An ambiguous send must be abandoned on the first attempt: the provider's
        // acceptance state is unknown, so replaying could deliver a duplicate.
        $this->assertFalse($sent);
        $this->assertSame(1, FlakyTransport::$attempts, 'Ambiguous delivery must never be replayed.');
    }

    public function test_permanent_rejection_is_not_retried(): void
    {
        $this->verifyEmail();
        Config::set('communication.transports.email', FlakyTransport::class);
        FlakyTransport::$outcome = DeliveryOutcome::Rejected;
        FlakyTransport::$attempts = 0;
        Config::set('communication.max_attempts', 3);

        $sent = MessageDispatcher::dispatch(new OutboundMessage(
            OutboundMessage::CHANNEL_EMAIL,
            OutboundMessage::PURPOSE_OTP,
            [OutboundMessage::CHANNEL_EMAIL => 'user@example.test'],
            'CBM verification',
            'Your code is 123456.',
        ));
        $this->assertFalse($sent);
        $this->assertSame(1, FlakyTransport::$attempts, 'A permanent rejection must not be retried.');
    }

    public function test_sms_delivery_fails_closed_with_no_bound_transport(): void
    {
        // An SMS transport may be bound in tests to prove provider-independent
        // behavior, but the platform binds none: without an authorized provider
        // integration it stays unavailable and reports no success.
        $this->enableSms();
        Config::set('communication.transports.sms', null);
        $sent = MessageDispatcher::dispatch(new OutboundMessage(
            OutboundMessage::CHANNEL_SMS,
            OutboundMessage::PURPOSE_OTP,
            [OutboundMessage::CHANNEL_SMS => '+919876543210'],
            'CBM verification',
            'Your code is 123456.',
        ));
        $this->assertFalse($sent);
    }

    public function test_sms_delivery_routes_through_a_bound_provider_independent_transport(): void
    {
        // Isolated fake transport: proves the provider-independent contract executes
        // end to end. This is simulated delivery, not a real provider integration.
        $this->enableSms();
        Config::set('communication.transports.sms', RecordingTransport::class);
        $sent = MessageDispatcher::dispatch(new OutboundMessage(
            OutboundMessage::CHANNEL_SMS,
            OutboundMessage::PURPOSE_OTP,
            [OutboundMessage::CHANNEL_SMS => '+919876543210'],
            'CBM verification',
            'Your code is 123456.',
        ));
        $this->assertTrue($sent);
        $this->assertSame('+919876543210', RecordingTransport::$lastRecipient);
    }

    private function verifyEmail(): void
    {
        // A real SMTP transport (not a dev capture, not a URL) counts as verified.
        config(['mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'smtp', 'url' => null], 'mail.to' => null]);
    }

    private function enableSms(): void
    {
        Config::set('communication.channels.sms.enabled', true);
        Config::set('communication.channels.sms.provider', 'approved-sms');
    }

    private function enableWhatsapp(): void
    {
        Config::set('communication.channels.whatsapp.enabled', true);
        Config::set('communication.channels.whatsapp.provider', 'approved-wa');
    }
}
