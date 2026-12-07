<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Unit\Model\Entity;

use Contenir\Commerce\Exception\OrderNotFoundException;
use Contenir\Commerce\Item\ItemStatus;
use Contenir\Commerce\Model\Entity\ItemEntity;
use Contenir\Commerce\Model\Entity\ItemVariantEntity;
use Contenir\Commerce\Model\Entity\OrderEntity;
use Contenir\Commerce\Model\Entity\OrderItemEntity;
use Contenir\Commerce\Model\Entity\ShippingClassEntity;
use Contenir\Commerce\Model\Entity\ShippingRateEntity;
use Contenir\Commerce\Model\Entity\ShippingZoneCountryEntity;
use Contenir\Commerce\Model\Entity\ShippingZoneEntity;
use Contenir\Commerce\Order\BillingAddress;
use Contenir\Commerce\Order\DeliveryAddress;
use Contenir\Commerce\Tests\TestAsset\Factory\CommerceFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
final class EntityAccessorsTest extends TestCase
{
    /**
     * @return array<string, array{ItemStatus, bool}>
     */
    public static function listingProvider(): array
    {
        return [
            'listed'   => [ItemStatus::Listed, true],
            'unlisted' => [ItemStatus::Unlisted, false],
        ];
    }

    /**
     * @return array<string, array{?int, int, bool}>
     */
    public static function stockProvider(): array
    {
        return [
            'untracked, any quantity' => [null, 1_000, true],
            'exactly enough'          => [3, 3, true],
            'more than enough'        => [3, 1, true],
            'one short'               => [3, 4, false],
            'sold out'                => [0, 1, false],
        ];
    }

    #[Test]
    public function aNewOrderHasNoBillingAddressAndNoNewsletterOptIn(): void
    {
        $order = new OrderEntity();

        static::assertSame(
            [null, null, false],
            [$order->billingCountry, $order->getBillingAddress(), $order->newsletterOptIn],
        );
    }

    #[DataProvider('listingProvider')]
    #[Test]
    public function anItemIsListedOnlyWhileItsStatusSaysSo(ItemStatus $status, bool $listed): void
    {
        static::assertSame($listed, CommerceFactory::item(status: $status)->isListed());
    }

    #[Test]
    public function anItemsTitleIsItsTitleColumn(): void
    {
        static::assertSame([null, 'Rip Tide'], [
            CommerceFactory::item(null)->getTitle(),
            CommerceFactory::item('Rip Tide')->getTitle(),
        ]);
    }

    #[Test]
    public function anOrderExposesItsTotalsAsMoney(): void
    {
        $order                 = new OrderEntity();
        $order->total          = 283_000;
        $order->shippingCharge = 2_500;
        $order->gstAmount      = 25_727;
        $order->taxRate        = 100_000;
        $order->refundedAmount = 50_000;
        $order->discount       = 4_000;

        static::assertSame(
            [283_000, 2_500, 4_000, 25_727, 100_000, 50_000],
            [
                $order->getTotal()->amount,
                $order->getShippingCharge()->amount,
                $order->getDiscount()->amount,
                $order->getGstAmount()->amount,
                $order->getTaxRate()->partsPerMillion,
                $order->getRefundedAmount()->amount,
            ],
        );
    }

    #[Test]
    public function anOrderItemPricesItsUnitsAsMoney(): void
    {
        $line            = new OrderItemEntity();
        $line->unitPrice = 3_500;
        $line->quantity  = 3;

        static::assertSame([3_500, 10_500], [$line->getUnitPrice()->amount, $line->getTotal()->amount]);
    }

    #[Test]
    public function anOrderReturnsTheBillingAddressItWasGiven(): void
    {
        $order = new OrderEntity();
        $order->setBillingAddress(CommerceFactory::billingAddress('NZ'));

        static::assertEquals(CommerceFactory::billingAddress('NZ'), $order->getBillingAddress());
    }

    #[Test]
    public function anOrderReturnsTheDeliveryAddressItWasGiven(): void
    {
        $order = new OrderEntity();
        $order->setDeliveryAddress(CommerceFactory::deliveryAddress('NZ'));

        static::assertEquals(CommerceFactory::deliveryAddress('NZ'), $order->getDeliveryAddress());
    }

    #[Test]
    public function anOrderStoresTheBillingAddressInItsColumns(): void
    {
        $order = new OrderEntity();
        $order->setBillingAddress(
            new BillingAddress('Accounts', '1 Queen St', null, 'Auckland', null, '1010', 'nz'),
        );

        static::assertSame(
            ['Accounts', '1 Queen St', null, 'Auckland', null, '1010', 'NZ'],
            [
                $order->billingName,
                $order->billingAddress1,
                $order->billingAddress2,
                $order->billingSuburb,
                $order->billingState,
                $order->billingPostcode,
                $order->billingCountry,
            ],
        );
    }

