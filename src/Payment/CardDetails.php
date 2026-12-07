<?php

declare(strict_types=1);

namespace Contenir\Commerce\Payment;

use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Exception\SensitiveDataException;
use JsonSerializable;
use Override;
use SensitiveParameter;

use function preg_match;
use function str_replace;
use function substr;
use function trim;

/**
 * A card as the buyer typed it, on its way to a direct-charge gateway. It is
 * never stored: it cannot be serialised (so it cannot reach a session or a
 * cache), it encodes to JSON and dumps with only the last four digits, and
 * every parameter that carries it is marked #[SensitiveParameter], so stack
 * traces show it redacted. Validation messages never quote what was typed.
 *
 * @api
 */
final readonly class CardDetails implements JsonSerializable
{
    private string $holderName;

    private string $number;

    private string $cvn;

    /**
     * @param string $number spaces and hyphens are ignored
     * @param int    $expiryMonth 1 to 12
     * @param int    $expiryYear four digits
     *
     * @throws InvalidArgumentException When a field is malformed; the message names the field, never its value.
     */
    public function __construct(
        #[SensitiveParameter]
        string $holderName,
        #[SensitiveParameter]
        string $number,
        #[SensitiveParameter]
        private int $expiryMonth,
        #[SensitiveParameter]
        private int $expiryYear,
        #[SensitiveParameter]
        string $cvn,
    ) {
        $this->holderName = trim($holderName);
        $this->number     = str_replace([' ', '-'], replace: '', subject: $number);
        $this->cvn        = trim($cvn);

        if ('' === $this->holderName) {
            throw new InvalidArgumentException('The cardholder name is required');
        }

        if (1 !== preg_match('/^\d{12,19}$/D', $this->number)) {
            throw new InvalidArgumentException('The card number must be 12 to 19 digits');
        }

        if ($expiryMonth < 1 || $expiryMonth > 12) {
            throw new InvalidArgumentException('The expiry month must be 1 to 12');
        }

        if ($expiryYear < 2000 || $expiryYear > 9999) {
            throw new InvalidArgumentException('The expiry year must have four digits');
        }

        if (1 !== preg_match('/^\d{3,4}$/', $this->cvn)) {
            throw new InvalidArgumentException('The card verification number must be 3 or 4 digits');
        }
    }

    public function cvn(): string
    {
        return $this->cvn;
    }

    public function expiryMonth(): int
    {
        return $this->expiryMonth;
    }

    public function expiryYear(): int
    {
        return $this->expiryYear;
    }

    public function holderName(): string
    {
        return $this->holderName;
    }

    /**
     * @return array{lastFour: string}
     */
    #[Override]
    public function jsonSerialize(): array
    {
        return ['lastFour' => $this->lastFour()];
    }

    /**
     * The last four digits of the number, which may be shown and kept.
     */
    public function lastFour(): string
    {
        return substr($this->number, -4);
    }

    /**
     * The number, digits only.
     */
    public function number(): string
    {
        return $this->number;
    }

    /**
     * @return array{lastFour: string}
     */
    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }

    /**
     * @return array<string, mixed>
     *
     * @throws SensitiveDataException Always.
     */
    public function __serialize(): array
    {
        throw SensitiveDataException::notSerializable(self::class);
    }
}
