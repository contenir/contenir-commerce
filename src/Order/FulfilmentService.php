<?php

declare(strict_types=1);

namespace Contenir\Commerce\Order;

use Contenir\Commerce\Event\NullEventDispatcher;
use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Exception\InvalidTransitionException;
use Contenir\Commerce\Exception\PaymentFailedException;
use Contenir\Commerce\Model\Entity\AbstractOrderEntity;
use Contenir\Commerce\Money\Money;
use Contenir\Commerce\Order\Event\OrderStatusChanged;
use Contenir\Commerce\Order\Event\RefundRecorded;
use Contenir\Commerce\Payment\PaymentGatewayInterface;
use Contenir\Db\Model\Exception\ExceptionInterface as DbModelException;
use DateTimeImmutable;
use Psr\EventDispatcher\EventDispatcherInterface;

use function trim;

/**
 * The back-office steps staff take in the CMS: processing, dispatch,
 * delivery, pickup, collection, refunds and cancellation. Each step that
 * moves an order to another status dispatches OrderStatusChanged once the
 * order is saved, and each step that refunds money dispatches
 * RefundRecorded.
 *
 * @api
 */
final readonly class FulfilmentService
{
    public function __construct(
        private OrderStore $store,
        private Refunder $refunder,
        private PaymentGatewayInterface $gateway,
        private EventDispatcherInterface $events = new NullEventDispatcher(),
    ) {}

    /**
     * Cancels the order.
     *
     * A pending order whose checkout has begun has its checkout session
     * expired first, so the buyer can no longer pay through it. If the
     * session is already complete (the buyer paid, or a delayed payment is
     * on its way), it cannot be expired; the order is cancelled all the
     * same, and completing the session later refunds the payment in full
     * (CompletionOutcome::RefundedCancelled).
     *
     * A paid or processing order is first refunded what is left of its
     * total through the payment provider, and is cancelled with
     * refundedAmount at the total and refundedAt set; RefundRecorded
     * follows OrderStatusChanged. An order awaiting pickup is cancelled
     * without a refund, as before the shipping statuses. A dispatched order
     * cannot be cancelled, only refunded.
     *
     * If the provider cannot be reached, the order is left as it was and the
     * exception propagates, so that cancelling can be retried.
     *
     * @throws InvalidTransitionException When the order can no longer be cancelled.
     * @throws PaymentFailedException When the checkout session could not be expired, or the paid order could not be refunded.
     * @throws InvalidArgumentException When the stored amounts are invalid.
     * @throws DbModelException
     */
    public function cancelOrder(AbstractOrderEntity $order): void
    {
        $from      = $order->status;
        $next      = $from->transitionTo(OrderStatus::Cancelled);
        $refund    = OrderStatus::Paid === $from || OrderStatus::Processing === $from;
        $sessionId = $order->stripeCheckoutSessionId;
        $refunded  = $refund ? $this->refunder->refundStaff($order, null) : null;

        if (OrderStatus::Pending === $from && null !== $sessionId) {
            $this->gateway->expireCheckoutSession($sessionId);
        }

        $now                = $this->store->now();
        $order->status      = $next;
        $order->cancelledAt = $now;
        $order->refundedAt  = $refund ? $now : $order->refundedAt;
        $this->saveMoved($order, $from, $now);
        if (null !== $refunded) {
            $this->events->dispatch(new RefundRecorded($order, $refunded, full: true, at: $now));
        }
    }

    /**
     * @throws InvalidTransitionException When the order is not paid.
     * @throws DbModelException
     */
    public function markAwaitingPickup(AbstractOrderEntity $order): void
    {
        $from          = $order->status;
        $order->status = $from->transitionTo(OrderStatus::AwaitingPickup);
        $this->saveMoved($order, $from, $this->store->now());
    }

    /**
     * @throws InvalidTransitionException When the order is not awaiting pickup.
     * @throws DbModelException
     */
    public function markCollected(AbstractOrderEntity $order): void
    {
        $from               = $order->status;
        $now                = $this->store->now();
        $order->status      = $from->transitionTo(OrderStatus::Collected);
        $order->collectedAt = $now;
        $this->saveMoved($order, $from, $now);
    }

    /**
     * @throws InvalidTransitionException When the order is not dispatched.
     * @throws DbModelException
     */
    public function markDelivered(AbstractOrderEntity $order): void
    {
        $from               = $order->status;
        $now                = $this->store->now();
        $order->status      = $from->transitionTo(OrderStatus::Delivered);
        $order->deliveredAt = $now;
        $this->saveMoved($order, $from, $now);
    }

    /**
     * Records the dispatch time, and the carrier and tracking number when
     * staff give them; they are trimmed, and blank ones are stored as null.
     *
     * @throws InvalidTransitionException When the order is not paid or processing.
     * @throws DbModelException
     */
    public function markDispatched(
        AbstractOrderEntity $order,
        ?string $carrier = null,
        ?string $trackingNumber = null,
    ): void {
        $from                  = $order->status;
        $now                   = $this->store->now();
        $carrier               = trim($carrier ?? '');
        $trackingNumber        = trim($trackingNumber ?? '');
        $order->status         = $from->transitionTo(OrderStatus::Dispatched);
        $order->carrier        = '' === $carrier ? null : $carrier;
        $order->trackingNumber = '' === $trackingNumber ? null : $trackingNumber;
        $order->dispatchedAt   = $now;
        $this->saveMoved($order, $from, $now);
    }

    /**
     * @throws InvalidTransitionException When the order is not paid.
     * @throws DbModelException
     */
    public function markProcessing(AbstractOrderEntity $order): void
    {
        $from          = $order->status;
        $order->status = $from->transitionTo(OrderStatus::Processing);
        $this->saveMoved($order, $from, $this->store->now());
    }

    /**
     * Refunds through the payment provider and adds the amount to the
     * order's refunded amount; a null amount refunds whatever is left. The
     * order keeps its status until its refunds add up to the total, and
     * then moves to refunded. Stock is left untouched: putting refunded
     * units back on sale is a decision made in the CMS, not
     * a side effect.
     *
     * The idempotency key is derived from the payment, the amount refunded
     * before and this refund, so a retry after the order failed to save
     * refunds once. Every refund dispatches RefundRecorded once the order
     * is saved; the one that moves the order to refunded dispatches
     * OrderStatusChanged before it.
     *
     * @throws PaymentFailedException When the order has no payment or the provider refuses the refund.
     * @throws InvalidTransitionException When the order cannot be refunded.
     * @throws InvalidArgumentException When the amount is more than is left to refund, or the stored amounts are invalid.
     * @throws DbModelException
     */
    public function refundOrder(AbstractOrderEntity $order, ?Money $amount = null): void
    {
        $this->refunder->paymentIntentOf($order);
        $from     = $order->status;
        $next     = $from->transitionTo(OrderStatus::Refunded);
        $refunded = $this->refunder->refundStaff($order, $amount);
        $full     = $order->getRefundedAmount()->equals($order->getTotal());
        $now      = $this->store->now();
        if ($full) {
            $order->status     = $next;
            $order->refundedAt = $now;
            $this->saveMoved($order, $from, $now);
        }

        if (! $full) {
            $order->updated = $now;
            $this->store->save($order);
        }

        $this->events->dispatch(new RefundRecorded($order, $refunded, $full, $now));
    }

    /**
     * Saves an order that has just moved from $from to its current status,
     * then tells the listeners.
     *
     * @throws DbModelException
     */
    private function saveMoved(AbstractOrderEntity $order, OrderStatus $from, DateTimeImmutable $now): void
    {
        $order->updated = $now;
        $this->store->save($order);
        $this->events->dispatch(new OrderStatusChanged($order, $from, $order->status, $now));
    }
}
