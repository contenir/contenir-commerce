<?php

declare(strict_types=1);

namespace Contenir\Commerce\Order\Factory;

use Contenir\Commerce\Container\ServiceLocator;
use Contenir\Commerce\Exception\ConfigurationException;
use Contenir\Commerce\Order\Email\OrderEmailQueue;
use Contenir\Db\Model\EntityManager;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;

/**
 * @api
 */
final class OrderEmailQueueFactory
{
    /**
     * @throws ConfigurationException When the EntityManager service has the wrong type.
     * @throws ContainerExceptionInterface
     */
    public function __invoke(ContainerInterface $container): OrderEmailQueue
    {
        return new OrderEmailQueue(ServiceLocator::get($container, EntityManager::class));
    }
}
