<?php

declare(strict_types=1);

namespace Contenir\Commerce\Order;

use Contenir\Commerce\Config\CommerceSettings;
use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Exception\InvalidTransitionException;
use Contenir\Commerce\Exception\ItemUnavailableException;
use Contenir\Commerce\Exception\OrderNotFoundException;
use Contenir\Commerce\Exception\OverflowException;
use Contenir\Commerce\Exception\PaymentFailedException;
use Contenir\Commerce\Exception\PurchaseItemMismatchException;
use Contenir\Commerce\Exception\UnshippableException;
use Contenir\Commerce\Exception\VoucherRejectedException;
use Contenir\Commerce\Model\Entity\AbstractItemEntity;
use Contenir\Commerce\Model\Entity\AbstractItemVariantEntity;
use Contenir\Commerce\Model\Entity\AbstractOrderEntity;
use Contenir\Commerce\Model\Repository\VoucherRepository;
use Contenir\Commerce\Payment\CheckoutDiscount;
use Contenir\Commerce\Payment\CheckoutLineItem;
use Contenir\Commerce\Payment\CheckoutRequest;
use Contenir\Commerce\Payment\CheckoutSession;
use Contenir\Commerce\Payment\PaymentGatewayInterface;
use Contenir\Commerce\Shipping\ShippingOption;
use Contenir\Db\Model\Exception\ExceptionInterface as DbModelException;
use Throwable;

use function array_map;
use function sprintf;

/**
 * The public site's side of an order: create the pending order from the
 * cart and send the buyer to the payment provider.
 *
 * @api
 */
