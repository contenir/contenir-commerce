<?php

declare(strict_types=1);

namespace Contenir\Commerce\Payment;

use Contenir\Commerce\Exception\PaymentFailedException;
use Contenir\Commerce\Money\Money;
use Override;
use SensitiveParameter;

/**
 * Stands in when the site has registered no direct-charge gateway, so the
 * container and the services depending on one stay constructible. Charging
 * or refunding fails with the same catchable exception an outage would
 * produce.
 *
 * @api
 */
final class UnconfiguredDirectChargeGateway implements DirectChargeGatewayInterface
{
    /**
     * @throws PaymentFailedException Always.
     */
    #[Override]
    public function charge(#[SensitiveParameter] DirectChargeRequest $request): DirectCharge
    {
        throw PaymentFailedException::directChargeNotConfigured();
    }

    /**
     * @throws PaymentFailedException Always.
     */
    #[Override]
    public function refund(string $chargeId, ?Money $amount = null, ?string $idempotencyKey = null): RefundResult
    {
        throw PaymentFailedException::directChargeNotConfigured();
    }
}
