<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Integration\Order;

use Contenir\Commerce\Exception\OrderNotFoundException;
use Contenir\Commerce\Model\Entity\OrderEntity;
use Contenir\Commerce\Money\Money;
use Contenir\Commerce\Order\Email\OrderEmailQueue;
use Contenir\Commerce\Order\Event\OrderStatusChanged;
use Contenir\Commerce\Order\Event\RefundRecorded;
use Contenir\Commerce\Order\OrderStatus;
use Contenir\Commerce\Tests\Trait\SqliteDatabaseTrait;
use DateTimeImmutable;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * The listener over a real EntityManager: what each order event leaves in
 * commerce_order_email_queue for the site to send.
 */
#[Group('integration')]
final class OrderEmailQueueTest extends TestCase
{
    use SqliteDatabaseTrait;

    private const string AT = '2026-12-08 09:30:00';

    /**
     * @return array<string, array{OrderStatus, OrderStatus}>
     */
    public static function quietMoveProvider(): array
    {
        return [
            'marked processing' => [OrderStatus::Paid, OrderStatus::Processing],
            'marked delivered'  => [OrderStatus::Dispatched, OrderStatus::Delivered],
            'refunded in full'  => [OrderStatus::Paid, OrderStatus::Refunded],
            'cancelled'         => [OrderStatus::Paid, OrderStatus::Cancelled],
            'paid'              => [OrderStatus::Pending, OrderStatus::Paid],
        ];
    }

    #[Test]
    public function aDispatchedOrderQueuesTheDispatchedEmail(): void
    {
        $this->queue()(new OrderStatusChanged(
            $this->order(7),
            OrderStatus::Paid,
            OrderStatus::Dispatched,
            new DateTimeImmutable(self::AT),
        ));

        static::assertSame(
            [
                'order_id'      => 7,
                'email'         => 'dispatched',
                'refund_amount' => null,
                'refund_full'   => 0,
                'queued_at'     => self::AT,
            ],
            $this->queued(1),
        );
    }

    #[Test]
    public function anOrderNeverSavedIsRefused(): void
    {
        $this->expectException(OrderNotFoundException::class);

        $this->queue()(
            new RefundRecorded(
                new OrderEntity(),
                Money::fromCents(100),
                false,
                new DateTimeImmutable(
                    self::AT,
                ),
            ),
        );
    }

    #[Test]
    public function anyOtherEventQueuesNothing(): void
    {
        $this->queue()(new stdClass());

        static::assertSame(0, $this->rowCount('commerce_order_email_queue'));
    }

    #[Test]
    public function aRefundInFullSaysSo(): void
    {
        $this->queue()(
            new RefundRecorded(
                $this->order(8),
                Money::fromCents(12_000),
                true,
                new DateTimeImmutable(
                    self::AT,
                ),
            ),
        );

        static::assertSame(1, $this->queued(1)['refund_full']);
    }

    #[Test]
    public function aRefundQueuesTheRefundEmailWithItsAmount(): void
    {
        $this->queue()(
            new RefundRecorded(
                $this->order(8),
                Money::fromCents(2_550),
                false,
                new DateTimeImmutable(
                    self::AT,
                ),
            ),
        );

        static::assertSame(
            [
                'order_id'      => 8,
                'email'         => 'refunded',
                'refund_amount' => 2_550,
                'refund_full'   => 0,
                'queued_at'     => self::AT,
            ],
            $this->queued(1),
        );
    }

    #[DataProvider('quietMoveProvider')]
    #[Test]
    public function otherMovesQueueNothing(OrderStatus $from, OrderStatus $to): void
    {
        $this->queue()(new OrderStatusChanged($this->order(7), $from, $to, new DateTimeImmutable(self::AT)));

        static::assertSame(0, $this->rowCount('commerce_order_email_queue'));
    }

    #[Override]
    protected function setUp(): void
    {
        $this->setUpDatabase();
    }

    private function order(int $id): OrderEntity
    {
        $order          = new OrderEntity();
        $order->orderId = $id;

        return $order;
    }

    private function queue(): OrderEmailQueue
    {
        return new OrderEmailQueue($this->em);
    }

    /**
     * @return array<string, mixed>
     */
    private function queued(int $id): array
    {
        $row = $this->row('commerce_order_email_queue', 'queued_email_id', $id);
        unset($row['queued_email_id'], $row['handled_at']);

        return $row;
    }
}
