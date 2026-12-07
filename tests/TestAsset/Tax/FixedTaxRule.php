<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\TestAsset\Tax;

use Contenir\Commerce\Money\TaxRate;
use Contenir\Commerce\Order\DeliveryAddress;
use Contenir\Commerce\Tax\TaxRuleInterface;
use Override;

/**
 * A site's own tax rule: the same rate wherever the order goes.
 */
final readonly class FixedTaxRule implements TaxRuleInterface
{
    public function __construct(
        private TaxRate $rate,
    ) {}

    #[Override]
    public function rateFor(?DeliveryAddress $address): TaxRate
    {
        return $this->rate;
    }
}
