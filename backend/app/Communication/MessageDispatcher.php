<?php

declare(strict_types=1);

namespace App\Communication;

use Illuminate\Support\Facades\Config;

/**
 * Central outbound-dispatch policy for every human-facing CBM message.
 *
 * Enforces the platform-wide prohibition on URLs and links (Master Decisions
 * 3.15.6 / 4.11) before any transport is selected, and resolves which approved
 * channel may carry a given purpose. Providers are never selected here.
 */
final class MessageDispatcher
{
    /**
     * Channels allowed for a delivery purpose, honouring enablement.
     *
     * @return list<string>
     */
    public static function allowedChannels(string $purpose): array
    {
        $allowed = [];
        foreach (Config::array('communication.channels', []) as $channel => $settings) {
            if (($settings['purpose'] ?? null) === null || ! in_array($purpose, (array) $settings['purpose'], true)) {
                continue;
            }
            if ($settings['enabled'] === true && self::channelVerified((string) $channel)) {
                $allowed[] = (string) $channel;
            }
        }

        return $allowed;
    }

    /** A channel is verified only when its transport is connected (never a URL or dev capture). */
    private static function channelVerified(string $channel): bool
    {
        $settings = Config::array('communication.channels.'.$channel, []);
        $transport = $settings['transport'] ?? null;
        if (! is_string($transport) || $transport === '') {
            return false;
        }

        return match ($transport) {
            'email' => ApprovedEmail::deliveryMailer() !== null,
            'sms', 'whatsapp' => is_string($settings['provider'] ?? null) && $settings['provider'] !== '',
            default => false,
        };
    }

    /**
     * Resolve the first available channel for a purpose from a recipient's handles.
     *
     * Channels are considered in the configured `communication.channels` order,
     * which is the only authorized priority; there is no separately approved
     * per-purpose channel ranking, so none is invented here.
     *
     * @param  array<string, string>  $identifiers  Handles keyed by channel.
     */
    public static function resolveChannel(string $purpose, array $identifiers): ?string
    {
        foreach (self::allowedChannels($purpose) as $channel) {
            $handle = $identifiers[$channel] ?? null;
            if (is_string($handle) && self::validHandle($channel, $handle)) {
                return $channel;
            }
        }

        return null;
    }

    /** Reject malformed recipient handles so a bad value can never select a channel. */
    public static function validHandle(string $channel, string $handle): bool
    {
        return match ($channel) {
            OutboundMessage::CHANNEL_EMAIL => filter_var($handle, FILTER_VALIDATE_EMAIL) !== false,
            OutboundMessage::CHANNEL_SMS, OutboundMessage::CHANNEL_WHATSAPP => preg_match('/^\+[1-9]\d{6,14}$/', $handle) === 1,
            default => false,
        };
    }

    /** The configured transport for a channel, or null when none is bound. */
    private static function transportFor(string $channel): ?ChannelTransport
    {
        $class = Config::get('communication.transports.'.$channel);
        if (! is_string($class) || $class === '' || ! class_exists($class) || ! is_a($class, ChannelTransport::class, true)) {
            return null;
        }

        return app($class);
    }

    /**
     * Dispatch one message through its channel's transport.
     *
     * Enforces no-URL/link before dispatch, then carries the message through the
     * channel's transport. Transient failures are retried within a bounded
     * attempt budget; an `ambiguous` result is never replayed because the
     * provider's acceptance state is unknown. Returns false when the channel is
     * unavailable, the handle is invalid, or every attempt fails — it never
     * reports unverified success.
     */
    public static function dispatch(OutboundMessage $message): bool
    {
        if (! self::contentAllowed($message->subject) || ! self::contentAllowed($message->body)) {
            return false;
        }
        if (! in_array($message->channel, self::allowedChannels($message->purpose), true)) {
            return false;
        }
        $recipient = $message->recipient();
        if ($recipient === null || ! self::validHandle($message->channel, $recipient)) {
            return false;
        }
        $transport = self::transportFor($message->channel);
        if ($transport === null) {
            // No transport bound for this channel: it is not connected, so it
            // fails closed rather than silently claiming success.
            return false;
        }

        $attempts = max(1, (int) Config::get('communication.max_attempts', 1));
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $outcome = $transport->send($message, $recipient);
            if ($outcome === DeliveryOutcome::Sent) {
                return true;
            }
            // An ambiguous send may already have reached the recipient: replaying
            // it could deliver a duplicate, so it is abandoned, never retried.
            if ($outcome->ambiguous() || ! $outcome->retriable()) {
                return false;
            }
        }

        return false;
    }

    /** Master Decisions 3.15.6 / 4.11: never transmit a URL, link or link action. */
    public static function contentAllowed(string $content): bool
    {
        // Scheme-qualified URLs and bare domains, HTML links, and markdown links.
        if (preg_match('/https?:\/\//i', $content) === 1) {
            return false;
        }
        if (preg_match('/\bwww\.[^\s]+/i', $content) === 1) {
            return false;
        }
        if (preg_match('/<\/?[a-z][^>]*>/i', $content) === 1) {
            return false;
        }
        if (preg_match('/\[[^\]]*\]\([^)]*\)/', $content) === 1) {
            return false;
        }

        return true;
    }
}
