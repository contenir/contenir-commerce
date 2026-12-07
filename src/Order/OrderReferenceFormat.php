<?php

declare(strict_types=1);

namespace Contenir\Commerce\Order;

use DateTimeInterface;

use function sprintf;

/**
 * How a new order's reference is built from its id, once the order has
 * been saved and has one. Until then the order carries a placeholder.
 *
 * @api
 */
enum OrderReferenceFormat: string
{
    /**
     * "<prefix>-<year>-<order id, at least 4 digits>", such as ORD-2026-0042.
     */
    case PrefixYearId = 'prefix-year-id';

    /**
     * The order id zero-padded to at least 8 digits, such as 00000042. The
     * prefix is not used.
     */
    case PaddedId = 'padded-id';

    /**
     * The placeholder an order carries until it has an id.
     */
    public function pending(string $prefix): string
    {
        return match ($this) {
            self::PrefixYearId => sprintf('%s-PENDING', $prefix),
            self::PaddedId     => 'PENDING',
        };
    }

    public function reference(string $prefix, int $orderId, DateTimeInterface $created): string
    {
        return match ($this) {
            self::PrefixYearId => sprintf('%s-%s-%04d', $prefix, $created->format('Y'), $orderId),
            self::PaddedId     => sprintf('%08d', $orderId),
        };
    }
}
