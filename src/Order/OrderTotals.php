<?php

declare(strict_types=1);

namespace Contenir\Commerce\Order;

use Contenir\Commerce\Money\Money;
use Contenir\Commerce\Money\TaxRate;

/**
 * What an order costs, tax included: its items, its shipping charge, the
 * total of the two, the tax rate chosen for it and the tax the total
 * includes at that rate. A priced cart shows these figures, and the order
 * created from it records them (total, shippingCharge, taxRate and
 * gstAmount).
 *
 * @api
 */
final readonly class OrderTotals
{
    /**
     * @param Money   $items    The sum of each item's unit price times its quantity.
     * @param Money   $shipping The shipping charge; $0 for an order that is not shipped.
     * @param Money   $total    The items plus the shipping charge.
     * @param Money   $tax      The tax included in the total, at $taxRate.
     * @param TaxRate $taxRate  The rate the tax rule chose for the delivery address; none for an export under the
     *                          standard rule.
     */
    public function __construct(
        public Money $items,
        public Money $shipping,
        public Money $total,
        public Money $tax,
        public TaxRate $taxRate,
    ) {}
}
