<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Integration\Container;

use Contenir\Commerce\Cart\Cart;
use Contenir\Commerce\Cart\CartCheckout;
use Contenir\Commerce\Cart\CartEditor;
use Contenir\Commerce\Cart\CartLineProblem;
use Contenir\Commerce\Cart\CartPricer;
use Contenir\Commerce\Clock\SystemClock;
use Contenir\Commerce\Config\CommerceSettings;
use Contenir\Commerce\ConfigProvider;
use Contenir\Commerce\Exception\CartLineRejectedException;
use Contenir\Commerce\Exception\PaymentFailedException;
use Contenir\Commerce\Model\Repository\EmailLogRepository;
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
use Contenir\Commerce\Module;
use Contenir\Commerce\Money\Money;
use Contenir\Commerce\Money\TaxRate;
use Contenir\Commerce\Order\CheckoutService;
use Contenir\Commerce\Order\CompletionOutcome;
use Contenir\Commerce\Order\CompletionService;
use Contenir\Commerce\Order\CustomerDetails;
use Contenir\Commerce\Order\DirectChargeService;
use Contenir\Commerce\Order\Email\OrderEmailQueue;
use Contenir\Commerce\Order\Event\OrderStatusChanged;
use Contenir\Commerce\Order\FulfilmentService;
use Contenir\Commerce\Order\ItemInventory;
use Contenir\Commerce\Order\OrderManager;
use Contenir\Commerce\Order\OrderPricing;
use Contenir\Commerce\Order\OrderStatus;
use Contenir\Commerce\Order\PurchaseItem;
use Contenir\Commerce\Payment\CardDetails;
use Contenir\Commerce\Payment\DirectChargeGatewayInterface;
use Contenir\Commerce\Payment\PaymentGatewayInterface;
use Contenir\Commerce\Payment\StripeGateway;
use Contenir\Commerce\Payment\UnconfiguredGateway;
use Contenir\Commerce\Shipping\RateTableShipping;
use Contenir\Commerce\Shipping\ShippingRateInterface;
use Contenir\Commerce\Tax\HomeCountryTaxRule;
use Contenir\Commerce\Tax\TaxRuleInterface;
use Contenir\Commerce\Tests\TestAsset\Event\RecordingEventDispatcher;
use Contenir\Commerce\Tests\TestAsset\Factory\CommerceFactory;
use Contenir\Commerce\Tests\TestAsset\Payment\FakeDirectChargeGateway;
use Contenir\Commerce\Tests\TestAsset\Payment\FakePaymentGateway;
use Contenir\Commerce\Tests\TestAsset\Tax\FixedTaxRule;
use Contenir\Commerce\Tests\Trait\RateTableTrait;
use Contenir\Commerce\Tests\Trait\SqliteDatabaseTrait;
use Contenir\Db\Model\ConfigProvider as DbModelConfigProvider;
use Laminas\ServiceManager\ServiceManager;
use Override;
use PhpDb\Adapter\AdapterInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

use function array_map;
use function array_merge_recursive;
use function count;

/**
 * The shipped wiring in a real laminas-servicemanager, alongside
 * contenir-db-model's own ConfigProvider, over an in-memory database.
 */
#[Group('integration')]
final class ContainerWiringTest extends TestCase
{
    use RateTableTrait;
    use SqliteDatabaseTrait;

    /**
     * @return array<string, array{0: class-string, 1?: class-string}>
     */
    public static function serviceProvider(): array
    {
        return [
            'items'              => [ItemRepository::class],
            'item variants'      => [ItemVariantRepository::class],
            'orders'             => [OrderRepository::class],
            'order items'        => [OrderItemRepository::class],
            'item inventory'     => [ItemInventory::class],
            'email log'          => [EmailLogRepository::class],
            'queued emails'      => [QueuedOrderEmailRepository::class],
            'order email queue'  => [OrderEmailQueue::class],
            'order manager'      => [OrderManager::class],
            'commerce settings'  => [CommerceSettings::class],
            'checkout service'   => [CheckoutService::class],
            'completion service' => [CompletionService::class],
            'direct charges'     => [DirectChargeService::class],
            'fulfilment service' => [FulfilmentService::class],
            'shipping zones'     => [ShippingZoneRepository::class],
            'zone countries'     => [ShippingZoneCountryRepository::class],
            'shipping classes'   => [ShippingClassRepository::class],
            'shipping rates'     => [ShippingRateRepository::class],
            'vouchers'           => [VoucherRepository::class],
            'the rate table'     => [RateTableShipping::class, ShippingRateInterface::class],
            'the tax rule'       => [HomeCountryTaxRule::class, TaxRuleInterface::class],
            'order pricing'      => [OrderPricing::class],
            'cart editor'        => [CartEditor::class],
            'cart pricer'        => [CartPricer::class],
            'cart checkout'      => [CartCheckout::class],
        ];
    }

