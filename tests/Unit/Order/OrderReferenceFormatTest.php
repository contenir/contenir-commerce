<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Unit\Order;

use Contenir\Commerce\Order\OrderReferenceFormat;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
final class OrderReferenceFormatTest extends TestCase
{
    /**
     * @return array<string, array{OrderReferenceFormat, string}>
     */
    public static function pendingProvider(): array
    {
        return [
            'prefix, year and id' => [OrderReferenceFormat::PrefixYearId, 'GG-PENDING'],
            'padded id'           => [OrderReferenceFormat::PaddedId, 'PENDING'],
        ];
    }

    /**
     * @return array<string, array{OrderReferenceFormat, int, string}>
     */
    public static function referenceProvider(): array
    {
        return [
            'prefix, year and a short id' => [OrderReferenceFormat::PrefixYearId, 42, 'GG-2027-0042'],
            'prefix, year and a long id'  => [OrderReferenceFormat::PrefixYearId, 123_456, 'GG-2027-123456'],
            'a short id padded to 8'      => [OrderReferenceFormat::PaddedId, 4_321, '00004321'],
            'an id longer than 8 digits'  => [OrderReferenceFormat::PaddedId, 123_456_789, '123456789'],
        ];
    }

    #[DataProvider('pendingProvider')]
    #[Test]
    public function anOrderWithoutAnIdCarriesAPlaceholder(OrderReferenceFormat $format, string $expected): void
    {
        static::assertSame($expected, $format->pending('GG'));
    }

    #[DataProvider('referenceProvider')]
    #[Test]
    public function theReferenceIsBuiltFromTheOrderId(
        OrderReferenceFormat $format,
        int $orderId,
        string $expected,
    ): void {
        static::assertSame($expected, $format->reference('GG', $orderId, new DateTimeImmutable('2027-01-02 08:00:00')));
    }
}
