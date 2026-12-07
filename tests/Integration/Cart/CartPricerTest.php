<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Integration\Cart;

use Contenir\Commerce\Cart\Cart;
use Contenir\Commerce\Cart\CartPricer;
use Contenir\Commerce\Cart\PricedLine;
use Contenir\Commerce\Discount\VoucherProblem;
use Contenir\Commerce\Exception\UnshippableException;
use Contenir\Commerce\Model\Repository\ItemRepository;
use Contenir\Commerce\Order\OrderTotals;
use Contenir\Commerce\Tests\TestAsset\Factory\CommerceFactory;
use Contenir\Commerce\Tests\Trait\OrderServicesTrait;
use Contenir\Commerce\Tests\Trait\RateTableTrait;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_map;

/**
 * Pricing a cart from the stored variants and the rate table, in a fresh in-memory database per test.
 */
#[Group('integration')]
final class CartPricerTest extends TestCase
{
    use OrderServicesTrait;
    use RateTableTrait;

    private CartPricer $pricer;

    /**
     * @return array<string, array{array<string, int|string|null>, string, VoucherProblem}>
     */
    public static function unusableVoucherProvider(): array
    {
        return [
            'an unknown code'   => [['code' => 'WINTER', 'discount_value' => 500], 'SUMMER', VoucherProblem::Unknown],
            'an expired code'   => [
                ['code' => 'WINTER', 'discount_value' => 500, 'ends_at' => '2026-08-20 10:00:00'],
                'WINTER',
                VoucherProblem::Expired,
            ],
            'below its minimum' => [
                ['code' => 'WINTER', 'discount_value' => 500, 'minimum_spend' => 194_001],
                'WINTER',
                VoucherProblem::BelowMinimumSpend,
            ],
        ];
    }

    /**
     * @return list<int>
     */
    private static function amounts(OrderTotals $totals): array
    {
        return [$totals->items->amount, $totals->shipping->amount, $totals->total->amount, $totals->tax->amount];
    }

    #[Test]
    public function aCartShippedHomeIncludesTaxAndAnExportNone(): void
    {
        $this->seedRateTable();
        $this->classify(1, 2);
        $this->classify(3, 1);
        $cart = Cart::empty()->add(1, 1)->add(3, 2);

        $home   = $this->pricer->price($cart, CommerceFactory::deliveryAddress('AU'))->totals;
        $export = $this->pricer->price($cart, CommerceFactory::deliveryAddress('NZ'))->totals;

        static::assertSame(
            [[194_000, 1_500, 195_500, 17_773], 100_000, 0],
            [self::amounts($home), $home->taxRate->partsPerMillion, $export->taxRate->partsPerMillion],
        );
    }

    #[Test]
    public function aCartThatCannotBeShippedToTheAddressIsRefused(): void
    {
        $this->expectException(UnshippableException::class);

        $this->pricer->price(Cart::empty()->add(1, 1), CommerceFactory::deliveryAddress('US'));
    }

    #[Test]
    public function aCartWithNothingGoneIsKeptAsItIs(): void
    {
        $cart = Cart::empty()->add(1, 1);

        static::assertSame($cart, $this->pricer->price($cart)->cart);
    }

    #[Test]
    public function aCartWithoutAnAddressPaysNoShipping(): void
    {
        $priced = $this->pricer->price(Cart::empty()->add(1, 1)->add(3, 2));

        static::assertSame([194_000, 0, 194_000, 17_636], self::amounts($priced->totals));
    }

    #[Test]
    public function anEmptyCartCostsNothing(): void
    {
        $priced = $this->pricer->price(Cart::empty(), CommerceFactory::deliveryAddress('US'));

        static::assertSame([true, [0, 0, 0, 0]], [$priced->isEmpty(), self::amounts($priced->totals)]);
    }

    #[Test]
    public function aVoucherCodeComesOffTheLinesThatCanBeBought(): void
    {
        $this->insert('commerce_voucher', [
            'code'           => 'WINTER',
            'discount_type'  => 'percentage',
            'discount_value' => 1_000,
        ]);
        $this->updateBehindTheManager('UPDATE item_variant SET stock = 0 WHERE item_variant_id = 2');

        $priced = $this->pricer->price(Cart::empty()->add(1, 1)->add(2, 1), null, 'winter');

        static::assertSame(
            [[185_000, 0, 166_500, 15_136], 18_500, 1, null],
            [
                self::amounts($priced->totals),
                $priced->totals->discount->amount,
                $priced->totals->voucher?->voucherId,
                $priced->voucherProblem,
            ],
        );
    }