    #[Test]
    public function aCartMaximumOfOneAllowsOneUnit(): void
    {
        $this->insertTote();
        $editor = $this->container(['contenir_commerce' => ['cart_max_quantity' => 1]])->get(CartEditor::class);

        static::assertSame(1, $editor->add(Cart::empty(), 1, 1)->quantityOf(1));
    }

    #[Test]
    public function aConfiguredSecretKeyGivesTheStripeGateway(): void
    {
        $container = $this->container(['stripe' => ['secret_key' => 'sk_test_fake']]);

        static::assertInstanceOf(StripeGateway::class, $container->get(PaymentGatewayInterface::class));
    }

    #[Test]
    public function aSitesOwnTaxRuleSetsTheSameFiguresForTheCartAndItsOrder(): void
    {
        $this->insertTote();
        $container = $this->container([]);
        $container->setService(TaxRuleInterface::class, new FixedTaxRule(TaxRate::fromPercent(20)));
        $cart = Cart::empty()->add(1, 2);

        $totals = $container->get(CartPricer::class)->price($cart)->totals;
        $order  = $container->get(CartCheckout::class)->createPendingOrder(
            $cart,
            new CustomerDetails('Avery Buyer', 'avery@example.test'),
        );

        static::assertSame(
            [
                [7_000, 1_167, 200_000],
                [7_000, 1_167, 200_000],
            ],
            [
                [$totals->total->amount, $totals->tax->amount, $totals->taxRate->partsPerMillion],
                [
                    $this->column('commerce_order', 'total', 'order_id', $order->getId()),
                    $this->column('commerce_order', 'gst_amount', 'order_id', $order->getId()),
                    $this->column('commerce_order', 'tax_rate', 'order_id', $order->getId()),
                ],
            ],
        );
    }

    /**
     * @param class-string      $class
     * @param class-string|null $service the service name, when it is not the class
     */
    #[DataProvider('serviceProvider')]
    #[Test]
    public function everyServiceResolves(string $class, ?string $service = null): void
    {
        static::assertInstanceOf($class, $this->container([])->get($service ?? $class));
    }

    #[Test]
    public function theCartMaximumComesFromTheCommerceConfigKey(): void
    {
        $this->insertTote();
        $editor = $this->container(['contenir_commerce' => ['cart_max_quantity' => 3]])->get(CartEditor::class);

        $this->expectExceptionObject(CartLineRejectedException::forProblem(1, 4, CartLineProblem::TooMany));

        $editor->add(Cart::empty()->add(1, 3), 1, 1);
    }

    #[Test]
    public function theClockIsTheSystemClockAndStripeStaysUnconfiguredWithoutAKey(): void
    {
        $container = $this->container([]);

        static::assertSame(
            [SystemClock::class, UnconfiguredGateway::class],
            [$container->get(ClockInterface::class)::class, $container->get(PaymentGatewayInterface::class)::class],
        );
    }

    #[Test]
    public function theHomeCountryComesFromTheCommerceConfigKey(): void
    {
        $rule = $this->container(['contenir_commerce' => ['home_country' => 'NZ', 'tax_rate' => 15]])->get(
            TaxRuleInterface::class,
        );

        static::assertSame(
            [150_000, 0],
            [
                $rule->rateFor(CommerceFactory::deliveryAddress('NZ'))->partsPerMillion,
                $rule->rateFor(CommerceFactory::deliveryAddress('AU'))->partsPerMillion,
            ],
        );
    }

    #[Test]
    public function theLaminasMvcModuleWiresTheSameServices(): void
    {
        $dependencies = array_merge_recursive(
            (new DbModelConfigProvider())->getDependencies(),
            (new Module())->getConfig()['service_manager'],
        );
        $dependencies['services'] = [
            'config'                => (new DbModelConfigProvider())(),
            AdapterInterface::class => $this->adapter,
        ];

        static::assertInstanceOf(OrderManager::class, (new ServiceManager($dependencies))->get(OrderManager::class));
    }

