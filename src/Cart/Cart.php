<?php

declare(strict_types=1);

namespace Contenir\Commerce\Cart;

use Contenir\Commerce\Exception\InvalidArgumentException;

use function array_sum;

/**
 * A buyer's cart: a quantity of each item variant, in the order the variants
 * were first added, and nothing else. Prices, titles and availability are
 * read from the stored variants whenever the cart is priced (CartPricer),
 * never kept in it, so a cart can be kept anywhere (a session, a cookie, a
 * table) as its lines.
 *
 * Immutable: every change returns a new cart. CartEditor makes the changes
 * a buyer asks for, checked against the stored variants.
 *
 * @api
 */
final readonly class Cart
{
    /**
     * @param array<int, int> $quantities Quantity by item variant id.
     */
    private function __construct(
        private array $quantities,
    ) {}

    public static function empty(): self
    {
        return new self([]);
    }

    /**
     * Adds $quantity units of the variant, to its line when the cart has one.
     *
     * @throws InvalidArgumentException When the variant id or the quantity is below 1.
     */
    public function add(int $itemVariantId, int $quantity): self
    {
        $line = new CartLine($itemVariantId, $quantity);

        return $this->withQuantity($line->itemVariantId, $this->quantityOf($line->itemVariantId) + $line->quantity);
    }

    /**
     * The number of units in the cart, across every line.
     */
    public function count(): int
    {
        return array_sum($this->quantities);
    }

    public function isEmpty(): bool
    {
        return [] === $this->quantities;
    }

    /**
     * @return list<CartLine>
     */
    public function lines(): array
    {
        $lines = [];
        foreach ($this->quantities as $itemVariantId => $quantity) {
            $lines[] = new CartLine($itemVariantId, $quantity);
        }

        return $lines;
    }

    public function quantityOf(int $itemVariantId): int
    {
        return $this->quantities[$itemVariantId] ?? 0;
    }

    /**
     * Removes the variant's line, if the cart has one.
     */
    public function without(int $itemVariantId): self
    {
        $quantities = $this->quantities;
        unset($quantities[$itemVariantId]);

        return new self($quantities);
    }

    /**
     * Sets the variant's quantity, adding a line at the end when the cart has
     * none; 0 removes the line.
     *
     * @throws InvalidArgumentException When the variant id is below 1 or the quantity is negative.
     */
    public function withQuantity(int $itemVariantId, int $quantity): self
    {
        if (0 === $quantity) {
            return $this->without($itemVariantId);
        }

        $line                             = new CartLine($itemVariantId, $quantity);
        $quantities                       = $this->quantities;
        $quantities[$line->itemVariantId] = $line->quantity;

        return new self($quantities);
    }
}
