<?php

declare(strict_types=1);

namespace Contenir\Commerce\Shipping;

use Contenir\Commerce\Exception\OverflowException;
use Contenir\Commerce\Exception\UnshippableException;
use Contenir\Commerce\Order\DeliveryAddress;
use Contenir\Commerce\Order\PurchaseItem;
use Contenir\Db\Model\Exception\ExceptionInterface as DbModelException;

/**
 * Prices a cart for a delivery address: what it can be shipped by, and
 * what each option costs. A cart that cannot be shipped there is
 * reported, never priced at $0: $0 only comes from a rate that is free.
 *
 * RateTableShipping, the shipped implementation, prices from the shipping
 * zones, classes and rates a site keeps in its database.
 *
 * @api
 */
interface ShippingRateInterface
{
    /**
     * The options, in the order the site offers them; CheckoutService
     * charges the first.
     *
     * @param list<PurchaseItem> $items
     *
     * @return non-empty-list<ShippingOption>
     *
     * @throws UnshippableException When an item cannot be shipped to the address.
     * @throws OverflowException When the charge exceeds the integer range of cents.
     * @throws DbModelException
     */
    public function optionsFor(array $items, DeliveryAddress $address): array;
}
