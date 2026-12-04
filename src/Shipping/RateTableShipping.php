<?php

declare(strict_types=1);

namespace Contenir\Commerce\Shipping;

use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Exception\OverflowException;
use Contenir\Commerce\Exception\UnshippableException;
use Contenir\Commerce\Model\Entity\ShippingRateEntity;
use Contenir\Commerce\Model\Repository\ItemVariantRepository;
use Contenir\Commerce\Model\Repository\ShippingRateRepository;
use Contenir\Commerce\Model\Repository\ShippingZoneCountryRepository;
use Contenir\Commerce\Order\DeliveryAddress;
use Contenir\Commerce\Order\PurchaseItem;
use Contenir\Db\Model\Exception\ExceptionInterface as DbModelException;
use Override;

use function array_map;

/**
 * The standard shipping rates: a table of shipping zones (each a set of
 * countries), shipping classes (what a variant ships as) and one rate per
 * class and zone, with a first-item and an each-additional price. It
 * offers one option, labelled ShippingOption::DEFAULT_LABEL and priced by
 * the CombinedParcel rule.
 *
 * A cart cannot be shipped when the address's country is in no zone, or
 * when an item's variant has no shipping class, or no rate for the zone.
 *
 * @api
 */
final readonly class RateTableShipping implements ShippingRateInterface
{
    public function __construct(
        private ItemVariantRepository $variants,
        private ShippingZoneCountryRepository $countries,
        private ShippingRateRepository $rates,
    ) {}

    /**
     * @param list<PurchaseItem> $items
     *
     * @return non-empty-list<ShippingOption>
     *
     * @throws UnshippableException When an item cannot be shipped to the address.
     * @throws OverflowException When the charge exceeds the integer range of cents.
     * @throws InvalidArgumentException When a stored price is negative.
     * @throws DbModelException
     */
    #[Override]
    public function optionsFor(array $items, DeliveryAddress $address): array
    {
        $zone = $this->countries->findOneByCountryCode($address->country)?->shippingZoneId;
        if (null === $zone) {
            throw UnshippableException::forTitles(
                $address->country,
                array_map(static fn(PurchaseItem $item): string => $item->title, $items),
            );
        }

        $units = [];
        $lost  = [];
        foreach ($items as $item) {
            $rate = $this->rateFor($item, $zone);
            if (null === $rate) {
                $lost[] = $item->title;
                continue;
            }

            $units[] = new RatedUnits($rate->getFirstItem(), $rate->getEachAdditional(), $item->quantity);
        }

        if ([] !== $lost) {
            throw UnshippableException::forTitles($address->country, $lost);
        }

        return [new ShippingOption(ShippingOption::DEFAULT_LABEL, CombinedParcel::charge($units))];
    }

    /**
     * @throws DbModelException
     */
    private function rateFor(PurchaseItem $item, int $zone): ?ShippingRateEntity
    {
        $class = $this->variants->find($item->itemVariantId)?->shippingClassId;

        return null === $class ? null : $this->rates->findOneByClassAndZone($class, $zone);
    }
}
