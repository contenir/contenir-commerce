<?php

declare(strict_types=1);

namespace Contenir\Commerce\Cart;

use Contenir\Commerce\Exception\CartLineRejectedException;
use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Model\Repository\ItemRepository;
use Contenir\Commerce\Model\Repository\ItemVariantRepository;
use Contenir\Db\Model\Exception\ExceptionInterface as DbModelException;

use function sprintf;

/**
 * Makes the changes a buyer asks of their cart, each checked against the
 * variant and its item as stored now: the item must be listed, the variant
 * must have the line's quantity in stock (always, when its stock is not
 * tracked), and a line holds at most the maximum quantity. A refused change
 * throws CartLineRejectedException and leaves the cart as it was.
 *
 * Removing a line is never refused: use Cart::without().
 *
 * @api
 */
final readonly class CartEditor
{
    public const int DEFAULT_MAX_QUANTITY = 99;

    /**
     * @param int $maxQuantity The most units of one variant a line may hold.
     *
     * @throws InvalidArgumentException When the maximum is below 1.
     */
    public function __construct(
        private ItemRepository $items,
        private ItemVariantRepository $variants,
        private int $maxQuantity = self::DEFAULT_MAX_QUANTITY,
    ) {
        if ($maxQuantity < 1) {
            throw new InvalidArgumentException(sprintf(
                'The most units in a cart line must be at least 1, got %d',
                $maxQuantity,
            ));
        }
    }

    /**
     * Adds $quantity units of the variant to its line.
     *
     * @throws CartLineRejectedException When the line's new quantity cannot be bought.
     * @throws InvalidArgumentException When the variant id or the quantity is below 1.
     * @throws DbModelException
     */
    public function add(Cart $cart, int $itemVariantId, int $quantity): Cart
    {
        $line = new CartLine($itemVariantId, $quantity);

        return $this->update($cart, $line->itemVariantId, $cart->quantityOf($line->itemVariantId) + $line->quantity);
    }

    /**
     * Sets the variant's line to $quantity units; 0 removes it.
     *
     * @throws CartLineRejectedException When the quantity cannot be bought.
     * @throws InvalidArgumentException When the variant id is below 1 or the quantity is negative.
     * @throws DbModelException
     */
    public function update(Cart $cart, int $itemVariantId, int $quantity): Cart
    {
        if (0 === $quantity) {
            return $cart->without($itemVariantId);
        }

        $line = new CartLine($itemVariantId, $quantity);
        $this->assertSellable($line);

        return $cart->withQuantity($line->itemVariantId, $line->quantity);
    }

    /**
     * @throws CartLineRejectedException
     * @throws DbModelException
     */
    private function assertSellable(CartLine $line): void
    {
        if ($line->quantity > $this->maxQuantity) {
            throw CartLineRejectedException::forProblem(
                $line->itemVariantId,
                $line->quantity,
                CartLineProblem::TooMany,
            );
        }

        $variant = $this->variants->findCurrent($line->itemVariantId);
        $item    = null === $variant ? null : $this->items->findCurrent($variant->itemId);
        if (null === $variant || null === $item || ! $item->isListed()) {
            throw CartLineRejectedException::forProblem(
                $line->itemVariantId,
                $line->quantity,
                CartLineProblem::Unavailable,
            );
        }

        if (! $variant->hasStock($line->quantity)) {
            throw CartLineRejectedException::forProblem(
                $line->itemVariantId,
                $line->quantity,
                CartLineProblem::NotEnoughStock,
            );
        }
    }
}
