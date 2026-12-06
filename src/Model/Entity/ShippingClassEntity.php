<?php

declare(strict_types=1);

namespace Contenir\Commerce\Model\Entity;

use Contenir\Db\Model\Mapping\Column;
use Contenir\Db\Model\Mapping\Id;
use Contenir\Db\Model\Mapping\Table;
use DateTimeImmutable;

/**
 * A shipping class: what a variant ships as, such as "Large print", which
 * decides its shipping rate. The weight and dimensions of a packed parcel
 * are kept for reference; prices come from the class's rates.
 *
 * @api
 */
#[Table('shipping_class')]
final class ShippingClassEntity
{
    #[Id(generated: true)]
    #[Column('shipping_class_id')]
    public ?int $shippingClassId = null;

    #[Column]
    public string $name = '';

    /**
     * The packed weight in grams.
     */
    #[Column]
    public ?int $weight = null;

    /**
     * The packed height in millimetres.
     */
    #[Column]
    public ?int $height = null;

    /**
     * The packed width in millimetres.
     */
    #[Column]
    public ?int $width = null;

    /**
     * The packed depth in millimetres.
     */
    #[Column]
    public ?int $depth = null;

    #[Column]
    public int $sequence = 0;

    #[Column]
    public ?DateTimeImmutable $created = null;

    #[Column]
    public ?DateTimeImmutable $updated = null;
}