    #[Test]
    public function anOrderStoresTheDeliveryAddressInItsColumns(): void
    {
        $order = new OrderEntity();
        $order->setDeliveryAddress(
            new DeliveryAddress('Avery Buyer', '1 Queen St', null, 'Auckland', null, '1010', 'nz'),
        );

        static::assertSame(
            ['Avery Buyer', '1 Queen St', null, 'Auckland', null, '1010', 'NZ'],
            [
                $order->deliveryName,
                $order->deliveryAddress1,
                $order->deliveryAddress2,
                $order->deliverySuburb,
                $order->deliveryState,
                $order->deliveryPostcode,
                $order->deliveryCountry,
            ],
        );
    }

    #[Test]
    public function anOrderWithoutABillingCountryHasNoBillingAddress(): void
    {
        $order                  = new OrderEntity();
        $order->billingName     = 'Accounts';
        $order->billingAddress1 = '2 Example Road';
        $order->billingSuburb   = 'Carlton';

        static::assertNull($order->getBillingAddress());
    }

    #[Test]
    public function anOrderWithoutADeliveryCountryIsNotShipped(): void
    {
        $order                   = new OrderEntity();
        $order->deliveryName     = 'Avery Buyer';
        $order->deliveryAddress1 = '12 Wharf Road';
        $order->deliverySuburb   = 'Fitzroy';

        static::assertNull($order->getDeliveryAddress());
    }

    #[Test]
    public function anUnsavedOrderHasNoId(): void
    {
        $this->expectException(OrderNotFoundException::class);
        $this->expectExceptionMessage('The order has no id; save it first');

        (new OrderEntity())->getId();
    }

    #[Test]
    public function aSavedOrderReturnsItsId(): void
    {
        $order          = new OrderEntity();
        $order->orderId = 7;

        static::assertSame(7, $order->getId());
    }

    #[Test]
    public function aShippingRateExposesItsPricesAsMoney(): void
    {
        $rate                 = new ShippingRateEntity();
        $rate->firstItem      = 2_500;
        $rate->eachAdditional = 900;

        static::assertSame([2_500, 900], [$rate->getFirstItem()->amount, $rate->getEachAdditional()->amount]);
    }

    #[Test]
    public function aVariantHasStockForOneUnitByDefault(): void
    {
        static::assertSame([true, false], [
            CommerceFactory::variant(1, stock: 1)->hasStock(),
            CommerceFactory::variant(1, stock: 0)->hasStock(),
        ]);
    }

    #[DataProvider('stockProvider')]
    #[Test]
    public function aVariantHasStockWhileEnoughUnitsRemain(?int $stock, int $quantity, bool $hasStock): void
    {
        static::assertSame($hasStock, CommerceFactory::variant(1, stock: $stock)->hasStock($quantity));
    }

    #[Test]
    public function aVariantPriceIsMoney(): void
    {
        static::assertSame(98_000, CommerceFactory::variant(1, price: 98_000)->getPrice()->amount);
    }

    #[Test]
    public function aVariantTracksStockOnlyWhenItHasACount(): void
    {
        static::assertSame([true, true, false], [
            CommerceFactory::variant(1, stock: 5)->isStockTracked(),
            CommerceFactory::variant(1, stock: 0)->isStockTracked(),
            CommerceFactory::variant(1, stock: null)->isStockTracked(),
        ]);
    }

    #[Test]
    public function newEntitiesTakeTheColumnDefaults(): void
    {
        $order   = new OrderEntity();
        $item    = new ItemEntity();
        $variant = new ItemVariantEntity();
        $line    = new OrderItemEntity();

        static::assertSame(
            [
                '',
                'pending',
                0,
                0,
                0,
                null,
                null,
                null,
                0,
                0,
                0,
                null,
                null,
                null,
                'listed',
                null,
                null,
                0,
                null,
                null,
                0,
                0,
                1,
            ],
            [
                $order->orderRef,
                $order->status->value,
                $order->total,
                $order->shippingCharge,
                $order->discount,
                $order->voucherId,
                $order->voucherCode,
                $order->voucherRedeemedAt,
                $order->gstAmount,
                $order->taxRate,
                $order->refundedAmount,
                $order->deliveryCountry,
                $order->getDeliveryAddress(),
                $item->title,
                $item->status->value,
                $variant->label,
                $variant->sku,
                $variant->price,
                $variant->stock,
                $variant->shippingClassId,
                $variant->sequence,
                $line->unitPrice,
                $line->quantity,
            ],
        );
    }

    #[Test]
    public function newShippingEntitiesTakeTheColumnDefaults(): void
    {
        $zone    = new ShippingZoneEntity();
        $country = new ShippingZoneCountryEntity();
        $class   = new ShippingClassEntity();
        $rate    = new ShippingRateEntity();

        static::assertSame(
            ['', 0, 0, '', '', null, null, null, null, 0, 0, 0, 0, 0],
            [
                $zone->name,
                $zone->sequence,
                $country->shippingZoneId,
                $country->countryCode,
                $class->name,
                $class->weight,
                $class->height,
                $class->width,
                $class->depth,
                $class->sequence,
                $rate->shippingClassId,
                $rate->shippingZoneId,
                $rate->firstItem,
                $rate->eachAdditional,
            ],
        );
    }
}
