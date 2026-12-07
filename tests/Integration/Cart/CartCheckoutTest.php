<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Integration\Cart;

use Contenir\Commerce\Cart\Cart;
use Contenir\Commerce\Cart\CartCheckout;
use Contenir\Commerce\Cart\CartPricer;
use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Exception\ItemUnavailableException;
use Contenir\Commerce\Model\Repository\ItemRepository;
use Contenir\Commerce\Tests\TestAsset\Factory\CommerceFactory;
use Contenir\Commerce\Tests\Trait\OrderServicesTrait;
use Contenir\Commerce\Tests\Trait\RateTableTrait;
use Override;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_slice;

/**
 * Creating the pending order for a cart, in a fresh in-memory database per test.
 */
#[Group('integration')]
final class CartCheckoutTest extends TestCase
{
    use OrderServicesTrait;
    use RateTableTrait;

    private CartCheckout $cartCheckout;

    private CartPricer $pricer;

    #[Test]
    public function aCartWithALineThatCannotBeBoughtIsRefused(): void
    {
        $this->expectExceptionObject(ItemUnavailableException::forTitles(['Withdrawn']));

        $this->cartCheckout->createPendingOrder(Cart::empty()->add(3, 1)->add(5, 1), CommerceFactory::customer());
    }

    #[Test]
    public function aCartWithALineWhoseVariantIsGoneIsRefused(): void
    {
        $this->expectExceptionObject(ItemUnavailableException::forTitles(['Item variant 404', 'Item variant 6']));

        $this->cartCheckout->createPendingOrder(
            Cart::empty()->add(404, 1)->add(3, 1)->add(6, 1),
            CommerceFactory::customer(),
        );
    }

    #[Test]
    public function anEmptyCartIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->cartCheckout->createPendingOrder(Cart::empty(), CommerceFactory::customer());
    }

    #[Test]
    public function theOrderRecordsEachLineFromTheStoredRows(): void
    {
        $order = $this->cartCheckout->createPendingOrder(
            Cart::empty()->add(3, 2)->add(1, 1),
            CommerceFactory::customer(),
        );

        static::assertSame(
            [
                [$order->getId(), 3, 3, 'Swan Bay (print)', 'A3', null, 4_500, 2],
                [$order->getId(), 1, 1, 'Headland, Dawn', null, null, 185_000, 1],
            ],
            [
                array_slice($this->lineRow(1), offset: 0, length: 8),
                array_slice($this->lineRow(2), offset: 0, length: 8),
            ],
        );
    }

    #[Test]
    public function theOrderRecordsTheBuyersBillingAddressAndNewsletterOptIn(): void
    {
        $order = $this->cartCheckout->createPendingOrder(Cart::empty()->add(1, 1), CommerceFactory::billedCustomer());

        static::assertSame(
            ['billing_name' => 'Accounts', 'billing_country' => 'AU', 'newsletter_opt_in' => 1],
            $this->orderRow(['billing_name', 'billing_country', 'newsletter_opt_in'], (int) $order->getId()),
        );
    }

    #[Test]
    public function theOrderRecordsTheDiscountThePricedCartShows(): void
    {
        $this->seedRateTable();
        $this->classify(1, 2);
        $this->classify(3, 1);
        $this->insert('commerce_voucher', [
            'code'           => 'WINTER',
            'discount_type'  => 'percentage',
            'discount_value' => 1_250,
        ]);
        $cart    = Cart::empty()->add(1, 1)->add(3, 2);
        $address = CommerceFactory::deliveryAddress('AU');
        $totals  = $this->pricer->price($cart, $address, 'WINTER')->totals;

        $order = $this->cartCheckout->createPendingOrder($cart, CommerceFactory::customer(), $address, 'WINTER');

        static::assertSame(
            [
                'total'        => $totals->total->amount,
                'discount'     => $totals->discount->amount,
                'gst_amount'   => $totals->tax->amount,
                'tax_rate'     => $totals->taxRate->partsPerMillion,
                'voucher_code' => 'WINTER',
            ],
            $this->orderRow(['total', 'discount', 'gst_amount', 'tax_rate', 'voucher_code'], (int) $order->getId()),
        );
    }

    #[Test]
    public function theOrderRecordsTheFiguresThePricedCartShows(): void
    {
        $this->seedRateTable();
        $this->classify(1, 2);
        $this->classify(3, 1);
        $cart    = Cart::empty()->add(1, 1)->add(3, 2);
        $address = CommerceFactory::deliveryAddress('NZ');
        $totals  = $this->pricer->price($cart, $address)->totals;

        $order = $this->cartCheckout->createPendingOrder($cart, CommerceFactory::customer(), $address);

        static::assertSame(
            [
                'total'            => $totals->total->amount,
                'shipping_charge'  => $totals->shipping->amount,
                'gst_amount'       => $totals->tax->amount,
                'delivery_country' => 'NZ',
            ],
            $this->orderRow(['total', 'shipping_charge', 'gst_amount', 'delivery_country'], (int) $order->getId()),
        );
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
        $this->cartCheckout = new CartCheckout($this->pricer, $this->checkout);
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