    /**
     * @param array<string, int|string|null> $voucher
     */
    #[DataProvider('unusableVoucherProvider')]
    #[Test]
    public function aVoucherCodeThatCannotBeUsedIsReportedAndNotApplied(
        array $voucher,
        string $code,
        VoucherProblem $problem,
    ): void {
        $this->insert('commerce_voucher', $voucher);

        $priced = $this->pricer->price(Cart::empty()->add(1, 1)->add(3, 2), null, $code);

        static::assertSame(
            [$problem, [194_000, 0, 194_000, 17_636], 0, null],
            [
                $priced->voucherProblem,
                self::amounts($priced->totals),
                $priced->totals->discount->amount,
                $priced->totals->voucher,
            ],
        );
    }

    #[Test]
    public function itPricesEachLineFromItsStoredVariantAndItem(): void
    {
        $priced = $this->pricer->price(Cart::empty()->add(3, 2)->add(1, 1));

        static::assertSame(
            [
                [3, 'Swan Bay (print)', 'A3', 2, 4_500,   9_000,   true],
                [1, 'Headland, Dawn',   null, 1, 185_000, 185_000, true],
            ],
            array_map(
                static fn(PricedLine $line): array => [
                    $line->itemVariantId,
                    $line->getTitle(),
                    $line->getLabel(),
                    $line->quantity,
                    $line->getUnitPrice()->amount,
                    $line->total->amount,
                    $line->available,
                ],
                $priced->lines,
            ),
        );
    }

    #[Test]
    public function linesThatCannotBeBoughtAreMarkedAndLeftOutOfTheTotals(): void
    {
        $this->updateBehindTheManager('UPDATE item_variant SET stock = 0 WHERE item_variant_id = 2');
        $priced = $this->pricer->price(Cart::empty()->add(5, 1)->add(2, 1)->add(3, 2));

        static::assertSame(
            [[false, false, true], 9_000],
            [
                array_map(static fn(PricedLine $line): bool => $line->available, $priced->lines),
                $priced->totals->items->amount,
            ],
        );
    }

    #[Test]
    public function linesWhoseVariantOrItemIsGoneAreLeftOutOfTheCart(): void
    {
        $priced = $this->pricer->price(Cart::empty()->add(404, 1)->add(3, 1)->add(6, 2));

        static::assertEquals(
            [Cart::empty()->add(3, 1), [3], 4_500],
            [
                $priced->cart,
                array_map(static fn(PricedLine $line): int => $line->itemVariantId, $priced->lines),
                $priced->totals->items->amount,
            ],
        );
    }

    #[Test]
    public function shippingForAnAddressComesFromTheRateTable(): void
    {
        $this->seedRateTable();
        $this->classify(1, 2);
        $this->classify(3, 1);

        $priced = $this->pricer->price(Cart::empty()->add(1, 1)->add(3, 2), CommerceFactory::deliveryAddress('NZ'));

        static::assertSame([194_000, 9_000, 203_000, 0], self::amounts($priced->totals));
    }

    #[Override]
    protected function setUp(): void
    {
        $this->setUpOrderServices();
        $this->seedCatalogue();
        $this->pricer = new CartPricer(
            new ItemRepository($this->em),
            $this->variants,
            $this->pricing(),
            $this->vouchers,
        );
    }

    /**
     * Beside the trait's items 1 and 2 (one unit each): variant 3, an A3 print of 10; variant 4, untracked; variant 5,
     * of an unlisted item; and variant 6, whose item is gone.
     */
    private function seedCatalogue(): void
    {
        foreach ([
            ['Swan Bay (print)', 'listed'],
            ['Gift card',        'listed'],
            ['Withdrawn',        'unlisted'],
        ] as [$title, $status]) {
            $this->insert('item', ['title' => $title, 'status' => $status]);
        }

        foreach ([
            [3,  'A3', 4_500, 10],
            [4,  null, 5_000, null],
            [5,  null, 1_000, 5],
            [99, null, 700,   5],
        ] as [
            $item,
            $label,
            $price,
            $stock,
        ]) {
            $this->insert('item_variant', [
                'item_id' => $item,
                'label'   => $label,
                'price'   => $price,
                'stock'   => $stock,
            ]);
        }
    }
}
