<?php

declare(strict_types=1);

namespace Contenir\Commerce\Discount;

/**
 * How a voucher takes its discount off the items: a fixed amount, or a
 * percentage of them.
 *
 * @api
 */
enum VoucherDiscountType: string
{
    /**
     * A fixed amount, in cents, off the items; never more than the items cost.
     */
    case Amount = 'amount';

    /**
     * A percentage of the items, in hundredths of a percent (1,250 is 12.5%).
     */
    case Percentage = 'percentage';

    public function label(): string
    {
        return match ($this) {
            self::Amount     => 'Amount',
            self::Percentage => 'Percentage',
        };
    }
}
