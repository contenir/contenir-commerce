<?php

declare(strict_types=1);

namespace Contenir\Commerce\Order;

use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Exception\OverflowException;
use Contenir\Commerce\Exception\UnshippableException;
use Contenir\Commerce\Exception\VoucherRejectedException;
use Contenir\Commerce\Model\Entity\VoucherEntity;
use Contenir\Commerce\Money\Money;
use Contenir\Commerce\Shipping\ShippingRateInterface;
use Contenir\Commerce\Tax\TaxRuleInterface;
use Contenir\Db\Model\Exception\ExceptionInterface as DbModelException;
use Psr\Clock\ClockInterface;

/**
 * Works out what a set of purchase items costs: the one calculation behind
 * both a priced cart (CartPricer) and a new order (CheckoutService), so the
 * order records the figures the buyer was shown.
 *
 * A voucher's discount comes off the items, never the shipping, and never
 * more than the items cost; the voucher's rules are checked against the
 * items before the discount, at the clock's time. With a delivery address
 * the items are shipped, and the shipping rate's first option is charged;
 * without one the shipping charge is $0. The tax rule chooses one rate for
 * the delivery address (for no address, when there is none), and the tax
 * is that rate's share of the total actually charged.
 *
 * @api
 */
final readonly class OrderPricing
{
    public function __construct(
        private ShippingRateInterface $shipping,
        private TaxRuleInterface $taxRule,
        private ClockInterface $clock,
    ) {}

    /**
     * @param list<PurchaseItem> $items
     *
     * @throws VoucherRejectedException When the voucher cannot be used for the items now.
     * @throws InvalidArgumentException When the voucher's stored rules are not valid.
     * @throws UnshippableException When an item cannot be shipped to the delivery address.
     * @throws OverflowException When a total exceeds the integer range of cents.
     * @throws DbModelException
     */
    public function totalsFor(
        array $items,
        ?DeliveryAddress $deliveryAddress = null,
        ?VoucherEntity $voucher = null,
    ): OrderTotals {
        $itemsTotal = Money::zero();
        foreach ($items as $item) {
            $itemsTotal = $itemsTotal->add($item->getTotal());
        }

        $discount = null === $voucher ? Money::zero() : $this->discountFor($voucher, $itemsTotal);
        $shipping =
            null === $deliveryAddress || [] === $items
                ? Money::zero()
                : $this->shipping->optionsFor($items, $deliveryAddress)[0]->charge;
        $total   = $itemsTotal->subtract($discount)->add($shipping);
        $taxRate = $this->taxRule->rateFor($deliveryAddress);

        return new OrderTotals(
            $itemsTotal,
            $shipping,
            $total,
            $total->gstComponent($taxRate),
            $taxRate,
            $discount,
            $voucher,
        );
    }

    /**
     * @throws VoucherRejectedException
     * @throws InvalidArgumentException
     */
    private function discountFor(VoucherEntity $voucher, Money $items): Money
    {
        $rules   = $voucher->rules();
        $problem = $rules->problemFor($items, $voucher->timesUsed, $this->clock->now());
        if (null !== $problem) {
            throw VoucherRejectedException::forProblem($voucher->code, $problem);
        }

        return $rules->discountOn($items);
    }
}
