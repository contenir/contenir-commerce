<?php

declare(strict_types=1);

namespace Contenir\Commerce\Order;

use Contenir\Commerce\Exception\OverflowException;
use Contenir\Commerce\Exception\UnshippableException;
use Contenir\Commerce\Money\Money;
use Contenir\Commerce\Shipping\ShippingRateInterface;
use Contenir\Commerce\Tax\TaxRuleInterface;
use Contenir\Db\Model\Exception\ExceptionInterface as DbModelException;

/**
 * Works out what a set of purchase items costs: the one calculation behind
 * both a priced cart (CartPricer) and a new order (CheckoutService), so the
 * order records the figures the buyer was shown.
 *
 * With a delivery address the items are shipped, and the shipping rate's
 * first option is charged; without one the shipping charge is $0. The tax
 * rule chooses one rate for the delivery address (for no address, when
 * there is none), and the tax is that rate's share of the total.
 *
 * Discounts are not applied: vouchers are not built yet. When they are, they
 * come off here, so the cart and the order keep agreeing.
 *
 * @api
 */
final readonly class OrderPricing
{
    public function __construct(
        private ShippingRateInterface $shipping,
        private TaxRuleInterface $taxRule,
    ) {}

    /**
     * @param list<PurchaseItem> $items
     *
     * @throws UnshippableException When an item cannot be shipped to the delivery address.
     * @throws OverflowException When a total exceeds the integer range of cents.
     * @throws DbModelException
     */
    public function totalsFor(array $items, ?DeliveryAddress $deliveryAddress = null): OrderTotals
    {
        $itemsTotal = Money::zero();
        foreach ($items as $item) {
            $itemsTotal = $itemsTotal->add($item->getTotal());
        }

        $shipping =
            null === $deliveryAddress || [] === $items
                ? Money::zero()
                : $this->shipping->optionsFor($items, $deliveryAddress)[0]->charge;
        $total   = $itemsTotal->add($shipping);
        $taxRate = $this->taxRule->rateFor($deliveryAddress);

        return new OrderTotals($itemsTotal, $shipping, $total, $total->gstComponent($taxRate), $taxRate);
    }
}
