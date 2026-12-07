<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Unit\Cart;

use Contenir\Commerce\Cart\Cart;
use Contenir\Commerce\Cart\PricedCart;
use Contenir\Commerce\Cart\PricedLine;
use Contenir\Commerce\Money\Money;
use Contenir\Commerce\Money\TaxRate;
use Contenir\Commerce\Order\OrderTotals;
use Contenir\Commerce\Order\PurchaseItem;
use Contenir\Commerce\Tests\TestAsset\Factory\CommerceFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_map;

#[Group('unit')]
final class PricedCartTest extends TestCase
{
    /**
     * @param list<PricedLine> $lines
     */
    private static function cart(array $lines): PricedCart
    {
        return new PricedCart(
            Cart::empty(),
            $lines,
            new OrderTotals(Money::zero(), Money::zero(), Money::zero(), Money::zero(), TaxRate::gst()),
        );
    }

    /**
     * @mago-expect lint:excessive-parameter-list One parameter per figure a test varies.
     */
    private static function line(
        int $itemVariantId,
        ?string $title = 'Headland, Dawn',
        int $quantity = 1,
        ?string $label = null,
        int $price = 185_000,
        bool $available = true,
    ): PricedLine {
        return new PricedLine(
            $itemVariantId,
            CommerceFactory::item($title),
            CommerceFactory::variant(1, $price, label: $label),
            $quantity,
            Money::fromCents($price * $quantity),
            $available,
        );
    }

    #[Test]
    public function aCartPricedWithoutAVoucherHasNoVoucherProblem(): void
    {
        static::assertNull(self::cart([])->voucherProblem);
    }

    #[Test]
    public function aCartThatCanAllBeBoughtHasNothingUnavailable(): void
    {
        $cart = self::cart([self::line(7, available: true), self::line(9, available: true)]);

        static::assertSame([false, false], [$cart->hasUnavailable(), $cart->isEmpty()]);
    }

    #[Test]
    public function aLineGivesItsTitleLabelAndUnitPriceFromTheStoredRows(): void
    {
        $line = self::line(7, title: 'Headland, Dawn', label: 'A3', price: 4_500);

        static::assertSame(['Headland, Dawn', 'A3', 4_500], [
            $line->getTitle(),
            $line->getLabel(),
            $line->getUnitPrice()->amount,
        ]);
    }

    #[Test]
    public function anEmptyCartIsEmpty(): void
    {
        $cart = self::cart([]);

        static::assertSame([true, false, [], []], [
            $cart->isEmpty(),
            $cart->hasUnavailable(),
            $cart->availableLines(),
            $cart->purchaseItems(),
        ]);
    }

    #[Test]
    public function anItemWithoutATitleGivesAnEmptyOne(): void
    {
        static::assertSame('', self::line(7, title: null)->getTitle());
    }

    #[Test]
    public function theLinesThatCanBeBoughtBecomeOrderLines(): void
    {
        $cart = self::cart([
            self::line(7, quantity: 2, label: 'A3', price: 4_500),
            self::line(11, available: false),
            self::line(9, title: 'Untitled'),
        ]);

        static::assertEquals(
            [
                new PurchaseItem(7, 'Headland, Dawn', Money::fromCents(4_500), 2, 'A3'),
                new PurchaseItem(9, 'Untitled', Money::fromCents(185_000)),
            ],
            $cart->purchaseItems(),
        );
    }

    #[Test]
    public function unavailableLinesAreMarkedAndLeftOutOfTheAvailableOnes(): void
    {
        $cart = self::cart([self::line(7), self::line(11, available: false), self::line(9)]);

        static::assertSame(
            [true, [7, 9]],
            [
                $cart->hasUnavailable(),
                array_map(static fn(PricedLine $line): int => $line->itemVariantId, $cart->availableLines()),
            ],
        );
    }
}
