<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Integration\Model\Repository;

use Contenir\Commerce\Exception\ConfigurationException;
use Contenir\Commerce\Model\Entity\OrderEntity;
use Contenir\Commerce\Model\Entity\OrderItemEntity;
use Contenir\Commerce\Model\Repository\OrderRepository;
use Contenir\Commerce\Order\OrderStatus;
use Contenir\Commerce\Tests\TestAsset\Factory\CommerceFactory;
use Contenir\Commerce\Tests\Trait\SqliteDatabaseTrait;
use Contenir\Db\Model\Type\DateTimeType;
use Contenir\Db\Model\Type\TypeRegistry;
use DateTimeImmutable;
use Override;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_map;

#[Group('integration')]
#[Group('repository')]
final class OrderRepositoryTest extends TestCase
{
    use SqliteDatabaseTrait;

    private OrderRepository $repository;

    #[Test]
    public function aCancelledOrderIsMarkedRefundedOnce(): void
    {
        $this->updateBehindTheManager("UPDATE commerce_order SET status = 'cancelled' WHERE order_id = 2");
        $orders = new OrderRepository($this->em, adapter: $this->adapter);

        static::assertSame(
            [true, false, '2026-08-20 10:00:00'],
            [
                $orders->markCancelledRefunded(2, new DateTimeImmutable('2026-08-20 10:00:00')),
                $orders->markCancelledRefunded(2, new DateTimeImmutable('2026-08-20 10:05:00')),
                $this->column('commerce_order', 'refunded_at', 'order_id', 2),
            ],
        );
    }

    #[Test]
    public function aCancelledOrderIsMarkedRefundedThroughTheGivenTypes(): void
    {
        $this->updateBehindTheManager("UPDATE commerce_order SET status = 'cancelled' WHERE order_id = 2");
        $types = new TypeRegistry(['datetime' => new DateTimeType('Y-m-d')]);

        (new OrderRepository($this->em, adapter: $this->adapter, types: $types))->markCancelledRefunded(
            2,
            new DateTimeImmutable('2026-08-20 10:00:00'),
        );

        static::assertSame('2026-08-20', $this->column('commerce_order', 'refunded_at', 'order_id', 2));
    }

    #[Test]
    public function aClaimForChargeNeedsTheAdapter(): void
    {
        $this->expectExceptionObject(ConfigurationException::missingAdapter(OrderRepository::class));

        (new OrderRepository($this->em))->claimForCharge(2, 'attempt-1');
    }

    #[Test]
    public function anOrderThatIsNotCancelledOrDoesNotExistIsNotMarkedRefunded(): void
    {
        $orders = new OrderRepository($this->em, adapter: $this->adapter);
        $at     = new DateTimeImmutable('2026-08-20 10:00:00');

        static::assertSame(
            [false, false, null],
            [
                $orders->markCancelledRefunded(2, $at),
                $orders->markCancelledRefunded(99, $at),
                $this->column('commerce_order', 'refunded_at', 'order_id', 2),
            ],
        );
    }

    #[Test]
    public function anOrderThatIsNotPendingOrDoesNotExistIsNotClaimedForACharge(): void
    {
        $claims = new OrderRepository($this->em, adapter: $this->adapter);

        static::assertSame(
            [false, false, null],
            [
                $claims->claimForCharge(1, 'attempt-1'),
                $claims->claimForCharge(99, 'attempt-1'),
                $this->column('commerce_order', 'direct_charge_id', 'order_id', 1),
            ],
        );
    }

    #[Test]
    public function anOrderThatIsNotPendingOrDoesNotExistIsNotMarkedPaid(): void
    {
        $this->updateBehindTheManager("UPDATE commerce_order SET status = 'cancelled' WHERE order_id = 1");
        $orders = new OrderRepository($this->em, adapter: $this->adapter);

        static::assertSame(
            [false, false, 'cancelled'],
            [$orders->markPaid(1), $orders->markPaid(99), $this->column('commerce_order', 'status', 'order_id', 1)],
        );
    }

    #[Test]
    public function aPendingOrderIsClaimedForAChargeOnce(): void
    {
        $claims = new OrderRepository($this->em, adapter: $this->adapter);

        static::assertSame(
            [true, false, 'attempt-1', 'pending'],
            [
                $claims->claimForCharge(2, 'attempt-1'),
                $claims->claimForCharge(2, 'attempt-2'),
                $this->column('commerce_order', 'direct_charge_id', 'order_id', 2),
                $this->column('commerce_order', 'status', 'order_id', 2),
            ],
        );
    }

    #[Test]
    public function aPendingOrderIsMarkedPaidOnce(): void
    {
        $orders = new OrderRepository($this->em, adapter: $this->adapter);

        static::assertSame(
            [true, false, 'paid'],
            [$orders->markPaid(2), $orders->markPaid(2), $this->column('commerce_order', 'status', 'order_id', 2)],
        );
    }

    #[Test]
    public function findsAnOrderByItsCheckoutSession(): void
    {
        static::assertSame(
            [2, null],
            [
                $this->repository->findOneByCheckoutSessionId('cs_2')?->orderId,
                $this->repository->findOneByCheckoutSessionId('cs_nowhere'),
            ],
        );
    }

    #[Test]
    public function findsAnOrderByItsReference(): void
    {
        static::assertSame(
            [3, null],
            [
                $this->repository->findOneByOrderRef('LR-2026-0003')?->orderId,
                $this->repository->findOneByOrderRef('LR-2026-9999'),
            ],
        );
    }