final readonly class CheckoutService
{
    /**
     * @mago-expect lint:excessive-parameter-list One collaborator per concern of creating and paying for an order.
     */
    public function __construct(
        private OrderStore $store,
        private ItemInventory $inventory,
        private PurchaseItemCheck $itemCheck,
        private PaymentGatewayInterface $gateway,
        private CommerceSettings $settings,
        private OrderPricing $pricing,
        private VoucherRepository $vouchers,
    ) {}

    /**
     * Sends the buyer to the payment provider for a pending order that has
     * not started checkout yet. Each checkout attempt needs its own order,
     * so that a payment through an older session can still be matched. A
     * shipped order (one with a delivery address) sends its shipping
     * charge as the session's shipping line, even when it is free. An
     * order with a discount sends it to be taken off the line items,
     * labelled with its voucher code.
     *
     * @throws ItemUnavailableException When an item has sold out or been unlisted since the order was created.
     * @throws InvalidTransitionException When the order is not pending or checkout has already begun.
     * @throws OrderNotFoundException When the order has not been saved.
     * @throws PaymentFailedException
     * @throws InvalidArgumentException When a stored price is negative.
     * @throws DbModelException
     */
    public function beginCheckout(AbstractOrderEntity $order, string $successUrl, string $cancelUrl): CheckoutSession
    {
        if (OrderStatus::Pending !== $order->status) {
            throw InvalidTransitionException::checkoutNotPending($order->status);
        }

        if (null !== $order->stripeCheckoutSessionId) {
            throw InvalidTransitionException::checkoutAlreadyStarted($order->orderRef);
        }

        $items = $this->store->purchaseItemsFor($order);
        $this->inventory->assertAvailable($items);

        $session = $this->gateway->createCheckoutSession(new CheckoutRequest(
            array_map(
                static fn(PurchaseItem $item): CheckoutLineItem => new CheckoutLineItem(
                    null === $item->variantLabel ? $item->title : sprintf('%s — %s', $item->title, $item->variantLabel),
                    $item->unitPrice,
                    $item->quantity,
                    $item->description,
                ),
                $items,
            ),
            $successUrl,
            $cancelUrl,
            $order->customerEmail,
            [
                'order_ref' => $order->orderRef,
                'order_id'  => (string) $order->getId(),
            ],
            shipping: null === $order->deliveryCountry
                ? null
                : new ShippingOption(ShippingOption::DEFAULT_LABEL, $order->getShippingCharge()),
            discount: 0 === $order->discount
                ? null
                : new CheckoutDiscount($order->voucherCode ?? CheckoutDiscount::DEFAULT_LABEL, $order->getDiscount()),
        ));

        $order->stripeCheckoutSessionId = $session->id;
        $order->updated                 = $this->store->now();
        $this->store->save($order);

        return $session;
    }

    /**
     * Creates a pending order with a snapshot of each item. Each item's
     * unit price, and its title and variant label where the item and
     * variant have them, must match them as stored: the order never trusts
     * the caller's prices. The
     * reference takes the configured format. The total, shipping charge,
     * tax rate and tax (gstAmount) are worked out by OrderPricing, as
     * CartPricer shows them for a cart. The order and its lines are written
     * in one transaction.
     *
     * With a delivery address the order is shipped: the shipping rate
     * prices the items for the address, and its first option's charge is
     * recorded as the shipping charge and included in the total and the
     * tax. Without one the order is not shipped and its charge is $0.
     *
     * With a voucher code the voucher's discount comes off the items, and
     * the order records it with the voucher and its code. The voucher is
     * not used up here, but when the order's payment completes.
     *
     * The customer's billing address, when they gave one, and their
     * newsletter opt-in are recorded on the order.
     *
     * @param list<PurchaseItem> $items
     *
     * @throws ItemUnavailableException When an item has sold out or been unlisted since it was carted.
     * @throws UnshippableException When an item cannot be shipped to the delivery address.
     * @throws VoucherRejectedException When the voucher code cannot be used for the items.
     * @throws PurchaseItemMismatchException When an item's price, title or label differs from the stored one.
     * @throws InvalidArgumentException When there are no items, a variant appears twice, or a voucher's stored rules
     *                                  are not valid.
     * @throws OverflowException When the total exceeds the integer range of cents.
     * @throws DbModelException
     * @throws Throwable Database errors, after rolling back.
     */
    public function createPendingOrder(
        array $items,
        CustomerDetails $customer,
        ?DeliveryAddress $deliveryAddress = null,
        ?string $voucherCode = null,
    ): AbstractOrderEntity {
        if ([] === $items) {
            throw new InvalidArgumentException('An order requires at least one item');
        }

        $this->itemCheck->assertDistinct($items);
        $listed = $this->inventory->available($items);
        $this->itemCheck->assertListed($listed);

        $totals = $this->pricing->totalsFor(
            $items,
            $deliveryAddress,
            null === $voucherCode ? null : $this->vouchers->getByCode($voucherCode),
        );

        return $this->store->transactional(
            /**
             * @throws OrderNotFoundException
             * @throws DbModelException
             */
            fn(): AbstractOrderEntity => $this->writeOrder($listed, $customer, $deliveryAddress, $totals),
        );
    }

    /**
     * The order's lines as purchase items, in the order they were added. A
     * line whose variant has since been deleted has variant id 0.
     *
     * @return list<PurchaseItem>
     *
     * @throws OrderNotFoundException When the order has not been saved.
     * @throws InvalidArgumentException When a stored price is negative.
     * @throws DbModelException
     */
    public function purchaseItemsFor(AbstractOrderEntity $order): array
    {
        return $this->store->purchaseItemsFor($order);
    }

    /**
     * @param list<array{PurchaseItem, AbstractItemVariantEntity, AbstractItemEntity}> $listed
     *
     * @throws OrderNotFoundException
     * @throws DbModelException
     *
     * @mago-expect lint:halstead One assignment per column of a new order and its lines.
     */
    private function writeOrder(
        array $listed,
        CustomerDetails $customer,
        ?DeliveryAddress $deliveryAddress,
        OrderTotals $totals,
    ): AbstractOrderEntity {
        $now                   = $this->store->now();
        $order                 = $this->store->newOrder();
        $order->orderRef       = $this->settings->pendingOrderReference();
        $order->customerName   = $customer->name;
        $order->customerEmail  = $customer->email;
        $order->customerPhone  = $customer->phone;
        $order->customerNotes  = $customer->notes;
        $order->status         = OrderStatus::Pending;
        $order->shippingCharge = $totals->shipping->amount;
        $order->discount       = $totals->discount->amount;
        $order->voucherId      = $totals->voucher?->voucherId;
        $order->voucherCode    = $totals->voucher?->code;
        $order->total          = $totals->total->amount;
        $order->taxRate        = $totals->taxRate->partsPerMillion;
        $order->gstAmount      = $totals->tax->amount;
        $order->created        = $now;
        $order->updated        = $now;
        if (null !== $deliveryAddress) {
            $order->setDeliveryAddress($deliveryAddress);
        }

        if (null !== $customer->billingAddress) {
            $order->setBillingAddress($customer->billingAddress);
        }

        $order->newsletterOptIn = $customer->newsletterOptIn;

        $this->store->save($order);

        $order->orderRef = $this->settings->orderReference($order->getId(), $now);
        $this->store->save($order);

        foreach ($listed as [$item, $variant]) {
            $line                = $this->store->newLine();
            $line->orderId       = $order->getId();
            $line->itemId        = $variant->itemId;
            $line->itemVariantId = $item->itemVariantId;
            $line->title         = $item->title;
            $line->variantLabel  = $item->variantLabel;
            $line->description   = $item->description;
            $line->unitPrice     = $item->unitPrice->amount;
            $line->quantity      = $item->quantity;
            $line->created       = $now;
            $this->store->save($line);
        }

        return $order;
    }
}