    #[Test]
    public function theSettingsComeFromTheCommerceConfigKey(): void
    {
        $settings = $this->container(['contenir_commerce' => ['order_reference_prefix' => 'GG']])->get(
            CommerceSettings::class,
        );

        static::assertSame('GG', $settings->orderReferencePrefix);
    }

    #[Test]
    public function theWiredCartCheckoutRecordsTheCartsLines(): void
    {
        $this->insertTote();
        $order = $this->container([])->get(CartCheckout::class)->createPendingOrder(
            Cart::empty()->add(1, 2),
            new CustomerDetails('Avery Buyer', 'avery@example.test'),
        );

        static::assertSame(7_000, $this->column('commerce_order', 'total', 'order_id', $order->getId()));
    }

    #[Test]
    public function theWiredCompletionClaimsStockInsideTheEntityManagersTransaction(): void
    {
        $this->insertTote();
        $gateway   = new FakePaymentGateway();
        $container = $this->container([]);
        $container->setService(PaymentGatewayInterface::class, $gateway);
        $manager = $container->get(OrderManager::class);
        $order   = $manager->createPendingOrder(
            [new PurchaseItem(1, 'Tote bag', Money::fromCents(3_500))],
            new CustomerDetails('Avery Buyer', 'avery@example.test'),
        );
        $manager->beginCheckout($order, 'https://example.test/thanks', 'https://example.test/cart');
        $gateway->completeSession('cs_fake_1', 'pi_fake_1');

        static::assertSame(
            [CompletionOutcome::Completed, 9],
            [
                $manager->completeFromCheckoutSession('cs_fake_1')->outcome,
                $this->column('item_variant', 'stock', 'item_variant_id', 1),
            ],
        );
    }

    #[Test]
    public function theWiredCompletionUsesTheOrdersVoucherInsideTheEntityManagersTransaction(): void
    {
        $this->insertTote();
        $this->insert('commerce_voucher', ['code' => 'WINTER', 'discount_value' => 500, 'usage_limit' => 1]);
        $gateway   = new FakePaymentGateway();
        $container = $this->container([]);
        $container->setService(PaymentGatewayInterface::class, $gateway);
        $order = $container->get(CartCheckout::class)->createPendingOrder(
            Cart::empty()->add(1, 2),
            new CustomerDetails('Avery Buyer', 'avery@example.test'),
            voucherCode: 'WINTER',
        );
        $container->get(CheckoutService::class)->beginCheckout(
            $order,
            'https://example.test/thanks',
            'https://example.test/cart',
        );
        $gateway->completeSession('cs_fake_1', 'pi_fake_1');

        $result = $container->get(CompletionService::class)->completeFromCheckoutSession('cs_fake_1');

        static::assertSame(
            [false, 6_500, 1],
            [
                $result->voucherLost,
                $this->column('commerce_order', 'total', 'order_id', $order->getId()),
                $this->column('commerce_voucher', 'times_used', 'voucher_id', 1),
            ],
        );
    }

    #[Test]
    public function theWiredDirectChargeFailsCatchablyWithoutAGateway(): void
    {
        $this->insertTote();
        $container = $this->container([]);
        $order     = $container->get(CheckoutService::class)->createPendingOrder(
            [new PurchaseItem(1, 'Tote bag', Money::fromCents(3_500))],
            new CustomerDetails('Avery Buyer', 'avery@example.test'),
        );

        $this->expectExceptionObject(PaymentFailedException::directChargeNotConfigured());

        $container->get(DirectChargeService::class)->chargeOrder($order, $this->card(), 'attempt-1');
    }

