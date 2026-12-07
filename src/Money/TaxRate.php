<?php

declare(strict_types=1);

namespace Contenir\Commerce\Money;

use Contenir\Commerce\Exception\InvalidArgumentException;

use function is_finite;
use function round;
use function sprintf;
use function var_export;

/**
 * A tax rate held as an integer number of parts per million of the
 * pre-tax amount, so that tax arithmetic never passes through a float: 10%
 * is 100,000 parts per million. A percentage is honoured to four decimal
 * places; finer rates are rounded to the nearest part per million.
 *
 * @api
 */
final readonly class TaxRate
{
    /**
     * The pre-tax amount, in parts.
     */
    public const int PARTS_PER_MILLION = 1_000_000;

    private const int PARTS_PER_PERCENT = 10_000;

    private const int GST_PARTS_PER_MILLION = 100_000;

    private const int MAX_PERCENT = 100;

    private const int MAX_PARTS_PER_MILLION = 1_000_000;

    private function __construct(
        public int $partsPerMillion,
    ) {}

    /**
     * A rate as stored: an order's tax_rate column, say.
     *
     * @throws InvalidArgumentException When the rate is not from 0 to 1,000,000 parts per million (0% to 100%).
     */
    public static function fromPartsPerMillion(int $partsPerMillion): self
    {
        if ($partsPerMillion < 0 || $partsPerMillion > self::MAX_PARTS_PER_MILLION) {
            throw new InvalidArgumentException(sprintf(
                'A tax rate must be from 0 to %d parts per million, got %d',
                self::MAX_PARTS_PER_MILLION,
                $partsPerMillion,
            ));
        }

        return new self($partsPerMillion);
    }

    /**
     * @throws InvalidArgumentException When the rate is not a finite percentage from 0 to 100.
     */
    public static function fromPercent(int|float $percent): self
    {
        if (! is_finite($percent) || $percent < 0 || $percent > self::MAX_PERCENT) {
            throw new InvalidArgumentException(sprintf(
                'A tax rate must be a percentage from 0 to %d, got %s',
                self::MAX_PERCENT,
                var_export($percent, return: true),
            ));
        }

        return new self((int) round($percent * self::PARTS_PER_PERCENT));
    }

    /**
     * Australian GST, 10%: the package default.
     */
    public static function gst(): self
    {
        return new self(self::GST_PARTS_PER_MILLION);
    }

    /**
     * No tax: an export, say.
     */
    public static function none(): self
    {
        return new self(0);
    }

    public function equals(self $other): bool
    {
        return $this->partsPerMillion === $other->partsPerMillion;
    }

    public function isNone(): bool
    {
        return 0 === $this->partsPerMillion;
    }
}
