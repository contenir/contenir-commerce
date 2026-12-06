<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Unit\Order;

use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Order\DeliveryAddress;
use Contenir\Commerce\Tests\TestAsset\Factory\CommerceFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function sprintf;

#[Group('unit')]
final class DeliveryAddressTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function malformedCountryProvider(): array
    {
        return [
            'empty'          => [''],
            'one letter'     => ['A'],
            'three letters'  => ['AUS'],
            'a digit'        => ['A1'],
            'a space'        => ['A '],
            'a new line'     => ["AU\n"],
            'a leading line' => ["\nAU"],
        ];
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function missingFieldProvider(): array
    {
        return [
            'no name'       => ['', '12 Wharf Road', 'Fitzroy'],
            'no first line' => ['Avery Buyer', '', 'Fitzroy'],
            'no suburb'     => ['Avery Buyer', '12 Wharf Road', ''],
        ];
    }

    #[Test]
    public function emptyOptionalLinesAreStoredAsNull(): void
    {
        $address = new DeliveryAddress('Avery Buyer', '12 Wharf Road', '', 'Auckland', '', '', 'NZ');

        static::assertSame([null, null, null], [$address->addressLine2, $address->state, $address->postcode]);
    }

    #[Test]
    public function keepsEveryLineAsGiven(): void
    {
        $address = CommerceFactory::deliveryAddress();

        static::assertSame(
            ['Avery Buyer', '12 Wharf Road', 'Unit 4', 'Fitzroy', 'VIC', '3065', 'AU'],
            [
                $address->name,
                $address->addressLine1,
                $address->addressLine2,
                $address->suburb,
                $address->state,
                $address->postcode,
                $address->country,
            ],
        );
    }

    #[Test]
    public function missingOptionalLinesStayNull(): void
    {
        $address = new DeliveryAddress('Avery Buyer', '12 Wharf Road', null, 'Auckland', null, null, 'NZ');

        static::assertSame([null, null, null], [$address->addressLine2, $address->state, $address->postcode]);
    }

    #[DataProvider('malformedCountryProvider')]
    #[Test]
    public function rejectsACountryThatIsNotTwoLetters(string $country): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('A delivery country must be a two-letter code, got "%s"', $country));

        new DeliveryAddress('Avery Buyer', '12 Wharf Road', null, 'Fitzroy', null, null, $country);
    }

    #[DataProvider('missingFieldProvider')]
    #[Test]
    public function requiresANameAFirstLineAndASuburb(string $name, string $line1, string $suburb): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A delivery address needs a name, a first line and a suburb');

        new DeliveryAddress($name, $line1, null, $suburb, null, null, 'AU');
    }

    #[Test]
    public function storesTheCountryInUpperCase(): void
    {
        static::assertSame('XK', CommerceFactory::deliveryAddress('xk')->country);
    }
}
