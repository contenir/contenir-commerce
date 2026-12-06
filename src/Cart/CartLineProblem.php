<?php

declare(strict_types=1);

namespace Contenir\Commerce\Cart;

/**
 * Why CartEditor refused a quantity of a variant.
 *
 * @api
 */
enum CartLineProblem: string
{
    /**
     * The variant or its item is gone, or the item is not listed for sale.
     */
    case Unavailable = 'unavailable';

    /**
     * The variant has fewer units in stock than the quantity.
     */
    case NotEnoughStock = 'not_enough_stock';

    /**
     * The quantity is more than one line may hold.
     */
    case TooMany = 'too_many';

    /**
     * A sentence for the buyer.
     */
    public function message(): string
    {
        return match ($this) {
            self::Unavailable => 'Sorry, that is no longer available.',
            self::NotEnoughStock => 'Sorry, there are not that many left.',
            self::TooMany => 'That is more than can be ordered at once.',
        };
    }
}
