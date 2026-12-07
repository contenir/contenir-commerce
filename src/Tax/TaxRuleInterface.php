<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tax;

use Contenir\Commerce\Money\TaxRate;
use Contenir\Commerce\Order\DeliveryAddress;

/**
 * Chooses the tax rate of an order: one rate for its items and its
 * shipping, recorded on the order (taxRate) with the tax it gives
 * (gstAmount). Prices include the tax at any rate, so the rate changes the
 * tax an order records, not what the buyer pays.
 *
 * HomeCountryTaxRule, the shipped implementation, charges the configured
 * rate on delivery in the home country and none elsewhere.
 *
 * @api
 */
interface TaxRuleInterface
{
    /**
     * @param DeliveryAddress|null $address null for an order that is not shipped, and for a cart priced before
     *                                      the buyer gives an address
     */
    public function rateFor(?DeliveryAddress $address): TaxRate;
}
