<?php

declare(strict_types=1);

namespace Contenir\Commerce\Payment;

use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Money\Money;

/**
 * The discount an order takes off its items, for the payment provider to
 * take off the line items (never the shipping), so the payment comes to
 * the order's total.
 *
 * @api
 */
final readonly class CheckoutDiscount
{
    public const string DEFAULT_LABEL = 'Discount';

    /**
     * @param string $label what the buyer's receipt calls it, such as the voucher code
     *
     * @throws InvalidArgumentException When the amount is $0 or the label is empty.
     */
    public function __construct(
        public string $label,
        public Money $amount,
    ) {
        if ('' === $label || $amount->isZero()) {
            throw new InvalidArgumentException('A checkout discount needs a label and an amount above $0');
        }
    }
}
