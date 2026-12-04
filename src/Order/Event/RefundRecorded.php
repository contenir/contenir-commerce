<?php

declare(strict_types=1);

namespace Contenir\Commerce\Order\Event;

use Contenir\Commerce\Model\Entity\AbstractOrderEntity;
use Contenir\Commerce\Money\Money;
use DateTimeImmutable;

/**
 * The PSR-14 event the order services dispatch after a refund, in part or
 * in full, has been recorded against an order and saved. Listeners can send
 * the buyer's refund email; the refund is already stored, so a listener
 * that fails cannot undo it.
 *
 * A refund that also moves the order to another status dispatches
 * OrderStatusChanged first, so send refund emails from this event only.
 *
 * @api
 */
final readonly class RefundRecorded
{
    /**
     * @param AbstractOrderEntity $order  the order, as saved
     * @param Money               $amount what this refund added to the order's refunded amount
     * @param bool                $full   whether the order's refunds now add up to its total, which is
     *                                    also true of the refund that settles what earlier ones left
     * @param DateTimeImmutable   $at     when it was recorded, from the package's clock
     */
    public function __construct(
        public AbstractOrderEntity $order,
        public Money $amount,
        public bool $full,
        public DateTimeImmutable $at,
    ) {}
}
