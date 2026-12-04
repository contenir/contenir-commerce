<?php

declare(strict_types=1);

namespace Contenir\Commerce\Model\Entity;

use Contenir\Db\Model\Mapping\Column;
use Contenir\Db\Model\Mapping\Id;
use Contenir\Db\Model\Mapping\Table;
use DateTimeImmutable;

/**
 * A shipping zone: a set of destination countries priced alike, such as
 * "New Zealand" or "Rest of world". Its countries are rows of
 * ShippingZoneCountryRepository.
 *
 * @api
 */
#[Table('shipping_zone')]
final class ShippingZoneEntity
{
    #[Id(generated: true)]
    #[Column('shipping_zone_id')]
    public ?int $shippingZoneId = null;

    #[Column]
    public string $name = '';

    #[Column]
    public int $sequence = 0;

    #[Column]
    public ?DateTimeImmutable $created = null;

    #[Column]
    public ?DateTimeImmutable $updated = null;
}
