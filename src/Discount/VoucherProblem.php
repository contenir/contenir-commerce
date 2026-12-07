<?php

declare(strict_types=1);

namespace Contenir\Commerce\Discount;

/**
 * Why a voucher code cannot be used for an order.
 *
 * @api
 */
enum VoucherProblem: string
{
    /**
     * No voucher has the code.
     */
    case Unknown = 'unknown';

    /**
     * The voucher's start date has not come yet.
     */
    case NotStarted = 'not_started';

    /**
     * The voucher's end date has passed.
     */
    case Expired = 'expired';

    /**
     * The voucher has been used as many times as its limit allows.
     */
    case UsedUp = 'used_up';

    /**
     * The items cost less than the voucher's minimum spend.
     */
    case BelowMinimumSpend = 'below_minimum_spend';

    /**
     * A sentence for the buyer.
     */
    public function message(): string
    {
        return match ($this) {
            self::Unknown           => 'Sorry, that code is not valid.',
            self::NotStarted        => 'Sorry, that code cannot be used yet.',
            self::Expired           => 'Sorry, that code has expired.',
            self::UsedUp            => 'Sorry, that code has already been used.',
            self::BelowMinimumSpend => 'That code needs a larger order.',
        };
    }
}
