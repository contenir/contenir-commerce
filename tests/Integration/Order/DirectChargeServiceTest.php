<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Integration\Order;

use Contenir\Commerce\Config\CommerceSettings;
use Contenir\Commerce\Exception\InvalidTransitionException;
use Contenir\Commerce\Exception\ItemUnavailableException;
use Contenir\Commerce\Exception\PaymentDeclinedException;
use Contenir\Commerce\Exception\PaymentFailedException;
use Contenir\Commerce\Model\Entity\AbstractOrderEntity;
use Contenir\Commerce\Model\Repository\ItemRepository;
use Contenir\Commerce\Model\Repository\OrderRepository;
use Contenir\Commerce\Money\Money;
use Contenir\Commerce\Order\CompletionOutcome;
use Contenir\Commerce\Order\DirectChargeService;
use Contenir\Commerce\Order\FulfilmentService;
use Contenir\Commerce\Order\ItemInventory;
use Contenir\Commerce\Order\Refunder;
use Contenir\Commerce\Payment\CardDetails;
use Contenir\Commerce\Tests\TestAsset\Factory\CommerceFactory;
use Contenir\Commerce\Tests\TestAsset\Payment\FakeDirectChargeGateway;
use Contenir\Commerce\Tests\Trait\OrderServicesTrait;
use Override;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_filter;
use function array_map;
use function array_values;
use function is_string;
use function str_contains;

/**
 * Paying orders by charging a card directly, against a real in-memory
 * database and a scriptable direct-charge gateway. Each test builds a
 * fresh database.
 */
#[Group('integration')]
final class DirectChargeServiceTest extends TestCase
{
    use OrderServicesTrait;

    private FakeDirectChargeGateway $directCharges;

    private DirectChargeService $charging;

    #[Test]
    public function aCancelledOrderIsNotCharged(): void
    {
        $order = $this->pendingOrder();
        $this->fulfilment->cancelOrder($order);

        try {
            $this->charging->chargeOrder($order, $this->card(), 'attempt-1');
            static::fail('Expected InvalidTransitionException');
        } catch (InvalidTransitionException $e) {
            $message = $e->getMessage();
        }

        static::assertSame(
            ['Checkout can only begin for a pending order, not a "cancelled" one', []],
            [$message, $this->directCharges->attempts],
        );
    }

    #[Test]
    public function aChargeWhoseVoucherWasUsedUpFirstIsStillMadeWithItsDiscount(): void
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
        $this->charging->chargeOrder($first, $this->card(), 'attempt-1');

        $result = $this->charging->chargeOrder($second, $this->card(), 'attempt-1');

