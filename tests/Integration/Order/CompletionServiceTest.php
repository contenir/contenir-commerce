<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Integration\Order;

use Contenir\Commerce\Exception\OrderNotFoundException;
use Contenir\Commerce\Exception\PaymentFailedException;
use Contenir\Commerce\Model\Repository\ItemRepository;
use Contenir\Commerce\Money\Money;
use Contenir\Commerce\Order\CompletionOutcome;
use Contenir\Commerce\Order\CompletionService;
use Contenir\Commerce\Order\Event\RefundRecorded;
use Contenir\Commerce\Order\ItemInventory;
use Contenir\Commerce\Order\Refunder;
use Contenir\Commerce\Tests\TestAsset\Event\ThrowingEventDispatcher;
use Contenir\Commerce\Tests\TestAsset\Factory\CommerceFactory;
use Contenir\Commerce\Tests\TestAsset\Payment\FakePaymentGateway;
use Contenir\Commerce\Tests\Trait\OrderServicesTrait;
use Override;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function array_map;
use function array_slice;
use function count;

/**
 * Settling orders from their checkout sessions, against a real in-memory
 * database and a scriptable gateway. Each test builds a fresh database.
 */
#[Group('integration')]
final class CompletionServiceTest extends TestCase
{
    use OrderServicesTrait;

    #[Test]
    public function aCancelledOrderThatIsPaidAfterwardsIsRefundedAndStaysCancelled(): void
    {
        $order = $this->checkedOutOrder();
        $this->clock->moveTo('2026-08-20 10:05:00');
        $this->fulfilment->cancelOrder($order);
        $this->gateway->completeSession('cs_fake_1', 'pi_late');
        $this->clock->moveTo('2026-08-20 10:10:00');

        $result = $this->completion->completeFromCheckoutSession('cs_fake_1');

        static::assertSame(
            [
                CompletionOutcome::RefundedCancelled,
                [[
                    'paymentIntentId' => 'pi_late',
                    'amount'          => null,
                    'idempotencyKey'  => 'contenir-commerce-cancelled-refund-pi_late',
                ]],
                [
                    'status'                   => 'cancelled',
                    'refunded_amount'          => 283_000,
                    'stripe_payment_intent_id' => 'pi_late',
                    'paid_at'                  => '2026-08-20 10:10:00',
                    'refunded_at'              => '2026-08-20 10:10:00',
                    'cancelled_at'             => '2026-08-20 10:05:00',
                    'updated'                  => '2026-08-20 10:10:00',
                ],
                1,
            ],
            [
                $result->outcome,
                $this->gateway->refunds,
                $this->orderRow([
                    'status',
                    'refunded_amount',
                    'stripe_payment_intent_id',
                    'paid_at',
                    'refunded_at',
                    'cancelled_at',
                    'updated',
                ]),
                $this->variantStock(1),
            ],
        );
    }

    #[Test]
    public function aCancelledOrderWhoseSessionWasNeverPaidReportsNotPaid(): void
    {
        $order = $this->checkedOutOrder();
        $this->fulfilment->cancelOrder($order);

        static::assertSame(
            [CompletionOutcome::NotPaid, [], 'cancelled'],
            [
                $this->completion->completeFromCheckoutSession('cs_fake_1')->outcome,
                $this->gateway->refunds,
                $this->orderRow(['status'])['status'],
            ],
        );
    }

    #[Test]
    public function aCheckoutSessionWithNoOrderIsRejected(): void
    {
        $this->expectException(OrderNotFoundException::class);
        $this->expectExceptionMessage('No order for checkout session "cs_nowhere"');

        $this->completion->completeFromCheckoutSession('cs_nowhere');
    }

