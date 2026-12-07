<?php

declare(strict_types=1);

namespace Contenir\Commerce\Order;

use Contenir\Commerce\Event\NullEventDispatcher;
use Contenir\Commerce\Exception\InvalidTransitionException;
use Contenir\Commerce\Exception\ItemUnavailableException;
use Contenir\Commerce\Exception\OrderNotFoundException;
use Contenir\Commerce\Exception\PaymentFailedException;
use Contenir\Commerce\Model\Entity\AbstractOrderEntity;
use Contenir\Commerce\Order\Event\OrderStatusChanged;
use Contenir\Commerce\Order\Event\RefundRecorded;
use Contenir\Commerce\Payment\CheckoutSession;
use Contenir\Commerce\Payment\PaymentGatewayInterface;
use Contenir\Db\Model\Exception\ExceptionInterface as DbModelException;
use DateTimeImmutable;
use Psr\EventDispatcher\EventDispatcherInterface;
use Throwable;

/**
 * Settles orders from their checkout sessions, for the payment provider's
 * webhook and the thank-you page.
 *
 * There are no customer holds: if two buyers pay for the last of an item,
 * the first completed payment wins and the second is refunded in full.
 * Stock is claimed with a conditional update, so two payments completing at
 * the same instant cannot both take the same units.
 * Completion is idempotent: webhook retries and thank-you page revisits for
 * an order that is already settled change nothing, and the refunds it
 * issues carry idempotency keys, so a retry after a failure part-way
 * through never refunds twice.
 *
 * A voucher is used up only here, when the payment completes, in the same
 * transaction as the stock claims, with a conditional update: of two
 * payments racing for a voucher's last use, the first uses it and the
 * second still completes with its discount, reported as voucherLost.
 *
 * Once a completion has moved an order and committed, OrderStatusChanged
 * is dispatched: pending to paid, or pending to refunded when the payment
 * lost the race for the last of an item. The refunds it issues, for a lost
 * race and for a payment on a cancelled order, dispatch RefundRecorded once
 * saved.
 *
 * @api
 */
