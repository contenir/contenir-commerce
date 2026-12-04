<?php

declare(strict_types=1);

namespace Contenir\Commerce\Shipping;

use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Money\Money;

use function sprintf;

/**
 * A quantity of units that ship at one shipping rate: its first-item and
 * each-additional prices.
 *
 * @api
 */
final readonly class RatedUnits
{
    /**
     * @throws InvalidArgumentException When the quantity is below 1.
     */
    public function __construct(
        public Money $firstItem,
        public Money $eachAdditional,
        public int $quantity = 1,
    ) {
        if ($quantity < 1) {
            throw new InvalidArgumentException(sprintf('Rated units need a quantity of at least 1, got %d', $quantity));
        }
    }
}
