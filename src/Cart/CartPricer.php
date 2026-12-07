<?php

declare(strict_types=1);

namespace Contenir\Commerce\Cart;

use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Exception\OverflowException;
use Contenir\Commerce\Exception\UnshippableException;
use Contenir\Commerce\Exception\VoucherRejectedException;
use Contenir\Commerce\Model\Repository\ItemRepository;
use Contenir\Commerce\Model\Repository\ItemVariantRepository;
use Contenir\Commerce\Model\Repository\VoucherRepository;
use Contenir\Commerce\Order\DeliveryAddress;
use Contenir\Commerce\Order\OrderPricing;
use Contenir\Db\Model\Exception\ExceptionInterface as DbModelException;

/**
 * Prices a cart without writing an order: each line from its variant and
 * item as stored now, and the totals (items, shipping for a delivery
 * address, total, tax) through the same OrderPricing that the order created
 * from the cart is recorded with.
 *
 * A line whose variant or item has been deleted is left out, and out of the
 * returned cart. A line that can no longer be bought (its item unlisted, or
 * its variant short of stock) is kept and marked, and left out of the totals.
 *
 * A voucher code is applied to the lines that can be bought. A code that
 * cannot be used for them is not applied, and the priced cart says why
 * (voucherProblem), so the buyer can see it and remove it.
 *
 * @api
 */
final readonly class CartPricer
{
    public function __construct(
        private ItemRepository $items,
        private ItemVariantRepository $variants,
        private OrderPricing $pricing,
        private VoucherRepository $vouchers,
    ) {}

    /**
     * @throws UnshippableException When an item cannot be shipped to the delivery address.
     * @throws OverflowException When a total exceeds the integer range of cents.
     * @throws InvalidArgumentException When a stored price, or a voucher's stored rules, are not valid.
     * @throws VoucherRejectedException Never in practice: a code that cannot be used is reported in voucherProblem.
     * @throws DbModelException
     */
    public function price(Cart $cart, ?DeliveryAddress $deliveryAddress = null, ?string $voucherCode = null): PricedCart
    {
        $kept      = $cart;
        $lines     = [];
        $available = [];
        foreach ($cart->lines() as $line) {
            $variant = $this->variants->findCurrent($line->itemVariantId);
            $item    = null === $variant ? null : $this->items->findCurrent($variant->itemId);
            if (null === $variant || null === $item) {
                $kept = $kept->without($line->itemVariantId);
                continue;
            }

            $priced = new PricedLine(
                $line->itemVariantId,
                $item,
                $variant,
                $line->quantity,
                $variant->getPrice()->multiply($line->quantity),
                $item->isListed() && $variant->hasStock($line->quantity),
            );
            $lines[] = $priced;
            if ($priced->available) {
                $available[] = $priced->toPurchaseItem();
            }
        }

        if (null === $voucherCode) {
            return new PricedCart($kept, $lines, $this->pricing->totalsFor($available, $deliveryAddress));
        }

        try {
            $totals = $this->pricing->totalsFor(
                $available,
                $deliveryAddress,
                $this->vouchers->getByCode($voucherCode),
            );
        } catch (VoucherRejectedException $e) {
            return new PricedCart(
                $kept,
                $lines,
                $this->pricing->totalsFor($available, $deliveryAddress),
                $e->getProblem(),
            );
        }

        return new PricedCart($kept, $lines, $totals);
    }
}
