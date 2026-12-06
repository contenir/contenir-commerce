<?php

declare(strict_types=1);

namespace Contenir\Commerce\Order\Factory;

use Contenir\Commerce\Container\ServiceLocator;
use Contenir\Commerce\Event\NullEventDispatcher;
use Contenir\Commerce\Exception\ConfigurationException;
use Contenir\Commerce\Order\FulfilmentService;
use Contenir\Commerce\Order\OrderStore;
use Contenir\Commerce\Order\Refunder;
use Contenir\Commerce\Payment\PaymentGatewayInterface;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Builds the FulfilmentService, with the container's PSR-14 EventDispatcherInterface
 * when it has one and NullEventDispatcher otherwise.
 *
 * @api
 */
final class FulfilmentServiceFactory
{
    /**
     * @throws ConfigurationException When a service has the wrong type.
     * @throws ContainerExceptionInterface
     */
    public function __invoke(ContainerInterface $container): FulfilmentService
    {
        return new FulfilmentService(
            ServiceLocator::get($container, OrderStore::class),
            ServiceLocator::get($container, Refunder::class),
            ServiceLocator::get($container, PaymentGatewayInterface::class),
            ServiceLocator::optional($container, EventDispatcherInterface::class) ?? new NullEventDispatcher(),
        );
    }
}
