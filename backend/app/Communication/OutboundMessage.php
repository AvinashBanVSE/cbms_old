<?php

declare(strict_types=1);

namespace App\Communication;

/**
 * A single human-facing outbound message routed to one recipient on one channel.
 *
 * The dispatcher owns the platform-wide prohibition on URLs and links
 * (Master Decisions 3.15.6 / 4.11), so a message can never carry one.
 */
final class OutboundMessage
{
    public const CHANNEL_EMAIL = 'email';

    public const CHANNEL_SMS = 'sms';

    public const CHANNEL_WHATSAPP = 'whatsapp';

    public const CHANNELS = [self::CHANNEL_EMAIL, self::CHANNEL_SMS, self::CHANNEL_WHATSAPP];

    /** Delivery purposes. Temporary Password is email-only; OTP may use any channel. */
    public const PURPOSE_OTP = 'otp';

    public const PURPOSE_TEMPORARY_PASSWORD = 'temporary_password';

    public const PURPOSE_NOTIFICATION = 'notification';

    /** Mobile-ownership verification code, carried only over the number's own channel. */
    public const PURPOSE_MOBILE_VERIFICATION = 'mobile_verification';

    public const PURPOSES = [
        self::PURPOSE_OTP,
        self::PURPOSE_TEMPORARY_PASSWORD,
        self::PURPOSE_NOTIFICATION,
        self::PURPOSE_MOBILE_VERIFICATION,
    ];

    /**
     * @param  array<string, string>  $identifiers  Recipient handles keyed by channel
     *                                              ('email' => address, 'sms'/'whatsapp' => E.164).
     */
    public function __construct(
        public readonly string $channel,
        public readonly string $purpose,
        public readonly array $identifiers,
        public readonly string $subject,
        public readonly string $body,
    ) {
        if (! in_array($this->channel, self::CHANNELS, true)) {
            throw new \InvalidArgumentException('Unsupported communication channel.');
        }
        if (! in_array($this->purpose, self::PURPOSES, true)) {
            throw new \InvalidArgumentException('Unsupported communication purpose.');
        }
    }

    /** The recipient handle for this message's channel, or null when unavailable. */
    public function recipient(): ?string
    {
        return $this->identifiers[$this->channel] ?? null;
    }
}
