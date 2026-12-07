<?php

declare(strict_types=1);

namespace Contenir\Commerce\Order;

use Contenir\Commerce\Exception\InvalidArgumentException;

use function preg_match;
use function sprintf;
use function strtoupper;

/**
 * The address the buyer pays from, when it differs from where the order is
 * sent. It is recorded on the order and plays no part in its price. It has
 * the shape of a DeliveryAddress: the country is a two-letter code, stored
 * in upper case and checked for its shape only, and an empty second line,
 * state or postcode is stored as null.
 *
 * @api
 */
final readonly class BillingAddress
{
    public ?string $addressLine2;

    public ?string $state;

    public ?string $postcode;

    public string $country;

    /**
     * @param string $country a two-letter country code, in either case
     *
     * @throws InvalidArgumentException When the name, first line or suburb is empty, or the country is not two letters.
     *
     * @mago-expect lint:excessive-parameter-list One parameter per line of a postal address.
     */
    public function __construct(
        public string $name,
        public string $addressLine1,
        ?string $addressLine2,
        public string $suburb,
        ?string $state,
        ?string $postcode,
        string $country,
    ) {
        if ('' === $name || '' === $addressLine1 || '' === $suburb) {
            throw new InvalidArgumentException('A billing address needs a name, a first line and a suburb');
        }

        if (1 !== preg_match('/^[A-Za-z]{2}$/D', $country)) {
            throw new InvalidArgumentException(sprintf(
                'A billing country must be a two-letter code, got "%s"',
                $country,
            ));
        }

        $this->addressLine2 = '' === $addressLine2 ? null : $addressLine2;
        $this->state        = '' === $state ? null : $state;
        $this->postcode     = '' === $postcode ? null : $postcode;
        $this->country      = strtoupper($country);
    }
}
