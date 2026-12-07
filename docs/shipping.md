# Shipping

An order can be **shipped**: it then carries a **delivery address** and a **shipping charge**, which is part of its
total and its tax. The charge comes from a **shipping rate**, behind `Shipping\ShippingRateInterface`; the package's
standard implementation is a **rate table** of zones, classes and rates kept in the site's database.

| Term | Meaning |
| --- | --- |
| Delivery address | Where an order is sent; it is known before payment because it decides the shipping charge |
| Shipping charge | What an order pays for delivery, separate from the price of its items, tax included |
| Shipping zone | A set of destination countries priced alike |
| Shipping class | What a variant ships as; it decides the variant's rate |
| Shipping rate | What one class costs to send to one zone, as a first-item and an each-additional price |

## Delivery addresses

`Order\DeliveryAddress` holds a name, two address lines, a suburb, a state, a postcode and a country:

```php
use Contenir\Commerce\Order\DeliveryAddress;

$address = new DeliveryAddress(
    name: 'Avery Buyer',
    addressLine1: '12 Wharf Road',
    addressLine2: null,
    suburb: 'Fitzroy',
    state: 'VIC',
    postcode: '3065',
    country: 'au',
);
$address->country; // "AU"
```

The name, first line and suburb are required, and the country must be two letters (stored in upper case); anything
else throws `InvalidArgumentException`. The country is checked for its shape only, so a user-assigned code such as
`XK` (Kosovo) is accepted. An empty second line, state or postcode is stored as null. Which countries can be chosen
is the rate's business: with the rate table, the countries of its zones
(`ShippingZoneCountryRepository::findAllOrdered()`).

## Shipped orders

Pass the address to `createPendingOrder()`:

```php
$order = $orders->createPendingOrder($items, $customer, $address);

$order->getDeliveryAddress();  // the DeliveryAddress, or null for an order that is not shipped
$order->getShippingCharge();   // Money, included in getTotal() and getGstAmount()
```

