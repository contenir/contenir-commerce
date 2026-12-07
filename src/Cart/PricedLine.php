<?php

declare(strict_types=1);

namespace Contenir\Commerce\Cart;

use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Model\Entity\AbstractItemEntity;
use Contenir\Commerce\Model\Entity\AbstractItemVariantEntity;
use Contenir\Commerce\Money\Money;
use Contenir\Commerce\Order\PurchaseItem;

/**
 * A cart line as it stands now: its variant and item as stored, its total,
 * and whether its quantity can still be bought.
 *
 * @api
 */
final readonly class PricedLine
{
    /**
     * @param Money $total     The variant's price times the quantity.
     * @param bool  $available Whether the item is listed and the variant has the quantity in stock.
     *
     * @mago-expect lint:excessive-parameter-list One parameter per figure of a priced line.
     */
    public function __construct(
        public int $itemVariantId,
        public AbstractItemEntity $item,
        public AbstractItemVariantEntity $variant,
        public int $quantity,
        public Money $total,
        public bool $available,
    ) {}

    /**
     * The variant's label, such as "A3"; null for an item's only variant.
     */
    public function getLabel(): ?string
    {
        return $this->variant->label;
    }

    /**
     * The item's title, as new orders check it; empty when the item gives none.
     */
    public function getTitle(): string
    {
        return $this->item->getTitle() ?? '';
    }

    /**
     * @throws InvalidArgumentException When the stored price is negative.
     */
    public function getUnitPrice(): Money
    {
        return $this->variant->getPrice();
    }

    /**
     * The line as an order line, built from the stored rows.
     *
     * @throws InvalidArgumentException When the stored price is negative.
     */
    public function toPurchaseItem(): PurchaseItem
    {
        return new PurchaseItem(
            $this->itemVariantId,
            $this->getTitle(),
            $this->getUnitPrice(),
            $this->quantity,
            $this->getLabel(),
        );
    }
}
