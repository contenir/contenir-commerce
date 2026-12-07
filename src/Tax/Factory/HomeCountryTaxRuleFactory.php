<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tax\Factory;

use Contenir\Commerce\Config\CommerceSettings;
use Contenir\Commerce\Config\ConfigReader;
use Contenir\Commerce\Container\ServiceLocator;
use Contenir\Commerce\Exception\ConfigurationException;
use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Tax\HomeCountryTaxRule;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;

/**
 * Builds the HomeCountryTaxRule from the configured tax rate and
 * "contenir_commerce.home_country" (AU by default).
 *
 * @api
 */
final class HomeCountryTaxRuleFactory
{
    /**
     * @throws ConfigurationException When a service has the wrong type, or the home country is not two letters.
     * @throws ContainerExceptionInterface
     */
    public function __invoke(ContainerInterface $container): HomeCountryTaxRule
    {
        $homeCountry = ConfigReader::fromContainer($container)->string(
            'home_country',
            HomeCountryTaxRule::DEFAULT_HOME_COUNTRY,
        );

        try {
            return new HomeCountryTaxRule(
                ServiceLocator::get($container, CommerceSettings::class)->taxRate,
                $homeCountry,
            );
        } catch (InvalidArgumentException $e) {
            throw ConfigurationException::invalidSetting(
                ConfigReader::SECTION . '.home_country',
                'a two-letter country code',
                $homeCountry,
                $e,
            );
        }
    }
}
