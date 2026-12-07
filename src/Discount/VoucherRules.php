<?php

declare(strict_types=1);

namespace Contenir\Commerce\Discount;

use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Money\Money;
use DateTimeImmutable;

use function intdiv;
use function min;
use function sprintf;

/**
 * What a voucher takes off and when it may be used: a fixed amount or a
 * percentage off the items (never the shipping), an optional minimum
 * spend on the items, an optional window from its start (inclusive) to its
 * end (exclusive), and an optional limit on how many paid orders may use
 * it. The rules are checked when they are built, so a CMS can build them
 * from a form to validate it.
 *
 * @api
 */
final readonly class VoucherRules
{
    /**
     * A whole percentage discount, in hundredths of a percent.
     */
    public const int MAX_PERCENTAGE = 10_000;

    /**
     * @param int      $value      cents for an amount; hundredths of a percent for a percentage (1,250 is 12.5%)
     * @param int|null $usageLimit how many paid orders may use the voucher; null for any number
     *
     * @throws InvalidArgumentException When the value is below 1 or a percentage over 100%, the limit is below 1, or
     *                                  the voucher ends before it starts.
     *
     * @mago-expect lint:excessive-parameter-list One parameter per rule a voucher can set.
     */
    public function __construct(
        public VoucherDiscountType $type,
        public int $value,
        public ?Money $minimumSpend = null,
        public ?DateTimeImmutable $startsAt = null,
        public ?DateTimeImmutable $endsAt = null,
        public ?int $usageLimit = null,
    ) {
        if ($value < 1 || VoucherDiscountType::Percentage === $type && $value > self::MAX_PERCENTAGE) {
            throw new InvalidArgumentException(sprintf(
                'A voucher takes off at least 1 cent or 0.01%%, and at most 100%%, got %s %d',
                $type->value,
                $value,
            ));
        }

        if (null !== $usageLimit && $usageLimit < 1) {
            throw new InvalidArgumentException(sprintf(
                'A voucher may be used at least once, or any number of times, got a limit of %d',
                $usageLimit,
            ));
        }

        if (null !== $startsAt && null !== $endsAt && $endsAt <= $startsAt) {
            throw new InvalidArgumentException('A voucher must end after it starts');
        }
    }

    /**
     * What the voucher takes off items costing $items: the fixed amount, or
     * the percentage rounded half up to the nearest cent, never more than
     * the items cost.
     */
    public function discountOn(Money $items): Money
    {
        if (VoucherDiscountType::Amount === $this->type) {
            return Money::fromCents(min($this->value, $items->amount));
        }

        $whole = intdiv($items->amount, self::MAX_PERCENTAGE) * $this->value;
        $part  = intdiv(
            (($items->amount % self::MAX_PERCENTAGE) * $this->value * 2) + self::MAX_PERCENTAGE,
            self::MAX_PERCENTAGE * 2,
        );

        return Money::fromCents($whole + $part);
    }

    /**
     * Why the voucher cannot be used now for items costing $items after
     * $timesUsed paid orders have used it, or null when it can.
     */
    public function problemFor(Money $items, int $timesUsed, DateTimeImmutable $now): ?VoucherProblem
    {
        return match (true) {
            null !== $this->startsAt && $now < $this->startsAt            => VoucherProblem::NotStarted,
            null !== $this->endsAt && $now >= $this->endsAt               => VoucherProblem::Expired,
            null !== $this->usageLimit && $timesUsed >= $this->usageLimit => VoucherProblem::UsedUp,
            $this->isBelowMinimumSpend($items)                            => VoucherProblem::BelowMinimumSpend,
            default                                                       => null,
        };
    }

    private function isBelowMinimumSpend(Money $items): bool
    {
        return null !== $this->minimumSpend && $items->amount < $this->minimumSpend->amount;
    }
}
