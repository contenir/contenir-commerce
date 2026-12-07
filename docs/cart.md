# The cart

A **cart** is what a buyer means to order: a quantity of each item variant. It holds nothing else. Prices, titles and
availability are read from the stored variants and items whenever the cart is priced, so a price changed in the CMS
shows at once and a price never comes from the buyer.

| Class | Does |
| --- | --- |
| `Cart\Cart` | The lines, as variant ids and quantities; immutable |
| `Cart\CartEditor` | Adds to and updates lines, each checked against the stored variant |
| `Cart\CartPricer` | Prices a cart without writing an order: its lines, items, a voucher's discount, shipping for an address, tax and total |
| `Cart\CartCheckout` | Creates the pending order for a cart, which records the figures the pricer shows |

The package keeps no cart anywhere: a web layer (such as contenir-commerce-mezzio's session cart) stores the lines
and rebuilds the `Cart` from them.

## Lines

```php
use Contenir\Commerce\Cart\Cart;

$cart = Cart::empty()->add(31, 2)->add(40, 1);   // two of variant 31, one of variant 40
$cart = $cart->add(31, 1);                       // three of variant 31, still the first line
$cart = $cart->withQuantity(40, 4);              // sets a quantity; 0 removes the line
$cart = $cart->without(31);                      // removes a line

$cart->lines();          // list<CartLine>, each with itemVariantId and quantity, in the order first added
$cart->quantityOf(40);   // 4; 0 when the cart has no such line
$cart->count();          // units across every line
$cart->isEmpty();
```

Every change returns a new cart. A variant id or an added quantity below 1, or a negative quantity, throws
`InvalidArgumentException`. A cart has one line per variant, so its order never repeats a variant.

`Cart` itself does not check the variants: it is what a session or a cookie stores. Make the buyer's changes through
`CartEditor`.

## Changing a cart

```php
use Contenir\Commerce\Cart\CartEditor;
use Contenir\Commerce\Exception\CartLineRejectedException;

$editor = $container->get(CartEditor::class);

try {
    $cart = $editor->add($cart, $variantId, 2);       // adds to the line
    $cart = $editor->update($cart, $variantId, 5);    // sets the line; 0 removes it
} catch (CartLineRejectedException $e) {
    $e->getProblem();         // CartLineProblem::Unavailable, NotEnoughStock or TooMany
    $e->getProblem()->message(); // "Sorry, there are not that many left."
    $e->getItemVariantId();
}
```

The line's new quantity is checked against the variant and its item as stored now (re-read even when the
`EntityManager` already holds them):

| Problem | When |
| --- | --- |
| `CartLineProblem::TooMany` | The quantity is more than a line may hold: `contenir_commerce.cart_max_quantity`, 99 by default |
| `CartLineProblem::Unavailable` | The variant or its item has been deleted, or the item is not listed |
| `CartLineProblem::NotEnoughStock` | The variant tracks its stock and has fewer units than the quantity |

A refused change leaves the cart as it was. Removing a line is never refused: use `Cart::without()`.

## Pricing a cart

```php
use Contenir\Commerce\Cart\CartPricer;

$priced = $container->get(CartPricer::class)->price($cart);              // not shipped
$priced = $container->get(CartPricer::class)->price($cart, $address);    // shipped to a DeliveryAddress

foreach ($priced->lines as $line) {
    $line->getTitle();        // the item's title (getTitle()), as orders check it
    $line->getLabel();        // the variant's label, or null
    $line->getUnitPrice();    // Money
    $line->quantity;
    $line->total;             // Money: unit price times quantity
    $line->available;         // false once the item is unlisted or the variant is short of stock
}

$priced->totals->items;       // Money: the lines that can be bought
$priced->totals->shipping;    // Money: the shipping rate's first option for the address; $0 without one
$priced->totals->discount;    // Money: a voucher's discount off the items; $0 without one
$priced->totals->total;       // items less the discount, plus shipping
$priced->totals->tax;         // the tax the total includes, at the tax rule's rate for the address
$priced->totals->taxRate;     // that rate (TaxRate): the configured one without an address, none for an export
$priced->hasUnavailable();
$priced->cart;                // the cart without lines whose variant or item is gone
```

The totals cover the lines that can be bought; a line that cannot is kept, marked `available: false`, so the buyer
can see it and remove it. A line whose variant or item has been deleted is left out of the lines and out of
`$priced->cart`, which is the same instance as the cart priced when nothing is gone: store it back when it is not.
With an address the items are priced by the configured `ShippingRateInterface` (see [shipping](shipping.md)), and a
cart that cannot be shipped there throws `UnshippableException`. `$priced->purchaseItems()` gives the lines that
can be bought as `PurchaseItem`s, built from the stored rows.

The totals come from `Order\OrderPricing`, the calculation `CheckoutService::createPendingOrder()` records an order
with, so a priced cart and the order created from it always agree: items, then shipping, then tax on the whole at the
rate the tax rule (`Tax\TaxRuleInterface`) chooses for the address. Without an address the cart shows the configured
rate, since the country is not known yet; see [money and tax](money.md#the-tax-rate-of-an-order).

### Discounts

`price($cart, $address, $voucherCode)` applies a voucher to the lines that can be bought: `$priced->totals->discount`
comes off the items before the shipping and the tax, and `$priced->totals->voucher` is the voucher. A code that
cannot be used is not applied, and `$priced->voucherProblem` says why. See [vouchers](vouchers.md).

## Ordering a cart

```php
use Contenir\Commerce\Cart\CartCheckout;

$order = $container->get(CartCheckout::class)->createPendingOrder($cart, $customer, $address, $voucherCode);
```

`CartCheckout` builds one `PurchaseItem` per line from the stored rows and passes them to
`CheckoutService::createPendingOrder()`, which checks them again and writes the order: the same total, shipping
charge, tax rate, tax (`gstAmount`) and discount as `CartPricer` shows for the cart, address and voucher code (each
optional). A code that cannot be used throws `VoucherRejectedException`. Every line must be bought: a line that can
no longer be bought, or whose variant or item is gone ("Item variant 31"), throws `ItemUnavailableException`, and an
empty cart throws `InvalidArgumentException`. Nothing is written then. Continue with `beginCheckout()` as for any
pending order (see [orders](orders.md)).
