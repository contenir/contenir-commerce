<?php

declare(strict_types=1);

namespace Contenir\Commerce\Cart\Factory;

use Contenir\Commerce\Cart\CartCheckout;
use Contenir\Commerce\Cart\CartPricer;
use Contenir\Commerce\Container\ServiceLocator;
use Contenir\Commerce\Exception\ConfigurationException;
use Contenir\Commerce\Order\CheckoutService;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;

/**
 * Builds the CartCheckout.
 *
 * @api
 */
final class CartCheckoutFactory
{
    /**
     * @throws ConfigurationException When a service has the wrong type.
     * @throws ContainerExceptionInterface
     */
    public function __invoke(ContainerInterface $container): CartCheckout
    {
        return new CartCheckout(
            ServiceLocator::get($container, CartPricer::class),
            ServiceLocator::get($container, CheckoutService::class),
        );
    }
}
