<?php

declare(strict_types=1);

namespace Contenir\Commerce\Order;

use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Exception\PaymentFailedException;
use Contenir\Commerce\Model\Entity\AbstractOrderEntity;
use Contenir\Commerce\Money\Money;
use Contenir\Commerce\Payment\PaymentGatewayInterface;

use function sprintf;

/**
 * Finds the payment behind an order and refunds it with an idempotency
 * key: in full, for the refunds completion issues on its own, or in part,
 * for staff.
 *
 * @internal
 */
final readonly class Refunder
{
    public function __construct(
        private PaymentGatewayInterface $gateway,
    ) {}

    /**
     * @throws PaymentFailedException When the order has no payment.
     */
    public function paymentIntentOf(AbstractOrderEntity $order): string
    {
        $paymentIntentId = $order->stripePaymentIntentId ?? '';

        return '' === $paymentIntentId
            ? throw PaymentFailedException::nothingToRefund($order->orderRef)
            : $paymentIntentId;
    }

    /**
     * Refunds the whole payment with an idempotency key derived from the
     * reason and the payment, so repeating the call refunds once.
     *
     * @throws PaymentFailedException When the order has no payment or the provider refuses the refund.
     */
    public function refundInFull(AbstractOrderEntity $order, string $reason): void
    {
        $paymentIntentId = $this->paymentIntentOf($order);

        $this->gateway->refund(
            $paymentIntentId,
            idempotencyKey: sprintf('contenir-commerce-%s-refund-%s', $reason, $paymentIntentId),
        );
    }

    /**
     * Refunds $amount of the payment (null: what is left of the total) and
     * adds it to the order's refunded amount, without saving the order.
     * Returns whether the order's refunds now add up to its total.
     *
     * The idempotency key is derived from the payment, the amount refunded
     * before and this refund, so a retry after the order failed to save
     * refunds once.
     *
     * @throws PaymentFailedException When the order has no payment or the provider refuses the refund.
     * @throws InvalidArgumentException When the amount is more than is left to refund, or the stored amounts are invalid.
     */
    public function refundStaff(AbstractOrderEntity $order, ?Money $amount): bool
    {
        $paymentIntentId = $this->paymentIntentOf($order);
        $total           = $order->getTotal();
        $refunded        = $order->getRefundedAmount();
        $left            = $total->subtract($refunded);
        $refund          = $amount ?? $left;
        if ($refund->amount > $left->amount) {
            throw new InvalidArgumentException(sprintf(
                'Cannot refund %s on order "%s": only %s of its %s total is left to refund',
                $refund->format(),
                $order->orderRef,
                $left->format(),
                $total->format(),
            ));
        }

        $this->gateway->refund(
            $paymentIntentId,
            $amount,
            sprintf('contenir-commerce-staff-refund-%s-%d-%d', $paymentIntentId, $refunded->amount, $refund->amount),
        );

        $order->refundedAmount = $refunded->amount + $refund->amount;

        return $refund->equals($left);
    }
}
