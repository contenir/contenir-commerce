<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Unit\Payment;

use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Money\Money;
use Contenir\Commerce\Payment\CheckoutDiscount;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
final class CheckoutDiscountTest extends TestCase
{
    /**
     * @return array<string, array{string, int}>
     */
    public static function invalidProvider(): array
    {
        return [
            'no label'  => ['', 2_000],
            'no amount' => ['WINTER', 0],
        ];
    }

    #[DataProvider('invalidProvider')]
    #[Test]
    public function aDiscountNeedsALabelAndAnAmount(string $label, int $amount): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A checkout discount needs a label and an amount above $0');

        new CheckoutDiscount($label, Money::fromCents($amount));
    }

    #[Test]
    public function aDiscountOfACentIsADiscount(): void
    {
        static::assertSame(1, (new CheckoutDiscount('WINTER', Money::fromCents(1)))->amount->amount);
    }
}