    #[Test]
    public function aFailedRaceRefundRollsBackAndARetryRefundsOnce(): void
    {
        $this->paidOrder();
        $this->secondBuyerPays();
        $this->gateway->failRefunds();

        try {
            $this->completion->completeFromCheckoutSession('cs_fake_2');
            static::fail('Expected PaymentFailedException');
        } catch (PaymentFailedException) {
            $afterFailure = $this->orderRow(['status', 'stripe_payment_intent_id'], 2);
        }

        $retry = new FakePaymentGateway();
        $retry->completeSession('cs_fake_2', 'pi_second');
        $result = $this->completionWith($retry)->completeFromCheckoutSession('cs_fake_2');

        static::assertSame(
            [
                ['status' => 'pending', 'stripe_payment_intent_id' => null],
                CompletionOutcome::RefundedRace,
                ['contenir-commerce-race-refund-pi_second'],
            ],
            [
                $afterFailure,
                $result->outcome,
                array_map(static fn(array $refund): ?string => $refund['idempotencyKey'], $retry->refunds),
            ],
        );
    }

    #[Test]
    public function aFailedRefundOfACancelledOrderRollsBackAndARetryRefundsOnce(): void
    {
        $order = $this->checkedOutOrder();
        $this->fulfilment->cancelOrder($order);
        $this->gateway->completeSession('cs_fake_1', 'pi_late');
        $this->gateway->failRefunds();

        try {
            $this->completion->completeFromCheckoutSession('cs_fake_1');
            static::fail('Expected PaymentFailedException');
        } catch (PaymentFailedException) {
            $afterFailure = $this->orderRow(['refunded_amount', 'refunded_at']);
        }

        $retry = new FakePaymentGateway();
        $retry->completeSession('cs_fake_1', 'pi_late');
        $result = $this->completionWith($retry)->completeFromCheckoutSession('cs_fake_1');

        static::assertSame(
            [
                ['refunded_amount' => 0, 'refunded_at' => null],
                CompletionOutcome::RefundedCancelled,
                ['contenir-commerce-cancelled-refund-pi_late'],
                ['refunded_amount' => 283_000, 'refunded_at' => '2026-08-20 10:00:00'],
                ['pending -> cancelled @ 2026-08-20 10:00:00', 'refund 283000 full @ 2026-08-20 10:00:00'],
            ],
            [
                $afterFailure,
                $result->outcome,
                array_map(static fn(array $refund): ?string => $refund['idempotencyKey'], $retry->refunds),
                $this->orderRow(['refunded_amount', 'refunded_at']),
                $this->events->moves(),
            ],
        );
    }

    #[Test]
    public function aFailingListenerCannotUndoTheRefundOfAnOrderCancelledWhileItsPaymentLostTheRace(): void
    {
        $order      = $this->checkedOutOrder();
        $completion = new CompletionService(
            $this->store(),
            new ItemInventory(new ItemRepository($this->em), $this->variants, $this->vouchers),
            new Refunder($this->gateway),
            $this->gateway,
            new ThrowingEventDispatcher(),
        );
        $this->gateway->completeSession('cs_fake_1', 'pi_late');
        $this->gateway->beforeNextRetrieval(function () use ($order): void {
            $this->fulfilment->cancelOrder($order);
            $this->updateBehindTheManager('UPDATE item_variant SET stock = 0 WHERE item_variant_id = 1');
        });

        try {
            $completion->completeFromCheckoutSession('cs_fake_1');
            static::fail('Expected RuntimeException');
        } catch (RuntimeException $e) {
            static::assertSame(
                ['listener failed', ['status' => 'cancelled', 'refunded_amount' => 283_000]],
                [$e->getMessage(), $this->orderRow(['status', 'refunded_amount'])],
            );
        }
    }

    #[Test]
    public function aLatePaymentOnAPartlyRefundedCancelledOrderRecordsOnlyWhatWasLeft(): void
    {
        $order = $this->paidOrder();
        $this->fulfilment->markAwaitingPickup($order);
        $this->fulfilment->refundOrder($order, Money::fromCents(50_000));
        $this->fulfilment->cancelOrder($order);
        $this->clock->moveTo('2026-08-24 10:00:00');

        $this->completion->completeFromCheckoutSession('cs_fake_1');

        static::assertSame(
            ['refund 233000 full @ 2026-08-24 10:00:00'],
            array_slice($this->events->moves(), offset: 4),
        );
    }

