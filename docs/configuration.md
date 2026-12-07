# Configuration and container

## Services

`Contenir\Commerce\ConfigProvider` registers, under `dependencies` (Mezzio and laminas-config-aggregator):

| Service | Built by |
| --- | --- |
| `ItemRepository`, `ItemVariantRepository`, `OrderRepository`, `OrderItemRepository`, `EmailLogRepository` | `Model\Repository\Factory\RepositoryFactory`, over the shared `EntityManager`, with the configured entity classes |
| `ShippingZoneRepository`, `ShippingZoneCountryRepository`, `ShippingClassRepository`, `ShippingRateRepository`, `VoucherRepository` | `Model\Repository\Factory\RepositoryFactory`, over the shared `EntityManager` |
| `ShippingRateInterface` | `Shipping\Factory\RateTableShippingFactory`: the rate table, `RateTableShipping` |
| `OrderManager` | `Order\Factory\OrderManagerFactory`: the façade over the three services below |
| `CheckoutService`, `CompletionService`, `FulfilmentService` | `Order\Factory\CheckoutServiceFactory`, `CompletionServiceFactory`, `FulfilmentServiceFactory` |
| `DirectChargeService` | `Order\Factory\DirectChargeServiceFactory`, over the site's `DirectChargeGatewayInterface` |
| `OrderStore`, `ItemInventory`, `Refunder` (internal) | `Order\Factory\OrderStoreFactory`, `ItemInventoryFactory`, `RefunderFactory` |
| `PurchaseItemCheck` (internal) | invokable |
| `CommerceSettings` | `Config\Factory\CommerceSettingsFactory`, from the `contenir_commerce` key |
| `TaxRuleInterface` | `Tax\Factory\HomeCountryTaxRuleFactory`: the standard rule, `HomeCountryTaxRule`, with the configured rate and home country |
| `OrderPricing` | `Order\Factory\OrderPricingFactory`, over `ShippingRateInterface`, `TaxRuleInterface` and the clock |
| `CartEditor`, `CartPricer`, `CartCheckout` | `Cart\Factory\CartEditorFactory` (with `cart_max_quantity`), `CartPricerFactory`, `CartCheckoutFactory` |
| `PaymentGatewayInterface` | `Payment\Factory\StripeGatewayFactory`: `StripeGateway`, or `UnconfiguredGateway` without a key |
| `SystemClock` (alias `Psr\Clock\ClockInterface`) | invokable |