        static::assertSame(
            [
                CompletionOutcome::Completed,
                true,
                96_000,
                ['status' => 'paid', 'discount' => 2_000, 'voucher_redeemed_at' => null],
                1,
            ],
            [
                $result->outcome,
                $result->voucherLost,
                $this->directCharges->charges[1]['amount'],
                $this->orderRow(['status', 'discount', 'voucher_redeemed_at'], 2),
                $this->column('commerce_voucher', 'times_used', 'voucher_id', 1),
            ],
        );
    }

    #[Test]
    public function aChargeWithoutAVoucherLosesNone(): void
    {
        static::assertFalse($this->charging->chargeOrder(
            $this->pendingOrder(),
            $this->card(),
            'attempt-1',
        )->voucherLost);
    }

    #[Test]
    public function aClaimLostAfterTheItemsWereCheckedChargesNothingAndReturnsTheStockClaimed(): void
    {
        $order = $this->pendingOrder();
        $this->updateBehindTheManager(
            'CREATE TRIGGER another_buyer AFTER UPDATE OF stock ON item_variant WHEN NEW.item_variant_id = 1
             BEGIN UPDATE item_variant SET stock = 0 WHERE item_variant_id = 2; END',
        );

        try {
            $this->charging->chargeOrder($order, $this->card(), 'attempt-1');
            static::fail('Expected ItemUnavailableException');
        } catch (ItemUnavailableException $e) {
            $titles = $e->getTitles();
        }

        static::assertSame(
            [['Swan Bay Nocturne'], [], 1, 1, ['status' => 'pending', 'direct_charge_id' => null]],
            [
                $titles,
                $this->directCharges->attempts,
                $this->variantStock(1),
                $this->variantStock(2),
                $this->orderRow(['status', 'direct_charge_id']),
            ],
        );
    }

    #[Test]
    public function aDeclinedCardLeavesTheOrderPayableWithAnotherCard(): void
    {
        $order = $this->pendingOrder();
        $this->directCharges->declineNext('05', 'Do Not Honour');

        try {
            $this->charging->chargeOrder($order, $this->card(), 'attempt-1');
            static::fail('Expected PaymentDeclinedException');
        } catch (PaymentDeclinedException $e) {
            $declined = [
                $e->getDeclineCode(),
                $this->orderRow(['status', 'direct_charge_id', 'paid_at']),
                $this->variantStock(1),
                $this->events->moves(),
            ];
        }

        $result = $this->charging->chargeOrder($order, $this->card(), 'attempt-2');

        static::assertSame(
            [
                [
                    '05',
                    ['status' => 'pending', 'direct_charge_id' => null, 'paid_at' => null],
                    1,
                    [],
                ],
                CompletionOutcome::Completed,
                [
                    'contenir-commerce-charge-ORD-2026-0001-attempt-1',
                    'contenir-commerce-charge-ORD-2026-0001-attempt-2',
                ],
                'txn_fake_1',
            ],
            [
                $declined,
                $result->outcome,
                $this->directCharges->attempts,
                $this->orderRow(['direct_charge_id'])['direct_charge_id'],
            ],
        );
    }

    #[Test]
    public function aDeclinedCardLeavesTheOrdersVoucherUnused(): void
    {
        $this->insert('commerce_voucher', ['code' => 'WINTER', 'discount_value' => 2_000, 'usage_limit' => 1]);
        $order = $this->checkout->createPendingOrder(
            $this->items(),
            CommerceFactory::customer(),
            voucherCode: 'WINTER',
        );
        $this->directCharges->declineNext('05', 'Do Not Honour');

        try {
            $this->charging->chargeOrder($order, $this->card(), 'attempt-1');
            static::fail('Expected PaymentDeclinedException');
        } catch (PaymentDeclinedException) {
            static::assertSame(
                [0, null],
                [
                    $this->column('commerce_voucher', 'times_used', 'voucher_id', 1),
                    $this->column('commerce_order', 'voucher_redeemed_at', 'order_id', 1),
                ],
            );
        }
    }

    #[Test]
    public function aDirectChargeIsWhatIsRefundedEvenBesideAStrayPaymentIntent(): void
    {
        $order                        = $this->chargedOrder();
        $order->stripePaymentIntentId = 'pi_stray';

        $this->fulfilment->refundOrder($order);

        static::assertSame(
            [['txn_fake_1'], []],
            [
                array_map(static fn(array $refund): string => $refund['chargeId'], $this->directCharges->refunds),
                $this->gateway->refunds,
            ],
        );
    }

    #[Test]
    public function aDirectlyChargedOrderIsCancelledWithARefundThroughTheDirectChargeGateway(): void
    {
        $order = $this->chargedOrder();

        $this->fulfilment->cancelOrder($order);

        static::assertSame(
            [
                [[
                    'chargeId'       => 'txn_fake_1',
                    'amount'         => null,
                    'idempotencyKey' => 'contenir-commerce-staff-refund-txn_fake_1-0-283000',
                ]],
                [],
                ['status' => 'cancelled', 'refunded_amount' => 283_000],
            ],
            [
                $this->directCharges->refunds,
                $this->gateway->refunds,
                $this->orderRow(['status', 'refunded_amount']),
            ],
        );
    }

    #[Test]
    public function aDirectlyChargedOrderIsRefundedThroughTheDirectChargeGateway(): void
    {
        $order = $this->chargedOrder();

        $this->fulfilment->refundOrder($order, Money::fromCents(50_000));

        static::assertSame(
            [
                [[
                    'chargeId'       => 'txn_fake_1',
                    'amount'         => 50_000,
                    'idempotencyKey' => 'contenir-commerce-staff-refund-txn_fake_1-0-50000',
                ]],
                [],
                ['status' => 'paid', 'refunded_amount' => 50_000],
            ],
            [
                $this->directCharges->refunds,
                $this->gateway->refunds,
                $this->orderRow(['status', 'refunded_amount']),
            ],
        );
    }

    #[Test]
    public function aDirectlyChargedOrderKeepsTheBuyersBillingAddressAndNewsletterOptIn(): void
    {
        $order = $this->checkout->createPendingOrder($this->items(), CommerceFactory::billedCustomer());

        $this->charging->chargeOrder($order, $this->card(), 'attempt-1');

        static::assertSame(
            ['status' => 'paid', 'billing_name' => 'Accounts', 'billing_country' => 'AU', 'newsletter_opt_in' => 1],
            $this->orderRow(['status', 'billing_name', 'billing_country', 'newsletter_opt_in']),
        );
    }

    #[Test]
    public function anApprovedChargeUsesTheOrdersVoucherAndChargesTheDiscountedTotal(): void
    {
        $this->insert('commerce_voucher', ['code' => 'WINTER', 'discount_value' => 2_000, 'usage_limit' => 1]);
        $order = $this->checkout->createPendingOrder(
            $this->items(),
            CommerceFactory::customer(),
            voucherCode: 'WINTER',
        );
        $this->clock->moveTo('2026-08-20 10:05:00');

        $result = $this->charging->chargeOrder($order, $this->card(), 'attempt-1');

        static::assertSame(
            [false, 281_000, 1, '2026-08-20 10:05:00'],
            [
                $result->voucherLost,
                $this->directCharges->charges[0]['amount'],
                $this->column('commerce_voucher', 'times_used', 'voucher_id', 1),
                $this->column('commerce_order', 'voucher_redeemed_at', 'order_id', 1),
            ],
        );
    }

    #[Test]
    public function anItemUnlistedSinceTheOrderWasCreatedIsNotCharged(): void
    {
        $order = $this->pendingOrder();
        $this->updateBehindTheManager("UPDATE item SET status = 'unlisted' WHERE item_id = 2");

        try {
            $this->charging->chargeOrder($order, $this->card(), 'attempt-1');
            static::fail('Expected ItemUnavailableException');
        } catch (ItemUnavailableException $e) {
            $titles = $e->getTitles();
        }

        static::assertSame(
            [['Swan Bay Nocturne'], [], 1, ['status' => 'pending', 'direct_charge_id' => null]],
            [
                $titles,
                $this->directCharges->attempts,
                $this->variantStock(1),
                $this->orderRow(['status', 'direct_charge_id']),
            ],
        );
    }

    #[Test]
    public function anOrderPaidMeanwhileIsReportedAlreadyCompletedWithoutCharging(): void
    {
        $order = $this->pendingOrder();
        $this->updateBehindTheManager(
            "UPDATE commerce_order SET status = 'paid', direct_charge_id = 'txn_elsewhere' WHERE order_id = 1",
        );

        $result = $this->charging->chargeOrder($order, $this->card(), 'attempt-2');

        static::assertSame(
            [CompletionOutcome::AlreadyCompleted, 'paid', 'txn_elsewhere', [], [], 1],
            [
                $result->outcome,
                $result->order->status->value,
                $result->order->directChargeId,
                $this->directCharges->attempts,
                $this->events->moves(),
                $this->variantStock(1),
            ],
        );
    }

    #[Test]
    public function anOrderStillClaimedByAnUnfinishedAttemptIsNotCharged(): void
    {
        $order = $this->pendingOrder();
        $this->updateBehindTheManager("UPDATE commerce_order SET direct_charge_id = 'attempt-0' WHERE order_id = 1");

        try {
            $this->charging->chargeOrder($order, $this->card(), 'attempt-1');
            static::fail('Expected PaymentFailedException');
        } catch (PaymentFailedException $e) {
            $message = $e->getMessage();
        }

        static::assertSame(
            [
                'Order "ORD-2026-0001" is claimed by a direct charge that never finished; '
                    . 'check the provider before charging again',
                [],
                ['status' => 'pending', 'direct_charge_id' => 'attempt-0'],
            ],
            [$message, $this->directCharges->attempts, $this->orderRow(['status', 'direct_charge_id'])],
        );
    }

    #[Test]
    public function anOrderWhoseHostedCheckoutHasBegunIsNotCharged(): void
    {
        $order = $this->checkedOutOrder();

        try {
            $this->charging->chargeOrder($order, $this->card(), 'attempt-1');
            static::fail('Expected InvalidTransitionException');
        } catch (InvalidTransitionException $e) {
            $message = $e->getMessage();
        }

        static::assertSame(
            [
                'Checkout has already begun for order "ORD-2026-0001"; create a new pending order to check out again',
                [],
            ],
            [$message, $this->directCharges->attempts],
        );
    }

    #[Test]
    public function chargingAPendingOrderMarksItPaidAndClaimsItsStock(): void
    {
        $order   = $this->pendingOrder();
        $variant = $this->variants->find(1);
        $this->clock->moveTo('2026-08-20 10:05:00');

        $result = $this->charging->chargeOrder($order, $this->card(), 'attempt-1');

        static::assertSame(
            [
                CompletionOutcome::Completed,
                $order,
                [
                    'status'                     => 'paid',
                    'direct_charge_id'           => 'txn_fake_1',
                    'stripe_checkout_session_id' => null,
                    'stripe_payment_intent_id'   => null,
                    'paid_at'                    => '2026-08-20 10:05:00',
                    'updated'                    => '2026-08-20 10:05:00',
                ],
                [0, 0],
                0,
                ['pending -> paid @ 2026-08-20 10:05:00'],
            ],
            [
                $result->outcome,
                $result->order,
                $this->orderRow([
                    'status',
                    'direct_charge_id',
                    'stripe_checkout_session_id',
                    'stripe_payment_intent_id',
                    'paid_at',
                    'updated',
                ]),
                [$this->variantStock(1), $this->variantStock(2)],
                $variant?->stock,
                $this->events->moves(),
            ],
        );
    }

    #[Test]
    public function theCardIsRedactedFromTheTraceOfAProviderFailure(): void
    {
        $order = $this->pendingOrder();
        $this->directCharges->failNext();

        try {
            $this->charging->chargeOrder($order, $this->card(), 'attempt-1');
            static::fail('Expected PaymentFailedException');
        } catch (PaymentFailedException $e) {
            $trace = $e->getTraceAsString();
            $after = $this->orderRow(['status', 'direct_charge_id']);
        }

        static::assertSame(
            [false, true, ['status' => 'pending', 'direct_charge_id' => null], 1],
            [
                str_contains($trace, 'CardDetails'),
                str_contains($trace, 'Object(SensitiveParameterValue)'),
                $after,
                $this->variantStock(1),
            ],
        );
    }

    #[Test]
    public function theCardIsStoredNowhereOnTheOrder(): void
    {
        $this->chargedOrder();

        static::assertSame(
            [],
            array_values(array_filter(
                $this->row('commerce_order', 'order_id', 1),
                static fn(mixed $value): bool => (
                    is_string($value)
                    && (
                        str_contains($value, '4111111111111111')
                        || str_contains($value, 'Card Holder')
                        || str_contains($value, '1111')
                        || str_contains($value, '987')
                    )
                ),
            )),
        );
    }

    #[Test]
    public function theChargeIsForTheOrdersTotalWithTheOrdersReferenceAndAnIdempotencyKeyPerAttempt(): void
    {
        $order = $this->pendingOrder();

        $this->charging->chargeOrder(
            $order,
            $this->card(),
            'attempt-1',
            ['customer_ip' => '203.0.113.9', 'order_ref' => 'ORD-SPOOFED'],
        );

        static::assertSame(
            [[
                'amount'         => 283_000,
                'currency'       => 'AUD',
                'reference'      => 'ORD-2026-0001',
                'lastFour'       => '1111',
                'idempotencyKey' => 'contenir-commerce-charge-ORD-2026-0001-attempt-1',
                'customerEmail'  => 'avery@example.test',
                'metadata'       => ['customer_ip' => '203.0.113.9', 'order_ref' => 'ORD-2026-0001', 'order_id' => '1'],
            ]],
            $this->directCharges->charges,
        );
    }

    #[Override]
    protected function setUp(): void
    {
        $this->setUpOrderServices();
        $this->directCharges = new FakeDirectChargeGateway();
        $this->charging      = new DirectChargeService(
            $this->store(),
            new OrderRepository($this->em, adapter: $this->adapter),
            new ItemInventory(new ItemRepository($this->em), $this->variants, $this->vouchers),
            $this->directCharges,
            new CommerceSettings(),
            $this->events,
        );
        $this->fulfilment = new FulfilmentService(
            $this->store(),
            new Refunder($this->gateway, $this->directCharges),
            $this->gateway,
            $this->events,
        );
    }

    private function card(): CardDetails
    {
        return new CardDetails('Card Holder', '4111 1111 1111 1111', 12, 2030, '987');
    }

    private function chargedOrder(): AbstractOrderEntity
    {
        return $this->charging->chargeOrder($this->pendingOrder(), $this->card(), 'attempt-1')->order;
    }

    private function pendingOrder(): AbstractOrderEntity
    {
        return $this->checkout->createPendingOrder($this->items(), CommerceFactory::customer());
    }
}
