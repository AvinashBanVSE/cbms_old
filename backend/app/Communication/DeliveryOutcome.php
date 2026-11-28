<?php

declare(strict_types=1);

namespace App\Communication;

/**
 * The authoritative delivery-state taxonomy for an outbound message.
 *
 * Providers return one of these; nothing else is recorded. `sent` is the only
 * state that reports success — a transport that cannot reach a provider reports
 * `unavailable`, never a fabricated success. The taxonomy distinguishes
 * permanent rejection from transient failure so a bounded retry can decide
 * whether to retry at all, and `ambiguous` marks a send whose result is unknown
 * so it is never replayed (duplicate prevention).
 */
enum DeliveryOutcome: string
{
    case Sent = 'sent';

    /** Permanent, non-retriable provider rejection (bad handle, rejected recipient). */
    case Rejected = 'rejected';

    /** Transient failure; a bounded retry may succeed. */
    case TransientFailure = 'transient_failure';

    /**
     * The send could not be completed before the result became unknown (e.g. a
     * timeout after the provider accepted the request). Never replayed.
     */
    case Ambiguous = 'ambiguous';

    /** No connected transport/provider is configured for the channel. */
    case Unavailable = 'unavailable';

    /** Whether this outcome should be retried within a bounded attempt budget. */
    public function retriable(): bool
    {
        return $this === self::TransientFailure;
    }

    /** True when the provider result is unknown and the message must never be replayed. */
    public function ambiguous(): bool
    {
        return $this === self::Ambiguous;
    }
}
