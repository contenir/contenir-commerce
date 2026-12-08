<?php

declare(strict_types=1);

namespace Contenir\Commerce\Model\Entity;

use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Money\Money;
use Contenir\Commerce\Order\Email\QueuedEmailKind;
use Contenir\Db\Model\Mapping\Column;
use Contenir\Db\Model\Mapping\Id;
use Contenir\Db\Model\Mapping\Table;
use DateTimeImmutable;

/**
 * An order email waiting for the site to send it, queued by
 * Order\Email\OrderEmailQueue where the site's own listeners don't run,
 * such as in the CMS. A refund email carries what the refund added and
 * whether it settled the order, which the order itself does not keep.
 * handledAt is set once the site has taken it, whether the email then went
 * out or failed.
 *
 * @api
 */
#[Table('commerce_order_email_queue')]
final class QueuedOrderEmailEntity
{
    #[Id(generated: true)]
    #[Column('queued_email_id')]
    public ?int $queuedEmailId = null;

    #[Column('order_id')]
    public int $orderId = 0;

    #[Column]
    public QueuedEmailKind $email = QueuedEmailKind::Dispatched;

    /**
     * What the refund added to the order's refunded amount, in cents; null for any other email.
     */
    #[Column('refund_amount')]
    public ?int $refundAmount = null;

    /**
     * Whether the order's refunds added up to its total with this one.
     */
    #[Column('refund_full')]
    public bool $refundFull = false;

    #[Column('queued_at')]
    public ?DateTimeImmutable $queuedAt = null;

    #[Column('handled_at')]
    public ?DateTimeImmutable $handledAt = null;

    /**
     * The refund the email is about; zero for any other email.
     *
     * @throws InvalidArgumentException When the stored amount is negative.
     */
    public function getRefundAmount(): Money
    {
        return Money::fromCents($this->refundAmount ?? 0);
    }
}
