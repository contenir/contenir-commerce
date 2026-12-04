<?php

declare(strict_types=1);

namespace Contenir\Commerce\Order\Event;

use Contenir\Commerce\Model\Entity\AbstractOrderEntity;
use Contenir\Commerce\Order\OrderStatus;
use DateTimeImmutable;

/**
 * The PSR-14 event the order services dispatch after an order has moved
 * from one status to another and been saved. Listeners can send the
 * buyer's emails or record the order's timeline; the order is already
 * stored, so a listener that fails cannot undo the move.
 *
 * @api
 */
final readonly class OrderStatusChanged
{
    /**
     * @param AbstractOrderEntity $order the order, as saved
     * @param OrderStatus         $from  the status it had before
     * @param OrderStatus         $to    the status it has now, the same as $order->status
     * @param DateTimeImmutable   $at    when it moved, from the package's clock
     */
    public function __construct(
        public AbstractOrderEntity $order,
        public OrderStatus $from,
        public OrderStatus $to,
        public DateTimeImmutable $at,
    ) {}
}
