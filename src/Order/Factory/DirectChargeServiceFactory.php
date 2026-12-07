<?php

declare(strict_types=1);

namespace Contenir\Commerce\Order\Factory;

use Contenir\Commerce\Config\CommerceSettings;
use Contenir\Commerce\Container\ServiceLocator;
use Contenir\Commerce\Event\NullEventDispatcher;
use Contenir\Commerce\Exception\ConfigurationException;
use Contenir\Commerce\Model\Repository\OrderRepository;
use Contenir\Commerce\Order\DirectChargeService;
use Contenir\Commerce\Order\ItemInventory;
use Contenir\Commerce\Order\OrderStore;
use Contenir\Commerce\Payment\DirectChargeGatewayInterface;
use Contenir\Commerce\Payment\UnconfiguredDirectChargeGateway;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Builds the DirectChargeService, with the container's
 * DirectChargeGatewayInterface when the site has registered one and
 * UnconfiguredDirectChargeGateway otherwise, and the container's PSR-14
 * EventDispatcherInterface when it has one and NullEventDispatcher
 * otherwise.
 *
 * @api
 */
final class DirectChargeServiceFactory
{
    /**
     * @throws ConfigurationException When a service has the wrong type.
     * @throws ContainerExceptionInterface
     */
    public function __invoke(ContainerInterface $container): DirectChargeService
    {
        $directCharges = ServiceLocator::optional($container, DirectChargeGatewayInterface::class);

        return new DirectChargeService(
            ServiceLocator::get($container, OrderStore::class),
            ServiceLocator::get($container, OrderRepository::class),
            ServiceLocator::get($container, ItemInventory::class),
            $directCharges ?? new UnconfiguredDirectChargeGateway(),
            ServiceLocator::get($container, CommerceSettings::class),
            ServiceLocator::optional($container, EventDispatcherInterface::class) ?? new NullEventDispatcher(),
        );
    }
}
