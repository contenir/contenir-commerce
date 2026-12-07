<?php

declare(strict_types=1);

namespace Contenir\Commerce\Order;

use Contenir\Commerce\Model\Entity\AbstractOrderEntity;

/**
 * @api
 */
final readonly class CompletionResult
{
    /**
     * @param list<string> $unavailableTitles titles that were lost to
     *     another buyer when the outcome is RefundedRace
     * @param bool $voucherLost whether a Completed order's voucher had been
     *     used up by other paid orders first (or deleted): the payment went
     *     through with the discount, and the order keeps its voucher code
     *     with no voucherRedeemedAt
     */
    public function __construct(
        public AbstractOrderEntity $order,
        public CompletionOutcome $outcome,
        public array $unavailableTitles = [],
        public bool $voucherLost = false,
    ) {}
}