    #[Test]
    public function theWiredDirectChargeGoesThroughTheSitesGatewayAndIsRefundedThroughIt(): void
    {
        $this->insertTote();
        $events    = new RecordingEventDispatcher();
        $gateway   = new FakeDirectChargeGateway();
        $container = $this->container([]);
        $container->setService(DirectChargeGatewayInterface::class, $gateway);
        $container->setService(EventDispatcherInterface::class, $events);
        $order = $container->get(CheckoutService::class)->createPendingOrder(
            [new PurchaseItem(1, 'Tote bag', Money::fromCents(3_500))],
            new CustomerDetails('Avery Buyer', 'avery@example.test'),
        );

        $outcome = $container->get(DirectChargeService::class)->chargeOrder($order, $this->card(), 'a')->outcome;
        $container->get(FulfilmentService::class)->refundOrder($order);

        static::assertSame(
            [CompletionOutcome::Completed, 9, ['txn_fake_1'], 3],
            [
                $outcome,
                $this->column('item_variant', 'stock', 'item_variant_id', 1),
                array_map(static fn(array $refund): string => $refund['chargeId'], $gateway->refunds),
                count($events->events),
            ],
        );
    }

    #[Test]
    public function theWiredOrderManagerPricesShippingFromTheRateTable(): void
    {
        $this->insertTote();
        $this->seedRateTable();
        $this->classify(1, 1);
        $manager = $this->container([])->get(OrderManager::class);

        $order = $manager->createPendingOrder(
            [new PurchaseItem(1, 'Tote bag', Money::fromCents(3_500), 2)],
            new CustomerDetails('Avery Buyer', 'avery@example.test'),
            CommerceFactory::deliveryAddress('NZ'),
        );

        static::assertSame(
            [4_500, 11_500],
            [
                $this->column('commerce_order', 'shipping_charge', 'order_id', $order->getId()),
                $this->column('commerce_order', 'total', 'order_id', $order->getId()),
            ],
        );
    }

    #[Test]
    public function theWiredOrderManagerWritesThroughTheSharedEntityManager(): void
    {
        $this->insertTote();
        $manager = $this->container([])->get(OrderManager::class);

        $order = $manager->createPendingOrder(
            [new PurchaseItem(1, 'Tote bag', Money::fromCents(3_500))],
            new CustomerDetails('Avery Buyer', 'avery@example.test'),
        );

        static::assertSame(3_500, $this->column('commerce_order', 'total', 'order_id', $order->getId()));
    }

    #[Test]
    public function theWiredOrderServicesDispatchThroughTheContainersEventDispatcher(): void
    {
        $this->insertTote();
        $events    = new RecordingEventDispatcher();
        $gateway   = new FakePaymentGateway();
        $container = $this->container([]);
        $container->setService(PaymentGatewayInterface::class, $gateway);
        $container->setService(EventDispatcherInterface::class, $events);
        $checkout = $container->get(CheckoutService::class);
        $order    = $checkout->createPendingOrder(
            [new PurchaseItem(1, 'Tote bag', Money::fromCents(3_500))],
            new CustomerDetails('Avery Buyer', 'avery@example.test'),
        );
        $checkout->beginCheckout($order, 'https://example.test/thanks', 'https://example.test/cart');
        $gateway->completeSession('cs_fake_1', 'pi_fake_1');
        $container->get(CompletionService::class)->completeFromCheckoutSession('cs_fake_1');

        $container->get(FulfilmentService::class)->markDispatched($order);

        static::assertSame(
            [
                [OrderStatus::Pending, OrderStatus::Paid],
                [OrderStatus::Paid,    OrderStatus::Dispatched],
            ],
            array_map(
                static fn(object $event): array => (
                    $event instanceof OrderStatusChanged ? [$event->from, $event->to] : []
                ),
                $events->events,
            ),
        );
    }

    #[Override]
    protected function setUp(): void
    {
        $this->setUpDatabase();
    }

    private function card(): CardDetails
    {
        return new CardDetails('Avery Buyer', '4111111111111111', 12, 2030, '123');
    }

    /**
     * @param array<string, mixed> $config
     */
    private function container(array $config): ServiceManager
    {
        $dependencies = array_merge_recursive(
            (new DbModelConfigProvider())()['dependencies'],
            (new ConfigProvider())()['dependencies'],
        );
        $dependencies['services'] = [
            'config'                => [...(new DbModelConfigProvider())(), ...$config],
            AdapterInterface::class => $this->adapter,
        ];

        return new ServiceManager($dependencies);
    }

    private function insertTote(): void
    {
        $this->insert('item', ['title' => 'Tote bag', 'status' => 'listed']);
        $this->insert('item_variant', ['item_id' => 1, 'price' => 3_500, 'stock' => 10]);
    }
}
