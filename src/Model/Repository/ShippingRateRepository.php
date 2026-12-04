<?php

declare(strict_types=1);

namespace Contenir\Commerce\Model\Repository;

use Contenir\Commerce\Model\Entity\ShippingRateEntity;
use Contenir\Db\Model\EntityManager;
use Contenir\Db\Model\Exception\ExceptionInterface as DbModelException;
use Contenir\Db\Model\Repository;

/**
 * Finders for shipping rates: one per shipping class and zone.
 *
 * @extends Repository<ShippingRateEntity>
 *
 * @api
 */
final class ShippingRateRepository extends Repository
{
    /**
     * @throws DbModelException When the entity mapping is invalid.
     */
    public function __construct(EntityManager $em)
    {
        parent::__construct($em, ShippingRateEntity::class);
    }

    /**
     * Every rate for a zone, by class.
     *
     * @return list<ShippingRateEntity>
     *
     * @throws DbModelException
     */
    public function findByZoneId(int $shippingZoneId): array
    {
        return $this->findBy(['shippingZoneId' => $shippingZoneId], ['shippingClassId' => 'ASC']);
    }

    /**
     * The rate of a class for a zone, or null when the class has none
     * there and cannot be shipped to it.
     *
     * @throws DbModelException
     */
    public function findOneByClassAndZone(int $shippingClassId, int $shippingZoneId): ?ShippingRateEntity
    {
        return $this->findOneBy(['shippingClassId' => $shippingClassId, 'shippingZoneId' => $shippingZoneId]);
    }

    public function newEntity(): ShippingRateEntity
    {
        return new ShippingRateEntity();
    }
}
