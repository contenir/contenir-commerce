<?php

declare(strict_types=1);

namespace Contenir\Commerce\Order;

use Contenir\Commerce\Config\CommerceSettings;
use Contenir\Commerce\Event\NullEventDispatcher;
use Contenir\Commerce\Exception\ConfigurationException;
use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Exception\InvalidTransitionException;
use Contenir\Commerce\Exception\ItemUnavailableException;
use Contenir\Commerce\Exception\OrderNotFoundException;
use Contenir\Commerce\Exception\PaymentDeclinedException;
use Contenir\Commerce\Exception\PaymentFailedException;
use Contenir\Commerce\Model\Entity\AbstractOrderEntity;
use Contenir\Commerce\Model\Repository\OrderRepository;
use Contenir\Commerce\Order\Event\OrderStatusChanged;
use Contenir\Commerce\Payment\CardDetails;
use Contenir\Commerce\Payment\DirectChargeGatewayInterface;
use Contenir\Commerce\Payment\DirectChargeRequest;
use Contenir\Db\Model\Exception\ExceptionInterface as DbModelException;
use DateTimeImmutable;
use Psr\EventDispatcher\EventDispatcherInterface;
use SensitiveParameter;
use Throwable;

use function sprintf;

/**
 * Pays a pending order by charging a card the buyer typed on the site,
 * through the site's direct-charge gateway: the path beside hosted
 * checkout, for providers that take the card from the site's own page.
 *
 * The order is claimed for the attempt, its items are checked and their
 * units claimed from stock, the card is charged and the order is marked
 * paid, all in one transaction. A buyer whose item has sold is told so
 * before the card is charged; a declined card or a provider failure rolls
 * everything back, so the order stays pending and can be paid again. Of
 * two requests paying for one order at once, one charges and the other
 * reports the order already completed. Once the order is paid and saved,
 * OrderStatusChanged is dispatched, as for hosted checkout.
 *
 * The order's voucher, if any, is used up once the charge is approved, in
 * the same transaction, exactly as on hosted checkout's completion: a
 * declined card leaves it unused, and a voucher used up by other orders
 * first leaves the charge made with its discount, reported as voucherLost.
 *
 * The card is passed straight to the gateway: nothing of it is stored on
 * the order, in an event or in an exception.
 *
 * @api
 */
