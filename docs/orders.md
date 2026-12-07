# Orders and the lifecycle

Three services in `Contenir\Commerce\Order` run the steps of an order:

| Service | Steps | Used by |
| --- | --- | --- |
| `CheckoutService` | `createPendingOrder()`, `beginCheckout()`, `purchaseItemsFor()` | The cart (through `Cart\CartCheckout`, see [the cart](cart.md)) |
| `CompletionService` | `completeFromCheckoutSession()`, `expireCheckout()` | The Stripe webhook and the thank-you page |
| `DirectChargeService` | `chargeOrder()` | The checkout page, when the site takes the card itself ([charging a card directly](#charging-a-card-directly)) |
| `FulfilmentService` | `markProcessing()`, `markDispatched()`, `markDelivered()`, `markAwaitingPickup()`, `markCollected()`, `refundOrder()`, `cancelOrder()` | Staff, in the CMS |

`OrderManager` offers the RC1 steps in one place and delegates each to its service; it is what RC1 sites call, and
keeps working unchanged. The shipping steps (`markProcessing()`, `markDispatched()`, `markDelivered()`) are on
`FulfilmentService` only. Inject a single service where a class needs only its part (see
[configuration](configuration.md#injecting-one-order-service)). They write through the contenir-db-model
`EntityManager` and read the time from the PSR-20 `ClockInterface`.

## Statuses

| From | May move to |
| --- | --- |
| `pending` | `paid`, `cancelled` |
| `paid` | `processing`, `dispatched`, `awaiting_pickup`, `refunded`, `cancelled` |
| `processing` | `dispatched`, `refunded`, `cancelled` |
| `dispatched` | `delivered`, `refunded` |
| `delivered` | `refunded` |
| `awaiting_pickup` | `collected`, `refunded`, `cancelled` |
| `collected` | `refunded` |
| `refunded`, `cancelled` | nothing (final) |

A paid order is either shipped or picked up. A shop that ships moves it to `dispatched`, through `processing` (being
prepared) when it wants to show that step, and on to `delivered` when it knows the parcel arrived; both are
optional. A shop with pickup moves it to `awaiting_pickup`, then `collected`. A dispatched or delivered order can
be refunded but not cancelled. Cancelling a `paid` or `processing` order refunds it (below).

`OrderStatus::canTransitionTo()`, `allowedTransitions()` and `isFinal()` describe the lifecycle;
`transitionTo()` returns the next status or throws `InvalidTransitionException`. The services change a status
only through `transitionTo()`, so no method can skip a step.

## Steps

| Method | Does | Throws |
| --- | --- | --- |
| `createPendingOrder(list<PurchaseItem>, CustomerDetails, ?DeliveryAddress, ?string $voucherCode)` | Checks every item is listed with its quantity in stock and matches its stored variant, checks the voucher code, prices shipping when there is a delivery address, then writes the order (reference `<prefix>-<year>-<id, 4 digits>`, delivery address, discount and voucher, shipping charge, total, tax) and one line per item, in one transaction | `InvalidArgumentException` (no items, a variant twice), `ItemUnavailableException`, `PurchaseItemMismatchException`, `UnshippableException`, `VoucherRejectedException` |
| `beginCheckout(order, successUrl, cancelUrl)` | Re-checks availability, creates the checkout session (with the shipping charge of a shipped order as its shipping line), stores its id | `InvalidTransitionException` (not pending, or checkout already begun), `ItemUnavailableException`, `PaymentFailedException` |
| `completeFromCheckoutSession(sessionId)` | Settles the order from its session (below) | `OrderNotFoundException`, `PaymentFailedException` |
| `chargeOrder(order, card, attempt, ?metadata)` | Charges the order's total to a card through the direct-charge gateway and marks the order paid (below) | `PaymentDeclinedException`, `PaymentFailedException`, `ItemUnavailableException`, `InvalidTransitionException` (cancelled, or hosted checkout begun) |
| `expireCheckout(sessionId)` | Deletes the order and its lines if it is still pending; returns the deleted order, or null. Stripe is not called: the session has already expired | |
| `markProcessing(order)` | `paid` → `processing` | `InvalidTransitionException` |
| `markDispatched(order, ?carrier, ?trackingNumber)` | `paid` or `processing` → `dispatched`, sets `dispatchedAt`, and `carrier` and `trackingNumber` (trimmed; blank ones are stored as null) | `InvalidTransitionException` |
| `markDelivered(order)` | `dispatched` → `delivered`, sets `deliveredAt` | `InvalidTransitionException` |
| `markAwaitingPickup(order)` | `paid` → `awaiting_pickup` | `InvalidTransitionException` |
| `markCollected(order)` | `awaiting_pickup` → `collected`, sets `collectedAt` | `InvalidTransitionException` |
| `refundOrder(order, ?Money)` | Refunds through the gateway (null: whatever is left) and adds it to `refundedAmount`; moves to `refunded` once the refunds add up to the total (below); stock is not returned | `PaymentFailedException` (no payment, provider refused), `InvalidTransitionException`, `InvalidArgumentException` (more than is left) |
| `cancelOrder(order)` | Expires the checkout session of a pending order, or refunds what is left of a paid or processing one (below), then moves to `cancelled` and sets `cancelledAt` | `InvalidTransitionException`, `PaymentFailedException` |
| `purchaseItemsFor(order)` | The order's lines as `PurchaseItem`s, in the order they were added | |

### Refunds

An order that is `paid`, `processing`, `dispatched`, `delivered`, `awaiting_pickup` or `collected` can be refunded
in parts. Each refund adds to the order's
`refundedAmount` (`getRefundedAmount()`, in cents like `total`), and the order keeps its status until its refunds add
up to its total; the refund that completes it moves the order to `refunded` and sets `refundedAt`. A null amount
refunds whatever is left. An amount larger than what is left throws `InvalidArgumentException` before the gateway is
called, and a `refunded` order cannot be refunded again (`InvalidTransitionException`).

Each refund carries an idempotency key made of the payment intent, the amount refunded before it and its own amount,
so retrying a refund whose order failed to save refunds once. Submitting the same refund again after it was saved is
a second refund, limited to what is left.

Each checkout attempt needs its own pending order. `beginCheckout()` refuses an order whose checkout has already
begun, so that a payment through an older session can always be matched to its order.

## Prices are checked, not trusted

A `PurchaseItem` is a quantity of one variant: `new PurchaseItem($variantId, $title, $unitPrice, $quantity,
$variantLabel, $description)`, with a quantity of at least 1. The description is shown under the title at checkout
(an artist's name, say). `createPendingOrder()` reads each variant and its item as stored and compares the
`PurchaseItem`:

- its **unit price** must equal the variant's `price`;
- its **title** must equal the item's (`AbstractItemEntity::getTitle()`), unless that is null;
- its **variant label** must equal the variant's `label`, unless that is null.

A difference throws `PurchaseItemMismatchException` (an `UnexpectedValueException`), whose message names the
variant and both values, and `getItemVariantId()` the variant; nothing is written. Availability is checked first, so
a cart with a sold-out, unlisted or deleted item reports `ItemUnavailableException`, listing every unavailable title.
Build items from the variant and item rows on the server, and rebuild a cart that holds prices across a price
change. A variant may appear in an order once, with its quantity.

Each line records the item and variant ids and snapshots of the title, label, description, unit price and quantity,
so the order stays accurate after the item changes or is deleted (the ids become null). The order total is the sum of
unit price times quantity, less a voucher's discount (see [vouchers](vouchers.md)), plus the shipping charge of a
shipped order, worked out by `Order\OrderPricing`, which
also prices a cart (`Cart\CartPricer`), so an order records the figures its cart showed. The tax rate (`taxRate`)
and the tax it gives (`gstAmount`) come from the tax rule for the delivery address (see
[money and tax](money.md#the-tax-rate-of-an-order)): by default 10% GST, or none for delivery outside Australia. The
reference prefix comes from [configuration](configuration.md); the default is `ORD`.

## Shipped orders

With a `DeliveryAddress`, `createPendingOrder()` asks the configured `ShippingRateInterface` for the shipping options
for the items and the address, after the items are checked, and records the first option's charge as the order's
`shippingCharge`. The charge is included in the total and in the tax. A cart that cannot be shipped there throws
`UnshippableException` (naming the items) and writes nothing. Without an address the order is not shipped: no
delivery columns and no charge. See [shipping](shipping.md).

## Billing address and newsletter opt-in

The buyer's `CustomerDetails` may carry a `BillingAddress`, for a buyer who pays from an address other than the one
the order is sent to, and a newsletter opt-in. `createPendingOrder()` records both on the order: the address in the
`billing_*` columns and the opt-in in `newsletter_opt_in`. Neither changes the price, and the package sends no
newsletter: a site reads `newsletterOptIn` from the paid order to add the buyer to its list.

```php
use Contenir\Commerce\Order\BillingAddress;
use Contenir\Commerce\Order\CustomerDetails;

$customer = new CustomerDetails(
    'Avery Buyer',
    'avery@example.test',
    billingAddress: new BillingAddress('Accounts', '2 Example Road', 'Level 3', 'Carlton', 'VIC', '3053', 'AU'),
    newsletterOptIn: true,
);

$order->getBillingAddress(); // the BillingAddress, or null when the buyer gave none
$order->newsletterOptIn;     // bool
```

A `BillingAddress` is checked as a `DeliveryAddress` is: a name, a first line and a suburb are required, the country is
two letters and stored in upper case, and an empty second line, state or postcode is stored as null.
`getBillingAddress()` returns null while `billingCountry` is null; `setBillingAddress()` copies an address into the
columns, for staff correcting one.

| Property | Column | Type |
| --- | --- | --- |
| `billingName` | `billing_name` | `?string` |
| `billingAddress1`, `billingAddress2` | `billing_address_1`, `billing_address_2` | `?string` |
| `billingSuburb`, `billingState`, `billingPostcode` | `billing_suburb`, `billing_state`, `billing_postcode` | `?string` |
| `billingCountry` | `billing_country` | `?string`, two letters; null when the buyer gave no billing address |
| `newsletterOptIn` | `newsletter_opt_in` | `bool`, false by default |

## Completing a checkout

`completeFromCheckoutSession()` is safe to call from both the webhook and the thank-you page, any number of times,
including at the same time:

| Order status | Session | Result |
| --- | --- | --- |
| `pending` | not paid (open, or complete with funds still to come) | `NotPaid`; nothing changes |
| `pending` | paid, every item claimed | `Completed`: the order is `paid`, its units taken from stock and its voucher used, in one transaction (a voucher used up by other orders first leaves the payment completed: `voucherLost`; see [vouchers](vouchers.md)) |
| `pending` | paid, the last units of an item sold to someone else first | `RefundedRace`: refunded in full, order `refunded` with `refundedAmount` set to the total; `unavailableTitles` lists the lost items |
| `cancelled` | paid (the order was cancelled while the buyer paid) | `RefundedCancelled`: refunded in full, order stays `cancelled` with `refundedAmount` set to the total |
| `cancelled` | not paid | `NotPaid` |
| anything else | not consulted | `AlreadyCompleted` |

There are no holds: the first completed payment wins. Refunds issued here carry an idempotency key derived from the
payment intent, so a retry after a failure part-way through refunds at most once.

### The atomic claim

Each line's quantity is claimed from its variant's stock with one conditional update, inside the completion
transaction:

```sql
UPDATE item_variant SET stock = stock - ?, updated = ? WHERE item_variant_id = ? AND stock >= ?
```

The affected-row count says whether this payment got the units (`ItemVariantRepository::claim()`). Two payments for
the last unit completing at the same instant cannot both get it: the database applies the two updates one after the
other, and the second matches no row. An edition with units left serves both. This needs no `SELECT ... FOR UPDATE`,
does not depend on the isolation level, and behaves the same on SQLite, MySQL and PostgreSQL. Variants whose stock is
not tracked are not claimed; a variant deleted since checkout cannot be.

Before it claims anything, the completion moves the order itself from `pending` with one conditional update, the
first write of its transaction (`OrderRepository::markPaid()`):

```sql
UPDATE commerce_order SET status = 'paid' WHERE order_id = ? AND status = 'pending'
```

Of two completions of the same order at once (the webhook and the thank-you page together), the database lets one
through and holds the other until it commits; the second then matches no row, writes nothing, and settles the order as
it now stands: `AlreadyCompleted`, with its stock taken, its voucher used and `OrderStatusChanged` dispatched once,
whether or not its variants' stock is tracked. An order cancelled while its payment completed is refunded and stays
`cancelled` (`RefundedCancelled`).

A cancelled order's late payment is refunded the same way: before calling the gateway, the completion records the
refund with one conditional update, the first write of the transaction the refund runs in
(`OrderRepository::markCancelledRefunded()`):

```sql
UPDATE commerce_order SET refunded_at = ? WHERE order_id = ? AND status = 'cancelled' AND refunded_at IS NULL
```

Of two completions of the same cancelled order at once, the second matches no row and reports `RefundedCancelled`
without refunding, so `RefundRecorded` is dispatched once. A refund that fails rolls the update back, so a retry
refunds.

If any line of the order cannot be claimed, the transaction is rolled back, returning the units already claimed for
it and the order to `pending`, and the payment takes the race-refund path, which moves the order from `pending` the
same way before refunding: if another completion of the same order settled it in the meantime, the claim was lost to
the order itself, and the outcome is `AlreadyCompleted` with nothing refunded.

After a successful completion, variants the `EntityManager` already holds are re-read, so they show their new stock.

## Charging a card directly

`DirectChargeService::chargeOrder()` pays a pending order with a card the buyer typed on the site's own page, through
the site's `DirectChargeGatewayInterface` (see [payments](payments.md#charging-a-card-directly)). It is the hosted
checkout's `beginCheckout()` and `completeFromCheckoutSession()` in one step, in one transaction:

1. The order is claimed for this attempt with one conditional update (`direct_charge_id` set to the attempt's key
   while the order is `pending` and unclaimed). The database holds the row until the transaction ends, so of two
   requests paying for one order at once, the second waits and then finds it paid.
2. The items are checked as `beginCheckout()` checks them, and their units claimed from stock as completion claims
   them. A sold, unlisted or deleted item throws `ItemUnavailableException` **before the card is charged**.
3. The card is charged for the order's total, in the configured currency, with the order reference.
4. The order is marked `paid`, with `directChargeId` set to the provider's charge id and `paidAt`.

| Situation | Result |
| --- | --- |
| Charged | `CompletionResult` with `Completed`; `OrderStatusChanged` (`pending` → `paid`) after the commit |
| Already paid (a resubmitted form, two tabs) | `AlreadyCompleted`; the card is not charged, nothing is dispatched |
| Declined | `PaymentDeclinedException` (`getDeclineCode()`, a message fit to show the buyer); everything is rolled back and the order stays `pending`, payable with another card |
| Provider failure or no answer | `PaymentFailedException`; rolled back, the order stays `pending`. The charge may have been made: check the provider before the buyer pays again |
| An item sold or unlisted meanwhile | `ItemUnavailableException`, listing the titles; nothing is charged |
| Cancelled order, or one whose hosted checkout has begun | `InvalidTransitionException`; nothing is charged |
| Pending, but still claimed by an attempt that never finished (only possible on a database without transactions) | `PaymentFailedException`; nothing is charged. Check the provider, then clear `direct_charge_id` or cancel the order |
| The order cannot be saved after the provider approved the charge | The database error; rolled back, so the buyer is charged but the order stays `pending` without the charge id. Find the charge at the provider by the order reference |

`$attempt` identifies one attempt to pay: generate one per card form shown and send it with the form, so that a
resubmitted form keeps its key. The idempotency key is `contenir-commerce-charge-<order ref>-<attempt>`. A new
attempt (another card after a decline) needs a new value.

Nothing of the card is stored: the order records only the provider's charge id, and `Payment\CardDetails` refuses to
be serialised and dumps and encodes to JSON with its last four digits only (see
[payments](payments.md#card-details)).

Refunds and cancelling work as for any paid order; an order with a `directChargeId` is refunded through the
direct-charge gateway, with the same idempotency keys.

## Cancelling

`cancelOrder()` checks the transition first: `pending`, `paid`, `processing` and `awaiting_pickup` orders can be
cancelled.

A `paid` or `processing` order is refunded what is left of its total through the gateway (null amount, with the same
idempotency key `refundOrder()` would use), and is cancelled with `refundedAmount` at the total and `refundedAt` and
`cancelledAt` set. If the gateway refuses the refund, or the order has no payment, `PaymentFailedException` is
thrown and the order stays as it was. An `awaiting_pickup` order is cancelled without a refund, as before; refund it
first with `refundOrder()` when the buyer should get their money back.

For a `pending` order whose checkout has begun, `cancelOrder()` asks the gateway to expire the checkout session, so
the buyer can no longer pay through it:

| Session at Stripe | Result |
| --- | --- |
| open | Expired; the order is cancelled |
| already expired | The order is cancelled |
| complete, paid or with funds still to come | The order is cancelled; when the session completes (webhook, thank-you page), the payment is refunded in full: `RefundedCancelled` |
| Stripe cannot be reached | `PaymentFailedException`; the order stays `pending`, so cancelling can be retried |

## Expired checkouts

`expireCheckout()`, for the `checkout.session.expired` webhook, deletes the pending order and its lines in one
transaction and returns the deleted order. A pending order was never paid and holds no stock, so nothing else changes:
Stripe is not called and no event is dispatched. An order that is no longer pending, or a session with no order,
returns null and is left alone.

## Events

### Status changes

After an order moves to another status and is saved, the service that moved it dispatches
`Order\Event\OrderStatusChanged` through the PSR-14 `EventDispatcherInterface`:

| Property | Holds |
| --- | --- |
| `order` | The `AbstractOrderEntity`, as saved |
| `from` | The `OrderStatus` it had |
| `to` | The `OrderStatus` it has now |
| `at` | When it moved (a `DateTimeImmutable` from the clock, the time written to `updated`) |

| Step | Event |
| --- | --- |
| `chargeOrder()`, `Completed` | `pending` → `paid`, once |
| `completeFromCheckoutSession()`, `Completed` | `pending` → `paid`, once: retries and revisits report `AlreadyCompleted` and dispatch nothing |
| `completeFromCheckoutSession()`, `RefundedRace` | `pending` → `refunded`, one event (the order never stays `paid`) |
| `markProcessing()`, `markDispatched()`, `markDelivered()`, `markAwaitingPickup()`, `markCollected()`, `cancelOrder()` | From the old status to the new one |
| `refundOrder()` | Only the refund that moves the order to `refunded`; a partial refund keeps the status and dispatches no status change (it dispatches `RefundRecorded`, below) |
| `completeFromCheckoutSession()`, any other outcome; `expireCheckout()` | No status change |

### Refunds recorded

After a refund, in part or in full, has been added to an order's `refundedAmount` and saved, the service that made it
dispatches `Order\Event\RefundRecorded`:

| Property | Holds |
| --- | --- |
| `order` | The `AbstractOrderEntity`, as saved |
| `amount` | The `Money` this refund added to `refundedAmount` (not the running total, which is `order->getRefundedAmount()`) |
| `full` | `true` when the order's refunds now add up to its total, also for the refund that settles what earlier ones left; `false` for a partial refund |
| `at` | When it was recorded (a `DateTimeImmutable` from the clock, the time written to `updated`) |

| Step | Event |
| --- | --- |
| `refundOrder()` | Every refund |
| `cancelOrder()` on a `paid` or `processing` order | What was left of the total, `full` |
| `completeFromCheckoutSession()`, `RefundedRace` | The total, `full` |
| `completeFromCheckoutSession()`, the call that refunds a payment on a `cancelled` order (`RefundedCancelled`) | What was left of the total, `full`; later calls dispatch nothing |
| `cancelOrder()` on a `pending` or `awaiting_pickup` order; `expireCheckout()` | Nothing |

When a refund also moves the order (a closing `refundOrder()`, a cancel that refunds, a lost race),
`OrderStatusChanged` is dispatched first and `RefundRecorded` after it. Send refund emails from `RefundRecorded` only,
or the buyer gets two. A payment on a cancelled order changes no status, so it dispatches `RefundRecorded` alone. If
the webhook and the thank-you page settle such an order at the same instant, the provider refunds once but each may
dispatch the event.

### Listening

Listen to send the buyer's emails or record the order's timeline. The order is already saved when an event is
dispatched, so a listener that throws does not undo the move or the refund; the exception reaches the caller, and any
event that would have followed is not dispatched. Retrying a step that moved the order dispatches nothing more, but
submitting a partial refund again is a second refund. Catch and log failures in the listener (an email that cannot be
sent, say). Without an `EventDispatcherInterface` service in the container, the services use
`Event\NullEventDispatcher`, which calls no listener (see [configuration](configuration.md#events)).

## Results

`CompletionResult` carries the `order` (an `AbstractOrderEntity`), the `outcome`, for `RefundedRace`,
`unavailableTitles`, and for `Completed`, `voucherLost`: whether the order's voucher had been used up by other paid
orders (or deleted) before its payment completed.
