<?php

declare(strict_types=1);

namespace Contenir\Commerce\Payment;

use Contenir\Commerce\Exception\PaymentDeclinedException;
use Contenir\Commerce\Exception\PaymentFailedException;
use Contenir\Commerce\Money\Money;
use SensitiveParameter;

/**
 * A provider that charges a card the buyer typed on the site, beside the
 * hosted checkout of PaymentGatewayInterface. The package ships none: a
 * site registers its own implementation for its provider.
 *
 * An implementation passes the card straight to the provider and keeps
 * nothing of it: it never logs, stores or puts into an exception message
 * the card's number, expiry, verification number or holder name.
 *
 * @api
 */
interface DirectChargeGatewayInterface
{
    /**
     * Charges the card. A decline (the issuer refused, the card is expired,
     * the verification number is wrong) throws PaymentDeclinedException:
     * nothing was charged. Any other failure, including one where the
     * provider's answer never arrived, throws PaymentFailedException: the
     * charge may or may not have been made, and a retry should carry the
     * same idempotency key.
     *
     * @throws PaymentDeclinedException When the charge was declined.
     * @throws PaymentFailedException When the provider cannot be reached or fails for any other reason.
     */
    public function charge(#[SensitiveParameter] DirectChargeRequest $request): DirectCharge;

    /**
     * Refunds a charge: a null amount refunds all of it. Requests repeated
     * with the same idempotency key refund at most once. A gateway whose
     * refunds staff make in the provider's own portal may record the refund
     * and return without calling the provider.
     *
     * @throws PaymentFailedException
     */
    public function refund(string $chargeId, ?Money $amount = null, ?string $idempotencyKey = null): RefundResult;
}
