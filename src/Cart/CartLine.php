<?php

declare(strict_types=1);

namespace Contenir\Commerce\Cart;

use Contenir\Commerce\Exception\InvalidArgumentException;

use function sprintf;

/**
 * A quantity of one item variant in a cart.
 *
 * @api
 */
final readonly class CartLine
{
    /**
     * @throws InvalidArgumentException When the variant id or the quantity is below 1.
     */
    public function __construct(
        public int $itemVariantId,
        public int $quantity,
    ) {
        if ($itemVariantId < 1 || $quantity < 1) {
            throw new InvalidArgumentException(sprintf(
                'A cart line needs a variant id and a quantity of at least 1, got %d and %d',
                $itemVariantId,
                $quantity,
            ));
        }
    }
}