final readonly class DirectChargeService
{
    /**
     * @mago-expect lint:excessive-parameter-list One collaborator per concern of charging for an order.
     */
    public function __construct(
        private OrderStore $store,
        private OrderRepository $orders,
        private ItemInventory $inventory,
        private DirectChargeGatewayInterface $gateway,
        private CommerceSettings $settings,
        private EventDispatcherInterface $events = new NullEventDispatcher(),
    ) {}

    /**
     * Charges the order's total to the card and marks the order paid.
     *
     * $attempt identifies this attempt to pay: one per card form shown to
     * the buyer, sent again with the form if it is resubmitted. With the
     * order reference it makes the charge's idempotency key, so a
     * resubmitted form is one charge at a provider that supports
     * idempotency, while another card after a decline is a new attempt.
     *
     * Returns Completed when this call charged the card, or
     * AlreadyCompleted, without charging, when the order was already paid.
     *
     * The provider is called inside the transaction, so the order's row and
     * its variants' rows stay locked for the length of the call. If saving
     * or committing fails after the provider approved the charge, the buyer
     * has been charged but the order stays pending and the charge id is not
     * recorded: the database error propagates, and the charge must be found
     * at the provider by the order reference.
     *
     * @param array<string, string> $metadata sent to the gateway with the order's reference and id
     *
     * @throws PaymentDeclinedException When the card was declined; the order stays pending.
     * @throws PaymentFailedException When the provider failed; the order stays pending, and the charge may have been made.
     *     Also when an earlier attempt's claim on the order was never released (only possible without transactions).
     * @throws ItemUnavailableException When an item has sold out, been unlisted or been deleted; nothing was charged.
     * @throws InvalidTransitionException When the order has been cancelled or its hosted checkout has begun.
     * @throws OrderNotFoundException When the order has not been saved.
     * @throws ConfigurationException When the order repository has no adapter.
     * @throws InvalidArgumentException When a stored amount is invalid.
     * @throws DbModelException
     * @throws Throwable Database errors, after rolling back.
     */
    public function chargeOrder(
        AbstractOrderEntity $order,
        #[SensitiveParameter]
        CardDetails $card,
        string $attempt,
        array $metadata = [],
    ): CompletionResult {
        if (null !== $order->stripeCheckoutSessionId) {
            throw InvalidTransitionException::checkoutAlreadyStarted($order->orderRef);
        }

        $key     = sprintf('contenir-commerce-charge-%s-%s', $order->orderRef, $attempt);
        $request = new DirectChargeRequest(
            $order->getTotal(),
            $this->settings->currency,
            $order->orderRef,
            $card,
            $key,
            $order->customerEmail,
            [...$metadata, 'order_ref' => $order->orderRef, 'order_id' => (string) $order->getId()],
        );
        $items       = $this->store->purchaseItemsFor($order);
        $now         = $this->store->now();
        $voucherLost = $this->store->transactional(
            /**
             * @throws PaymentDeclinedException
             * @throws PaymentFailedException
             * @throws ItemUnavailableException
             * @throws InvalidTransitionException
             * @throws OrderNotFoundException
             * @throws ConfigurationException
             * @throws InvalidArgumentException
             * @throws DbModelException
             */
            fn(): ?bool => $this->claimAndCharge($order, $request, $items, $now),
        );
        if (null === $voucherLost) {
            return $this->notCharged($order);
        }

        $this->inventory->refresh($items);
        $this->events->dispatch(new OrderStatusChanged($order, OrderStatus::Pending, $order->status, $now));

        return new CompletionResult($order, CompletionOutcome::Completed, voucherLost: $voucherLost);
    }

    /**
     * Claims the order and its items, charges the card, uses the order's
     * voucher and marks the order paid. Returns whether the voucher was
     * lost to other orders, or null, having done nothing, when the order is
     * no longer pending.
     *
     * @param list<PurchaseItem> $items
     *
     * @throws PaymentDeclinedException
     * @throws PaymentFailedException
     * @throws ItemUnavailableException
     * @throws InvalidTransitionException
     * @throws OrderNotFoundException
     * @throws ConfigurationException
     * @throws InvalidArgumentException
     * @throws DbModelException
     */
    private function claimAndCharge(
        AbstractOrderEntity $order,
        #[SensitiveParameter]
        DirectChargeRequest $request,
        array $items,
        DateTimeImmutable $now,
    ): ?bool {
        if (! $this->orders->claimForCharge($order->getId(), $request->idempotencyKey)) {
            return null;
        }

        $this->inventory->assertAvailable($items);
        $lost = $this->inventory->claim($items, $now);
        if ([] !== $lost) {
            throw ItemUnavailableException::forTitles($lost);
        }

        $charge      = $this->gateway->charge($request);
        $voucherLost = $this->inventory->redeemVoucher($order, $now);

        $order->directChargeId = $charge->id;
        $order->status         = $order->status->transitionTo(OrderStatus::Paid);
        $order->paidAt         = $now;
        $order->updated        = $now;
        $this->store->save($order);

        return $voucherLost;
    }

    /**
     * An order this call could not claim: paid or settled since, cancelled,
     * or still pending with the claim of an attempt that never finished.
     *
     * @throws InvalidTransitionException When the order has been cancelled.
     * @throws PaymentFailedException When the order is pending but claimed.
     * @throws DbModelException
     */
    private function notCharged(AbstractOrderEntity $order): CompletionResult
    {
        $this->store->refresh($order);
        if (OrderStatus::Pending === $order->status) {
            throw PaymentFailedException::chargeUnfinished($order->orderRef);
        }

        if (OrderStatus::Cancelled === $order->status) {
            throw InvalidTransitionException::checkoutNotPending($order->status);
        }

        return new CompletionResult($order, CompletionOutcome::AlreadyCompleted);
    }
}
