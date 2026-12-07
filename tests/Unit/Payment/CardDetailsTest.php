<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Unit\Payment;

use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Exception\SensitiveDataException;
use Contenir\Commerce\Payment\CardDetails;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SensitiveParameterValue;

use function array_map;
use function json_encode;
use function print_r;
use function serialize;

#[Group('unit')]
final class CardDetailsTest extends TestCase
{
    /**
     * @return array<string, array{callable(): CardDetails, string}>
     */
    public static function invalidCardProvider(): array
    {
        return [
            'blank holder name'        => [
                static fn(): CardDetails => new CardDetails(' ', '4111111111111111', 12, 2030, '123'),
                'The cardholder name is required',
            ],
            'eleven digits'            => [
                static fn(): CardDetails => new CardDetails('Avery', '41111111111', 12, 2030, '123'),
                'The card number must be 12 to 19 digits',
            ],
            'twenty digits'            => [
                static fn(): CardDetails => new CardDetails('Avery', '41111111111111111111', 12, 2030, '123'),
                'The card number must be 12 to 19 digits',
            ],
            'letter before the digits' => [
                static fn(): CardDetails => new CardDetails('Avery', 'x4111111111111111', 12, 2030, '123'),
                'The card number must be 12 to 19 digits',
            ],
            'letter after the digits'  => [
                static fn(): CardDetails => new CardDetails('Avery', '4111111111111111x', 12, 2030, '123'),
                'The card number must be 12 to 19 digits',
            ],
            'trailing newline'         => [
                static fn(): CardDetails => new CardDetails('Avery', "4111111111111111\n", 12, 2030, '123'),
                'The card number must be 12 to 19 digits',
            ],
            'month 0'                  => [
                static fn(): CardDetails => new CardDetails('Avery', '4111111111111111', 0, 2030, '123'),
                'The expiry month must be 1 to 12',
            ],
            'month 13'                 => [
                static fn(): CardDetails => new CardDetails('Avery', '4111111111111111', 13, 2030, '123'),
                'The expiry month must be 1 to 12',
            ],
            'two-digit year'           => [
                static fn(): CardDetails => new CardDetails('Avery', '4111111111111111', 12, 30, '123'),
                'The expiry year must have four digits',
            ],
            'year 1999'                => [
                static fn(): CardDetails => new CardDetails('Avery', '4111111111111111', 12, 1999, '123'),
                'The expiry year must have four digits',
            ],
            'five-digit year'          => [
                static fn(): CardDetails => new CardDetails('Avery', '4111111111111111', 12, 10_000, '123'),
                'The expiry year must have four digits',
            ],
            'two-digit cvn'            => [
                static fn(): CardDetails => new CardDetails('Avery', '4111111111111111', 12, 2030, '12'),
                'The card verification number must be 3 or 4 digits',
            ],
            'five-digit cvn'           => [
                static fn(): CardDetails => new CardDetails('Avery', '4111111111111111', 12, 2030, '12345'),
                'The card verification number must be 3 or 4 digits',
            ],
            'letter before the cvn'    => [
                static fn(): CardDetails => new CardDetails('Avery', '4111111111111111', 12, 2030, 'x123'),
                'The card verification number must be 3 or 4 digits',
            ],
            'letter after the cvn'     => [
                static fn(): CardDetails => new CardDetails('Avery', '4111111111111111', 12, 2030, '123x'),
                'The card verification number must be 3 or 4 digits',
            ],
        ];
    }

    /**
     * @return array<string, array{string, int, int, string}>
     */
    public static function validEdgeProvider(): array
    {
        return [
            'twelve digits, month 1, year 2000, three-digit cvn'   => ['411111111111', 1, 2000, '123'],
            'nineteen digits, month 12, year 9999, four-digit cvn' => ['4111111111111111111', 12, 9_999, '1234'],
        ];
    }

    #[Test]
    public function itDumpsWithOnlyTheLastFourDigits(): void
    {
        static::assertSame(
            "Contenir\\Commerce\\Payment\\CardDetails Object\n(\n    [lastFour] => 1234\n)\n",
            print_r($this->card(), return: true),
        );
    }

    #[Test]
    public function itEncodesToJsonWithOnlyTheLastFourDigits(): void
    {
        static::assertSame('{"lastFour":"1234"}', json_encode($this->card()));
    }

    #[Test]
    public function itIsNeverSerialised(): void
    {
        $this->expectExceptionObject(SensitiveDataException::notSerializable(CardDetails::class));

        serialize($this->card());
    }

    #[Test]
    public function itKeepsTheDigitsOfTheNumberAndTheTrimmedNameAndCvn(): void
    {
        $card = new CardDetails('  Avery Buyer ', '4000 0566-5566 1234', 7, 2031, ' 987 ');

        static::assertSame(
            ['Avery Buyer', '4000056655661234', 7, 2031, '987', '1234'],
            [
                $card->holderName(),
                $card->number(),
                $card->expiryMonth(),
                $card->expiryYear(),
                $card->cvn(),
                $card->lastFour(),
            ],
        );
    }

    #[DataProvider('invalidCardProvider')]
    #[Test]
    /**
     * @param callable(): CardDetails $card
     */
    public function itRefusesAMalformedFieldWithoutQuotingIt(callable $card, string $message): void
    {
        $this->expectExceptionObject(new InvalidArgumentException($message));

        $card();
    }

    #[DataProvider('validEdgeProvider')]
    #[Test]
    public function itTakesEveryFieldAtTheEdgeOfItsRange(string $number, int $month, int $year, string $cvn): void
    {
        $card = new CardDetails('Avery', $number, $month, $year, $cvn);

        static::assertSame([$number, $month, $year, $cvn], [
            $card->number(),
            $card->expiryMonth(),
            $card->expiryYear(),
            $card->cvn(),
        ]);
    }

    #[Test]
    public function stackTracesShowItsFieldsRedacted(): void
    {
        try {
            new CardDetails('Avery Buyer', '4111111111111111', 13, 2030, '123');
            static::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            $arguments = $e->getTrace()[0]['args'] ?? [];
        }

        static::assertSame(
            [true, true, true, true, true],
            array_map(static fn(mixed $argument): bool => $argument instanceof SensitiveParameterValue, $arguments),
        );
    }

    private function card(): CardDetails
    {
        return new CardDetails('Avery Buyer', '4000056655661234', 12, 2030, '123');
    }
}
