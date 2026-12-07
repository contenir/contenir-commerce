<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Unit\Order;

use Contenir\Commerce\Exception\OverflowException;
use Contenir\Commerce\Money\Money;
use Contenir\Commerce\Money\TaxRate;
use Contenir\Commerce\Order\OrderPricing;
use Contenir\Commerce\Order\OrderTotals;
use Contenir\Commerce\Order\PurchaseItem;
use Contenir\Commerce\Shipping\ShippingOption;
use Contenir\Commerce\Tax\HomeCountryTaxRule;
use Contenir\Commerce\Tests\TestAsset\Factory\CommerceFactory;
use Contenir\Commerce\Tests\TestAsset\Shipping\FixedShippingRate;
use Contenir\Commerce\Tests\TestAsset\Tax\FixedTaxRule;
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
        ];
    }

    #[Test]
    public function anExportPaysTheSamePriceWithNoTax(): void
    {
        static::assertSame(
            [194_000, 1_500, 195_500, 0, 0],
            self::amounts($this->pricing()->totalsFor($this->items(), CommerceFactory::deliveryAddress('NZ'))),
        );
    }

    #[Test]
    public function anOrderThatIsNotShippedPaysNoShippingAndTheHomeRate(): void
    {
        static::assertSame(
            [194_000, 0, 194_000, 17_636, 100_000],
            self::amounts($this->pricing()->totalsFor($this->items())),
        );
    }

    #[Test]
    public function aShippedOrderPaysTheFirstOptionAndTaxOnTheWhole(): void
    {
        static::assertSame(
            [194_000, 1_500, 195_500, 17_773, 100_000],
            self::amounts($this->pricing()->totalsFor($this->items(), CommerceFactory::deliveryAddress('AU'))),
        );
    }

    #[Test]
    public function noItemsCostNothingAndAreNotPricedForShipping(): void
    {
        static::assertSame(
            [0, 0, 0, 0, 100_000],
            self::amounts($this->pricing()->totalsFor([], CommerceFactory::deliveryAddress('AU'))),
        );
    }

    #[Test]
    public function theTaxIsAtTheRateTheRuleChooses(): void
    {
        $pricing = new OrderPricing(
            new FixedShippingRate([new ShippingOption('Post', Money::zero())]),
            new FixedTaxRule(TaxRate::fromPercent(20)),
        );

        static::assertSame(
            [12_000, 0, 12_000, 2_000, 200_000],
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
        );
    }
}
