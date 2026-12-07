# Payments and Stripe

Payments go through `Contenir\Commerce\Payment\PaymentGatewayInterface`:

```php
interface PaymentGatewayInterface
{
    public function createCheckoutSession(CheckoutRequest $request): CheckoutSession;
    public function expireCheckoutSession(string $sessionId): CheckoutSession;
    public function refund(string $paymentIntentId, ?Money $amount = null, ?string $idempotencyKey = null): RefundResult;
    public function retrieveCheckoutSession(string $sessionId): CheckoutSession;
}
```

Every method throws `Exception\PaymentFailedException` when the provider cannot complete it. Implement the
interface for another provider, or for a test double. A gateway must charge the line items less
`CheckoutRequest::$discount`, plus `CheckoutRequest::$shipping`, or the payment will not match the order's total. `expireCheckoutSession()` was added in 2.0.0-RC2: custom
implementations must add it.

### Expiring a session

`expireCheckoutSession()` expires an open session so it can no longer be paid, and returns it (status `expired`). A
session that is already complete or expired cannot be expired; it is returned as it is, **without an error**, and the
caller reads its status: `isComplete()`, `isPaid()`, `isOpen()`. Any other failure throws `PaymentFailedException`.
`FulfilmentService::cancelOrder()` calls it for pending orders; see [orders](orders.md#cancelling).

## StripeGateway

`StripeGateway` uses Stripe hosted Checkout in the configured currency (`contenir_commerce.currency`, AUD by
default), with stripe-php 22 (API version `2026-09-30.endive`).

- Each `CheckoutLineItem` becomes a `price_data` line: `currency` (the ISO code in lower case, `aud` by default),
  `unit_amount` in cents, the quantity, the name, and the description. `CheckoutService` names a labelled variant
  "Title — Label" and passes the purchase item's description.
- The session expires `expiresAfterMinutes` after the injected clock's now. `CheckoutRequest` accepts 30 to 1,440
  minutes, Stripe's range; the default is 30.
- `customer_email` and `metadata` are sent when given. `CheckoutService` sends `order_ref` and `order_id`.
- `CheckoutRequest::$shipping` (a `Shipping\ShippingOption`), when given, becomes the session's one shipping option:
  `shipping_options[0].shipping_rate_data` with `type` `fixed_amount`, the option's label as `display_name`, and
  `fixed_amount` (`amount` in cents, `currency`). `CheckoutService` sends it for every shipped order, a $0 charge
  included, so the session's total is the order's.
- `CheckoutRequest::$discount` (a `Payment\CheckoutDiscount`: a label and an amount), when given, is what the order
  takes off its line items, never the shipping. The gateway first creates a one-off coupon (`coupons.create` with
  `amount_off`, `currency`, `duration` `once`, `max_redemptions` 1, and the label as `name` when it is 40 characters
  or fewer), then sends it as the session's `discounts[0].coupon`. Stripe takes a coupon off the line items only, so
  the session comes to the order's total. `CheckoutService` sends it for every order with a discount, labelled with
  its voucher code. A coupon Stripe refuses fails the checkout before a session is created.
- Every stripe-php exception (API, network, authentication, rate limit, invalid argument) is rethrown as
  `PaymentFailedException`, with the Stripe exception as its previous.
- A refund with an idempotency key sends it as Stripe's `Idempotency-Key` header, so repeating it refunds once.
- `expireCheckoutSession()` calls `checkout.sessions.expire`. When Stripe refuses with an invalid request error (it
  only expires open sessions), the gateway retrieves the session: complete or expired, it is returned; still open,
  the refusal had another cause and `PaymentFailedException` is thrown.

## Paid, not just complete

A Checkout session is `complete` when the buyer finishes the form. With delayed payment methods (BECS Direct Debit,
for example) the funds arrive later: the session is complete but its `payment_status` is still `unpaid`.

`CheckoutSession::isComplete()` reports the first, `isPaid()` both. Completion fulfils only on `isPaid()`, and
reports `NotPaid` until then. Handle these webhook events:

| Event | Call |
| --- | --- |
| `checkout.session.completed` | `completeFromCheckoutSession($session->id)` |
| `checkout.session.async_payment_succeeded` | `completeFromCheckoutSession($session->id)` |
| `checkout.session.async_payment_failed` | `expireCheckout($session->id)` |
| `checkout.session.expired` | `expireCheckout($session->id)` |

Both `expireCheckout()` events delete the order if it is still pending: it was never paid (see
[orders](orders.md#expired-checkouts)). Verify the webhook signature first (`Stripe\Webhook::constructEvent()`); the
package does not receive webhooks itself.

## Without a secret key

`Payment\Factory\StripeGatewayFactory` returns `UnconfiguredGateway` when `stripe.secret_key` is absent, null or
empty. The container and everything depending on the gateway still build; each gateway method (expiring a session
included) throws
`PaymentFailedException` ("Stripe is not configured"), the same exception a Stripe outage produces, so sites need one
error path.

## Charging a card directly

Some providers take the card on the site's own page and charge it in one request (a bank's card
API, for example), rather than sending the buyer to a hosted page. That path goes through
`Contenir\Commerce\Payment\DirectChargeGatewayInterface`, beside `PaymentGatewayInterface`:

```php
interface DirectChargeGatewayInterface
{
    public function charge(#[SensitiveParameter] DirectChargeRequest $request): DirectCharge;
    public function refund(string $chargeId, ?Money $amount = null, ?string $idempotencyKey = null): RefundResult;
}
```

The package ships no implementation: a site registers its own under `DirectChargeGatewayInterface` in its container.
Without one, `DirectChargeService` and refunds of directly charged orders throw `PaymentFailedException` ("No
direct-charge gateway is configured"), as `UnconfiguredGateway` does for Stripe. A site can use both paths, and
changing from one to the other changes only the gateway and the checkout's card step.

- `charge()` receives a `DirectChargeRequest`: the `amount` (the order's total), `currency` (the configured code),
  `reference` (the order reference), `card`, `idempotencyKey`, `customerEmail` and `metadata` (`order_ref`,
  `order_id` and whatever the caller adds, a buyer's IP address, say). It returns a `DirectCharge` with the provider's
  charge id.
- A **decline** throws `Exception\PaymentDeclinedException::withReason($code, $reason)`: nothing was charged. Any other
  failure throws `PaymentFailedException`, including a timeout whose outcome is unknown. Pass the idempotency key to
  the provider when it supports one, so a retried attempt charges once.
- `refund()` refunds a charge (null: all of it). A provider whose refunds staff make in its own portal may record the
  refund and return a `RefundResult` without calling the provider; the order's `refundedAmount` and status still
  follow the refund.

Use it through `Order\DirectChargeService::chargeOrder()` (see [orders](orders.md#charging-a-card-directly)):

```php
use Contenir\Commerce\Exception\PaymentDeclinedException;
use Contenir\Commerce\Payment\CardDetails;

try {
    $result = $directCharges->chargeOrder(
        $order,
        new CardDetails($holderName, $number, $expiryMonth, $expiryYear, $cvn),
        $attempt, // the token sent with this card form
    );
    // $result->outcome: Completed, or AlreadyCompleted for a form submitted twice
} catch (PaymentDeclinedException $e) {
    // Show $e->getMessage(); the order can be paid with another card.
}
```

### Card details

`Payment\CardDetails` carries the cardholder name, number (spaces and hyphens ignored, 12 to 19 digits), expiry
month and four-digit year, and verification number (3 or 4 digits) from the form to the gateway, and nowhere else:

- an invalid field throws `InvalidArgumentException` naming the field, never its value;
- `serialize()` throws `Exception\SensitiveDataException`, so it cannot reach a session or a cache;
- `json_encode()`, `print_r()` and `var_dump()` show only `lastFour`;
- every parameter that carries it (`CardDetails`, `DirectChargeRequest`, `chargeOrder()`,
  `DirectChargeGatewayInterface::charge()`) is `#[SensitiveParameter]`, so stack traces show it redacted.

The order stores only the provider's charge id (`directChargeId`). A gateway must keep to the same rule: never log,
store or put into an exception message the number, expiry, verification number or name. Card data on the site's page
puts the site in the scope of PCI DSS; serve the page over HTTPS and keep the card out of request logs.

## Testing

The package's own tests never reach the network. `StripeGateway` is tested against stripe-php's real request and
response handling, with `Stripe\ApiRequestor::setHttpClient()` pointed at an in-memory client; the order services
use a scriptable `PaymentGatewayInterface` fake, and the direct-charge path a scriptable
`DirectChargeGatewayInterface` fake. Sites can do the same.
