<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\TestAsset\Factory;

use Contenir\Commerce\Discount\VoucherDiscountType;
use Contenir\Commerce\Item\ItemStatus;
use Contenir\Commerce\Model\Entity\ItemEntity;
use Contenir\Commerce\Model\Entity\ItemVariantEntity;
use Contenir\Commerce\Model\Entity\VoucherEntity;
use Contenir\Commerce\Money\Money;
use Contenir\Commerce\Order\BillingAddress;
use Contenir\Commerce\Order\CustomerDetails;
use Contenir\Commerce\Order\DeliveryAddress;
use Contenir\Commerce\Order\PurchaseItem;
use DateTimeImmutable;

/**
 * Builds valid commerce objects for tests.
 */
final class CommerceFactory
{
    /**
     * A buyer who pays from another address and asked for the newsletter.
     */
    public static function billedCustomer(): CustomerDetails
    {
        return new CustomerDetails(
            'Avery Buyer',
            'avery@example.test',
            billingAddress: self::billingAddress(),
            newsletterOptIn: true,
        );
    }

    public static function billingAddress(string $country = 'AU'): BillingAddress
    {
        return new BillingAddress(
            name: 'Accounts',
            addressLine1: '2 Example Road',
            addressLine2: 'Level 3',
            suburb: 'Carlton',
            state: 'VIC',
            postcode: '3053',
            country: $country,
        );
    }

    public static function customer(): CustomerDetails
    {
        return new CustomerDetails('Avery Buyer', 'avery@example.test', '0400 000 000', 'Will collect Saturday');
    }

    public static function deliveryAddress(string $country = 'AU'): DeliveryAddress
    {
        return new DeliveryAddress(
            name: 'Avery Buyer',
            addressLine1: '12 Wharf Road',
            addressLine2: 'Unit 4',
            suburb: 'Fitzroy',
            state: 'VIC',
            postcode: '3065',
            country: $country,
        );
    }

    public static function item(
        ?string $title = 'Headland, Dawn',
        ItemStatus $status = ItemStatus::Listed,
    ): ItemEntity {
        $item         = new ItemEntity();
        $item->title  = $title;
        $item->status = $status;

        return $item;
    }

    public static function purchaseItem(
        int $itemVariantId,
        string $title = 'Headland, Dawn',
        int $price = 185_000,
        int $quantity = 1,
        ?string $variantLabel = null,
    ): PurchaseItem {
        return new PurchaseItem(
            $itemVariantId,
            $title,
            Money::fromCents($price),
            $quantity,
            $variantLabel,
            'June Hollis',
        );
    }

    public static function variant(
        int $itemId,
        int $price = 185_000,
        ?int $stock = 1,
        ?string $label = null,
    ): ItemVariantEntity {
        $variant         = new ItemVariantEntity();
        $variant->itemId = $itemId;
        $variant->price  = $price;
        $variant->stock  = $stock;
        $variant->label  = $label;

        return $variant;
    }

    /**
     * A voucher for $20.00 off by default, with no minimum spend, no dates and no limit.
     *
     * @mago-expect lint:excessive-parameter-list One parameter per rule a test varies.
     */
    public static function voucher(
        string $code = 'WINTER',
        VoucherDiscountType $type = VoucherDiscountType::Amount,
        int $value = 2_000,
        ?int $minimumSpend = null,
        ?int $usageLimit = null,
        int $timesUsed = 0,
        ?DateTimeImmutable $startsAt = null,
        ?DateTimeImmutable $endsAt = null,
    ): VoucherEntity {
        $voucher                = new VoucherEntity();
        $voucher->code          = $code;
        $voucher->discountType  = $type;
        $voucher->discountValue = $value;
        $voucher->minimumSpend  = $minimumSpend;
        $voucher->usageLimit    = $usageLimit;
        $voucher->timesUsed     = $timesUsed;
        $voucher->startsAt      = $startsAt;
        $voucher->endsAt        = $endsAt;

        return $voucher;
    }
}
