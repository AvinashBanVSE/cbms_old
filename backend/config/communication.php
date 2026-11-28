<?php

declare(strict_types=1);

use App\Communication\EmailTransport;
use App\Communication\OutboundMessage;

/*
 * Approved human-facing communication channels (Master Decisions 3.15.3, 3.15.5,
 * 4.11 Group B1). Email, SMS and WhatsApp are all approved; a channel is usable
 * only when it is both enabled here and has a verified transport configured.
 *
 * OTP (authentication proof) may use any enabled+verified channel. Temporary
 * Password delivery stays email-only (3.15.4). Optional business notifications
 * remain email-only here: the approved rules establish the channels generally
 * (4.11 B1) but the per-event consent/sensitivity policy for optional
 * notifications over SMS/WhatsApp is not established, so it is not invented.
 * Optional-notification routing remains a separate responsibility from delivery.
 *
 * A null provider means the channel is not yet connected to an external
 * provider; dispatch then fails closed rather than silently claiming success.
 */

return [
    /*
     * Channel purpose scope. OTP may use any enabled+verified channel. Temporary
     * Password stays email-only (3.15.4). Optional business notifications remain
     * email-only: the per-event consent/sensitivity policy for SMS/WhatsApp is
     * not established, so it is not invented. `mobile_verification` proves
     * ownership of a mobile number, so it deliberately resolves ONLY on the
     * number's own channel (SMS/WhatsApp): delivering the code to the mailbox
     * would prove control of the inbox, not of the mobile, and would let an
     * attacker mark an unowned number verified (the takeover DEC-2 warns about).
     * Initial verification over SMS/WhatsApp therefore requires a connected
     * mobile transport; isolated test transports exercise the flow in dev.
     * Optional-notification routing remains a separate responsibility from delivery.
     */
    'channels' => [
        OutboundMessage::CHANNEL_EMAIL => [
            'enabled' => true,
            'transport' => 'email',
            'purpose' => ['otp', 'temporary_password', 'notification'],
        ],
        OutboundMessage::CHANNEL_SMS => [
            'enabled' => (bool) env('COMM_SMS_ENABLED', false),
            'transport' => 'sms',
            'provider' => env('COMM_SMS_PROVIDER'),
            'purpose' => ['otp', 'mobile_verification'],
        ],
        OutboundMessage::CHANNEL_WHATSAPP => [
            'enabled' => (bool) env('COMM_WHATSAPP_ENABLED', false),
            'transport' => 'whatsapp',
            'provider' => env('COMM_WHATSAPP_PROVIDER'),
            'purpose' => ['otp', 'mobile_verification'],
        ],
    ],

    /*
     * Provider credentials are read from the environment at dispatch time and
     * must never be committed or logged (3.15.8 / credential security).
     */
    'providers' => [
        'sms' => [
            'sender_id' => env('COMM_SMS_SENDER_ID'),
            'key' => env('COMM_SMS_KEY'),
        ],
        'whatsapp' => [
            'sender_number' => env('COMM_WHATSAPP_SENDER'),
            'key' => env('COMM_WHATSAPP_KEY'),
        ],
    ],

    /*
     * Transport classes per channel (provider-independent `ChannelTransport`
     * implementations). Email ships with the platform transport. SMS/WhatsApp
     * have no platform transport until an authorized provider integration is
     * added, so they resolve to nothing and fail closed as `unavailable`. A
     * transport class may be bound here for a connected provider or replaced
     * with an isolated fake in tests; selecting a provider is out of scope.
     */
    'transports' => [
        OutboundMessage::CHANNEL_EMAIL => EmailTransport::class,
    ],

    /*
     * Bounded retry budget for a transient failure. Only `transient_failure`
     * outcomes are retried, and `ambiguous` is never replayed.
     */
    'max_attempts' => 3,
];
