<?php

declare(strict_types=1);

namespace Contenir\Commerce\Exception;

use RuntimeException;

use function implode;
use function sprintf;

/**
 * One or more items in a cart cannot be shipped to the delivery address's
 * country: the country is in no shipping zone, or an item has no shipping
 * rate there.
 *
 * @api
 */
final class UnshippableException extends RuntimeException implements ExceptionInterface
{
    /**
     * @param list<string> $titles
     */
    private function __construct(
        string $message,
        private readonly string $country,
        private readonly array $titles,
    ) {
        parent::__construct($message);
    }

    /**
     * @param list<string> $titles
     */
    public static function forTitles(string $country, array $titles): self
    {
        return new self(sprintf('Cannot be shipped to %s: %s', $country, implode(', ', $titles)), $country, $titles);
    }

    /**
     * The two-letter code of the country the items cannot be shipped to.
     */
    public function getCountry(): string
    {
        return $this->country;
    }

    /**
     * @return list<string>
     */
    public function getTitles(): array
    {
        return $this->titles;
    }
}
