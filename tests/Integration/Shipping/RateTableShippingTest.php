<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Integration\Shipping;

use Contenir\Commerce\Exception\UnshippableException;
use Contenir\Commerce\Model\Repository\ItemVariantRepository;
use Contenir\Commerce\Model\Repository\ShippingRateRepository;
use Contenir\Commerce\Model\Repository\ShippingZoneCountryRepository;
use Contenir\Commerce\Order\PurchaseItem;
use Contenir\Commerce\Shipping\RateTableShipping;
use Contenir\Commerce\Shipping\ShippingOption;
use Contenir\Commerce\Tests\TestAsset\Factory\CommerceFactory;
use Contenir\Commerce\Tests\Trait\RateTableTrait;
use Contenir\Commerce\Tests\Trait\SqliteDatabaseTrait;
use Contenir\Db\Model\Type\TypeRegistry;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_map;

/**
 * The rate table over the rates of RateTableTrait. Variant 1 is a book,
 * 2 a print, 3 merchandise, and 4 has no shipping class.
 */
#[Group('integration')]
final class RateTableShippingTest extends TestCase
{
    use RateTableTrait;
    use SqliteDatabaseTrait;

    private RateTableShipping $shipping;

    /**
     * @return array<string, array{array<int, int>, string, int}>
     */
    public static function chargeProvider(): array
    {
        return [
            'a book at home'                       => [[1 => 1], 'AU', 1_000],
            'two books at home'                    => [[1 => 2], 'AU', 1_500],
            'a free print at home'                 => [[2 => 3], 'AU', 0],
            'merchandise at home'                  => [[3 => 4], 'AU', 800],
            'a mixed cart at home'                 => [[1 => 2, 2 => 1, 3 => 1], 'AU', 1_500],
            'a mixed cart overseas'                => [[1 => 1, 2 => 2], 'GB', 9_500],
            'the same cart in another zone member' => [[1 => 1, 2 => 2], 'NZ', 9_500],
        ];
    }

    /**
     * @return array<string, array{array<int, int>, string, list<string>}>
     */
    public static function unshippableProvider(): array
    {
        return [
            'a country in no zone'               => [[1 => 1, 2 => 1], 'US', ['Item 1', 'Item 2']],
            'a class with no rate for the zone'  => [[1 => 1, 3 => 1], 'NZ', ['Item 3']],
            'a variant without a shipping class' => [[1 => 1, 4 => 1], 'AU', ['Item 4']],
            'a variant that has been deleted'    => [[1 => 1, 99 => 1], 'AU', ['Item 99']],
            'every unshippable item together'    => [[1 => 1, 3 => 1, 4 => 2], 'GB', ['Item 3', 'Item 4']],
        ];
    }

    /**
     * @param array<int, int> $cart quantities by variant id
     */
    #[DataProvider('chargeProvider')]
    #[Test]
    public function offersOneOptionPricedByTheHighestFirstItemRule(array $cart, string $country, int $charge): void
    {
        $options = $this->shipping->optionsFor($this->items($cart), CommerceFactory::deliveryAddress($country));

        static::assertSame(
            [[ShippingOption::DEFAULT_LABEL, $charge]],
            array_map(static fn(ShippingOption $option): array => [$option->label, $option->charge->amount], $options),
        );
    }

    /**
     * @param array<int, int> $cart   quantities by variant id
     * @param list<string>    $titles
     */
    #[DataProvider('unshippableProvider')]
    #[Test]
    public function reportsTheItemsThatCannotBeShippedThere(array $cart, string $country, array $titles): void
    {
        try {
            $this->shipping->optionsFor($this->items($cart), CommerceFactory::deliveryAddress($country));
            static::fail('Expected UnshippableException');
        } catch (UnshippableException $e) {
            static::assertSame([$country, $titles], [$e->getCountry(), $e->getTitles()]);
        }
    }

    #[Override]
    protected function setUp(): void
    {
        $this->setUpDatabase();
        $this->seedRateTable();
        foreach ([1 => 1, 2 => 2, 3 => 3, 4 => null] as $variant => $class) {
            $this->insert('item', ['title' => "Item {$variant}"]);
            $this->insert('item_variant', [
                'item_id'           => $variant,
                'price'             => 1_000,
                'shipping_class_id' => $class,
            ]);
        }

        $this->shipping = new RateTableShipping(
            new ItemVariantRepository($this->em, $this->adapter, TypeRegistry::withDefaults()),
            new ShippingZoneCountryRepository($this->em),
            new ShippingRateRepository($this->em),
        );
    }

    /**
     * @param array<int, int> $cart quantities by variant id
     *
     * @return list<PurchaseItem>
     */
    private function items(array $cart): array
    {
        $items = [];
        foreach ($cart as $variant => $quantity) {
            $items[] = CommerceFactory::purchaseItem($variant, "Item {$variant}", 1_000, $quantity);
        }

        return $items;
    }
}