    #[Test]
    public function findsOrdersInOneStatusNewestFirst(): void
    {
        static::assertSame(
            [3, 1],
            array_map(
                static fn(OrderEntity $order): ?int => $order->orderId,
                $this->repository->findByStatus(OrderStatus::Paid),
            ),
        );
    }

    #[Test]
    public function itsItemsLoadInTheOrderTheyWereAdded(): void
    {
        $this->insert('commerce_order_item', ['order_id' => 1, 'title' => 'Zebra Finch', 'unit_price' => 100]);
        $this->insert('commerce_order_item', ['order_id' => 2, 'title' => 'Elsewhere', 'unit_price' => 100]);
        $this->insert('commerce_order_item', ['order_id' => 1, 'title' => 'Apple Gum', 'unit_price' => 200]);

        static::assertSame(
            ['Zebra Finch', 'Apple Gum'],
            array_map(
                static fn(OrderItemEntity $item): string => $item->title,
                $this->repository->find(1)?->items->toArray() ?? [],
            ),
        );
    }

    #[Test]
    public function mapsEveryColumn(): void
    {
        $this->insert('commerce_order', [
            'order_id'                   => 9,
            'order_ref'                  => 'LR-2026-0009',
            'customer_name'              => 'Avery Buyer',
            'customer_email'             => 'avery@example.test',
            'customer_phone'             => '0400 000 000',
            'status'                     => 'collected',
            'total'                      => 283_000,
            'gst_amount'                 => 25_727,
            'refunded_amount'            => 50_000,
            'stripe_checkout_session_id' => 'cs_9',
            'stripe_payment_intent_id'   => 'pi_9',
            'direct_charge_id'           => 'txn_9',
            'customer_notes'             => 'Saturday',
            'staff_notes'                => 'Wrapped',
            'paid_at'                    => '2026-08-20 10:00:00',
            'collected_at'               => '2026-08-22 11:00:00',
            'refunded_at'                => '2026-08-23 12:00:00',
            'cancelled_at'               => '2026-08-24 13:00:00',
            'created'                    => '2026-08-20 09:00:00',
            'updated'                    => '2026-08-24 13:00:00',
        ]);

        $order = $this->repository->find(9);

        static::assertEquals(
            [
                9,
                'LR-2026-0009',
                'Avery Buyer',
                'avery@example.test',
                '0400 000 000',
                OrderStatus::Collected,
                283_000,
                25_727,
                50_000,
                'cs_9',
                'pi_9',
                'txn_9',
                'Saturday',
                'Wrapped',
                new DateTimeImmutable('2026-08-20 10:00:00'),
                new DateTimeImmutable('2026-08-22 11:00:00'),
                new DateTimeImmutable('2026-08-23 12:00:00'),
                new DateTimeImmutable('2026-08-24 13:00:00'),
                new DateTimeImmutable('2026-08-20 09:00:00'),
                new DateTimeImmutable('2026-08-24 13:00:00'),
            ],
            [
                $order?->orderId,
                $order?->orderRef,
                $order?->customerName,
                $order?->customerEmail,
                $order?->customerPhone,
                $order?->status,
                $order?->total,
                $order?->gstAmount,
                $order?->refundedAmount,
                $order?->stripeCheckoutSessionId,
                $order?->stripePaymentIntentId,
                $order?->directChargeId,
                $order?->customerNotes,
                $order?->staffNotes,
                $order?->paidAt,
                $order?->collectedAt,
                $order?->refundedAt,
                $order?->cancelledAt,
                $order?->created,
                $order?->updated,
            ],
        );
    }

    #[Test]
    public function mapsTheBillingAddressAndNewsletterOptIn(): void
    {
        $this->insert('commerce_order', [
            'order_id'          => 9,
            'order_ref'         => 'LR-2026-0009',
            'billing_name'      => 'Accounts',
            'billing_address_1' => '2 Example Road',
            'billing_address_2' => 'Level 3',
            'billing_suburb'    => 'Carlton',
            'billing_state'     => 'VIC',
            'billing_postcode'  => '3053',
            'billing_country'   => 'AU',
            'newsletter_opt_in' => 1,
        ]);

        $order = $this->repository->find(9);

        static::assertEquals(
            [CommerceFactory::billingAddress(), true, false],
            [$order?->getBillingAddress(), $order?->newsletterOptIn, $this->repository->find(1)?->newsletterOptIn],
        );
    }

    #[Test]
    public function markingACancelledOrderRefundedNeedsTheAdapter(): void
    {
        $this->expectExceptionObject(ConfigurationException::missingAdapter(OrderRepository::class));

        (new OrderRepository($this->em))->markCancelledRefunded(2, new DateTimeImmutable('2026-08-20 10:00:00'));
    }

    #[Test]
    public function markingAnOrderPaidNeedsTheAdapter(): void
    {
        $this->expectExceptionObject(ConfigurationException::missingAdapter(OrderRepository::class));

        (new OrderRepository($this->em))->markPaid(2);
    }

    #[Override]
    protected function setUp(): void
    {
        $this->setUpDatabase();
        $this->repository = new OrderRepository($this->em);

        $this->insert('commerce_order', [
            'order_ref'                  => 'LR-2026-0001',
            'status'                     => 'paid',
            'stripe_checkout_session_id' => 'cs_1',
        ]);
        $this->insert('commerce_order', [
            'order_ref'                  => 'LR-2026-0002',
            'status'                     => 'pending',
            'stripe_checkout_session_id' => 'cs_2',
        ]);
        $this->insert('commerce_order', [
            'order_ref'                  => 'LR-2026-0003',
            'status'                     => 'paid',
            'stripe_checkout_session_id' => 'cs_3',
        ]);
    }
}
