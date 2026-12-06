<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Trait;

use function sprintf;

/**
 * A small rate table, for a class that also uses SqliteDatabaseTrait:
 *
 * | Class     | Domestic (AU)   | Overseas (NZ, GB) |
 * | --------- | --------------- | ----------------- |
 * | 1 Book    | 10.00 / 5.00    | 30.00 / 15.00     |
 * | 2 Print   | free            | 60.00 / 20.00     |
 * | 3 Merch   | 8.00 / 0.00     | no rate           |
 *
 * Each cell is first item / each additional. Call seedRateTable() from
 * setUp().
 */
trait RateTableTrait
{
    /**
     * Give a variant a shipping class, behind the entity manager's back.
     */
    private function classify(int $itemVariantId, int $shippingClassId): void
    {
        $this->updateBehindTheManager(sprintf(
            'UPDATE item_variant SET shipping_class_id = %d WHERE item_variant_id = %d',
            $shippingClassId,
            $itemVariantId,
        ));
    }

    private function seedRateTable(): void
    {
        foreach (['Domestic' => ['AU'], 'Overseas' => ['NZ', 'GB']] as $zone => $countries) {
            $this->insert('shipping_zone', ['name' => $zone]);
            $zoneId = $this->rowCount('shipping_zone');
            foreach ($countries as $country) {
                $this->insert('shipping_zone_country', ['shipping_zone_id' => $zoneId, 'country_code' => $country]);
            }
        }

        foreach (['Book', 'Print', 'Merch'] as $class) {
            $this->insert('shipping_class', ['name' => $class]);
        }

        foreach ([[1, 1, 1_000, 500], [1, 2, 3_000, 1_500], [2, 1, 0, 0], [2, 2, 6_000, 2_000], [3, 1, 800, 0]] as [
            $class,
            $zone,
            $first,
            $additional,
        ]) {
            $this->insert('shipping_rate', [
                'shipping_class_id' => $class,
                'shipping_zone_id'  => $zone,
                'first_item'        => $first,
                'each_additional'   => $additional,
            ]);
        }
    }
}