After checking the items (availability, prices, titles and labels, as before), `CheckoutService` asks the configured
`ShippingRateInterface` for the options for the items and the address, and records the **first** option's charge.
The order's total is the items plus the shipping charge, and its tax (`gstAmount`) is worked out on that total at the
rate the tax rule chooses for the address (`taxRate`; see [money and tax](money.md#the-tax-rate-of-an-order)): one
rate for the items and the shipping, none for an export under the standard rule. A cart that cannot be shipped to the address throws `UnshippableException` and nothing is written.
The charge is always worked out on the server: `createPendingOrder()` does not accept one.

Without an address the order is not shipped, exactly as before: no delivery columns, and a shipping charge of $0.

`beginCheckout()` sends a shipped order's charge to the payment provider as the checkout's shipping line
(`CheckoutRequest::$shipping`, a `ShippingOption` labelled "Shipping"), even when it is $0, so the provider collects
the order's whole total. See [payments](payments.md).

`AbstractOrderEntity::setDeliveryAddress()` copies an address into the delivery columns, for staff correcting an
address; it does not recalculate the charge. `getDeliveryAddress()` returns null while the delivery country is null,
and throws `InvalidArgumentException` for a stored address that is incomplete.

| Property | Column | Type |
| --- | --- | --- |
| `deliveryName` | `delivery_name` | `?string` |
| `deliveryAddress1`, `deliveryAddress2` | `delivery_address_1`, `delivery_address_2` | `?string` |
| `deliverySuburb`, `deliveryState`, `deliveryPostcode` | `delivery_suburb`, `delivery_state`, `delivery_postcode` | `?string` |
| `deliveryCountry` | `delivery_country` | `?string`, two letters; null for an order that is not shipped |
| `shippingCharge` | `shipping_charge` | `int` cents, tax-inclusive, default 0; also `getShippingCharge(): Money` |

## The shipping rate

```php
interface ShippingRateInterface
{
    /**
     * @param list<PurchaseItem> $items
     * @return non-empty-list<ShippingOption>
     * @throws UnshippableException
     */
    public function optionsFor(array $items, DeliveryAddress $address): array;
}
```

It answers "what can these items be shipped by to this address, and what does each cost". A `ShippingOption` has a
`label` and a tax-inclusive `charge` (`Money`). Call it directly to show the charge in the cart before the order is
created. An implementation must never price an item it cannot ship at $0: it throws
`Exception\UnshippableException::forTitles($country, $titles)`, whose message reads "Cannot be shipped to NZ: Kleins"
and whose `getCountry()` and `getTitles()` name the country and the items. $0 only comes from a rate that is free.

The container binds `ShippingRateInterface` to the rate table (`Shipping\Factory\RateTableShippingFactory`). A site
with its own rules registers its own factory under `Contenir\Commerce\Shipping\ShippingRateInterface`.

## The rate table

`Shipping\RateTableShipping` prices from four tables:

- **zones** (`shipping_zone`, `ShippingZoneEntity`): a name and a display `sequence`;
- **zone countries** (`shipping_zone_country`, `ShippingZoneCountryEntity`): a zone and a two-letter
  `countryCode`. A country is in one zone at most; a country in no zone cannot be shipped to;
- **classes** (`shipping_class`, `ShippingClassEntity`): a name, a display `sequence`, and for reference the packed
  `weight` in grams and `height`, `width` and `depth` in millimetres. A variant's class is
  `AbstractItemVariantEntity::$shippingClassId` (`item_variant.shipping_class_id`);
- **rates** (`shipping_rate`, `ShippingRateEntity`): one per class and zone, with a `firstItem` and an
  `eachAdditional` price in tax-inclusive cents (`getFirstItem()`, `getEachAdditional()`: `Money`).

It offers one option, labelled "Shipping" (`ShippingOption::DEFAULT_LABEL`). A cart cannot be shipped, and
`UnshippableException` names the items, when:

- the address's country is in no zone (every item is named);
- an item's variant has no shipping class, or has been deleted;
- an item's class has no rate for the zone.

A rate of $0 / $0 ships free. A missing rate is never treated as free.

### Mixed carts

A cart is priced as one combined parcel (`Shipping\CombinedParcel::charge()`, over `Shipping\RatedUnits`):

- the **highest first-item price** among all the units in the cart is charged **once**;
- **every other unit** pays its own class's **each-additional** price.

Quantities count as units: three of one variant are a first item and two additional ones, and two lines of the same
class are priced as if they were one. For example, with Books at $10 / $5 and Prints at $60 / $20 to one zone, two
Books and one Print cost $60 (the Print's first item) + $5 + $5 (each Book) = $70.

When several units share the highest first-item price, the one with the highest each-additional price is charged as
the first item, so the charge never depends on the order of the cart's lines, and the buyer pays the lower of the
possible charges.

### Repositories

```php
$zones->findAllOrdered();                     // zones by sequence, then id
$countries->findAllOrdered();                 // every shippable country, by code
$countries->findByZoneId(2);                  // a zone's countries, by code
$countries->findOneByCountryCode('nz');       // the country's row (and zone), or null; any case
$classes->findAllOrdered();                   // classes by sequence, then id
$rates->findByZoneId(2);                      // a zone's rates, by class
$rates->findOneByClassAndZone(1, 2);          // the rate, or null when the class cannot ship there
```

Each has `newEntity()`; save with the `EntityManager`. The shipping entities are final and not configurable: a site
that needs other rules implements `ShippingRateInterface` instead. The package holds no zones, classes or rates of
its own; a site seeds its table in its own migration, and edits it in the CMS.

## Database

MySQL. On a new install, create `item_variant` and `commerce_order` with these columns already in place; when
upgrading, see [UPGRADE-2.0.md](../UPGRADE-2.0.md#after-200-rc3).

```sql
CREATE TABLE shipping_zone (
  shipping_zone_id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name varchar(255) NOT NULL,
  sequence int NOT NULL DEFAULT 0,
  created datetime DEFAULT CURRENT_TIMESTAMP,
  updated datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

CREATE TABLE shipping_zone_country (
  shipping_zone_country_id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  shipping_zone_id int unsigned NOT NULL,
  country_code char(2) NOT NULL,
  UNIQUE KEY country_code (country_code),
  KEY shipping_zone_id (shipping_zone_id),
  FOREIGN KEY (shipping_zone_id) REFERENCES shipping_zone (shipping_zone_id) ON DELETE CASCADE ON UPDATE CASCADE
);

CREATE TABLE shipping_class (
  shipping_class_id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name varchar(255) NOT NULL,
  weight int unsigned DEFAULT NULL,
  height int unsigned DEFAULT NULL,
  width int unsigned DEFAULT NULL,
  depth int unsigned DEFAULT NULL,
  sequence int NOT NULL DEFAULT 0,
  created datetime DEFAULT CURRENT_TIMESTAMP,
  updated datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

CREATE TABLE shipping_rate (
  shipping_rate_id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  shipping_class_id int unsigned NOT NULL,
  shipping_zone_id int unsigned NOT NULL,
  first_item int unsigned NOT NULL DEFAULT 0,
  each_additional int unsigned NOT NULL DEFAULT 0,
  created datetime DEFAULT CURRENT_TIMESTAMP,
  updated datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY shipping_class_zone (shipping_class_id, shipping_zone_id),
  KEY shipping_zone_id (shipping_zone_id),
  FOREIGN KEY (shipping_class_id) REFERENCES shipping_class (shipping_class_id) ON DELETE CASCADE ON UPDATE CASCADE,
  FOREIGN KEY (shipping_zone_id) REFERENCES shipping_zone (shipping_zone_id) ON DELETE CASCADE ON UPDATE CASCADE
);

ALTER TABLE item_variant
  ADD shipping_class_id int unsigned DEFAULT NULL AFTER stock,
  ADD KEY shipping_class_id (shipping_class_id),
  ADD FOREIGN KEY (shipping_class_id) REFERENCES shipping_class (shipping_class_id) ON DELETE SET NULL ON UPDATE CASCADE;

ALTER TABLE commerce_order
  ADD delivery_name varchar(255) DEFAULT NULL AFTER customer_phone,
  ADD delivery_address_1 varchar(255) DEFAULT NULL AFTER delivery_name,
  ADD delivery_address_2 varchar(255) DEFAULT NULL AFTER delivery_address_1,
  ADD delivery_suburb varchar(255) DEFAULT NULL AFTER delivery_address_2,
  ADD delivery_state varchar(255) DEFAULT NULL AFTER delivery_suburb,
  ADD delivery_postcode varchar(32) DEFAULT NULL AFTER delivery_state,
  ADD delivery_country char(2) DEFAULT NULL AFTER delivery_postcode,
  ADD shipping_charge int unsigned NOT NULL DEFAULT 0 AFTER total;
```

Deleting a class leaves its variants without one (`ON DELETE SET NULL`), so they cannot be shipped until they are
given another; deleting a zone or class deletes its rates and, for a zone, its countries.
