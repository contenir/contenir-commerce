<?php

declare(strict_types=1);

namespace Contenir\Commerce\Order\Email;

use Contenir\Commerce\Exception\OrderNotFoundException;
use Contenir\Commerce\Model\Entity\AbstractOrderEntity;
use Contenir\Commerce\Model\Entity\QueuedOrderEmailEntity;
use Contenir\Commerce\Money\Money;
use Contenir\Commerce\Order\Event\OrderStatusChanged;
use Contenir\Commerce\Order\Event\RefundRecorded;
use Contenir\Commerce\Order\OrderStatus;
use Contenir\Db\Model\EntityManager;
use Contenir\Db\Model\Exception\ExceptionInterface as DbModelException;
use DateTimeImmutable;

/**
 * A PSR-14 listener that queues the buyer's order emails in
 * commerce_order_email_queue for the site to send, for code that changes
 * orders where the site's own listeners don't run, such as the CMS: the
 * dispatched email when an order is dispatched, and the refund email for
 * each refund recorded, with its amount and whether it was in full.
 *
 * Register it for OrderStatusChanged and RefundRecorded. A row that cannot
 * be saved throws, for the dispatcher to log.
 *
 * @api
 */
final readonly class OrderEmailQueue
{
    public function __construct(
        private EntityManager $em,
    ) {}

    /**
     * @throws DbModelException
     * @throws OrderNotFoundException
     */
    private function queue(
        AbstractOrderEntity $order,
        QueuedEmailKind $kind,
        DateTimeImmutable $at,
        ?Money $refund = null,
        bool $full = false,
    ): void {
        $email               = new QueuedOrderEmailEntity();
        $email->orderId      = $order->getId();
        $email->email        = $kind;
        $email->refundAmount = $refund?->amount;
        $email->refundFull   = $full;
        $email->queuedAt     = $at;
        $this->em->save($email);
    }

    /**
     * @throws DbModelException       When the row cannot be saved.
     * @throws OrderNotFoundException When the order has not been saved.
     */
    public function __invoke(object $event): void
    {
        match (true) {
            $event instanceof RefundRecorded => $this->queue(
                $event->order,
                QueuedEmailKind::Refunded,
                $event->at,
                $event->amount,
                $event->full,
            ),
            $event instanceof OrderStatusChanged && OrderStatus::Dispatched === $event->to => $this->queue(
                $event->order,
                QueuedEmailKind::Dispatched,
                $event->at,
            ),
            default => null,
        };
    }
}
