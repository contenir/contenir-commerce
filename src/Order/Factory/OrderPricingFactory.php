<?php

declare(strict_types=1);

namespace Contenir\Commerce\Order\Factory;

use Contenir\Commerce\Container\ServiceLocator;
use Contenir\Commerce\Exception\ConfigurationException;
use Contenir\Commerce\Order\OrderPricing;
use Contenir\Commerce\Shipping\ShippingRateInterface;
use Contenir\Commerce\Tax\TaxRuleInterface;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;

/**
 * Builds the OrderPricing.
 *
 * @api
 */
final class OrderPricingFactory
{
    /**
     * @throws ConfigurationException When a service has the wrong type.
     * @throws ContainerExceptionInterface
     */
    public function __invoke(ContainerInterface $container): OrderPricing
    {
        return new OrderPricing(
            ServiceLocator::get($container, ShippingRateInterface::class),
            ServiceLocator::get($container, TaxRuleInterface::class),
            ServiceLocator::get($container, ClockInterface::class),
        );
    }
}
