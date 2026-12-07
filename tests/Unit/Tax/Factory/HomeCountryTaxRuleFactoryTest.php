<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Unit\Tax\Factory;

use Contenir\Commerce\Config\CommerceSettings;
use Contenir\Commerce\Exception\ConfigurationException;
use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Tax\Factory\HomeCountryTaxRuleFactory;
use Contenir\Commerce\Tax\HomeCountryTaxRule;
use Contenir\Commerce\Tests\TestAsset\Container\ArrayContainer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
final class HomeCountryTaxRuleFactoryTest extends TestCase
{
    /**
     * @param array<string, mixed> $commerce
     */
    private static function rule(array $commerce): HomeCountryTaxRule
    {
        return (new HomeCountryTaxRuleFactory())(new ArrayContainer([
            'config'                => ['contenir_commerce' => $commerce],
            CommerceSettings::class => new CommerceSettings(taxRate: 15),
        ]));
    }

    #[Test]
    public function aHomeCountryThatIsNoStringIsRefused(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Config "contenir_commerce.home_country" must be a string, got int');

        self::rule(['home_country' => 64]);
    }

    #[Test]
    public function aHomeCountryThatIsNotACountryCodeIsRefusedNamingItsKey(): void
    {
        try {
            self::rule(['home_country' => 'NZL']);
            static::fail('Expected ConfigurationException');
        } catch (ConfigurationException $e) {
            static::assertSame(
                [
                    'Config "contenir_commerce.home_country" must be a two-letter country code, got "NZL"',
                    InvalidArgumentException::class,
                ],
                [$e->getMessage(), $e->getPrevious() === null ? null : $e->getPrevious()::class],
            );
        }
    }

    #[Test]
    public function theConfiguredRateAppliesInTheConfiguredHomeCountry(): void
    {
        $rule = self::rule(['home_country' => 'nz']);

        static::assertSame(['NZ', 150_000], [$rule->homeCountry, $rule->rate->partsPerMillion]);
    }

    #[Test]
    public function withoutAHomeCountryItIsAustralia(): void
    {
        static::assertSame('AU', self::rule([])->homeCountry);
    }
}
