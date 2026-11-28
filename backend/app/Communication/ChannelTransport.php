<?php

declare(strict_types=1);

namespace App\Communication;

/**
 * A provider-independent transport for one communication channel.
 *
 * The dispatcher resolves channel eligibility and enforces the platform-wide
 * no-URL/no-link rule; a transport only carries an already-validated message to
 * its configured provider. Implementations must fail closed (never report an
 * unverified success) and must never log recipient handles or secrets.
 */
interface ChannelTransport
{
    /**
     * Deliver one message to its recipient on this channel.
     *
     * Returns the delivery outcome: sent, or one of the failure
     * classifications. A transport that cannot reach a provider returns
     * DeliveryOutcome::unavailable, not a fake success.
     */
    public function send(OutboundMessage $message, string $recipient): DeliveryOutcome;
}
