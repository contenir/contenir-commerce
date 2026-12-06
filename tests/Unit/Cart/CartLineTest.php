<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Unit\Cart;

use Contenir\Commerce\Cart\CartLine;
use Contenir\Commerce\Exception\InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
final class CartLineTest extends TestCase
{
    /**
     * @return array<string, array{int, int, string}>
     */
    public static function invalidLineProvider(): array
    {
        return [
            'no variant'    => [0, 1, 'A cart line needs a variant id and a quantity of at least 1, got 0 and 1'],
            'no quantity'   => [3, 0, 'A cart line needs a variant id and a quantity of at least 1, got 3 and 0'],
            'negative both' => [-2, -5, 'A cart line needs a variant id and a quantity of at least 1, got -2 and -5'],
        ];
    }

    #[Test]
    public function itHoldsTheSmallestVariantIdAndQuantity(): void
    {
        $line = new CartLine(1, 1);

        static::assertSame([1, 1], [$line->itemVariantId, $line->quantity]);
    }

    #[DataProvider('invalidLineProvider')]
    #[Test]
    public function itRefusesAVariantIdOrQuantityBelowOne(int $itemVariantId, int $quantity, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new CartLine($itemVariantId, $quantity);
    }
}
