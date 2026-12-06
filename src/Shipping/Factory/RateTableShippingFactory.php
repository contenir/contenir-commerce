<?php

declare(strict_types=1);

namespace Contenir\Commerce\Shipping\Factory;

use Contenir\Commerce\Container\ServiceLocator;
use Contenir\Commerce\Exception\ConfigurationException;
use Contenir\Commerce\Model\Repository\ItemVariantRepository;
use Contenir\Commerce\Model\Repository\ShippingRateRepository;
use Contenir\Commerce\Model\Repository\ShippingZoneCountryRepository;
use Contenir\Commerce\Shipping\RateTableShipping;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;

/**
 * Builds the rate table, the default ShippingRateInterface.
 *
 * @api
 */
final class RateTableShippingFactory
{
    /**
     * @throws ConfigurationException When a repository service is missing or the wrong type.
     * @throws ContainerExceptionInterface
     */
    public function __invoke(ContainerInterface $container): RateTableShipping
    {
        return new RateTableShipping(
            ServiceLocator::get($container, ItemVariantRepository::class),
            ServiceLocator::get($container, ShippingZoneCountryRepository::class),
            ServiceLocator::get($container, ShippingRateRepository::class),
        );
    }
}
