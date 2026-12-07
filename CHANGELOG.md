# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project
adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased] - 2026-10-19

Partial refunds; shipping statuses, dispatch details, status and refund events; shipping; the cart; a per-order tax
rate; vouchers; and the billing address and newsletter opt-in. See "After
2.0.0-RC3" in [UPGRADE-2.0.md](UPGRADE-2.0.md).

### Added

- The cart ([docs/cart.md](docs/cart.md)): `Cart\Cart` and `Cart\CartLine`, an immutable set of variants and
  quantities; `Cart\CartEditor`, which adds to and updates its lines after checking the stored variant (listed, in
  stock, at most `contenir_commerce.cart_max_quantity` units, 99 by default) and throws
  `Exception\CartLineRejectedException` with a `Cart\CartLineProblem` otherwise; `Cart\CartPricer`, which prices a cart
  without writing an order (`Cart\PricedCart`, `Cart\PricedLine`: items, shipping for a delivery address, total and
  tax); and `Cart\CartCheckout`, which creates the pending order for a cart. There is no discount yet.
- `Order\OrderPricing` and `Order\OrderTotals`: what a set of purchase items costs (items, shipping, total, tax). Both
  `CartPricer` and `CheckoutService::createPendingOrder()` use it, so an order records the figures its cart showed.
