<?php

declare(strict_types=1);

namespace Contenir\Commerce\Exception;

use RuntimeException;

use function sprintf;

/**
 * The card issuer or the payment provider declined a direct charge. Nothing
 * was charged, and the order can be paid with another card. The message is
 * the provider's reason, fit to show the buyer.
 *
 * @api
 */
final class PaymentDeclinedException extends RuntimeException implements ExceptionInterface
{
    private function __construct(
        string $message,
        private readonly string $declineCode,
    ) {
        parent::__construct($message);
    }

    /**
     * @param string $declineCode the provider's response code
     * @param string $reason      the provider's reason, fit to show the buyer
     */
    public static function withReason(string $declineCode, string $reason): self
    {
        return new self(sprintf('The card was declined: %s', $reason), $declineCode);
    }

    public function getDeclineCode(): string
    {
        return $this->declineCode;
    }
}
