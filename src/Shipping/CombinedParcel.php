<?php

declare(strict_types=1);

namespace Contenir\Commerce\Shipping;

use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Exception\OverflowException;
use Contenir\Commerce\Money\Money;

use function array_filter;
use function array_map;
use function max;

/**
 * The charging rule of a rate table, which prices a cart as one combined
 * parcel: the highest first-item price in the cart is charged once, and
 * every other unit pays its own rate's each-additional price.
 *
 * When several units share the highest first-item price, the one with the
 * highest each-additional price is the one charged as the first item, so
 * the charge never depends on the order of the cart's lines.
 *
 * @api
 */
final class CombinedParcel
{
    /**
     * The charge for the units, or $0 when there are none.
     *
     * @param list<RatedUnits> $units
     *
     * @throws OverflowException When the charge exceeds the integer range of cents.
     * @throws InvalidArgumentException Never in practice: the credited additional price is part of the sum.
     */
    public static function charge(array $units): Money
    {
        if ([] === $units) {
            return Money::zero();
        }

        $additional = Money::zero();
        foreach ($units as $rated) {
            $additional = $additional->add($rated->eachAdditional->multiply($rated->quantity));
        }

        $first = max(array_map(static fn(RatedUnits $rated): int => $rated->firstItem->amount, $units));
        $tied  = array_filter($units, static fn(RatedUnits $rated): bool => $first === $rated->firstItem->amount);

        return $additional->subtract(Money::fromCents(max(array_map(
            static fn(RatedUnits $rated): int => $rated->eachAdditional->amount,
            $tied,
        ))))
            ->add(Money::fromCents($first));
    }
}
