<?php

declare(strict_types=1);

namespace Contenir\Commerce\Model\Repository\Factory;

use Contenir\Commerce\Config\ConfigReader;
use Contenir\Commerce\Container\ServiceLocator;
use Contenir\Commerce\Exception\ConfigurationException;
use Contenir\Commerce\Model\Entity\AbstractEmailLogEntity;
use Contenir\Commerce\Model\Entity\AbstractItemEntity;
use Contenir\Commerce\Model\Entity\AbstractItemVariantEntity;
use Contenir\Commerce\Model\Entity\AbstractOrderEntity;
use Contenir\Commerce\Model\Entity\AbstractOrderItemEntity;
use Contenir\Commerce\Model\Entity\EmailLogEntity;
use Contenir\Commerce\Model\Entity\ItemEntity;
use Contenir\Commerce\Model\Entity\ItemVariantEntity;
use Contenir\Commerce\Model\Entity\OrderEntity;
use Contenir\Commerce\Model\Entity\OrderItemEntity;
use Contenir\Commerce\Model\Repository\EmailLogRepository;
use Contenir\Commerce\Model\Repository\ItemRepository;
use Contenir\Commerce\Model\Repository\ItemVariantRepository;
use Contenir\Commerce\Model\Repository\OrderItemRepository;
use Contenir\Commerce\Model\Repository\OrderRepository;
use Contenir\Commerce\Model\Repository\QueuedOrderEmailRepository;
use Contenir\Commerce\Model\Repository\ShippingClassRepository;
use Contenir\Commerce\Model\Repository\ShippingRateRepository;
use Contenir\Commerce\Model\Repository\ShippingZoneCountryRepository;
use Contenir\Commerce\Model\Repository\ShippingZoneRepository;
use Contenir\Commerce\Model\Repository\VoucherRepository;
use Contenir\Db\Model\EntityManager;
use Contenir\Db\Model\Exception\ExceptionInterface as DbModelException;
use Contenir\Db\Model\Repository;
use Contenir\Db\Model\Type\TypeRegistry;
use PhpDb\Adapter\AdapterInterface;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;

/**
 * Builds the repositories over the container's EntityManager. The item,
 * variant, order, order item and email log repositories hydrate the entity
 * class configured under "contenir_commerce": "item_entity",
 * "item_variant_entity", "order_entity", "order_item_entity" and
 * "email_log_entity"; without a key, the package's default entity. The
 * four shipping repositories and the voucher repository always hydrate the
 * package's own entities.
 *
 * ItemVariantRepository, OrderRepository, QueuedOrderEmailRepository and
 * VoucherRepository also get the database adapter the EntityManager runs on
 * (the service named by "contenir_db_model.adapter", AdapterInterface by
 * default), for their atomic claims and redemption, and all but
 * OrderRepository contenir-db-model's TypeRegistry.
 *
 * @api
 */
final class RepositoryFactory
{
    /**
     * The adapter the EntityManager runs on.
     *
     * @throws ConfigurationException When the service is not an adapter.
     * @throws ContainerExceptionInterface
     */
    private function adapter(ContainerInterface $container): AdapterInterface
    {
        $adapter = ConfigReader::fromContainer($container, section: 'contenir_db_model')->string(
            'adapter',
            AdapterInterface::class,
        );

        return ServiceLocator::get($container, AdapterInterface::class, $adapter);
    }

    /**
     * @throws ConfigurationException When a service or the entity class is not usable.
     * @throws ContainerExceptionInterface
     * @throws DbModelException When the entity class is not a valid mapping.
     */
    private function variants(
        ContainerInterface $container,
        EntityManager $em,
        ConfigReader $config,
    ): ItemVariantRepository {
        return new ItemVariantRepository(
            $em,
            $this->adapter($container),
            ServiceLocator::get($container, TypeRegistry::class),
            $config->className('item_variant_entity', AbstractItemVariantEntity::class, ItemVariantEntity::class),
        );
    }

    /**
     * @return Repository<object>
     *
     * @throws ConfigurationException When an entity class, or the EntityManager service, is not usable.
     * @throws ContainerExceptionInterface
     * @throws DbModelException When the entity class is not a valid mapping.
     */
    public function __invoke(ContainerInterface $container, string $requestedName): Repository
    {
        $config = ConfigReader::fromContainer($container);
        $em     = ServiceLocator::get($container, EntityManager::class);

        return match ($requestedName) {
            ItemRepository::class => new ItemRepository(
                $em,
                $config->className('item_entity', AbstractItemEntity::class, ItemEntity::class),
            ),
            ItemVariantRepository::class         => $this->variants($container, $em, $config),
            OrderRepository::class => new OrderRepository(
                $em,
                $config->className('order_entity', AbstractOrderEntity::class, OrderEntity::class),
                $this->adapter($container),
            ),
            OrderItemRepository::class => new OrderItemRepository(
                $em,
                $config->className('order_item_entity', AbstractOrderItemEntity::class, OrderItemEntity::class),
            ),
            EmailLogRepository::class => new EmailLogRepository(
                $em,
                $config->className('email_log_entity', AbstractEmailLogEntity::class, EmailLogEntity::class),
            ),
            QueuedOrderEmailRepository::class => new QueuedOrderEmailRepository(
                $em,
                $this->adapter($container),
                ServiceLocator::get($container, TypeRegistry::class),
            ),
            ShippingZoneRepository::class        => new ShippingZoneRepository($em),
            ShippingZoneCountryRepository::class => new ShippingZoneCountryRepository($em),
            ShippingClassRepository::class       => new ShippingClassRepository($em),
            ShippingRateRepository::class        => new ShippingRateRepository($em),
            VoucherRepository::class => new VoucherRepository(
                $em,
                $this->adapter($container),
                ServiceLocator::get($container, TypeRegistry::class),
            ),
            default                              => throw ConfigurationException::unknownRepository($requestedName),
        };
    }
}
