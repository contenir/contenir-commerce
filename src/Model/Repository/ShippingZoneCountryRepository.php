<?php

declare(strict_types=1);

namespace Contenir\Commerce\Model\Repository;

use Contenir\Commerce\Model\Entity\ShippingZoneCountryEntity;
use Contenir\Db\Model\EntityManager;
use Contenir\Db\Model\Exception\ExceptionInterface as DbModelException;
use Contenir\Db\Model\Repository;

use function strtoupper;

/**
 * Finders for the countries of the shipping zones.
 *
 * @extends Repository<ShippingZoneCountryEntity>
 *
 * @api
 */
final class ShippingZoneCountryRepository extends Repository
{
    /**
     * @throws DbModelException When the entity mapping is invalid.
     */
    public function __construct(EntityManager $em)
    {
        parent::__construct($em, ShippingZoneCountryEntity::class);
    }

    /**
     * Every country in any zone, by country code: the countries that can
     * be shipped to, for a delivery address form.
     *
     * @return list<ShippingZoneCountryEntity>
     *
     * @throws DbModelException
     */
    public function findAllOrdered(): array
    {
        return $this->findBy([], ['countryCode' => 'ASC']);
    }

    /**
     * Every country in a zone, by country code.
     *
     * @return list<ShippingZoneCountryEntity>
     *
     * @throws DbModelException
     */
    public function findByZoneId(int $shippingZoneId): array
    {
        return $this->findBy(['shippingZoneId' => $shippingZoneId], ['countryCode' => 'ASC']);
    }

    /**
     * The country's row, and so its zone, or null when the country is in
     * no zone. The code is matched in upper case.
     *
     * @throws DbModelException
     */
    public function findOneByCountryCode(string $countryCode): ?ShippingZoneCountryEntity
    {
        return $this->findOneBy(['countryCode' => strtoupper($countryCode)]);
    }

    public function newEntity(): ShippingZoneCountryEntity
    {
        return new ShippingZoneCountryEntity();
    }
}
