<?php

declare(strict_types=1);

namespace Contenir\Commerce\Cart\Factory;

use Contenir\Commerce\Cart\CartPricer;
use Contenir\Commerce\Container\ServiceLocator;
use Contenir\Commerce\Exception\ConfigurationException;
use Contenir\Commerce\Model\Repository\ItemRepository;
use Contenir\Commerce\Model\Repository\ItemVariantRepository;
use Contenir\Commerce\Model\Repository\VoucherRepository;
use Contenir\Commerce\Order\OrderPricing;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;

/**
 * Builds the CartPricer.
 *
 * @api
 */
final class CartPricerFactory
{
    /**
     * @throws ConfigurationException When a service has the wrong type.
     * @throws ContainerExceptionInterface
     */
    public function __invoke(ContainerInterface $container): CartPricer
    {
        return new CartPricer(
            ServiceLocator::get($container, ItemRepository::class),
            ServiceLocator::get($container, ItemVariantRepository::class),
            ServiceLocator::get($container, OrderPricing::class),
            ServiceLocator::get($container, VoucherRepository::class),
        );
    }
}
