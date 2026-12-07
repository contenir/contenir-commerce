<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\TestAsset\Order;

use Contenir\Commerce\Config\CommerceSettings;
use Contenir\Commerce\Model\Repository\ItemRepository;
use Contenir\Commerce\Model\Repository\ItemVariantRepository;
use Contenir\Commerce\Model\Repository\OrderItemRepository;
use Contenir\Commerce\Model\Repository\OrderRepository;
use Contenir\Commerce\Model\Repository\ShippingRateRepository;
use Contenir\Commerce\Model\Repository\ShippingZoneCountryRepository;
use Contenir\Commerce\Model\Repository\VoucherRepository;
use Contenir\Commerce\Money\TaxRate;
use Contenir\Commerce\Order\CheckoutService;
use Contenir\Commerce\Order\CompletionService;
use Contenir\Commerce\Order\DirectChargeService;
use Contenir\Commerce\Order\ItemInventory;
use Contenir\Commerce\Order\OrderPricing;
use Contenir\Commerce\Order\OrderStore;
use Contenir\Commerce\Order\PurchaseItemCheck;
use Contenir\Commerce\Order\Refunder;
use Contenir\Commerce\Payment\DirectChargeGatewayInterface;
use Contenir\Commerce\Payment\PaymentGatewayInterface;
use Contenir\Commerce\Shipping\RateTableShipping;
use Contenir\Commerce\Tax\HomeCountryTaxRule;
use Contenir\Commerce\Tests\TestAsset\Event\RecordingEventDispatcher;
use Contenir\Db\Model\EntityManager;
use Contenir\Db\Model\Type\TypeRegistry;
use PDO;
use PhpDb\Adapter\Adapter;
use PhpDb\Sqlite\AdapterPlatform;
use PhpDb\Sqlite\Pdo\Connection;
use PhpDb\Sqlite\Pdo\Driver;
use Psr\Clock\ClockInterface;

/**
 * One request's order services on its own database connection and its own
 * EntityManager, as a separate PHP process handling a webhook or a card
 * form would have,
 * with a dispatcher of its own that records the events it dispatches.
 */
final readonly class CommerceProcess
{
    public ItemVariantRepository $variants;

    public OrderRepository $orders;

    public CheckoutService $checkout;

    public CompletionService $completion;

    public DirectChargeService $charging;

    public RecordingEventDispatcher $events;

    public function __construct(
        string $dsn,
        PaymentGatewayInterface $gateway,
        DirectChargeGatewayInterface $directCharges,
        ClockInterface $clock,
    ) {
        $pdo = new PDO($dsn);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $driver  = new Driver(connection: new Connection($pdo));
        $adapter = new Adapter($driver, new AdapterPlatform($driver));
        $em      = new EntityManager($adapter);

        $this->variants = new ItemVariantRepository($em, $adapter, TypeRegistry::withDefaults());
        $this->orders   = new OrderRepository($em, adapter: $adapter);
        $store          = new OrderStore($em, $this->orders, new OrderItemRepository($em), $clock);
        $vouchers       = new VoucherRepository($em, $adapter, TypeRegistry::withDefaults());
        $inventory      = new ItemInventory(new ItemRepository($em), $this->variants, $vouchers);
        $this->checkout = new CheckoutService(
            $store,
            $inventory,
            new PurchaseItemCheck(),
            $gateway,
            new CommerceSettings(),
            new OrderPricing(
                new RateTableShipping(
                    $this->variants,
                    new ShippingZoneCountryRepository($em),
                    new ShippingRateRepository($em),
                ),
                new HomeCountryTaxRule(TaxRate::gst()),
                $clock,
            ),
            $vouchers,
        );
        $this->events     = new RecordingEventDispatcher();
        $this->completion = new CompletionService(
            $store,
            $inventory,
            new Refunder($gateway),
            $gateway,
            $this->events,
        );
        $this->charging = new DirectChargeService(
            $store,
            $this->orders,
            $inventory,
            $directCharges,
            new CommerceSettings(),
            $this->events,
        );
    }
}
