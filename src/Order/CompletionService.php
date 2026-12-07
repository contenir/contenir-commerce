<?php

declare(strict_types=1);

namespace Contenir\Commerce\Order;

use Contenir\Commerce\Event\NullEventDispatcher;
use Contenir\Commerce\Exception\ConfigurationException;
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
 * through never refunds twice. An order leaves pending through a
 * conditional update, the first write of the completion's transaction, so
 * of two completions of the same order at once (the webhook and the
 * thank-you page) only one marks it paid, claims its stock and tells the
 * listeners; the other reports it AlreadyCompleted.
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
     * @throws ConfigurationException When the order repository has no adapter.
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
     * Run once the order has been moved from pending in the database.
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
    ): CompletionResult {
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

        return new CompletionResult($order, CompletionOutcome::Completed, voucherLost: $voucherLost);
    }

    /**
     * Marks the order paid and claims every item of the order with a
     * conditional update, in one transaction. When any claim fails (another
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
            return $this->settleOnce(
                $order,
                $sessionId,
                /**
                 * @throws ItemUnavailableException When an item could not be claimed; rolls the claims back.
                 * @throws InvalidTransitionException
                 * @throws OrderNotFoundException
                 * @throws DbModelException
                 */
                fn(): CompletionResult => $this->claimAndMarkPaid($order, $session, $items, $now),
                /**
                 * @throws DbModelException
                 */
                function () use ($order, $items, $now): void {
                    $this->inventory->refresh($items);
                    $this->events->dispatch(new OrderStatusChanged($order, OrderStatus::Pending, $order->status, $now));
                },
            );
        } catch (ItemUnavailableException $e) {
            return $this->settleLostClaim($order, $session, $e->getTitles(), $now);
        }
    }

    /**
     * First completed payment wins: this payment arrived second for at least
     * one item, so refund it in full and close the order as paid-then-refunded.
     * Run once the order has been moved from pending in the database.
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
    ): CompletionResult {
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
     * cancelled. The refund is recorded in the database with a conditional
     * update, the first write of its transaction, so of two completions of
     * the same cancelled order at once only one refunds it and tells the
     * listeners, once it has committed; the other finds it refunded.
     *
     * @throws PaymentFailedException
     * @throws ConfigurationException When the order repository has no adapter.
     * @throws DbModelException
     * @throws Throwable Database and payment errors, after rolling back.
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

        $now      = $this->store->now();
        $left     = $order->getTotal()->subtract($order->getRefundedAmount());
        $refunded = $this->store->transactional(
            /**
             * @throws PaymentFailedException
             * @throws ConfigurationException
             * @throws OrderNotFoundException
             * @throws DbModelException
             */
            function () use ($order, $session, $now): bool {
                if (! $this->store->markCancelledRefunded($order, $now)) {
                    return false;
                }

                $order->stripePaymentIntentId = $session->paymentIntentId;
                $this->refunder->refundInFull($order, 'cancelled');

                $order->refundedAmount = $order->total;
                $order->paidAt         = $now;
                $order->refundedAt     = $now;
                $order->updated        = $now;
                $this->store->save($order);

                return true;
            },
        );
        if (! $refunded) {
            $this->store->refresh($order);

            return new CompletionResult($order, CompletionOutcome::RefundedCancelled);
        }

        $this->events->dispatch(new RefundRecorded($order, $left, full: true, at: $now));

        return new CompletionResult($order, CompletionOutcome::RefundedCancelled);
    }

    /**
     * Refunds a payment that lost the race for an item, in its own
     * transaction, and tells the listeners once it has committed.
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
        return $this->settleOnce(
            $order,
            $session->id,
            /**
             * @throws PaymentFailedException
             * @throws InvalidTransitionException
             * @throws DbModelException
             */
            fn(): CompletionResult => $this->refundRace($order, $session, $lost, $now),
            function () use ($order, $now): void {
                $this->events->dispatch(new OrderStatusChanged($order, OrderStatus::Pending, $order->status, $now));
                $this->events->dispatch(new RefundRecorded($order, $order->getTotal(), full: true, at: $now));
            },
        );
    }

    /**
     * Moves the order from pending to paid in the database and runs $work,
     * in one transaction, then $then once it has committed. When the order
     * is no longer pending (another completion of it got there first),
     * nothing is written: the order is re-read and settled as any settled
     * order, outside the transaction, so that no event is dispatched before
     * its commit.
     *
     * @param callable(): CompletionResult $work
     * @param callable(): void $then
     *
     * @throws PaymentFailedException
     * @throws DbModelException
     * @throws Throwable Whatever $work throws, after rolling back.
     */
    private function settleOnce(
        AbstractOrderEntity $order,
        string $sessionId,
        callable $work,
        callable $then,
    ): CompletionResult {
        $result = $this->store->transactional(
            /**
             * @throws Throwable
             */
            fn(): ?CompletionResult => $this->store->markPaid($order) ? $work() : null,
        );
        if (null === $result) {
            $this->store->refresh($order);

            return $this->settleSettled($order, $sessionId);
        }

        $then();

        return $result;
    }

    /**
     * An order that is no longer pending: a cancelled one may still need
     * its late payment refunded; any other is already settled.
     *
     * @throws PaymentFailedException
     * @throws ConfigurationException When the order repository has no adapter.
     * @throws DbModelException
     * @throws Throwable Database and payment errors, after rolling back.
     */
    private function settleSettled(AbstractOrderEntity $order, string $sessionId): CompletionResult
    {
        return OrderStatus::Cancelled === $order->status
            ? $this->settleCancelled($order, $sessionId)
            : new CompletionResult($order, CompletionOutcome::AlreadyCompleted);
    }
}
