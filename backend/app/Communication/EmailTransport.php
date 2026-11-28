<?php

declare(strict_types=1);

namespace App\Communication;

/**
 * The platform email transport.
 *
 * Delegates to the existing authoritative `ApprovedEmail` policy so email
 * eligibility, recipient-override rejection and the no-URL rules stay in one
 * owner rather than being duplicated here.
 */
final class EmailTransport implements ChannelTransport
{
    public function send(OutboundMessage $message, string $recipient): DeliveryOutcome
    {
        return ApprovedEmail::send($recipient, $message->subject, $message->body)
            ? DeliveryOutcome::Sent
            : DeliveryOutcome::TransientFailure;
    }
}
