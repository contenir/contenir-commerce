<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tax;

use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Money\TaxRate;
use Contenir\Commerce\Order\DeliveryAddress;
use Override;

use function preg_match;
use function sprintf;
use function strtoupper;

/**
 * The standard tax rule: the configured rate for delivery in the home
 * country, and none for delivery anywhere else (an export). An order that
 * is not shipped, and a cart without an address, take the configured rate.
 *
 * @api
 */
final readonly class HomeCountryTaxRule implements TaxRuleInterface
{
    public const string DEFAULT_HOME_COUNTRY = 'AU';

    /**
     * The home country's two-letter code, in upper case.
     */
    public string $homeCountry;

    /**
     * @param string $homeCountry a two-letter country code, in either case
     *
     * @throws InvalidArgumentException When the home country is not two letters.
     */
    public function __construct(
        public TaxRate $rate,
        string $homeCountry = self::DEFAULT_HOME_COUNTRY,
    ) {
        if (1 !== preg_match('/^[A-Za-z]{2}$/D', $homeCountry)) {
            throw new InvalidArgumentException(sprintf(
                'A home country must be a two-letter code, got "%s"',
                $homeCountry,
            ));
        }

        $this->homeCountry = strtoupper($homeCountry);
    }

    #[Override]
    public function rateFor(?DeliveryAddress $address): TaxRate
    {
        return null === $address || $this->homeCountry === $address->country ? $this->rate : TaxRate::none();
    }
}
