<?php

declare(strict_types=1);

namespace Contenir\Commerce\Cart;

use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Exception\ItemUnavailableException;
use Contenir\Commerce\Exception\OverflowException;
use Contenir\Commerce\Exception\PurchaseItemMismatchException;
use Contenir\Commerce\Exception\UnshippableException;
use Contenir\Commerce\Exception\VoucherRejectedException;
use Contenir\Commerce\Model\Entity\AbstractOrderEntity;
use Contenir\Commerce\Order\CheckoutService;
use Contenir\Commerce\Order\CustomerDetails;
use Contenir\Commerce\Order\DeliveryAddress;
use Contenir\Commerce\Order\PurchaseItem;
use Contenir\Db\Model\Exception\ExceptionInterface as DbModelException;
use Throwable;

use function array_map;
use function sprintf;

/**
 * Creates the pending order for a cart: one line per cart line, built from
 * the stored variant and item, through CheckoutService::createPendingOrder(),
 * which records the totals CartPricer shows for the cart.
 *
 * Every line must be bought: a cart with a line that can no longer be bought,
 * or whose variant is gone, is refused with ItemUnavailableException, so
 * the buyer is never charged for less than they saw.
 *
 * @api
 */
final readonly class CartCheckout
{
    public function __construct(
        private CartPricer $pricer,
        private CheckoutService $checkout,
    ) {}

    /**
     * @throws ItemUnavailableException When a line can no longer be bought, or its variant or item is gone.
     * @throws UnshippableException When an item cannot be shipped to the delivery address.
     * @throws VoucherRejectedException When the voucher code cannot be used for the cart.
     * @throws PurchaseItemMismatchException Never in practice: the lines are built from the stored rows.
     * @throws InvalidArgumentException When the cart is empty.
     * @throws OverflowException When the total exceeds the integer range of cents.
     * @throws DbModelException
     * @throws Throwable Database errors, after rolling back.
     */
    public function createPendingOrder(
        Cart $cart,
        CustomerDetails $customer,
        ?DeliveryAddress $deliveryAddress = null,
        ?string $voucherCode = null,
    ): AbstractOrderEntity {
        $priced = $this->pricer->price($cart);
        $gone   = [];
        foreach ($cart->lines() as $line) {
            if (0 !== $priced->cart->quantityOf($line->itemVariantId)) {
                continue;
            }

            $gone[] = sprintf('Item variant %d', $line->itemVariantId);
        }

        if ([] !== $gone) {
            throw ItemUnavailableException::forTitles($gone);
        }

        return $this->checkout->createPendingOrder(
            array_map(static fn(PricedLine $line): PurchaseItem => $line->toPurchaseItem(), $priced->lines),
            $customer,
            $deliveryAddress,
            $voucherCode,
        );
    }
}
