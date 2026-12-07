<?php

declare(strict_types=1);

namespace Contenir\Commerce\Cart;

use Contenir\Commerce\Discount\VoucherProblem;
use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Order\OrderTotals;
use Contenir\Commerce\Order\PurchaseItem;

use function array_filter;
use function array_map;
use function array_values;

/**
 * A cart read against the stored variants: its lines with their prices,
 * and the totals of the lines that can be bought, worked out as the order
 * created from them records them.
 *
 * @api
 */
final readonly class PricedCart
{
    /**
     * @param Cart             $cart   The cart without the lines whose variant or item is gone; the same
     *                                 instance as the one priced when nothing is gone.
     * @param list<PricedLine> $lines
     * @param OrderTotals      $totals The totals of the lines that can be bought, with the voucher's discount when it
     *                                 could be applied.
     * @param VoucherProblem|null $voucherProblem Why the voucher code given could not be applied; null when it was, or
     *                                 when there was none.
     */
    public function __construct(
        public Cart $cart,
        public array $lines,
        public OrderTotals $totals,
        public ?VoucherProblem $voucherProblem = null,
    ) {}

    /**
     * @return list<PricedLine>
     */
    public function availableLines(): array
    {
        return array_values(array_filter($this->lines, static fn(PricedLine $line): bool => $line->available));
    }

    /**
     * Whether a line can no longer be bought in its quantity, because its
     * item has been unlisted or its variant has too few units left.
     */
    public function hasUnavailable(): bool
    {
        return $this->availableLines() !== $this->lines;
    }

    public function isEmpty(): bool
    {
        return [] === $this->lines;
    }

    /**
     * The lines that can be bought, as order lines.
     *
     * @return list<PurchaseItem>
     *
     * @throws InvalidArgumentException When a stored price is negative.
     */
    public function purchaseItems(): array
    {
        return array_map(static fn(PricedLine $line): PurchaseItem => $line->toPurchaseItem(), $this->availableLines());
    }
}
