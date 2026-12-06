<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Unit\Cart;

use Contenir\Commerce\Cart\Cart;
use Contenir\Commerce\Cart\CartLine;
use Contenir\Commerce\Exception\InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
final class CartTest extends TestCase
{
    /**
     * @return array<string, array{int, int}>
     */
    public static function invalidAdditionProvider(): array
    {
        return [
            'no variant'        => [0, 1],
            'no quantity'       => [7, 0],
            'negative quantity' => [7, -1],
        ];
    }

    /**
     * @return array<string, array{int, int}>
     */
    public static function invalidQuantityProvider(): array
    {
        return [
            'no variant'        => [0, 1],
            'negative quantity' => [7, -1],
        ];
    }

    #[Test]
    public function aChangeLeavesTheOriginalCartAsItWas(): void
    {
        $cart = Cart::empty()->add(7, 2);
        $cart->add(7, 1);
        $cart->withQuantity(9, 4);
        $cart->without(7);

        static::assertEquals([new CartLine(7, 2)], $cart->lines());
    }

    #[Test]
    public function addingAVariantAgainAddsToItsLine(): void
    {
        $cart = Cart::empty()->add(7, 2)->add(9, 1)->add(7, 3);

        static::assertEquals([new CartLine(7, 5), new CartLine(9, 1)], $cart->lines());
    }

    #[Test]
    public function addingAVariantGivesItALine(): void
    {
        $cart = Cart::empty()->add(7, 2);

        static::assertEquals([false, [new CartLine(7, 2)], 2], [$cart->isEmpty(), $cart->lines(), $cart->count()]);
    }

    #[Test]
    public function anEmptyCartHasNoLinesOrUnits(): void
    {
        $cart = Cart::empty();

        static::assertSame(
            [true, [], 0, 0],
            [$cart->isEmpty(), $cart->lines(), $cart->count(), $cart->quantityOf(7)],
        );
    }

    #[Test]
    public function countingAddsTheUnitsOfEveryLine(): void
    {
        static::assertSame(6, Cart::empty()->add(7, 2)->add(9, 4)->count());
    }

    #[DataProvider('invalidAdditionProvider')]
    #[Test]
    public function itRefusesToAddAVariantIdOrQuantityBelowOne(int $itemVariantId, int $quantity): void
    {
        $this->expectException(InvalidArgumentException::class);

        Cart::empty()->add(7, 1)->add($itemVariantId, $quantity);
    }

    #[DataProvider('invalidQuantityProvider')]
    #[Test]
    public function itRefusesToSetAVariantIdBelowOneOrANegativeQuantity(int $itemVariantId, int $quantity): void
    {
        $this->expectException(InvalidArgumentException::class);

        Cart::empty()->withQuantity($itemVariantId, $quantity);
    }

    #[Test]
    public function removingALineLeavesTheOthers(): void
    {
        $cart = Cart::empty()->add(7, 2)->add(9, 1)->without(7)->without(12);

        static::assertEquals([[new CartLine(9, 1)], 0], [$cart->lines(), $cart->quantityOf(7)]);
    }

    #[Test]
    public function settingAQuantityOfANewVariantAddsALineAtTheEnd(): void
    {
        $cart = Cart::empty()->add(7, 2)->withQuantity(9, 3);

        static::assertEquals([new CartLine(7, 2), new CartLine(9, 3)], $cart->lines());
    }

    #[Test]
    public function settingAQuantityOfZeroRemovesTheLine(): void
    {
        $cart = Cart::empty()->add(7, 2)->add(9, 1)->withQuantity(7, 0);

        static::assertEquals([new CartLine(9, 1)], $cart->lines());
    }

    #[Test]
    public function settingAQuantityReplacesTheLineInItsPlace(): void
    {
        $cart = Cart::empty()->add(7, 2)->add(9, 1)->withQuantity(7, 4);

        static::assertEquals([new CartLine(7, 4), new CartLine(9, 1)], $cart->lines());
    }
}
