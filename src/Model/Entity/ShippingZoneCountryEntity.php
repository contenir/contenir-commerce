<?php

declare(strict_types=1);

namespace Contenir\Commerce\Model\Entity;

use Contenir\Db\Model\Mapping\Column;
use Contenir\Db\Model\Mapping\Id;
use Contenir\Db\Model\Mapping\Table;

/**
 * One country of a shipping zone. A country belongs to one zone at most;
 * a country in no zone cannot be shipped to.
 *
 * @api
 */
#[Table('shipping_zone_country')]
final class ShippingZoneCountryEntity
{
    #[Id(generated: true)]
    #[Column('shipping_zone_country_id')]
    public ?int $shippingZoneCountryId = null;

    #[Column('shipping_zone_id')]
    public int $shippingZoneId = 0;

    /**
     * The two-letter country code, in upper case.
     */
    #[Column('country_code')]
    public string $countryCode = '';
}
