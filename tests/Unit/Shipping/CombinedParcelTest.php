<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Unit\Shipping;

use Contenir\Commerce\Exception\OverflowException;
use Contenir\Commerce\Money\Money;
use Contenir\Commerce\Shipping\CombinedParcel;
use Contenir\Commerce\Shipping\RatedUnits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use const PHP_INT_MAX;

#[Group('unit')]
final class CombinedParcelTest extends TestCase
{
    /**
     * @return array<string, array{list<array{int, int, int}>, int}>
     */
    public static function cartProvider(): array
    {
        return [
            'no units'                                        => [[], 0],
            'one unit pays the first-item price'              => [[[2_500, 900, 1]], 2_500],
            'more units of one rate pay each additional'      => [[[2_500, 900, 3]], 4_300],
            'one rate over two lines is still charged once'   => [[[2_500, 900, 1], [2_500, 900, 2]], 4_300],
            'the highest first item is charged once'          => [[[6_100, 2_100, 1], [6_600, 2_600, 1]], 8_700],
            'the order of the lines does not matter'          => [[[6_600, 2_600, 1], [6_100, 2_100, 1]], 8_700],
            'a free rate adds nothing'                        => [[[0, 0, 4], [800, 0, 1]], 800],
            'a free first item with a priced additional'      => [[[0, 500, 2], [800, 0, 1]], 1_800],
            'a tie charges first the dearer additional'       => [[[2_500, 900, 1], [2_500, 500, 1]], 3_000],
            'a tie in the other order gives the same charge'  => [[[2_500, 500, 1], [2_500, 900, 1]], 3_000],
            'a tie within a later line gives the same charge' => [
                [[100, 0, 1], [2_500, 500, 1], [2_500, 900, 1]],
                3_000,
            ],
            'only the first-item unit skips its additional'   => [[[6_600, 2_600, 2], [6_100, 2_100, 2]], 13_400],
        ];
    }

    #[Test]
    public function aChargeBeyondTheIntegerRangeOverflows(): void
    {
        $this->expectException(OverflowException::class);
        $this->expectExceptionMessage('Money addition overflows the integer range of cents');

        CombinedParcel::charge([
            new RatedUnits(Money::fromCents(1), Money::fromCents(PHP_INT_MAX), 1),
            new RatedUnits(Money::fromCents(1), Money::fromCents(1), 1),
        ]);
    }

    /**
     * @param list<array{int, int, int}> $lines first item, each additional and quantity
     */
    #[DataProvider('cartProvider')]
    #[Test]
    public function chargesTheHighestFirstItemOnceAndEveryOtherUnitItsAdditional(array $lines, int $charge): void
    {
        $units = [];
        foreach ($lines as [$first, $additional, $quantity]) {
            $units[] = new RatedUnits(Money::fromCents($first), Money::fromCents($additional), $quantity);
        }

        static::assertSame($charge, CombinedParcel::charge($units)->amount);
    }
}
