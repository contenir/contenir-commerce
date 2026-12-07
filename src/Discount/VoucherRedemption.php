<?php

declare(strict_types=1);

namespace Contenir\Commerce\Discount;

/**
 * What redeeming an order's voucher did, when its payment completed.
 *
 * @api
 */
enum VoucherRedemption: string
{
    /**
     * This call used up one use of the voucher for the order.
     */
    case Redeemed = 'redeemed';

    /**
     * The voucher had already been redeemed for the order, by another
     * completion of it; nothing more was used.
     */
    case AlreadyRedeemed = 'already_redeemed';

    /**
     * The voucher could not be used: its limit was reached by other paid
     * orders first, or it has been deleted. The order keeps its discount.
     */
    case Lost = 'lost';
}