    #[Test]
    public function anItemSoldBehindTheManagersBackIsStillCaughtAtCompletion(): void
    {
        $this->checkedOutOrder();
        $this->updateBehindTheManager('UPDATE item_variant SET stock = 0 WHERE item_variant_id = 2');
        $this->gateway->completeSession('cs_fake_1', 'pi_fake_1');

        $result = $this->completion->completeFromCheckoutSession('cs_fake_1');

        static::assertSame(
            [CompletionOutcome::RefundedRace, ['Swan Bay Nocturne'], 1],
            [$result->outcome, $result->unavailableTitles, $this->variantStock(1)],
        );
    }

    #[Test]
    public function anOrderCancelledWhileItsPaymentLostTheRaceRecordsOneRefund(): void
    {
        $order = $this->checkedOutOrder();
        $this->gateway->completeSession('cs_fake_1', 'pi_late');
        $this->gateway->beforeNextRetrieval(function () use ($order): void {
            $this->fulfilment->cancelOrder($order);
            $this->updateBehindTheManager('UPDATE item_variant SET stock = 0 WHERE item_variant_id = 1');
        });

        $result = $this->completion->completeFromCheckoutSession('cs_fake_1');

        static::assertSame(
            [
                CompletionOutcome::RefundedCancelled,
                ['pending -> cancelled @ 2026-08-20 10:00:00', 'refund 283000 full @ 2026-08-20 10:00:00'],
            ],
            [$result->outcome, $this->events->moves()],
        );
    }

    #[Test]
    public function anOrderStillOpenAtStripeIsNotPaid(): void
    {
        $this->checkedOutOrder();

        static::assertSame(
            [CompletionOutcome::NotPaid, 'pending', 1],
            [
                $this->completion->completeFromCheckoutSession('cs_fake_1')->outcome,
                $this->orderRow(['status'])['status'],
                $this->variantStock(1),
            ],
        );
    }

    #[Test]
    public function anUnpaidSessionTellsTheListenersNothing(): void
    {
        $this->checkedOutOrder();

        $this->completion->completeFromCheckoutSession('cs_fake_1');

        static::assertSame([], $this->events->events);
    }

    #[Test]
    public function aPaidSessionWithoutAPaymentIntentCannotBeRefundedForARace(): void
    {
        $this->paidOrder();
        $this->secondBuyerPays(null);

        $this->expectException(PaymentFailedException::class);
        $this->expectExceptionMessage('Order "ORD-2026-0002" has no Stripe payment to refund');

        $this->completion->completeFromCheckoutSession('cs_fake_2');
    }

    #[Test]
    public function aPaymentThatLosesTheRaceForAnItemLeavesItsVoucherUnused(): void
    {
        $this->insert('commerce_voucher', ['code' => 'WINTER', 'discount_value' => 2_000, 'usage_limit' => 1]);
        $order = $this->checkout->createPendingOrder(
            $this->items(),
            CommerceFactory::customer(),
            voucherCode: 'WINTER',
        );
        $this->checkout->beginCheckout($order, 'https://example.test/thanks', 'https://example.test/cart');
        $this->updateBehindTheManager('UPDATE item_variant SET stock = 0 WHERE item_variant_id = 2');
        $this->gateway->completeSession('cs_fake_1', 'pi_fake_1');

        $result = $this->completion->completeFromCheckoutSession('cs_fake_1');

        static::assertSame(
            [CompletionOutcome::RefundedRace, 0, null],
            [
                $result->outcome,
                $this->column('commerce_voucher', 'times_used', 'voucher_id', 1),
                $this->column('commerce_order', 'voucher_redeemed_at', 'order_id', 1),
            ],
        );
    }

    #[Test]
    public function aPaymentThatLostTheRaceIsReportedAsOneMoveFromPendingToRefundedAndItsRefund(): void
    {
        $this->paidOrder();
        $this->secondBuyerPays();
        $this->clock->moveTo('2026-08-20 11:00:00');

        $this->completion->completeFromCheckoutSession('cs_fake_2');

        static::assertSame(
            [
                'pending -> paid @ 2026-08-20 10:00:00',
                'pending -> refunded @ 2026-08-20 11:00:00',
                'refund 185000 full @ 2026-08-20 11:00:00',
            ],
            $this->events->moves(),
        );
    }

