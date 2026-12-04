<?php

declare(strict_types=1);

namespace Contenir\Commerce\Shipping;

use Contenir\Commerce\Money\Money;

/**
 * One way a cart can be sent to a delivery address, and what it costs,
 * tax included.
 *
 * @api
 */
final readonly class ShippingOption
{
    /**
     * The label of a shipping line when no other is known: the rate
     * table's one option, and the shipping line CheckoutService sends to
     * the payment provider.
     */
    public const string DEFAULT_LABEL = 'Shipping';

    public function __construct(
        public string $label,
        public Money $charge,
    ) {}
}
