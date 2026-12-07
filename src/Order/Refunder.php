<?php

declare(strict_types=1);

namespace Contenir\Commerce\Order;

use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Exception\PaymentFailedException;
use Contenir\Commerce\Model\Entity\AbstractOrderEntity;
use Contenir\Commerce\Money\Money;
use Contenir\Commerce\Payment\DirectChargeGatewayInterface;
use Contenir\Commerce\Payment\PaymentGatewayInterface;
use Contenir\Commerce\Payment\UnconfiguredDirectChargeGateway;

use function sprintf;

/**
 * Finds the payment behind an order and refunds it with an idempotency
 * key: in full, for the refunds completion issues on its own, or in part,
 * for staff. An order paid by a direct charge is refunded through the
 * direct-charge gateway, any other through the hosted-checkout gateway.
 *
 * @internal
 */
final readonly class Refunder
{
    public function __construct(
        private PaymentGatewayInterface $gateway,
        private DirectChargeGatewayInterface $directCharges = new UnconfiguredDirectChargeGateway(),
    ) {}

    /**
     * The id of the payment behind the order: its direct charge, or its
     * payment intent.
     *
     * @throws PaymentFailedException When the order has no payment.
     */
    public function paymentOf(AbstractOrderEntity $order): string
    {
        $paymentId = $order->directChargeId ?? $order->stripePaymentIntentId ?? '';

        return '' === $paymentId ? throw PaymentFailedException::nothingToRefund($order->orderRef) : $paymentId;
    }

    /**
     * Refunds the whole payment with an idempotency key derived from the
     * reason and the payment, so repeating the call refunds once.
     *
     * @throws PaymentFailedException When the order has no payment or the provider refuses the refund.
     */
    public function refundInFull(AbstractOrderEntity $order, string $reason): void
    {
        $paymentId = $this->paymentOf($order);

        $this->refund($order, $paymentId, null, sprintf('contenir-commerce-%s-refund-%s', $reason, $paymentId));
    }

    /**
     * Refunds $amount of the payment (null: what is left of the total) and
     * adds it to the order's refunded amount, without saving the order.
     * Returns the amount refunded.
     *
     * The idempotency key is derived from the payment, the amount refunded
     * before and this refund, so a retry after the order failed to save
     * refunds once.
     *
     * @throws PaymentFailedException When the order has no payment or the provider refuses the refund.
     * @throws InvalidArgumentException When the amount is more than is left to refund, or the stored amounts are invalid.
     */
    public function refundStaff(AbstractOrderEntity $order, ?Money $amount): Money
    {
        $paymentId = $this->paymentOf($order);
        $total     = $order->getTotal();
        $refunded  = $order->getRefundedAmount();
        $left      = $total->subtract($refunded);
        $refund    = $amount ?? $left;
        if ($refund->amount > $left->amount) {
            throw new InvalidArgumentException(sprintf(
                'Cannot refund %s on order "%s": only %s of its %s total is left to refund',
                $refund->format(),
                $order->orderRef,
                $left->format(),
                $total->format(),
            ));
        }

        $this->refund(
            $order,
            $paymentId,
            $amount,
            sprintf('contenir-commerce-staff-refund-%s-%d-%d', $paymentId, $refunded->amount, $refund->amount),
        );

        $order->refundedAmount = $refunded->amount + $refund->amount;

        return $refund;
    }

    /**
     * @throws PaymentFailedException When the provider refuses the refund.
     */
    private function refund(AbstractOrderEntity $order, string $paymentId, ?Money $amount, string $key): void
    {
        if (null !== $order->directChargeId) {
            $this->directCharges->refund($paymentId, $amount, $key);

            return;
        }

        $this->gateway->refund($paymentId, $amount, $key);
    }
}