    #[Test]
    public function aPaymentWhoseVoucherWasUsedUpFirstStillCompletesWithItsDiscount(): void
    {
        $this->insert('commerce_voucher', ['code' => 'WINTER', 'discount_value' => 2_000, 'usage_limit' => 1]);
        $first = $this->checkout->createPendingOrder(
            [CommerceFactory::purchaseItem(1)],
            CommerceFactory::customer(),
            voucherCode: 'WINTER',
        );
        $second = $this->checkout->createPendingOrder(
            [CommerceFactory::purchaseItem(2, 'Swan Bay Nocturne', 98_000)],
            $this->buyer('Second Buyer'),
            voucherCode: 'WINTER',
        );
        $this->checkout->beginCheckout($first, 'https://example.test/thanks', 'https://example.test/cart');
        $this->checkout->beginCheckout($second, 'https://example.test/thanks', 'https://example.test/cart');
        $this->gateway->completeSession('cs_fake_1', 'pi_first');
        $this->gateway->completeSession('cs_fake_2', 'pi_second');
        $this->completion->completeFromCheckoutSession('cs_fake_1');
        $this->clock->moveTo('2026-08-20 10:05:00');

        $result = $this->completion->completeFromCheckoutSession('cs_fake_2');

        static::assertSame(
            [
                CompletionOutcome::Completed,
                true,
                [],
                [
                    'status'              => 'paid',
                    'total'               => 96_000,
                    'discount'            => 2_000,
                    'voucher_code'        => 'WINTER',
                    'voucher_redeemed_at' => null,
                ],
                1,
            ],
            [
                $result->outcome,
                $result->voucherLost,
                $this->gateway->refunds,
                $this->orderRow(['status', 'total', 'discount', 'voucher_code', 'voucher_redeemed_at'], 2),
                $this->column('commerce_voucher', 'times_used', 'voucher_id', 1),
            ],
        );
    }

    #[Test]
    public function aPaymentWithoutAVoucherLosesNone(): void
    {
        $this->checkedOutOrder();
        $this->gateway->completeSession('cs_fake_1', 'pi_fake_1');

        $result = $this->completion->completeFromCheckoutSession('cs_fake_1');

        static::assertSame(
            [CompletionOutcome::Completed, false, null],
            [
                $result->outcome,
                $result->voucherLost,
                $this->column('commerce_order', 'voucher_redeemed_at', 'order_id', 1),
            ],
        );
    }

    #[Test]
    public function aRetriedCompletionTellsTheListenersNothingMore(): void
    {
        $this->paidOrder();

        $this->completion->completeFromCheckoutSession('cs_fake_1');

        static::assertSame(['pending -> paid @ 2026-08-20 10:00:00'], $this->events->moves());
    }

    #[Test]
    public function aSessionCompletedWithFundsStillToComeLeavesTheOrderPending(): void
    {
        $this->checkedOutOrder();
        $this->gateway->completeSessionAwaitingFunds('cs_fake_1', 'pi_becs');

        $result = $this->completion->completeFromCheckoutSession('cs_fake_1');

        static::assertSame(
            [CompletionOutcome::NotPaid, ['status' => 'pending', 'stripe_payment_intent_id' => null], 1],
            [$result->outcome, $this->orderRow(['status', 'stripe_payment_intent_id']), $this->variantStock(1)],
        );
    }

    #[Test]
    public function aSettledCancelledOrderIsNotRefundedTwice(): void
    {
        $order = $this->checkedOutOrder();
        $this->fulfilment->cancelOrder($order);
        $this->gateway->completeSession('cs_fake_1', 'pi_late');
        $this->completion->completeFromCheckoutSession('cs_fake_1');

        $again = $this->completion->completeFromCheckoutSession('cs_fake_1');

        static::assertSame(
            [
                CompletionOutcome::RefundedCancelled,
                1,
                1,
                ['pending -> cancelled @ 2026-08-20 10:00:00', 'refund 283000 full @ 2026-08-20 10:00:00'],
            ],
            [$again->outcome, $this->gateway->retrievals, count($this->gateway->refunds), $this->events->moves()],
        );
    }

