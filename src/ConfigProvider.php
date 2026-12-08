<?php

declare(strict_types=1);

namespace Contenir\Commerce;

use Contenir\Commerce\Cart\CartCheckout;
use Contenir\Commerce\Cart\CartEditor;
use Contenir\Commerce\Cart\CartPricer;
use Contenir\Commerce\Cart\Factory\CartCheckoutFactory;
use Contenir\Commerce\Cart\Factory\CartEditorFactory;
use Contenir\Commerce\Cart\Factory\CartPricerFactory;
use Contenir\Commerce\Clock\SystemClock;
use Contenir\Commerce\Config\CommerceSettings;
use Contenir\Commerce\Config\Factory\CommerceSettingsFactory;
use Contenir\Commerce\Model\Repository\EmailLogRepository;
use Contenir\Commerce\Model\Repository\Factory\RepositoryFactory;
use Contenir\Commerce\Model\Repository\ItemRepository;
use Contenir\Commerce\Model\Repository\ItemVariantRepository;
use Contenir\Commerce\Model\Repository\OrderItemRepository;
use Contenir\Commerce\Model\Repository\OrderRepository;
use Contenir\Commerce\Model\Repository\QueuedOrderEmailRepository;
use Contenir\Commerce\Model\Repository\ShippingClassRepository;
use Contenir\Commerce\Model\Repository\ShippingRateRepository;
use Contenir\Commerce\Model\Repository\ShippingZoneCountryRepository;
use Contenir\Commerce\Model\Repository\ShippingZoneRepository;
use Contenir\Commerce\Model\Repository\VoucherRepository;
use Contenir\Commerce\Order\CheckoutService;
use Contenir\Commerce\Order\CompletionService;
use Contenir\Commerce\Order\DirectChargeService;
use Contenir\Commerce\Order\Email\OrderEmailQueue;
use Contenir\Commerce\Order\Factory\CheckoutServiceFactory;
use Contenir\Commerce\Order\Factory\CompletionServiceFactory;
use Contenir\Commerce\Order\Factory\DirectChargeServiceFactory;
use Contenir\Commerce\Order\Factory\FulfilmentServiceFactory;
use Contenir\Commerce\Order\Factory\ItemInventoryFactory;
use Contenir\Commerce\Order\Factory\OrderEmailQueueFactory;
use Contenir\Commerce\Order\Factory\OrderManagerFactory;
use Contenir\Commerce\Order\Factory\OrderPricingFactory;
use Contenir\Commerce\Order\Factory\OrderStoreFactory;
use Contenir\Commerce\Order\Factory\RefunderFactory;
use Contenir\Commerce\Order\FulfilmentService;
use Contenir\Commerce\Order\ItemInventory;
use Contenir\Commerce\Order\OrderManager;
use Contenir\Commerce\Order\OrderPricing;
use Contenir\Commerce\Order\OrderStore;
use Contenir\Commerce\Order\PurchaseItemCheck;
use Contenir\Commerce\Order\Refunder;
use Contenir\Commerce\Payment\Factory\StripeGatewayFactory;
use Contenir\Commerce\Payment\PaymentGatewayInterface;
use Contenir\Commerce\Shipping\Factory\RateTableShippingFactory;
use Contenir\Commerce\Shipping\ShippingRateInterface;
use Contenir\Commerce\Tax\Factory\HomeCountryTaxRuleFactory;
use Contenir\Commerce\Tax\TaxRuleInterface;
use Psr\Clock\ClockInterface;

/**
 * Registers the commerce services under "dependencies", the key Mezzio and
 * laminas-config-aggregator setups read; Module exposes the same services
 * to laminas-mvc. contenir-db-model's own ConfigProvider supplies the
 * EntityManager the repositories and order services need.
 *
 * @psalm-type ServiceConfig = array{
 *     aliases: array<class-string, class-string>,
 *     invokables: array<class-string, class-string>,
 *     factories: array<class-string, class-string>
 * }
 *
 * @api
 */
final class ConfigProvider
{
    /**
     * @return ServiceConfig
     */
    public function getDependencies(): array
    {
        return [
            'aliases'    => [
                ClockInterface::class => SystemClock::class,
            ],
            'invokables' => [
                SystemClock::class       => SystemClock::class,
                PurchaseItemCheck::class => PurchaseItemCheck::class,
            ],
            'factories'  => [
                ItemRepository::class                => RepositoryFactory::class,
                ItemVariantRepository::class         => RepositoryFactory::class,
                OrderRepository::class               => RepositoryFactory::class,
                OrderItemRepository::class           => RepositoryFactory::class,
                EmailLogRepository::class            => RepositoryFactory::class,
                QueuedOrderEmailRepository::class    => RepositoryFactory::class,
                ShippingZoneRepository::class        => RepositoryFactory::class,
                ShippingZoneCountryRepository::class => RepositoryFactory::class,
                ShippingClassRepository::class       => RepositoryFactory::class,
                ShippingRateRepository::class        => RepositoryFactory::class,
                VoucherRepository::class             => RepositoryFactory::class,
                CheckoutService::class               => CheckoutServiceFactory::class,
                CompletionService::class             => CompletionServiceFactory::class,
                DirectChargeService::class           => DirectChargeServiceFactory::class,
                FulfilmentService::class             => FulfilmentServiceFactory::class,
                OrderEmailQueue::class               => OrderEmailQueueFactory::class,
                OrderManager::class                  => OrderManagerFactory::class,
                OrderStore::class                    => OrderStoreFactory::class,
                ItemInventory::class                 => ItemInventoryFactory::class,
                Refunder::class                      => RefunderFactory::class,
                PaymentGatewayInterface::class       => StripeGatewayFactory::class,
                CommerceSettings::class              => CommerceSettingsFactory::class,
                ShippingRateInterface::class         => RateTableShippingFactory::class,
                TaxRuleInterface::class              => HomeCountryTaxRuleFactory::class,
                OrderPricing::class                  => OrderPricingFactory::class,
                CartEditor::class                    => CartEditorFactory::class,
                CartPricer::class                    => CartPricerFactory::class,
                CartCheckout::class                  => CartCheckoutFactory::class,
            ],
        ];
    }

    /**
     * @return array{dependencies: ServiceConfig}
     */
    public function __invoke(): array
    {
        return ['dependencies' => $this->getDependencies()];
    }
}
