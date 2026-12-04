<?php

declare(strict_types=1);

namespace Contenir\Commerce\Model\Repository;

use Contenir\Commerce\Model\Entity\ShippingZoneEntity;
use Contenir\Db\Model\EntityManager;
use Contenir\Db\Model\Exception\ExceptionInterface as DbModelException;
use Contenir\Db\Model\Repository;

/**
 * Finders for shipping zones.
 *
 * @extends Repository<ShippingZoneEntity>
 *
 * @api
 */
final class ShippingZoneRepository extends Repository
{
    /**
     * @throws DbModelException When the entity mapping is invalid.
     */
    public function __construct(EntityManager $em)
    {
        parent::__construct($em, ShippingZoneEntity::class);
    }

    /**
     * Every zone, in display order.
     *
     * @return list<ShippingZoneEntity>
     *
     * @throws DbModelException
     */
    public function findAllOrdered(): array
    {
        return $this->findBy([], ['sequence' => 'ASC', 'shippingZoneId' => 'ASC']);
    }

    public function newEntity(): ShippingZoneEntity
    {
        return new ShippingZoneEntity();
    }
}