    #[Test]
    public function aVariantDeletedBeforePaymentIsReportedLostAndRefunded(): void
    {
        $this->checkedOutOrder();
        $this->updateBehindTheManager('DELETE FROM item_variant WHERE item_variant_id = 1');
        $this->updateBehindTheManager('UPDATE item_variant SET stock = 0 WHERE item_variant_id = 2');
        $this->em->clear();
        $this->gateway->completeSession('cs_fake_1', 'pi_fake_1');

        $result = $this->completion->completeFromCheckoutSession('cs_fake_1');

        static::assertSame(
            [CompletionOutcome::RefundedRace, ['Headland, Dawn', 'Swan Bay Nocturne']],
            [$result->outcome, $result->unavailableTitles],
        );
    }

    #[Test]
    public function completingMarksTheOrderPaidAndTakesTheStock(): void
    {
        $this->checkedOutOrder();
        $this->gateway->completeSession('cs_fake_1', 'pi_fake_1');
        $this->clock->moveTo('2026-08-20 10:20:00');

        $result = $this->completion->completeFromCheckoutSession('cs_fake_1');

        static::assertSame(
            [
                CompletionOutcome::Completed,
                [],
                [
                    'status'                   => 'paid',
                    'stripe_payment_intent_id' => 'pi_fake_1',
                    'paid_at'                  => '2026-08-20 10:20:00',
                    'updated'                  => '2026-08-20 10:20:00',
                ],
                ['stock' => 0, 'updated' => '2026-08-20 10:20:00'],
                ['stock' => 0, 'updated' => '2026-08-20 10:20:00'],
                [],
            ],
            [
                $result->outcome,
                $result->unavailableTitles,
                $this->orderRow(['status', 'stripe_payment_intent_id', 'paid_at', 'updated']),
                $this->variantRow(1),
                $this->variantRow(2),
                $this->gateway->refunds,
            ],
        );
    }

    #[Test]
    public function completingTellsTheListenersTheSavedOrderIsPaid(): void
    {
        $this->checkedOutOrder();
        $this->gateway->completeSession('cs_fake_1', 'pi_fake_1');
        $this->clock->moveTo('2026-08-20 10:20:00');

        $result = $this->completion->completeFromCheckoutSession('cs_fake_1');

        static::assertSame(
            [['pending -> paid @ 2026-08-20 10:20:00'], [$result->order]],
            [
                $this->events->moves(),
                array_map(static fn(object $event): mixed => $event->order ?? null, $this->events->events),
            ],
        );
    }

    #[Test]
    public function completingUpdatesVariantsTheEntityManagerAlreadyHolds(): void
    {
        $held = $this->variants->find(1);
        $this->checkedOutOrder();
        $this->gateway->completeSession('cs_fake_1', 'pi_fake_1');

        $this->completion->completeFromCheckoutSession('cs_fake_1');

        static::assertSame(0, $held?->stock);
    }

    #[Test]
    public function completionIsIdempotentAcrossWebhookRetries(): void
    {
        $order = $this->paidOrder();
        $this->clock->moveTo('2026-08-21 09:00:00');

        $again = $this->completion->completeFromCheckoutSession('cs_fake_1');

        static::assertSame(
            [CompletionOutcome::AlreadyCompleted, $order, 1, '2026-08-20 10:00:00'],
            [$again->outcome, $again->order, $this->gateway->retrievals, $this->orderRow(['paid_at'])['paid_at']],
        );
    }

    #[Test]
    public function expiringACheckoutDeletesThePendingOrderAndItsLines(): void
    {
        $order = $this->checkedOutOrder();

        $expired = $this->completion->expireCheckout('cs_fake_1');

        static::assertSame(
            [$order, 0, 0, null, []],
            [
                $expired,
                $this->rowCount('commerce_order'),
                $this->rowCount('commerce_order_item'),
                $this->completion->expireCheckout('cs_fake_1'),
                $this->events->events,
            ],
        );
    }

    #[Test]
    public function expiringACheckoutLeavesOtherOrdersAndTheirLinesAlone(): void
    {
        $this->paidOrder();
        $this->secondBuyerPays();

        $this->completion->expireCheckout('cs_fake_2');

        static::assertSame(
            [1, 2, 'paid'],
            [
                $this->rowCount('commerce_order'),
                $this->rowCount('commerce_order_item'),
                $this->orderRow(['status'])['status'],
            ],
        );
    }

