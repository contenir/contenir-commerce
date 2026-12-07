# Vouchers and discounts

A **voucher** is a code a buyer enters for a discount off the items, kept by staff in the CMS. One code applies per
order. The discount comes off the items only, never the shipping, and never takes the items below $0; the tax is worked
out on what is actually charged.

| Class | Does |
| --- | --- |
| `Model\Entity\VoucherEntity` | A voucher (`commerce_voucher`): code, discount, minimum spend, dates, use limit and uses |
| `Discount\VoucherRules` | What a voucher takes off and when it may be used; checked when built |
| `Discount\VoucherDiscountType` | `Amount` (cents off) or `Percentage` (hundredths of a percent off) |
| `Discount\VoucherProblem` | Why a code cannot be used, with a sentence for the buyer |
| `Model\Repository\VoucherRepository` | Finds a voucher by its code, and redeems it when a payment completes |
| `Exception\VoucherRejectedException` | A code that cannot be used for the order (`getProblem()`, `getVoucherCode()`) |

## The rules

| Column | Property | Rule |
| --- | --- | --- |
| `code` | `code` | Unique. Store it through `VoucherEntity::normaliseCode()` (trimmed, upper case): buyers may type it in any case |
| `discount_type` | `discountType` | `amount` or `percentage` |
| `discount_value` | `discountValue` | Cents for an amount; hundredths of a percent for a percentage (1,250 is 12.5%), at most 10,000 |
| `minimum_spend` | `minimumSpend` | Cents the items must cost before the discount; null for none |
| `starts_at`, `ends_at` | `startsAt`, `endsAt` | Usable from `starts_at` (inclusive) until `ends_at` (exclusive); null for open-ended. A CMS that asks for an end *date* stores the start of the next day |
| `usage_limit` | `usageLimit` | How many paid orders may use it: 1 for once, null for any number |
| `times_used` | `timesUsed` | Paid orders that used it. Changed only by `VoucherRepository::redeemFor()` |

`new VoucherRules($type, $value, $minimumSpend, $startsAt, $endsAt, $usageLimit)` throws `InvalidArgumentException`
for a value below 1, a percentage over 100%, a limit below 1 or an end that is not after the start, so a CMS can
validate its form by building the rules; `VoucherEntity::rules()` builds them from the stored columns.

`VoucherRules::discountOn($items)` is the amount off: a fixed amount, never more than the items, or the percentage
rounded half up to the nearest cent. `problemFor($items, $timesUsed, $now)` says why the voucher cannot be used, in
this order: `NotStarted`, `Expired`, `UsedUp`, `BelowMinimumSpend`; or null when it can. A code no voucher has is
`Unknown`.

## In the cart and the order

The discount comes off in `Order\OrderPricing`, the calculation a priced cart and the order created from it share,
so they always agree:

```php
$priced = $container->get(CartPricer::class)->price($cart, $address, $voucherCode);

$priced->totals->items;      // before the discount
$priced->totals->discount;   // Money off the items; $0 without a voucher
$priced->totals->shipping;   // never discounted
$priced->totals->total;      // items - discount + shipping
$priced->totals->tax;        // on the total
$priced->totals->voucher;    // the VoucherEntity applied, or null
$priced->voucherProblem;     // a VoucherProblem when the code could not be applied, or null
```

A code that cannot be used for the cart is not applied: the cart is priced without it and `voucherProblem` says why
(`$priced->voucherProblem->message()`), so the buyer sees it and can remove it. A cart whose lines change can fall below
a minimum spend this way.

`CartCheckout::createPendingOrder($cart, $customer, $address, $voucherCode)` and
`CheckoutService::createPendingOrder($items, $customer, $address, $voucherCode)` (and `OrderManager`) check the code
again and throw `VoucherRejectedException` when it cannot be used, writing nothing. The order records the discount
(`discount`, `getDiscount()`), the voucher (`voucherId`) and its code as typed into the CMS (`voucherCode`, kept when
the voucher changes or is deleted). Creating the order does **not** use the voucher up.

`beginCheckout()` sends the discount to the payment provider as `CheckoutRequest::$discount` (a
`Payment\CheckoutDiscount` labelled with the code), so the payment comes to the order's total. `StripeGateway` creates
a one-off amount-off coupon for the session (see [payments](payments.md)). `DirectChargeService::chargeOrder()`
charges the order's total, which already has the discount taken off.

## Used up when the payment completes

The voucher is used once, in the transaction that claims the order's stock and marks it paid, on both payment paths:
`CompletionService` for hosted checkout, and `DirectChargeService` once the provider approves the charge. A declined
or abandoned payment never wastes it, and a payment that loses the race for an item and is refunded returns it. Both
report a lost voucher as `CompletionResult::$voucherLost`. `VoucherRepository::redeemFor()` decides with conditional updates, so it is safe under concurrency on SQLite,
MySQL and PostgreSQL:

| Case | Result |
| --- | --- |
| The voucher has a use left | `times_used` goes up by one, and the order's `voucher_redeemed_at` records when |
| Two buyers' payments race for a once-only code | The first to complete uses it. The second **still completes**, with its discount: `CompletionResult::$voucherLost` is true and its `voucher_redeemed_at` stays null. Staff can refund the difference |
| The voucher was deleted before the payment completed | As a lost race |
| The same order completes twice at once (webhook and thank-you page) | The voucher is used once |

A paid order with a `voucher_code` and no `voucher_redeemed_at` did not use up its code: show it to staff. Refunding
or cancelling an order does not give the use back.

## Orders that come to $0

A voucher can take the items to $0; with free shipping the order's total is then $0. Payment providers do not take $0
payments, and `StripeGateway` fails such a checkout with `PaymentFailedException`. The package does not yet complete an
order without a payment: give such vouchers a minimum spend above their amount, or complete those orders yourself.

## Database

MySQL:

```sql
CREATE TABLE commerce_voucher (
  voucher_id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code varchar(64) NOT NULL,
  discount_type enum('amount', 'percentage') NOT NULL DEFAULT 'amount',
  discount_value int unsigned NOT NULL,
  minimum_spend int unsigned DEFAULT NULL,
  starts_at datetime DEFAULT NULL,
  ends_at datetime DEFAULT NULL,
  usage_limit int unsigned DEFAULT NULL,
  times_used int unsigned NOT NULL DEFAULT 0,
  created datetime DEFAULT CURRENT_TIMESTAMP,
  updated datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY code (code)
);

ALTER TABLE commerce_order
  ADD discount int unsigned NOT NULL DEFAULT 0 AFTER shipping_charge,
  ADD voucher_id int unsigned DEFAULT NULL AFTER discount,
  ADD voucher_code varchar(64) DEFAULT NULL AFTER voucher_id,
  ADD voucher_redeemed_at datetime DEFAULT NULL AFTER paid_at,
  ADD KEY voucher_id (voucher_id),
  ADD FOREIGN KEY (voucher_id) REFERENCES commerce_voucher (voucher_id) ON DELETE SET NULL ON UPDATE CASCADE;
```

Orders migrated from another system that were discounted keep their history in `discount` (cents) and `voucher_code`,
with `voucher_id` null and `voucher_redeemed_at` set to when they were paid. Vouchers carried over map onto the table
as: a fixed or percentage type; the amount in cents, or the percentage in hundredths; the minimum spend in cents; an
issue date as `starts_at` and an expiry as `ends_at`; single-use as a `usage_limit` of 1 and multi-use as null; and
the uses so far as `times_used`.
