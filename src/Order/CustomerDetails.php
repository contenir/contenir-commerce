<?php

declare(strict_types=1);

namespace Contenir\Commerce\Order;

use Contenir\Commerce\Exception\InvalidArgumentException;

/**
 * The buyer, as they gave themselves at checkout. A billing address is
 * given only when it differs from the delivery address, and the newsletter
 * opt-in records the buyer's consent; the package sends no newsletter.
 *
 * @api
 */
final readonly class CustomerDetails
{
    /**
     * @throws InvalidArgumentException When the name or email is empty.
     *
     * @mago-expect lint:excessive-parameter-list One parameter per detail the buyer gives at checkout.
     */
    public function __construct(
        public string $name,
        public string $email,
        public ?string $phone = null,
        public ?string $notes = null,
        public ?BillingAddress $billingAddress = null,
        public bool $newsletterOptIn = false,
    ) {
        if ('' === $name || '' === $email) {
            throw new InvalidArgumentException('Customer name and email are required');
        }
    }
}
