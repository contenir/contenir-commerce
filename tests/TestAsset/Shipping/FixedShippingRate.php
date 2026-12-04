<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\TestAsset\Shipping;

use Contenir\Commerce\Order\DeliveryAddress;
use Contenir\Commerce\Shipping\ShippingOption;
use Contenir\Commerce\Shipping\ShippingRateInterface;
use Override;

/**
 * Offers the same options for every cart and address.
 */
final readonly class FixedShippingRate implements ShippingRateInterface
{
    /**
     * @param non-empty-list<ShippingOption> $options
     */
    public function __construct(
        private array $options,
    ) {}

    #[Override]
    public function optionsFor(array $items, DeliveryAddress $address): array
    {
        return $this->options;
    }
}
