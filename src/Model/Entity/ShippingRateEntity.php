<?php

declare(strict_types=1);

namespace Contenir\Commerce\Model\Entity;

use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Money\Money;
use Contenir\Db\Model\Mapping\Column;
use Contenir\Db\Model\Mapping\Id;
use Contenir\Db\Model\Mapping\Table;
use DateTimeImmutable;

/**
 * What one shipping class costs to send to one shipping zone, as a
 * first-item price and an each-additional price, tax included. A rate of
 * $0 and $0 ships free; a class with no rate for a zone cannot be shipped
 * there.
 *
 * @api
 */
#[Table('shipping_rate')]
final class ShippingRateEntity
{
    #[Id(generated: true)]
    #[Column('shipping_rate_id')]
    public ?int $shippingRateId = null;

    #[Column('shipping_class_id')]
    public int $shippingClassId = 0;

    #[Column('shipping_zone_id')]
    public int $shippingZoneId = 0;

    /**
     * Tax-inclusive price of the first item in cents.
     */
    #[Column('first_item')]
    public int $firstItem = 0;

    /**
     * Tax-inclusive price of each additional item in cents.
     */
    #[Column('each_additional')]
    public int $eachAdditional = 0;

    #[Column]
    public ?DateTimeImmutable $created = null;

    #[Column]
    public ?DateTimeImmutable $updated = null;

    /**
     * @throws InvalidArgumentException When the stored price is negative.
     */
    public function getEachAdditional(): Money
    {
        return Money::fromCents($this->eachAdditional);
    }

    /**
     * @throws InvalidArgumentException When the stored price is negative.
     */
    public function getFirstItem(): Money
    {
        return Money::fromCents($this->firstItem);
    }
}
