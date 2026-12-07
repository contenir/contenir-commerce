<?php

declare(strict_types=1);

namespace Contenir\Commerce\Exception;

use Contenir\Commerce\Discount\VoucherProblem;
use RuntimeException;

use function sprintf;

/**
 * A voucher code cannot be used for the order: see getProblem() for why.
 * Nothing is written.
 *
 * @api
 */
final class VoucherRejectedException extends RuntimeException implements ExceptionInterface
{
    private function __construct(
        string $message,
        private readonly string $voucherCode,
        private readonly VoucherProblem $problem,
    ) {
        parent::__construct($message);
    }

    public static function forProblem(string $voucherCode, VoucherProblem $problem): self
    {
        return new self(
            sprintf('Voucher "%s" cannot be used: %s', $voucherCode, $problem->value),
            $voucherCode,
            $problem,
        );
    }

    public function getProblem(): VoucherProblem
    {
        return $this->problem;
    }

    public function getVoucherCode(): string
    {
        return $this->voucherCode;
    }
}
