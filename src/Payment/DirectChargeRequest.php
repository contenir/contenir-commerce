<?php

declare(strict_types=1);

namespace Contenir\Commerce\Payment;

use Contenir\Commerce\Money\Money;
use SensitiveParameter;

/**
 * One charge of a card, for a direct-charge gateway. Requests repeated with
 * the same idempotency key are one attempt to pay, so a gateway whose
 * provider supports idempotency charges them at most once.
 *
 * @api
 */
final readonly class DirectChargeRequest
{
    /**
     * @param string                $currency       ISO 4217 code, upper case
     * @param string                $reference      the order reference, sent to the provider as the purchase reference
     * @param array<string, string> $metadata
     *
     * @mago-expect lint:excessive-parameter-list One parameter per field a provider may need.
     */
    public function __construct(
        public Money $amount,
        public string $currency,
        public string $reference,
        #[SensitiveParameter]
        public CardDetails $card,
        public string $idempotencyKey,
        public ?string $customerEmail = null,
        public array $metadata = [],
    ) {}
}
