<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Unit\Order;

use Contenir\Commerce\Discount\VoucherDiscountType;
use Contenir\Commerce\Discount\VoucherProblem;
use Contenir\Commerce\Exception\OverflowException;
use Contenir\Commerce\Exception\VoucherRejectedException;
use Contenir\Commerce\Money\Money;
use Contenir\Commerce\Money\TaxRate;
use Contenir\Commerce\Order\OrderPricing;
use Contenir\Commerce\Order\OrderTotals;
use Contenir\Commerce\Order\PurchaseItem;
use Contenir\Commerce\Shipping\ShippingOption;
use Contenir\Commerce\Tax\HomeCountryTaxRule;
use Contenir\Commerce\Tests\TestAsset\Clock\FixedClock;
use Contenir\Commerce\Tests\TestAsset\Factory\CommerceFactory;
use Contenir\Commerce\Tests\TestAsset\Shipping\FixedShippingRate;
use Contenir\Commerce\Tests\TestAsset\Tax\FixedTaxRule;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use const PHP_INT_MAX;

#[Group('unit')]
final class OrderPricingTest extends TestCase
{
    /**
     * @return list<int>
     */
    private static function amounts(OrderTotals $totals): array
    {
        return [
            $totals->items->amount,
            $totals->shipping->amount,
            $totals->total->amount,
            $totals->tax->amount,
            $totals->taxRate->partsPerMillion,
            $totals->discount->amount,
        ];
    }

    #[Test]
    public function anExportPaysTheSamePriceWithNoTax(): void
    {
        static::assertSame(
            [194_000, 1_500, 195_500, 0, 0, 0],
            self::amounts($this->pricing()->totalsFor($this->items(), CommerceFactory::deliveryAddress('NZ'))),
        );
    }

    #[Test]
    public function anOrderThatIsNotShippedPaysNoShippingAndTheHomeRate(): void
    {
        static::assertSame(
            [194_000, 0, 194_000, 17_636, 100_000, 0],
            self::amounts($this->pricing()->totalsFor($this->items())),
        );
    }

    #[Test]
    public function aPercentageVoucherComesOffTheItemsAtTheCurrentTime(): void
    {
        $voucher = CommerceFactory::voucher(
            type: VoucherDiscountType::Percentage,
            value: 1_000,
            startsAt: new DateTimeImmutable('2026-08-20 10:00:00'),
        );

        static::assertSame(
            [194_000, 0, 174_600, 15_873, 100_000, 19_400],
            self::amounts($this->pricing()->totalsFor($this->items(), null, $voucher)),
        );
    }

    #[Test]
    public function aShippedOrderPaysTheFirstOptionAndTaxOnTheWhole(): void
    {
        static::assertSame(
            [194_000, 1_500, 195_500, 17_773, 100_000, 0],
            self::amounts($this->pricing()->totalsFor($this->items(), CommerceFactory::deliveryAddress('AU'))),
        );
    }

    #[Test]
    public function aVoucherComesOffTheItemsBeforeTaxAndNeverOffTheShipping(): void
    {
        $voucher = CommerceFactory::voucher(value: 4_000);
        $totals  = $this->pricing()->totalsFor($this->items(), CommerceFactory::deliveryAddress('AU'), $voucher);

        static::assertSame(
            [[194_000, 1_500, 191_500, 17_409, 100_000, 4_000], $voucher],
            [self::amounts($totals), $totals->voucher],
        );
    }

    #[Test]
    public function aVoucherNeverTakesMoreThanTheItemsCost(): void
    {
        $voucher = CommerceFactory::voucher(value: 250_000);

        static::assertSame(
            [194_000, 1_500, 1_500, 136, 100_000, 194_000],
            self::amounts($this->pricing()->totalsFor(
                $this->items(),
                CommerceFactory::deliveryAddress('AU'),
                $voucher,
            )),
        );
    }

    #[Test]
    public function aVoucherThatHasBeenUsedUpIsRefused(): void
    {
        $this->expectExceptionObject(VoucherRejectedException::forProblem('WINTER', VoucherProblem::UsedUp));

        $this->pricing()->totalsFor($this->items(), null, CommerceFactory::voucher(
            usageLimit: 3,
            timesUsed: 3,
        ));
    }

    #[Test]
    public function aVoucherThatHasEndedIsRefused(): void
    {
        $this->expectExceptionObject(VoucherRejectedException::forProblem('WINTER', VoucherProblem::Expired));

        $this->pricing()->totalsFor(
            $this->items(),
            null,
            CommerceFactory::voucher(endsAt: new DateTimeImmutable('2026-08-20 10:00:00')),
        );
    }

    #[Test]
    public function noItemsCostNothingAndAreNotPricedForShipping(): void
    {
        static::assertSame(
            [0, 0, 0, 0, 100_000, 0],
            self::amounts($this->pricing()->totalsFor([], CommerceFactory::deliveryAddress('AU'))),
        );
    }

    #[Test]
    public function theTaxIsAtTheRateTheRuleChooses(): void
    {
        $pricing = new OrderPricing(
            new FixedShippingRate([new ShippingOption('Post', Money::zero())]),
            new FixedTaxRule(TaxRate::fromPercent(20)),
            new FixedClock(new DateTimeImmutable('2026-08-20 10:00:00')),
        );

        static::assertSame(
            [12_000, 0, 12_000, 2_000, 200_000, 0],
            self::amounts($pricing->totalsFor(
                [new PurchaseItem(1, 'Print', Money::fromCents(6_000), 2)],
                CommerceFactory::deliveryAddress('NZ'),
            )),
        );
    }

    #[Test]
    public function totalsPastTheIntegerRangeAreRefused(): void
    {
        $this->expectException(OverflowException::class);

        $this->pricing()->totalsFor([
            new PurchaseItem(1, 'A', Money::fromCents(PHP_INT_MAX)),
            new PurchaseItem(2, 'B', Money::fromCents(1)),
        ]);
    }

    #[Test]
    public function withoutAVoucherNothingIsTakenOff(): void
    {
        $totals = $this->pricing()->totalsFor($this->items());

        static::assertSame([0, null], [$totals->discount->amount, $totals->voucher]);
    }

    /**
     * @return list<PurchaseItem>
     */
    private function items(): array
    {
        return [
            new PurchaseItem(1, 'Headland, Dawn', Money::fromCents(4_500), 2),
            new PurchaseItem(2, 'Swan Bay Nocturne', Money::fromCents(185_000)),
        ];
    }

    private function pricing(): OrderPricing
    {
        return new OrderPricing(
            new FixedShippingRate([
                new ShippingOption('Standard', Money::fromCents(1_500)),
                new ShippingOption('Express', Money::fromCents(3_000)),
            ]),
            new HomeCountryTaxRule(TaxRate::gst()),
            new FixedClock(new DateTimeImmutable('2026-08-20 10:00:00')),
        );
    }
}
