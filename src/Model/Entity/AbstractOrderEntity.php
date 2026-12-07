<?php

declare(strict_types=1);

namespace Contenir\Commerce\Model\Entity;

use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Exception\OrderNotFoundException;
use Contenir\Commerce\Money\Money;
use Contenir\Commerce\Money\TaxRate;
use Contenir\Commerce\Order\BillingAddress;
use Contenir\Commerce\Order\DeliveryAddress;
use Contenir\Commerce\Order\OrderStatus;
use Contenir\Db\Model\Collection;
use Contenir\Db\Model\Mapping\Column;
use Contenir\Db\Model\Mapping\HasMany;
use Contenir\Db\Model\Mapping\Id;
use DateTimeImmutable;

/**
 * An order. Change its status through the order services, which enforce
 * the OrderStatus lifecycle; the timestamps record when each step happened.
 *
 * Extend it with a final class carrying #[Table('commerce_order')] (or use
 * OrderEntity) and add the site's own columns there; point the
 * "contenir_commerce.order_entity" config key at that class.
 *
 * @api
 *
 * @consistent-constructor Entities are created with no constructor arguments.
 *
 * @mago-expect lint:too-many-properties One property per column of the commerce_order table.
 * @mago-expect lint:too-many-methods An accessor for each money column and each address.
 */
abstract class AbstractOrderEntity
{
    #[Id(generated: true)]
    #[Column('order_id')]
    public ?int $orderId = null;

    #[Column('order_ref')]
    public string $orderRef = '';

    #[Column('customer_name')]
    public ?string $customerName = null;

    #[Column('customer_email')]
    public ?string $customerEmail = null;

    #[Column('customer_phone')]
    public ?string $customerPhone = null;

    #[Column('delivery_name')]
    public ?string $deliveryName = null;

    #[Column('delivery_address_1')]
    public ?string $deliveryAddress1 = null;

    #[Column('delivery_address_2')]
    public ?string $deliveryAddress2 = null;

    #[Column('delivery_suburb')]
    public ?string $deliverySuburb = null;

    #[Column('delivery_state')]
    public ?string $deliveryState = null;

    #[Column('delivery_postcode')]
    public ?string $deliveryPostcode = null;

    /**
     * The delivery address's two-letter country code; null for an order that is not shipped.
     */
    #[Column('delivery_country')]
    public ?string $deliveryCountry = null;

    #[Column('billing_name')]
    public ?string $billingName = null;

    #[Column('billing_address_1')]
    public ?string $billingAddress1 = null;

    #[Column('billing_address_2')]
    public ?string $billingAddress2 = null;

    #[Column('billing_suburb')]
    public ?string $billingSuburb = null;

    #[Column('billing_state')]
    public ?string $billingState = null;

    #[Column('billing_postcode')]
    public ?string $billingPostcode = null;

    /**
     * The billing address's two-letter country code; null when the buyer gave no billing address.
     */
    #[Column('billing_country')]
    public ?string $billingCountry = null;

    /**
     * Whether the buyer asked for the shop's newsletter at checkout.
     */
    #[Column('newsletter_opt_in')]
    public bool $newsletterOptIn = false;

    #[Column]
    public OrderStatus $status = OrderStatus::Pending;

    /**
     * Tax-inclusive total in cents.
     */
    #[Column]
    public int $total = 0;

    /**
     * The tax-inclusive shipping charge in cents, included in the total.
     */
    #[Column('shipping_charge')]
    public int $shippingCharge = 0;

    /**
     * The tax-inclusive discount off the items in cents, already taken off the total; never off the shipping.
     */
    #[Column]
    public int $discount = 0;

    /**
     * The voucher that gave the discount; null without one, or once the voucher is deleted.
     */
    #[Column('voucher_id')]
    public ?int $voucherId = null;

    /**
     * The voucher's code as the order used it, kept when the voucher changes or is deleted.
     */
    #[Column('voucher_code')]
    public ?string $voucherCode = null;

    /**
     * When the order's payment used up one use of its voucher; null until then, and for a payment that found the
     * voucher used up by other orders first.
     */
    #[Column('voucher_redeemed_at')]
    public ?DateTimeImmutable $voucherRedeemedAt = null;

    /**
     * The tax included in the total, in cents, at the order's tax rate.
     */
    #[Column('gst_amount')]
    public int $gstAmount = 0;

    /**
     * The tax rate the tax rule chose when the order was created, in parts per million (10% is 100,000); 0 for an
     * order without tax, such as an export.
     */
    #[Column('tax_rate')]
    public int $taxRate = 0;

    /**
     * The tax-inclusive amount refunded so far, in cents; the total once the order is refunded in full.
     */
    #[Column('refunded_amount')]
    public int $refundedAmount = 0;

    #[Column('stripe_checkout_session_id')]
    public ?string $stripeCheckoutSessionId = null;

    #[Column('stripe_payment_intent_id')]
    public ?string $stripePaymentIntentId = null;

    /**
     * The direct-charge gateway's id for the charge that paid the order;
     * null for an order paid through hosted checkout, or not paid.
     */
    #[Column('direct_charge_id')]
    public ?string $directChargeId = null;

    #[Column('customer_notes')]
    public ?string $customerNotes = null;

