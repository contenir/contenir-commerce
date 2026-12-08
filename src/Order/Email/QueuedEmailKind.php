<?php

declare(strict_types=1);

namespace Contenir\Commerce\Order\Email;

/**
 * Which email a queued order email is: the dispatched email, or the refund
 * email (which a site heads as a cancellation when the order is cancelled).
 *
 * @api
 */
enum QueuedEmailKind: string
{
    case Dispatched = 'dispatched';

    case Refunded = 'refunded';
}