final readonly class CompletionService
{
    public function __construct(
        private OrderStore $store,
        private ItemInventory $inventory,
        private Refunder $refunder,
        private PaymentGatewayInterface $gateway,
        private EventDispatcherInterface $events = new NullEventDispatcher(),
    ) {}

    /**
     * Settles an order from its checkout session. Safe to call repeatedly
     * (webhook retries, thank-you page revisits).
     *
     * @throws OrderNotFoundException When no order has this checkout session.
     * @throws PaymentFailedException
     * @throws DbModelException
     * @throws Throwable Database and payment errors, after rolling back.
     */
    public function completeFromCheckoutSession(string $sessionId): CompletionResult
    {
        $order = $this->store->findByCheckoutSession($sessionId)
            ?? throw OrderNotFoundException::forCheckoutSession($sessionId);

        return OrderStatus::Pending === $order->status
            ? $this->completePending($order, $sessionId)
            : $this->settleSettled($order, $sessionId);
    }

    /**
     * checkout.session.expired: deletes the pending order and its lines.
     * The buyer never paid, no stock or voucher was ever held and the
     * session is already closed, so nothing else changes and no event is
     * dispatched. Returns the deleted order, or null when there is no such
     * order or it is no longer pending.
     *
     * @throws OrderNotFoundException When the order has not been saved.
     * @throws DbModelException
     * @throws Throwable Database errors, after rolling back.
     */
    public function expireCheckout(string $sessionId): ?AbstractOrderEntity
    {
        $order = $this->store->findByCheckoutSession($sessionId);
        if (null === $order || OrderStatus::Pending !== $order->status) {
            return null;
        }

        $this->store->deleteOrder($order);

        return $order;
    }

    /**
     * Returns whether the order's voucher was lost to other orders.
     *
     * @param list<PurchaseItem> $items
     *
     * @throws ItemUnavailableException When an item could not be claimed.
     * @throws InvalidTransitionException
     * @throws OrderNotFoundException
     * @throws DbModelException
     */
    private function claimAndMarkPaid(
        AbstractOrderEntity $order,
        CheckoutSession $session,
        array $items,
        DateTimeImmutable $now,
    ): bool {
        $lost = $this->inventory->claim($items, $now);
        if ([] !== $lost) {
            throw ItemUnavailableException::forTitles($lost);
        }

        $voucherLost                  = $this->inventory->redeemVoucher($order, $now);
        $order->stripePaymentIntentId = $session->paymentIntentId;
        $order->status                = $order->status->transitionTo(OrderStatus::Paid);
        $order->paidAt                = $now;
        $order->updated               = $now;
        $this->store->save($order);

        return $voucherLost;
    }

    /**
     * Claims every item of the order with a conditional update and marks
     * the order paid, in one transaction. When any claim fails (another
     * buyer's payment completed first), the transaction is rolled back,
     * releasing the claims that succeeded, and the payment is refunded.
     *
     * @throws PaymentFailedException
     * @throws Throwable Database and payment errors, after rolling back.
     */
    private function completePending(AbstractOrderEntity $order, string $sessionId): CompletionResult
    {
        $session = $this->gateway->retrieveCheckoutSession($sessionId);
        if (! $session->isPaid()) {
            return new CompletionResult($order, CompletionOutcome::NotPaid);
        }

        $items = $this->store->purchaseItemsFor($order);
        $now   = $this->store->now();

        try {
            $voucherLost = $this->store->transactional(
                /**
                 * @throws ItemUnavailableException When an item could not be claimed; rolls the claims back.
                 * @throws InvalidTransitionException
                 * @throws OrderNotFoundException
                 * @throws DbModelException
                 */
                fn(): bool => $this->claimAndMarkPaid($order, $session, $items, $now),
            );
        } catch (ItemUnavailableException $e) {
            return $this->settleLostClaim($order, $session, $e->getTitles(), $now);
        }

        $this->inventory->refresh($items);
        $this->dispatchMoved($order, OrderStatus::Pending, $now);

        return new CompletionResult($order, CompletionOutcome::Completed, voucherLost: $voucherLost);
    }

    /**
     * Tells the listeners an order has moved from $from to its current
     * status at $at.
     */
    private function dispatchMoved(AbstractOrderEntity $order, OrderStatus $from, DateTimeImmutable $at): void
    {
        $this->events->dispatch(new OrderStatusChanged($order, $from, $order->status, $at));
    }

    /**
     * First completed payment wins: this payment arrived second for at least
     * one item, so refund it in full and close the order as paid-then-refunded.
     *
     * The order is re-read first: if it is no longer pending (the webhook and
     * the thank-you page completing it at once, say), nothing is refunded
     * here and null is returned.
     *
     * @param list<string> $lost
     *
     * @throws PaymentFailedException
     * @throws InvalidTransitionException
     * @throws DbModelException
     */
    private function refundRace(
        AbstractOrderEntity $order,
        CheckoutSession $session,
        array $lost,
        DateTimeImmutable $now,
    ): ?CompletionResult {
        $this->store->refresh($order);
        if (OrderStatus::Pending !== $order->status) {
            return null;
        }

        $order->stripePaymentIntentId = $session->paymentIntentId;
        $this->refunder->refundInFull($order, 'race');

        $order->status         = $order->status->transitionTo(OrderStatus::Paid)->transitionTo(OrderStatus::Refunded);
        $order->refundedAmount = $order->total;
        $order->paidAt         = $now;
        $order->refundedAt     = $now;
        $order->updated        = $now;
        $this->store->save($order);

        return new CompletionResult($order, CompletionOutcome::RefundedRace, $lost);
    }

    /**
     * A cancelled order whose session was paid after all (the order was
     * cancelled while the buyer was paying) is refunded in full and stays
     * cancelled. The listeners are told of the refund once it is saved.
     *
     * @throws PaymentFailedException
     * @throws DbModelException
     */
    private function settleCancelled(AbstractOrderEntity $order, string $sessionId): CompletionResult
    {
        if (null !== $order->refundedAt) {
            return new CompletionResult($order, CompletionOutcome::RefundedCancelled);
        }

        $session = $this->gateway->retrieveCheckoutSession($sessionId);
        if (! $session->isPaid()) {
            return new CompletionResult($order, CompletionOutcome::NotPaid);
        }

        $order->stripePaymentIntentId = $session->paymentIntentId;
        $left                         = $order->getTotal()->subtract($order->getRefundedAmount());
        $this->refunder->refundInFull($order, 'cancelled');

        $now                   = $this->store->now();
        $order->refundedAmount = $order->total;
        $order->paidAt         = $now;
        $order->refundedAt     = $now;
        $order->updated        = $now;
        $this->store->save($order);
        $this->events->dispatch(new RefundRecorded($order, $left, full: true, at: $now));

        return new CompletionResult($order, CompletionOutcome::RefundedCancelled);
    }

    /**
     * Refunds a payment that lost the race for an item, in its own
     * transaction, and tells the listeners once it has committed. An order
     * that was settled meanwhile is handled as any settled order, outside
     * that transaction, so that no event is dispatched before its commit.
     *
     * @param list<string> $lost
     *
     * @throws Throwable Database and payment errors, after rolling back.
     */
    private function settleLostClaim(
        AbstractOrderEntity $order,
        CheckoutSession $session,
        array $lost,
        DateTimeImmutable $now,
    ): CompletionResult {
        $result = $this->store->transactional(
            /**
             * @throws PaymentFailedException
             * @throws InvalidTransitionException
             * @throws DbModelException
             */
            fn(): ?CompletionResult => $this->refundRace($order, $session, $lost, $now),
        );
        if (null === $result) {
            return $this->settleSettled($order, $session->id);
        }

        $this->dispatchMoved($order, OrderStatus::Pending, $now);
        $this->events->dispatch(new RefundRecorded($order, $order->getTotal(), full: true, at: $now));

        return $result;
    }

    /**
     * An order that is no longer pending: a cancelled one may still need
     * its late payment refunded; any other is already settled.
     *
     * @throws PaymentFailedException
     * @throws DbModelException
     */
    private function settleSettled(AbstractOrderEntity $order, string $sessionId): CompletionResult
    {
        return OrderStatus::Cancelled === $order->status
            ? $this->settleCancelled($order, $sessionId)
            : new CompletionResult($order, CompletionOutcome::AlreadyCompleted);
    }
}
