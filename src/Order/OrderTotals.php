<?php

declare(strict_types=1);

namespace Contenir\Commerce\Order;

use Contenir\Commerce\Model\Entity\VoucherEntity;
use Contenir\Commerce\Money\Money;
use Contenir\Commerce\Money\TaxRate;

/**
 * What an order costs, tax included: its items, the discount off them, its
 * shipping charge, the total, the tax rate chosen for it and the tax the
 * total includes at that rate. A priced cart shows these figures, and the
 * order created from it records them (total, discount, shippingCharge,
 * taxRate and gstAmount, and the voucher).
 *
 * @api
 */
final readonly class OrderTotals
{
    /**
     * @param Money              $items    The sum of each item's unit price times its quantity, before any discount.
     * @param Money              $shipping The shipping charge; $0 for an order that is not shipped.
     * @param Money              $total    The items less the discount, plus the shipping charge.
     * @param Money              $tax      The tax included in the total, at $taxRate.
     * @param TaxRate            $taxRate  The rate the tax rule chose for the delivery address; none for an export
     *                                     under the standard rule.
     * @param Money              $discount What the voucher takes off the items; $0 without one.
     * @param VoucherEntity|null $voucher  The voucher applied, if any.
     *
     * @mago-expect lint:excessive-parameter-list One parameter per figure an order records.
     */
    public function __construct(
        public Money $items,
        public Money $shipping,
        public Money $total,
        public Money $tax,
        public TaxRate $taxRate,
        public Money $discount = new Money(0),
        public ?VoucherEntity $voucher = null,
    ) {}
}
