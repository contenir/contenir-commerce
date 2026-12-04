<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Unit\Shipping;

use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Money\Money;
use Contenir\Commerce\Shipping\RatedUnits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function sprintf;

#[Group('unit')]
final class RatedUnitsTest extends TestCase
{
    /**
     * @return array<string, array{int}>
     */
    public static function invalidQuantityProvider(): array
    {
        return [
            'none'     => [0],
            'negative' => [-1],
        ];
    }

    #[Test]
    public function isOneUnitByDefault(): void
    {
        $units = new RatedUnits(Money::fromCents(2_500), Money::fromCents(900));

        static::assertSame([2_500, 900, 1], [
            $units->firstItem->amount,
            $units->eachAdditional->amount,
            $units->quantity,
        ]);
    }

    #[DataProvider('invalidQuantityProvider')]
    #[Test]
    public function needsAtLeastOneUnit(int $quantity): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('Rated units need a quantity of at least 1, got %d', $quantity));

        new RatedUnits(Money::fromCents(2_500), Money::fromCents(900), $quantity);
    }
}
