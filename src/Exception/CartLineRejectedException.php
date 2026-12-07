<?php

declare(strict_types=1);

namespace Contenir\Commerce\Exception;

use Contenir\Commerce\Cart\CartLineProblem;
use RuntimeException;

use function sprintf;

/**
 * A cart change asked for a quantity of a variant that cannot be bought:
 * see getProblem() for why. The cart is left as it was.
 *
 * @api
 */
final class CartLineRejectedException extends RuntimeException implements ExceptionInterface
{
    private function __construct(
        string $message,
        private readonly int $itemVariantId,
        private readonly CartLineProblem $problem,
    ) {
        parent::__construct($message);
    }

    public static function forProblem(int $itemVariantId, int $quantity, CartLineProblem $problem): self
    {
        return new self(
            sprintf('%d of variant %d cannot be carted: %s', $quantity, $itemVariantId, $problem->value),
            $itemVariantId,
            $problem,
        );
    }

    public function getItemVariantId(): int
    {
        return $this->itemVariantId;
    }

    public function getProblem(): CartLineProblem
    {
        return $this->problem;
    }
}