    #[Test]
    public function expiringACheckoutWithNoOrderDoesNothing(): void
    {
        static::assertNull($this->completion->expireCheckout('cs_never_existed'));
    }

    #[Test]
    public function expiringTheCheckoutOfAPaidOrderKeepsIt(): void
    {
        $this->paidOrder();

        static::assertSame(
            [null, 'paid', 2],
            [
                $this->completion->expireCheckout('cs_fake_1'),
                $this->orderRow(['status'])['status'],
                $this->rowCount('commerce_order_item'),
            ],
        );
    }

    #[Test]
    public function otherSettledOrdersReportAlreadyCompleted(): void
    {
        $order = $this->paidOrder();
        $this->fulfilment->markAwaitingPickup($order);

        static::assertSame(
            [CompletionOutcome::AlreadyCompleted, 1],
            [$this->completion->completeFromCheckoutSession('cs_fake_1')->outcome, $this->gateway->retrievals],
        );
    }

    #[Test]
    public function payingUsesTheOrdersVoucherAndRecordsWhen(): void
    {
        $this->insert('commerce_voucher', ['code' => 'WINTER', 'discount_value' => 2_000, 'usage_limit' => 1]);
        $order = $this->checkout->createPendingOrder(
            $this->items(),
            CommerceFactory::customer(),
            voucherCode: 'WINTER',
        );
        $this->checkout->beginCheckout($order, 'https://example.test/thanks', 'https://example.test/cart');
        $this->gateway->completeSession('cs_fake_1', 'pi_fake_1');
        $this->clock->moveTo('2026-08-20 10:05:00');

        $result = $this->completion->completeFromCheckoutSession('cs_fake_1');

        static::assertSame(
            [
                CompletionOutcome::Completed,
                false,
                ['status' => 'paid', 'voucher_redeemed_at' => '2026-08-20 10:05:00'],
                '2026-08-20 10:05:00',
                1,
            ],
            [
                $result->outcome,
                $result->voucherLost,
                $this->orderRow(['status', 'voucher_redeemed_at']),
                $order->voucherRedeemedAt?->format('Y-m-d H:i:s'),
                $this->column('commerce_voucher', 'times_used', 'voucher_id', 1),
            ],
        );
    }

    #[Test]
    public function theFirstCompletedPaymentWinsAndTheSecondIsRefundedInFull(): void
    {
        $this->paidOrder();
        $this->secondBuyerPays();
        $this->clock->moveTo('2026-08-20 11:00:00');

        $result = $this->completion->completeFromCheckoutSession('cs_fake_2');

        static::assertSame(
            [
                CompletionOutcome::RefundedRace,
                ['Headland, Dawn'],
                [[
                    'paymentIntentId' => 'pi_second',
                    'amount'          => null,
                    'idempotencyKey'  => 'contenir-commerce-race-refund-pi_second',
                ]],
                [
                    'status'                   => 'refunded',
                    'refunded_amount'          => 185_000,
                    'stripe_payment_intent_id' => 'pi_second',
                    'paid_at'                  => '2026-08-20 11:00:00',
                    'refunded_at'              => '2026-08-20 11:00:00',
                    'updated'                  => '2026-08-20 11:00:00',
                ],
            ],
            [
                $result->outcome,
                $result->unavailableTitles,
                $this->gateway->refunds,
                $this->orderRow(
                    ['status', 'refunded_amount', 'stripe_payment_intent_id', 'paid_at', 'refunded_at', 'updated'],
                    2,
                ),
            ],
        );
    }

    #[Test]
    public function theRefundOfALostRaceCarriesTheSavedOrder(): void
    {
        $this->paidOrder();
        $this->secondBuyerPays();

        $result = $this->completion->completeFromCheckoutSession('cs_fake_2');

        $event = $this->events->events[2] ?? null;
        static::assertSame(
            [$result->order, 185_000],
            $event instanceof RefundRecorded ? [$event->order, $event->amount->amount] : [],
        );
    }

    #[Override]
    protected function setUp(): void
    {
        $this->setUpOrderServices();
    }
}
