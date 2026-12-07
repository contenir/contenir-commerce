<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Unit\Tax;

use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Money\TaxRate;
use Contenir\Commerce\Order\DeliveryAddress;
use Contenir\Commerce\Tax\HomeCountryTaxRule;
use Contenir\Commerce\Tests\TestAsset\Factory\CommerceFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function sprintf;

#[Group('unit')]
final class HomeCountryTaxRuleTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function malformedCountryProvider(): array
    {
        return [
            'empty'         => [''],
            'one letter'    => ['A'],
            'three letters' => ['AUS'],
            'a digit'       => ['A1'],
            'a newline'     => ["AU\n"],
        ];
    }

    /**
     * @return array<string, array{?DeliveryAddress, int}>
     */
    public static function rateProvider(): array
    {
        return [
            'no address yet, or not shipped' => [null, 150_000],
            'delivery at home'               => [CommerceFactory::deliveryAddress('NZ'), 150_000],
            'delivery at home, lower case'   => [CommerceFactory::deliveryAddress('nz'), 150_000],
            'an export'                      => [CommerceFactory::deliveryAddress('AU'), 0],
        ];
    }

    #[DataProvider('malformedCountryProvider')]
    #[Test]
    public function aHomeCountryThatIsNotTwoLettersIsRefused(string $country): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('A home country must be a two-letter code, got "%s"', $country));

        new HomeCountryTaxRule(TaxRate::gst(), $country);
    }

    #[Test]
    public function australiaAtTheConfiguredRateIsTheDefault(): void
    {
        $rule = new HomeCountryTaxRule(TaxRate::gst());

        static::assertSame(
            ['AU', 100_000, 0],
            [
                $rule->homeCountry,
                $rule->rateFor(CommerceFactory::deliveryAddress('AU'))->partsPerMillion,
                $rule->rateFor(CommerceFactory::deliveryAddress('NZ'))->partsPerMillion,
            ],
        );
    }

    #[Test]
    public function theHomeCountryIsHeldInUpperCase(): void
    {
        static::assertSame('NZ', (new HomeCountryTaxRule(TaxRate::gst(), 'nz'))->homeCountry);
    }

    #[DataProvider('rateProvider')]
    #[Test]
    public function theRateFollowsTheDeliveryCountry(?DeliveryAddress $address, int $partsPerMillion): void
    {
        $rule = new HomeCountryTaxRule(TaxRate::fromPercent(15), 'nz');

        static::assertSame($partsPerMillion, $rule->rateFor($address)->partsPerMillion);
    }
}