    #[Column('staff_notes')]
    public ?string $staffNotes = null;

    /**
     * The carrier the order was dispatched with, when staff gave one.
     */
    #[Column]
    public ?string $carrier = null;

    /**
     * The carrier's tracking number, when staff gave one.
     */
    #[Column('tracking_number')]
    public ?string $trackingNumber = null;

    #[Column('paid_at')]
    public ?DateTimeImmutable $paidAt = null;

    #[Column('dispatched_at')]
    public ?DateTimeImmutable $dispatchedAt = null;

    #[Column('delivered_at')]
    public ?DateTimeImmutable $deliveredAt = null;

    #[Column('collected_at')]
    public ?DateTimeImmutable $collectedAt = null;

    #[Column('refunded_at')]
    public ?DateTimeImmutable $refundedAt = null;

    #[Column('cancelled_at')]
    public ?DateTimeImmutable $cancelledAt = null;

    #[Column]
    public ?DateTimeImmutable $created = null;

    #[Column]
    public ?DateTimeImmutable $updated = null;

    /**
     * The order's lines as the default OrderItemEntity. A site that
     * configures its own order item entity redeclares this property on its
     * order entity with that class in #[HasMany].
     *
     * @var Collection<AbstractOrderItemEntity>
     */
    #[HasMany(OrderItemEntity::class, foreignKey: 'order_id', orderBy: ['order_item_id' => 'ASC'])]
    public Collection $items;

    /**
     * The billing address, or null when the buyer gave none (no billing
     * country), as when it is the delivery address.
     *
     * @throws InvalidArgumentException When the stored address is incomplete or its country malformed.
     */
    public function getBillingAddress(): ?BillingAddress
    {
        return null === $this->billingCountry ? null : $this->billingAddressTo($this->billingCountry);
    }

    /**
     * The delivery address, or null for an order that is not shipped (no
     * delivery country).
     *
     * @throws InvalidArgumentException When the stored address is incomplete or its country malformed.
     */
    public function getDeliveryAddress(): ?DeliveryAddress
    {
        return null === $this->deliveryCountry ? null : $this->deliveryAddressTo($this->deliveryCountry);
    }

    /**
     * @throws InvalidArgumentException When the stored amount is negative.
     */
    public function getDiscount(): Money
    {
        return Money::fromCents($this->discount);
    }

    /**
     * @throws InvalidArgumentException When the stored amount is negative.
     */
    public function getGstAmount(): Money
    {
        return Money::fromCents($this->gstAmount);
    }

    /**
     * @throws OrderNotFoundException When the order has not been saved.
     */
    public function getId(): int
    {
        return $this->orderId ?? throw OrderNotFoundException::unsaved();
    }

    /**
     * @throws InvalidArgumentException When the stored amount is negative.
     */
    public function getRefundedAmount(): Money
    {
        return Money::fromCents($this->refundedAmount);
    }

    /**
     * @throws InvalidArgumentException When the stored amount is negative.
     */
    public function getShippingCharge(): Money
    {
        return Money::fromCents($this->shippingCharge);
    }

    /**
     * @throws InvalidArgumentException When the stored rate is outside 0% to 100%.
     */
    public function getTaxRate(): TaxRate
    {
        return TaxRate::fromPartsPerMillion($this->taxRate);
    }

    /**
     * @throws InvalidArgumentException When the stored amount is negative.
     */
    public function getTotal(): Money
    {
        return Money::fromCents($this->total);
    }

    /**
     * Copies the address into the billing columns.
     */
    public function setBillingAddress(BillingAddress $address): void
    {
        $this->billingName     = $address->name;
        $this->billingAddress1 = $address->addressLine1;
        $this->billingAddress2 = $address->addressLine2;
        $this->billingSuburb   = $address->suburb;
        $this->billingState    = $address->state;
        $this->billingPostcode = $address->postcode;
        $this->billingCountry  = $address->country;
    }

    /**
     * Copies the address into the delivery columns. The shipping charge is
     * not recalculated.
     */
    public function setDeliveryAddress(DeliveryAddress $address): void
    {
        $this->deliveryName     = $address->name;
        $this->deliveryAddress1 = $address->addressLine1;
        $this->deliveryAddress2 = $address->addressLine2;
        $this->deliverySuburb   = $address->suburb;
        $this->deliveryState    = $address->state;
        $this->deliveryPostcode = $address->postcode;
        $this->deliveryCountry  = $address->country;
    }

    /**
     * @throws InvalidArgumentException When the stored address is incomplete or its country malformed.
     */
    private function billingAddressTo(string $country): BillingAddress
    {
        return new BillingAddress(
            (string) $this->billingName,
            (string) $this->billingAddress1,
            $this->billingAddress2,
            (string) $this->billingSuburb,
            $this->billingState,
            $this->billingPostcode,
            $country,
        );
    }

    /**
     * @throws InvalidArgumentException When the stored address is incomplete or its country malformed.
     */
    private function deliveryAddressTo(string $country): DeliveryAddress
    {
        return new DeliveryAddress(
            (string) $this->deliveryName,
            (string) $this->deliveryAddress1,
            $this->deliveryAddress2,
            (string) $this->deliverySuburb,
            $this->deliveryState,
            $this->deliveryPostcode,
            $country,
        );
    }
}
