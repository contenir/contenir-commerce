<?php

declare(strict_types=1);

namespace Contenir\Commerce\Model\Repository;

use Contenir\Commerce\Model\Entity\ShippingClassEntity;
use Contenir\Db\Model\EntityManager;
use Contenir\Db\Model\Exception\ExceptionInterface as DbModelException;
use Contenir\Db\Model\Repository;

/**
 * Finders for shipping classes.
 *
 * @extends Repository<ShippingClassEntity>
 *
 * @api
 */
final class ShippingClassRepository extends Repository
{
    /**
     * @throws DbModelException When the entity mapping is invalid.
     */
    public function __construct(EntityManager $em)
    {
        parent::__construct($em, ShippingClassEntity::class);
    }

    /**
     * Every class, in display order.
     *
     * @return list<ShippingClassEntity>
     *
     * @throws DbModelException
     */
    public function findAllOrdered(): array
    {
        return $this->findBy([], ['sequence' => 'ASC', 'shippingClassId' => 'ASC']);
    }

    public function newEntity(): ShippingClassEntity
    {
        return new ShippingClassEntity();
    }
}