- Direct charges, beside hosted checkout ([docs/payments.md](docs/payments.md#charging-a-card-directly)):
  `Payment\DirectChargeGatewayInterface` (a site's own provider that charges a card typed on the site's page), with
  `DirectChargeRequest`, `DirectCharge`, `CardDetails` (never serialised, dumped with its last four digits only) and
  `UnconfiguredDirectChargeGateway`; `Order\DirectChargeService::chargeOrder()`, which claims the order and its
  stock, charges the card and marks the order paid in one transaction (a decline throws
  `Exception\PaymentDeclinedException` and leaves the order payable); `AbstractOrderEntity::$directChargeId`
  (`direct_charge_id`), through which refunds and cancellations of a directly charged order go to the direct-charge
  gateway; `OrderRepository::claimForCharge()`; and `Exception\SensitiveDataException`. **The `commerce_order` table
  needs the new column** (MySQL):

  ```sql
  ALTER TABLE commerce_order ADD direct_charge_id varchar(255) DEFAULT NULL AFTER stripe_payment_intent_id;
  ```

- `OrderStatus::Processing`, `Dispatched` and `Delivered` (`processing`, `dispatched`, `delivered`), labelled
  "Processing", "Dispatched" and "Delivered". `paid` may move to `processing` or `dispatched`, `processing` to
  `dispatched`, `refunded` or `cancelled`, `dispatched` to `delivered` or `refunded`, and `delivered` to
  `refunded`. The pickup statuses are unchanged.
- `FulfilmentService::markProcessing()`, `markDispatched(order, ?carrier, ?trackingNumber)` and `markDelivered()`.
- `AbstractOrderEntity::$carrier`, `$trackingNumber`, `$dispatchedAt` and `$deliveredAt` (the `carrier`,
  `tracking_number`, `dispatched_at` and `delivered_at` columns). **The `commerce_order` table needs the new
  columns** (MySQL):

  ```sql
  ALTER TABLE commerce_order
    ADD carrier varchar(255) DEFAULT NULL AFTER staff_notes,
    ADD tracking_number varchar(255) DEFAULT NULL AFTER carrier,
    ADD dispatched_at datetime DEFAULT NULL AFTER paid_at,
    ADD delivered_at datetime DEFAULT NULL AFTER dispatched_at;
  ```

- `Order\Event\OrderStatusChanged` (`order`, `from`, `to`, `at`), dispatched through the PSR-14
  `EventDispatcherInterface` after every status change `CompletionService` and `FulfilmentService` make, and
  `Event\NullEventDispatcher`, used when the container has no dispatcher. `CompletionService` and
  `FulfilmentService` take the dispatcher as an optional last constructor argument. Requires
  `psr/event-dispatcher` 1.x.
- `Order\Event\RefundRecorded` (`order`, `amount`, `full`, `at`), dispatched through the same dispatcher after every
  refund is saved: each `refundOrder()`, partial or not, a `cancelOrder()` that refunds, and the refunds completion
  issues for a lost race or a payment on a cancelled order. Where the status changes too, `OrderStatusChanged` comes
  first.

- `AbstractOrderEntity::$refundedAmount` (the `refunded_amount` column, in cents) and `getRefundedAmount(): Money`:
  how much of the order has been refunded so far. **The `commerce_order` table needs the new column** (MySQL):

  ```sql
  ALTER TABLE commerce_order ADD refunded_amount int unsigned NOT NULL DEFAULT 0 AFTER gst_amount;
  UPDATE commerce_order SET refunded_amount = total WHERE refunded_at IS NOT NULL;
  ```
- Shipping ([docs/shipping.md](docs/shipping.md)): `Order\DeliveryAddress` (name, two lines, suburb, state, postcode,
  two-letter country), and `createPendingOrder(..., ?DeliveryAddress $deliveryAddress = null)` on `CheckoutService`
  and `OrderManager`. A shipped order records its delivery address and a shipping charge, priced on the server by
  `Shipping\ShippingRateInterface` (its first option), and includes the charge in its total and its tax.
  `AbstractOrderEntity` gains `$deliveryName`, `$deliveryAddress1`, `$deliveryAddress2`, `$deliverySuburb`,
  `$deliveryState`, `$deliveryPostcode`, `$deliveryCountry`, `$shippingCharge`, `getDeliveryAddress()`,
  `setDeliveryAddress()` and `getShippingCharge()`.
- `Shipping\ShippingRateInterface` (`optionsFor(list<PurchaseItem>, DeliveryAddress): non-empty-list<ShippingOption>`),
  `Shipping\ShippingOption`, and `Exception\UnshippableException` for a cart that cannot be shipped to the address:
  never a silent $0.
- The rate table, the default `ShippingRateInterface`: `Shipping\RateTableShipping` and its factory, over shipping zones
  (with their countries), shipping classes and one rate per class and zone with a first-item and an each-additional
  price. `Shipping\CombinedParcel` and `Shipping\RatedUnits` hold its rule: the highest first-item price in the cart
  is charged once and every other unit pays its own class's each-additional price. New entities
  `ShippingZoneEntity`, `ShippingZoneCountryEntity`, `ShippingClassEntity` and `ShippingRateEntity`, and repositories
  `ShippingZoneRepository`, `ShippingZoneCountryRepository`, `ShippingClassRepository` and `ShippingRateRepository`.
- `AbstractItemVariantEntity::$shippingClassId` (`item_variant.shipping_class_id`).
- `CheckoutRequest::$shipping`: `StripeGateway` sends it as the session's fixed-amount shipping option, and
  `beginCheckout()` sets it for every shipped order. **The tables and columns are new** (MySQL, in
  [UPGRADE-2.0.md](UPGRADE-2.0.md#shipping)): `shipping_zone`, `shipping_zone_country`, `shipping_class`,
  `shipping_rate`, `item_variant.shipping_class_id`, `commerce_order.delivery_*` and `commerce_order.shipping_charge`.

- A per-order tax rate from a replaceable rule ([docs/money.md](docs/money.md#the-tax-rate-of-an-order)):
  `Tax\TaxRuleInterface` (`rateFor(?DeliveryAddress): TaxRate`) chooses one rate for an order's items and shipping,
  and `Tax\HomeCountryTaxRule`, the standard rule, gives the configured `tax_rate` for delivery in the new
  `contenir_commerce.home_country` (`AU` by default) and none elsewhere; an order that is not shipped, and a cart
  without an address, take the configured rate. `OrderTotals::$taxRate` carries the rate, and the order records it:
  `AbstractOrderEntity::$taxRate` (the `tax_rate` column, in parts per million) and `getTaxRate()`. **The
  `commerce_order` table needs the new column** (MySQL, in [UPGRADE-2.0.md](UPGRADE-2.0.md#the-tax-rate-of-an-order)).
- `TaxRate::fromPartsPerMillion()`, `TaxRate::none()` and `TaxRate::isNone()`.
- Vouchers ([docs/vouchers.md](docs/vouchers.md)): `Model\Entity\VoucherEntity` (`commerce_voucher`), a code taking a
  fixed amount or a percentage (`Discount\VoucherDiscountType`) off the items, never the shipping, with an optional
  minimum spend, start and end, and use limit, checked by `Discount\VoucherRules`; `Model\Repository\VoucherRepository`
  (`findOneByCode()`, `getByCode()`, `redeemFor()`); `Discount\VoucherProblem`, `Discount\VoucherRedemption` and
  `Exception\VoucherRejectedException`.
- A voucher code on `CartPricer::price()`, `CartCheckout::createPendingOrder()`, `CheckoutService::createPendingOrder()`
  and `OrderManager::createPendingOrder()`. The discount comes off in `OrderPricing`, before the shipping and the tax;
  `OrderTotals` gains `discount` and `voucher`, and `PricedCart` gains `voucherProblem`. The order records
  `AbstractOrderEntity::$discount` (`getDiscount()`), `$voucherId`, `$voucherCode` and `$voucherRedeemedAt`. **The
  `commerce_voucher` table and the `commerce_order` columns are new** (MySQL, in
  [docs/vouchers.md](docs/vouchers.md#database)).
- A voucher is used up only when its order's payment completes (hosted checkout's completion, or an approved direct
  charge), in the same transaction as the stock claims, with conditional updates: of two payments racing for its last use the first takes it, and the second completes with its discount and
  `CompletionResult::$voucherLost`.
- `CheckoutRequest::$discount` (`Payment\CheckoutDiscount`): `beginCheckout()` sends an order's discount, and
  `StripeGateway` takes it off the line items with a one-off amount-off coupon.
- A billing address and a newsletter opt-in on orders ([docs/orders.md](docs/orders.md#billing-address-and-newsletter-opt-in)):
  `Order\BillingAddress` (the shape of `DeliveryAddress`), and two optional `CustomerDetails` arguments,
  `?BillingAddress $billingAddress = null` and `bool $newsletterOptIn = false`, which `createPendingOrder()` records on
  the order, with or without a voucher. `AbstractOrderEntity` gains `$billingName`, `$billingAddress1`,
  `$billingAddress2`, `$billingSuburb`, `$billingState`, `$billingPostcode`, `$billingCountry`, `$newsletterOptIn`,
  `getBillingAddress()` and `setBillingAddress()`. **The `commerce_order` table needs the new columns** (MySQL, in
  [UPGRADE-2.0.md](UPGRADE-2.0.md#billing-address-and-newsletter-opt-in)).

### Fixed

- `refundOrder()` with less than what is left to refund no longer moves the order to `refunded`. The order keeps its
  status (`paid`, `awaiting_pickup` or `collected`) and the amount is added to `refundedAmount`; the refund that
  brings `refundedAmount` to the total moves the order to `refunded` and sets `refundedAt`. A null amount refunds
  what is left.
- `refundOrder()` rejects an amount larger than what is left to refund with `InvalidArgumentException`, before the
  gateway is called.
- Completing the same checkout twice at once (Stripe's webhook and the thank-you page, say) marks the order paid,
  takes its stock and dispatches `OrderStatusChanged` once: the second completion reports `AlreadyCompleted`. Before,
  an order whose variants' stock was untracked, or had units to spare, was marked paid twice, its stock taken twice and
  the event dispatched twice, so a listener that emails the buyer sent two confirmations. A completion now moves the
  order from `pending` with a conditional update (`OrderRepository::markPaid()`), the first write of its
  transaction. An order cancelled while its payment completed is refunded and stays cancelled, without taking stock.
- Completing a cancelled order's late payment twice at once refunds it and dispatches `RefundRecorded` once: the
  second completion reports `RefundedCancelled` without calling the gateway. Before, both completions found the order
  not yet refunded, so both refunded it (the idempotency key kept Stripe to one refund) and both dispatched
  `RefundRecorded`, so a listener that emails the buyer sent two refund emails. The refund is now recorded with a
  conditional update on `refunded_at` (`OrderRepository::markCancelledRefunded()`), the first write of the
  transaction the refund runs in; a refund that fails rolls it back, so a retry refunds.

### Changed

- **Breaking:** `CompletionService` needs `OrderRepository` built with the database adapter the `EntityManager`
  runs on, as `DirectChargeService` already did; `RepositoryFactory` passes it. Built without it, completing a
  checkout throws `ConfigurationException`.
- `OrderRepository` takes contenir-db-model's `TypeRegistry` as an optional fourth argument, to write the time
  `markCancelledRefunded()` records; `RepositoryFactory` passes the container's. Without it the registry's defaults
  are used.
- **Breaking:** cancelling a `paid` (or the new `processing`) order refunds what is left of it through the gateway,
  and records `refundedAmount` at the total and `refundedAt`; a refund that fails leaves the order as it was. Before,
  a paid order was cancelled and the payment kept. Cancelling an `awaiting_pickup` order is unchanged.
- **Breaking:** `expireCheckout()` deletes the pending order and its lines instead of cancelling it, and returns the
  deleted order.
- Code that matches over every `OrderStatus` case needs arms for the three new cases.
- `refundOrder()` sends the idempotency key `contenir-commerce-staff-refund-<payment intent>-<refunded before>-<amount
  in cents>`, so retrying a refund whose order failed to save refunds once.
- The refunds completion issues for a lost race (`RefundedRace`) and a cancelled order (`RefundedCancelled`) set
  `refundedAmount` to the total.
- **Breaking:** `ItemVariantEntity` and `OrderEntity` map the new shipping columns, so `item_variant` and
  `commerce_order` need them before upgrading, and `CheckoutService` needs the shipping tables (it reads them only for
  an order with a delivery address).
- **Breaking:** `CheckoutService`'s constructor takes a sixth argument, the `OrderPricing` it records orders with (and
  through it the shipping rate and the tax rule); the container supplies it. `OrderPricing`'s constructor takes the
  `TaxRuleInterface` in place of `CommerceSettings`.
- **Breaking:** `CheckoutService`'s constructor takes a seventh argument, the `VoucherRepository`; `CartPricer`'s a
  fourth, the `VoucherRepository`; and `OrderPricing`'s a third, the `ClockInterface`. The container supplies them.
- **Breaking:** `AbstractOrderEntity` maps `discount`, `voucher_id`, `voucher_code` and `voucher_redeemed_at`, so
  `commerce_order` needs them before upgrading, and `commerce_voucher` must exist.
- **Breaking:** an order delivered outside the home country (Australia unless `home_country` says otherwise) records
  no tax (`taxRate` and `gstAmount` 0) at the same price. Before, every order recorded the configured rate. A shop
  elsewhere sets `home_country`; a shop that wants one rate everywhere registers its own `TaxRuleInterface`.

## [2.0.0-RC3] - Unreleased

Sell anything, not only artworks. See "From 2.0.0-RC2 to 2.0.0-RC3" in [UPGRADE-2.0.md](UPGRADE-2.0.md).

### Added

- Items and variants: `AbstractItemEntity`/`ItemEntity` (`item`), with a `variants` relation, and
  `AbstractItemVariantEntity`/`ItemVariantEntity` (`item_variant`) carrying the label, SKU, price and stock (`null`
  when not tracked), with `hasStock()` and `isStockTracked()`. `Item\ItemStatus` (`listed`, `unlisted`).
- `ItemRepository` (`findListed()`, `findCurrent()`, `newEntity()`) and `ItemVariantRepository` (`findByItemId()`,
  `findCurrent()`, `newEntity()`, and `claim()`, an atomic conditional decrement of a variant's stock).
- Quantities: `PurchaseItem` takes a quantity, a variant label and a description, and has `getTotal()`; order lines
  record the item and variant ids, the variant label, the unit price and the quantity, and Stripe receives the
  quantity. `PurchaseItemMismatchException::forLabel()`.
- The `item_entity` and `item_variant_entity` config keys.

### Changed

- **Breaking:** `ArtworkReservation` becomes `ItemInventory`, claiming each line's quantity from its variant's stock;
  variants without tracked stock are never claimed. `ArtworkUnavailableException` becomes `ItemUnavailableException`,
  and `PurchaseItemMismatchException::getArtworkId()` becomes `getItemVariantId()`.
- **Breaking:** `PurchaseItem($itemVariantId, $title, $unitPrice, $quantity, $variantLabel, $description)`, and the
  order line columns `item_id`, `item_variant_id`, `variant_label`, `description`, `unit_price` and `quantity`
  replace `artwork_id`, `artist_name` and `price`. `AbstractOrderItemEntity::getPrice()` becomes `getUnitPrice()`.
- **Breaking:** the order tables are `commerce_order` and `commerce_order_item`.
- **Breaking:** the default order reference prefix is `ORD`.
- `findCurrent()` returns null for an entity the EntityManager holds whose row has since been deleted, rather than
  throwing.
- Tested against contenir-db-model 2.0.0-rc4.

### Removed

- **Breaking:** `AbstractArtworkEntity`, `ArtworkEntity`, `ArtworkRepository`, `ArtworkStatus`, `ItemType` and the
  `artwork_entity` key; the artist enquiry entities, repositories, `EnquiryStatus` and their config keys;
  `EmailLogEntity::$artistEnquiryId` and `EmailLogRepository::findByArtistEnquiryId()`.

## [2.0.0-RC2] - Unreleased

Follow-ups to RC1. See "From 2.0.0-RC1 to 2.0.0-RC2" in [UPGRADE-2.0.md](UPGRADE-2.0.md).

### Added

- `Order\CheckoutService` (`createPendingOrder()`, `beginCheckout()`, `purchaseItemsFor()`),
  `Order\CompletionService` (`completeFromCheckoutSession()`, `expireCheckout()`) and `Order\FulfilmentService`
  (`cancelOrder()`, `markAwaitingPickup()`, `markCollected()`, `refundOrder()`), each with a factory and registered in
  the container. Inject one directly when a class needs only its part of the lifecycle.
- `PaymentGatewayInterface::expireCheckoutSession()`, implemented by `StripeGateway` (Stripe's
  `checkout.sessions.expire`) and `UnconfiguredGateway`. `CheckoutSession::isOpen()` and the `STATUS_OPEN` and
  `STATUS_EXPIRED` constants.
- `ArtworkRepository::claim()`: marks a work sold only if it is still available, in one conditional `UPDATE`.
- `Config\CommerceSettings` and `Config\Factory\CommerceSettingsFactory`, from the new `contenir_commerce` config
  key: `order_reference_prefix` (default `LR`), `currency` (`AUD`), `tax_rate` (`10`) and `tax_label` (`GST`).
- `Money\TaxRate`, a rate in integer parts per million; `Money::gstComponent()` takes an optional `TaxRate`.
- `Abstract*Entity` base classes for the six entities, with the shipped entities as their final defaults, and the
  `contenir_commerce` keys `artwork_entity`, `order_entity`, `order_item_entity`, `artist_enquiry_entity`,
  `artist_enquiry_file_entity` and `email_log_entity` naming the class each repository hydrates.
  `AbstractArtworkEntity::getTitle()` is a hook for sites that map a title column. Every repository gains
  `newEntity()`.
- `Model\Repository\Factory\RepositoryFactory`, which builds the repositories with the configured entity classes.
- `Exception\PurchaseItemMismatchException`, and `ConfigurationException::invalidEntityClass()`, `invalidSetting()`
  and `unknownRepository()`.

### Changed

- **Custom payment gateways:** `PaymentGatewayInterface` gains `expireCheckoutSession(string $sessionId):
  CheckoutSession`. Implementations outside this package must add it (see UPGRADE-2.0.md).
- `OrderManager` is a façade over the three services, with the same public methods. Its constructor takes
  `(CheckoutService, CompletionService, FulfilmentService)`. The container builds it unchanged.
- `cancelOrder()` expires the Stripe checkout session of a pending order whose checkout has begun, before cancelling
  it. A session that is already complete or expired is left as it is, and the order is still cancelled; a session
  paid before the cancellation is refunded when it completes (`RefundedCancelled`), as in RC1. When Stripe cannot be
  reached, `PaymentFailedException` propagates and the order stays pending.
- `createPendingOrder()` checks each item's price, and its title when the artwork entity maps one, against the
  artwork as stored, and throws `PurchaseItemMismatchException` on a difference.
- The order reference prefix, Stripe currency, tax rate and tax label come from `CommerceSettings`. The defaults
  reproduce RC1.
- Repositories take the entity class to hydrate as an optional last constructor argument, and return
  `Abstract*Entity` types. `ArtworkRepository` also takes the database adapter and contenir-db-model's
  `TypeRegistry`: `(EntityManager, AdapterInterface, TypeRegistry, string $entityClass = ArtworkEntity::class)`.
  `CompletionResult::$order` and the `OrderManager` methods are typed against `AbstractOrderEntity`.
- The repositories are built by `Model\Repository\Factory\RepositoryFactory` instead of contenir-db-model's
  `Container\RepositoryFactory`.
- `StripeGateway` takes the currency as an optional third constructor argument (`AUD`); `StripeGatewayFactory`
  passes the configured one.
- `OrderManager`'s `too-many-methods`, `cyclomatic-complexity`, `kan-defect` and `excessive-parameter-list` Mago
  expectations are gone.

### Fixed

- Two payments for the same work completing at the same instant could both pass the availability check and both
  sell it. Completion now claims each work with `UPDATE artwork SET status = 'sold' ... WHERE artwork_id = ? AND
  status = 'available'` inside the completion transaction and checks the affected rows, on SQLite, MySQL and
  PostgreSQL alike. When a claim fails the claims already made are rolled back and the payment is refunded in full
  (`RefundedRace`, idempotent).
- When the webhook and the thank-you page completed the same order at once, the second could find the work already
  claimed (by its own order) and refund the winning payment. The race-refund path now re-reads the order and reports
  `AlreadyCompleted` when it has already been settled.
- `createPendingOrder()` trusted the caller's prices. A cart built from stale or tampered data is now refused.
- A pending order cancelled by staff left its checkout session open, so the buyer could still pay for it until the
  session expired (the payment was then refunded). The session is now expired on cancellation.

## [2.0.0-RC1] - 2026-10-06

The port to contenir-db-model 2, under the new package name. See [UPGRADE-2.0.md](UPGRADE-2.0.md).

### Changed

- Renamed from `contenir/commerce` to `contenir/contenir-commerce`. The package declares `replace` for the old name;
  require `contenir/contenir-commerce` instead. The namespace stays `Contenir\Commerce`.
- Requires PHP 8.3, 8.4 or 8.5, contenir/contenir-db-model 2 (php-db/phpdb 0.6) and stripe/stripe-php 22 (was 17;
  the pinned Stripe API version moves from a `basil` version, `2025-03-31` to `2025-08-27`, to `2026-09-30.endive`).
- Entities are attribute-mapped final classes with typed camelCase properties; statuses are enums, timestamps
  `DateTimeImmutable`, to-many relations `Collection`s. The tables and columns are unchanged: no migration.
- Repositories are final, extend `Contenir\Db\Model\Repository` and take the `EntityManager`. `create()`,
  `findOne()`, `save()` and `getTable()` are gone: build entities with `new`, find with `find()`/`findBy()`/
  `findOneBy()` or the typed finders, and save with `EntityManager::save()`.
- `OrderManager` takes the `EntityManager` as its first argument. `createPendingOrder()` and completion each write in
  one transaction.
- `ConfigProvider::__invoke()` returns `dependencies` (was `service_manager`); `Module::getConfig()` returns the same
  services under `service_manager`. `getDependencyConfig()` is now `getDependencies()`. Entities are no longer
  registered as services; repositories use contenir-db-model's `Container\RepositoryFactory`.
- `PaymentGatewayInterface::refund()` takes an optional `$idempotencyKey`, sent to Stripe as `Idempotency-Key`.
- `CheckoutSession` carries `paymentStatus`; `isPaid()` is true only when the session is complete and paid.
- `beginCheckout()` re-checks availability and refuses an order that is not pending or has already begun checkout.
- `CheckoutRequest` rejects an expiry over 1,440 minutes (Stripe's maximum) as well as under 30.
- `Money` arithmetic is integer only: GST is computed with `intdiv()` and `format()` never goes through a float.
  Sums and products beyond the integer range throw `OverflowException`.
- `StripeGatewayFactory` reads the clock from the container's `ClockInterface` instead of constructing its own, and
  rejects a mistyped `stripe` config with `ConfigurationException`.
- Value objects (`Money`, `CheckoutRequest`, `CheckoutSession`, `PurchaseItem`, ...) are `readonly` classes. Every
  exception implements `Exception\ExceptionInterface`; invalid arguments throw the package's
  `InvalidArgumentException` (a subclass of the SPL one), an unknown checkout session `OrderNotFoundException` and a
  refund without a payment `PaymentFailedException` (both still `RuntimeException`s).
- Mago replaces phpcs and PHPStan; PHPUnit unit and integration suites, Infection (MSI 100%) and Codecov in CI.

### Added

- `OrderRepository::findOneByCheckoutSessionId()`, `findOneByOrderRef()` and `findByStatus()`;
  `OrderItemRepository::findByOrderId()`; `ArtistEnquiryRepository::findByStatus()`;
  `ArtistEnquiryFileRepository::findByArtistEnquiryId()`; `EmailLogRepository::findByOrderId()` and
  `findByArtistEnquiryId()`; `ArtworkRepository::findCurrent()`.
- `ArtworkEntity::isAvailable()` and `getPrice()`, `OrderEntity::getId()`, `getTotal()` and `getGstAmount()`,
  `OrderItemEntity::getPrice()`, `Money::zero()`.
- `CompletionOutcome::RefundedCancelled`.
- `Exception\ExceptionInterface`, `InvalidArgumentException`, `OverflowException`, `OrderNotFoundException` and
  `ConfigurationException`.

### Fixes

- A checkout session that was complete but not yet paid was fulfilled. With a delayed payment method (BECS Direct
  Debit, for example) the order was marked paid and the works sold before the funds arrived. Completion now requires
  Stripe's `payment_status` to be `paid` and reports `NotPaid` until then; call it again on
  `checkout.session.async_payment_succeeded`.
- Beginning checkout twice for one order overwrote the first session's id, so a payment through the first session
  matched no order: the money was taken and the order never completed. Checkout could also begin for an order that
  was already paid or cancelled. Both are now refused with `InvalidTransitionException`.
- A payment for an order cancelled while the buyer was paying was kept and reported as `AlreadyCompleted`. It is now
  refunded in full (`RefundedCancelled`) and the order stays cancelled.
- Completion saved the paid order and then each sold work separately, so a failure part-way left a paid order whose
  works were still for sale. It is now one transaction. `createPendingOrder()` likewise could leave an order without
  its lines.
- A webhook retry after a race refund succeeded but before the order was saved refunded again; Stripe refused the
  second refund and the order stayed pending. Race refunds now carry an idempotency key and run inside the
  completion transaction.
- A race with no payment intent on the session marked the order refunded without refunding anything. It now throws
  `PaymentFailedException`.
- stripe-php errors other than `ApiErrorException` (its `InvalidArgumentException` for a blank session id, for
  example) escaped `StripeGateway` unwrapped. Every stripe-php exception now becomes `PaymentFailedException`.
- The same work could appear twice in one order and be charged twice. `createPendingOrder()` now rejects it.
- `ArtworkUnavailableException::getTitles()` threw an `Error` on an exception built with `new`. The constructor is
  now private; use `forTitles()`.

### Removed

- The magic-property entities of contenir-db-model 1 (`getArrayCopy()`, array constructors, `$columns`).
- Entity registrations in the container.
- phpcs, PHPStan and their configuration.

## [0.2.1] - 2026-08-20

### Changed

- Fail lazily when Stripe is unconfigured: `UnconfiguredGateway` stands in when there is no secret key.

## [0.2.0] - 2026-08-20

### Added

- `OrderManager`: shared order lifecycle orchestration for the public site and the CMS.

## [0.1.2] - 2026-08-20

### Added

- Artwork finders for gallery listings.

## [0.1.1] - 2026-08-20

### Added

- A laminas-mvc `Module` entry point.

## [0.1.0] - 2026-08-20

### Added

- The commerce domain: money, the order lifecycle, Stripe checkout and the entities.

[Unreleased]: https://github.com/contenir/contenir-commerce/compare/v2.0.0-RC3...main
[2.0.0-RC2]: https://github.com/contenir/contenir-commerce/compare/v2.0.0-RC1...main
[2.0.0-RC1]: https://github.com/contenir/contenir-commerce/compare/v0.2.1...v2.0.0-RC1
[0.2.1]: https://github.com/contenir/contenir-commerce/compare/v0.2.0...v0.2.1
[0.2.0]: https://github.com/contenir/contenir-commerce/compare/v0.1.2...v0.2.0
[0.1.2]: https://github.com/contenir/contenir-commerce/compare/v0.1.1...v0.1.2
[0.1.1]: https://github.com/contenir/contenir-commerce/compare/v0.1.0...v0.1.1
[0.1.0]: https://github.com/contenir/contenir-commerce/releases/tag/v0.1.0