The package registers no `Payment\DirectChargeGatewayInterface`: a site that charges cards directly registers its own
gateway under that name. `DirectChargeServiceFactory` and `RefunderFactory` take it when the container has it, and
use `Payment\UnconfiguredDirectChargeGateway` (which throws `PaymentFailedException`) otherwise. See
[payments](payments.md#charging-a-card-directly).

`CompletionServiceFactory`, `FulfilmentServiceFactory` and `DirectChargeServiceFactory` also take `Psr\EventDispatcher\EventDispatcherInterface`
when the container has it (see [events](#events)); the package does not register one.

`Contenir\Commerce\Module::getConfig()` returns the same services under `service_manager` for laminas-mvc.

The `EntityManager` comes from contenir-db-model's `ConfigProvider` or module, configured under
`contenir_db_model` (the adapter service, the metadata cache). `ItemVariantRepository` also takes that adapter service
(`contenir_db_model.adapter`, `PhpDb\Adapter\AdapterInterface` by default) and contenir-db-model's `TypeRegistry`
service, so that its atomic claim runs on the EntityManager's connection, inside its transactions; `OrderRepository`
takes the same adapter for the claim that guards a direct charge, and `VoucherRepository` the adapter and the
`TypeRegistry` for its atomic redemption. Entities are not
container services.

Override any service in your own `dependencies` (or `service_manager`). To use your application's clock, alias
`Psr\Clock\ClockInterface` to it; every time the package records comes from that service.

### Events

The order services dispatch `Order\Event\OrderStatusChanged` after every status change and
`Order\Event\RefundRecorded` after every refund (see [orders](orders.md#events)) through the container's PSR-14
`EventDispatcherInterface` service. Register any
PSR-14 dispatcher under that name to receive them:

```php
'dependencies' => [
    'factories' => [
        Psr\EventDispatcher\EventDispatcherInterface::class => App\Event\EventDispatcherFactory::class,
    ],
],
```

Without that service the services use `Event\NullEventDispatcher`, which calls no listener, so sites that do not
listen need no change. A service under that name that is not an `EventDispatcherInterface` throws
`Exception\ConfigurationException`. Constructing `CompletionService` or `FulfilmentService` yourself, pass the
dispatcher as the last argument; it defaults to `NullEventDispatcher`.

### Injecting one order service

A class that needs only part of the lifecycle can depend on that service instead of `OrderManager`:

```php
use Contenir\Commerce\Order\CompletionService;

final class StripeWebhookHandler
{
    public function __construct(private CompletionService $completion) {}
}

// factory
new StripeWebhookHandler($container->get(CompletionService::class));
```

`OrderManager` and the services share the same internal helpers, so mixing them in one request is safe.

## Keys

### `stripe`

| Key | Default | Used by |
| --- | --- | --- |
| `stripe.secret_key` | none | `StripeGatewayFactory`; a string. Absent, null or empty gives `UnconfiguredGateway` |

A `stripe` value that is not an array, or a secret key that is not a string, throws
`Exception\ConfigurationException` naming the key. Keep the secret key out of version control, in an untracked
`config/autoload/*.local.php`.

### `contenir_commerce`

Every key is optional.

```php
return [
    'contenir_commerce' => [
        'order_reference_prefix' => 'GG',   // GG-2026-0001
        'order_reference_format' => 'prefix-year-id',
        'currency'               => 'NZD',
        'tax_rate'               => 15,     // percent, included in every price
        'home_country'           => 'NZ',   // where tax_rate applies
        'tax_label'              => 'GST',
        'item_entity'            => App\Entity\Artwork::class,
    ],
];
```

| Key | Default | Valid values |
| --- | --- | --- |
| `order_reference_prefix` | `ORD` | A non-empty string, the prefix of `prefix-year-id` references |
| `order_reference_format` | `prefix-year-id` | `prefix-year-id`: `<prefix>-<year>-<order id, at least 4 digits>` (`GG-2026-0001`). `padded-id`: the order id zero-padded to at least 8 digits (`00000001`), without the prefix |
| `currency` | `AUD` | Three letters, either case (an ISO 4217 code). Stored upper case; sent to Stripe lower case |
| `tax_rate` | `10` | An int or float from 0 to 100, the percentage of tax included in prices. A numeric string is refused |
| `tax_label` | `GST` | A non-empty string, for templates: `CommerceSettings::$taxLabel` |
| `home_country` | `AU` | Two letters, either case: the country whose deliveries pay `tax_rate` under `HomeCountryTaxRule`; deliveries elsewhere pay none |
| `item_entity` | `ItemEntity` | A class extending `AbstractItemEntity` |
| `item_variant_entity` | `ItemVariantEntity` | A class extending `AbstractItemVariantEntity` |
| `order_entity` | `OrderEntity` | A class extending `AbstractOrderEntity` |
| `order_item_entity` | `OrderItemEntity` | A class extending `AbstractOrderItemEntity` |
| `email_log_entity` | `EmailLogEntity` | A class extending `AbstractEmailLogEntity` |
| `cart_max_quantity` | `99` | An int of at least 1: the most units of one variant a cart line may hold (`CartEditor`) |

A null value takes the default. A value of the wrong type, an empty prefix or label, an unknown reference format, a currency that is not three
letters, a rate outside 0 to 100 (or `NAN`, `INF`), a home country that is not two letters, or a class that does not
exist or does not extend its base throws `Exception\ConfigurationException` naming the key, when the service is first
built.

`CommerceSettings` holds the validated values: `orderReferencePrefix`, `orderReferenceFormat` (an
`Order\OrderReferenceFormat`), `currency`, `taxRate` (a `Money\TaxRate`) and `taxLabel`. Constructing it in code validates the same way. The package is single-currency: `Money` does not carry a
currency, and `Money::format()` always prints `$`.

The tax rule (`TaxRuleInterface`, see [money and tax](money.md#the-tax-rate-of-an-order)) sets the rate recorded on
each new order (`taxRate`) and the tax it gives (`gstAmount`; the column keeps its name): the configured rate for
delivery in the home country, or for an order that is not shipped, and none for an export. Orders already stored keep
the rate and tax they were created with.

## Database

The package reads and writes ten tables: `item`, `item_variant`, `commerce_order`, `commerce_order_item`,
`email_log`, the rate table's `shipping_zone`, `shipping_zone_country`, `shipping_class` and `shipping_rate` (read
only when an order has a delivery address), and `commerce_voucher`; it ships no migrations: the SQL is in
[shipping](shipping.md#database), [vouchers](vouchers.md#database) and [UPGRADE-2.0.md](../UPGRADE-2.0.md). Indexes on `item_variant.item_id`, `commerce_order.stripe_checkout_session_id`,
`commerce_order_item.order_id`, `shipping_zone_country.country_code` (unique) and
`shipping_rate (shipping_class_id, shipping_zone_id)` (unique) and `commerce_voucher.code` (unique) keep the lookups the order services make fast; the claim updates `item_variant`
by its primary key. Sites upgrading from RC2 and its gallery tables follow
[UPGRADE-2.0.md](../UPGRADE-2.0.md#from-200-rc2-to-200-rc3).

To add columns of your own, see [entities](entities.md).
