<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Integration\Order;

use Contenir\Commerce\Order\CompletionOutcome;
use Contenir\Commerce\Order\CompletionResult;
use Contenir\Commerce\Payment\CardDetails;
use Contenir\Commerce\Tests\TestAsset\Clock\MovableClock;
use Contenir\Commerce\Tests\TestAsset\Database\Schema;
use Contenir\Commerce\Tests\TestAsset\Factory\CommerceFactory;
use Contenir\Commerce\Tests\TestAsset\Order\CommerceProcess;
use Contenir\Commerce\Tests\TestAsset\Payment\FakeDirectChargeGateway;
use Contenir\Commerce\Tests\TestAsset\Payment\FakePaymentGateway;
use Override;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_map;
use function bin2hex;
use function is_array;
use function random_bytes;
use function sprintf;

/**
 * Two completions interleaved across two connections to one SQLite
 * database, each with its own EntityManager, as two PHP processes (the
 * webhook and the thank-you page, or two buyers' webhooks) would run them.
 * The second completion has already read its order, and holds the variant
 * with stock left, when the first runs to the end; only then does it claim.
 * A direct charge calls its provider inside its transaction, where SQLite
 * lets no second writer in, so its race is the second request holding the
 * order as it was read before the first charged it.
 *
 * The database is an in-memory, shared-cache SQLite database with a name
 * unique to each test, so nothing survives between tests.
 */
#[Group('integration')]
final class ConcurrentCompletionTest extends TestCase
{
    private MovableClock $clock;

    private FakeDirectChargeGateway $directCharges;

    private CommerceProcess $first;

    private FakePaymentGateway $gateway;

    private PDO $holder;

    private CommerceProcess $second;

    /**
     * @return array<string, array{?int, list<mixed>}>
     */
    public static function stockThatDoesNotRunOut(): array
    {
        return [
            'untracked stock'                => [null, [null, null]],
            'an edition with units to spare' => [2, [1, '2026-08-20 10:00:00']],
        ];
    }

    #[Test]
    public function aClaimLostPartWayReturnsTheStockAlreadyClaimed(): void
    {
        $both = $this->second->checkout->createPendingOrder(
            [CommerceFactory::purchaseItem(1), CommerceFactory::purchaseItem(2, 'Swan Bay Nocturne', 98_000)],
            CommerceFactory::customer(),
        );
        $this->second->checkout->beginCheckout($both, 'https://example.test/thanks', 'https://example.test/cart');
        $winner = $this->first->checkout->createPendingOrder(
            [CommerceFactory::purchaseItem(2, 'Swan Bay Nocturne', 98_000)],
            CommerceFactory::customer(),
        );
        $this->first->checkout->beginCheckout($winner, 'https://example.test/thanks', 'https://example.test/cart');
        $this->gateway->completeSession('cs_fake_1', 'pi_both');
        $this->gateway->completeSession('cs_fake_2', 'pi_winner');
        $this->gateway->beforeNextRetrieval(function (): void {
            $this->first->completion->completeFromCheckoutSession('cs_fake_2');
        });

        $lost = $this->second->completion->completeFromCheckoutSession('cs_fake_1');

        static::assertSame(
            [
                CompletionOutcome::RefundedRace,
                ['Swan Bay Nocturne'],
                [1, null],
                [0, '2026-08-20 10:00:00'],
            ],
            [
                $lost->outcome,
                $lost->unavailableTitles,
                $this->variantRow(1),
                $this->variantRow(2),
            ],
        );
    }

    #[Test]
    public function anOrderCancelledWhileItsPaymentCompletesIsRefundedWithoutTakingItsStock(): void
    {
        $order = $this->second->checkout->createPendingOrder(
            [CommerceFactory::purchaseItem(1)],
            CommerceFactory::customer(),
        );
        $this->second->checkout->beginCheckout($order, 'https://example.test/thanks', 'https://example.test/cart');
        $this->gateway->completeSession('cs_fake_1', 'pi_late');
        $this->gateway->beforeNextRetrieval(function (): void {
            $this->holder->exec("UPDATE commerce_order SET status = 'cancelled' WHERE order_id = 1");
        });

        $result = $this->second->completion->completeFromCheckoutSession('cs_fake_1');

        static::assertSame(
            [
                CompletionOutcome::RefundedCancelled,
                ['contenir-commerce-cancelled-refund-pi_late'],
                'cancelled',
                [1, null],
                ['refund 185000 full @ 2026-08-20 10:00:00'],
            ],
            [
                $result->outcome,
                array_map(static fn(array $refund): ?string => $refund['idempotencyKey'], $this->gateway->refunds),
                $this->orderStatus(1),
                $this->variantRow(1),
                $this->second->events->moves(),
            ],
        );
    }

    /**
     * @param list<mixed> $variantAfter
     */
    #[Test]
    #[DataProvider('stockThatDoesNotRunOut')]
    public function aSecondChargeOfTheSameOrderChargesAndTakesItsStockOnce(?int $stock, array $variantAfter): void
    {
        $this->stockVariantOne($stock);
        $order = $this->first->checkout->createPendingOrder(
            [CommerceFactory::purchaseItem(1)],
            CommerceFactory::customer(),
        );
        $heldBySecond = $this->second->orders->find((int) $order->orderId);
        $first        = $this->first->charging->chargeOrder($order, $this->card(), 'attempt-1');
        $this->clock->moveTo('2026-08-20 10:05:00');

        $second = $this->second->charging->chargeOrder(
            $heldBySecond ?? static::fail('The second request could not read the order'),
            $this->card(),
            'attempt-2',
        );

        static::assertSame(
            [
                CompletionOutcome::Completed,
                CompletionOutcome::AlreadyCompleted,
                ['contenir-commerce-charge-ORD-2026-0001-attempt-1'],
                ['paid', '2026-08-20 10:00:00'],
                $variantAfter,
                [['pending -> paid @ 2026-08-20 10:00:00'], []],
            ],
            [
                $first->outcome,
                $second->outcome,
                $this->directCharges->attempts,
                $this->orderRow(1),
                $this->variantRow(1),
                [$this->first->events->moves(), $this->second->events->moves()],
            ],
        );
    }

    #[Test]
    public function aSecondCompletionOfACancelledOrderDoesNotRecordItsRefundAgain(): void
    {
        $order = $this->first->checkout->createPendingOrder(
            [CommerceFactory::purchaseItem(1)],
            CommerceFactory::customer(),
        );
        $this->first->checkout->beginCheckout($order, 'https://example.test/thanks', 'https://example.test/cart');
        $this->holder->exec("UPDATE commerce_order SET status = 'cancelled' WHERE order_id = 1");
        $this->gateway->completeSession('cs_fake_1', 'pi_late');
        $webhook = null;
        $this->gateway->beforeNextRetrieval(function () use (&$webhook): void {
            $webhook = $this->first->completion->completeFromCheckoutSession('cs_fake_1');
            $this->clock->moveTo('2026-08-20 10:05:00');
        });

        $thankYouPage = $this->second->completion->completeFromCheckoutSession('cs_fake_1');

        static::assertSame(
            [
                CompletionOutcome::RefundedCancelled,
                CompletionOutcome::RefundedCancelled,
                185_000,
                ['contenir-commerce-cancelled-refund-pi_late'],
                ['cancelled', '2026-08-20 10:00:00', 185_000, '2026-08-20 10:00:00'],
                [['refund 185000 full @ 2026-08-20 10:00:00'], []],
            ],
            [
                $webhook instanceof CompletionResult ? $webhook->outcome : null,
                $thankYouPage->outcome,
                $thankYouPage->order->refundedAmount,
                array_map(static fn(array $refund): ?string => $refund['idempotencyKey'], $this->gateway->refunds),
                $this->refundRow(1),
                [$this->first->events->moves(), $this->second->events->moves()],
            ],
        );
    }

    #[Test]
    public function aSecondCompletionOfTheSameOrderDoesNotRefundTheOrderThatWon(): void
    {
        $order = $this->first->checkout->createPendingOrder([CommerceFactory::purchaseItem(
            1,
        )], CommerceFactory::customer());
        $this->first->checkout->beginCheckout($order, 'https://example.test/thanks', 'https://example.test/cart');
        $this->gateway->completeSession('cs_fake_1', 'pi_once');
        $webhook = null;
        $this->gateway->beforeNextRetrieval(function () use (&$webhook): void {
            $webhook = $this->first->completion->completeFromCheckoutSession('cs_fake_1');
        });

        $thankYouPage = $this->second->completion->completeFromCheckoutSession('cs_fake_1');

        static::assertSame(
            [
                CompletionOutcome::Completed,
                CompletionOutcome::AlreadyCompleted,
                [],
                'paid',
                [0, '2026-08-20 10:00:00'],
                [['pending -> paid @ 2026-08-20 10:00:00'], []],
            ],
            [
                $webhook instanceof CompletionResult ? $webhook->outcome : null,
                $thankYouPage->outcome,
                $this->gateway->refunds,
                $this->orderStatus(1),
                $this->variantRow(1),
                [$this->first->events->moves(), $this->second->events->moves()],
            ],
        );
    }

    #[Test]
    public function aSecondCompletionOfTheSameOrderDoesNotUseItsVoucherAgain(): void
    {
        $this->holder->exec('UPDATE item_variant SET stock = NULL WHERE item_variant_id = 1');
        $this->holder->exec(
            "INSERT INTO commerce_voucher (code, discount_value, times_used) VALUES ('SPRING', 500, 5)",
        );
        $order = $this->first->checkout->createPendingOrder(
            [CommerceFactory::purchaseItem(1)],
            CommerceFactory::customer(),
            voucherCode: 'SPRING',
        );
        $this->first->checkout->beginCheckout($order, 'https://example.test/thanks', 'https://example.test/cart');
        $this->gateway->completeSession('cs_fake_1', 'pi_once');
        $webhook = null;
        $this->gateway->beforeNextRetrieval(function () use (&$webhook): void {
            $webhook = $this->first->completion->completeFromCheckoutSession('cs_fake_1');
        });

        $thankYouPage = $this->second->completion->completeFromCheckoutSession('cs_fake_1');

        static::assertSame(
            [false, false, 6, '2026-08-20 10:00:00'],
            [
                $webhook instanceof CompletionResult ? $webhook->voucherLost : null,
                $thankYouPage->voucherLost,
                $this->holder->query('SELECT times_used FROM commerce_voucher')->fetchColumn(),
                $this->holder->query('SELECT voucher_redeemed_at FROM commerce_order')->fetchColumn(),
            ],
        );
    }

    /**
     * @param list<mixed> $variantAfter
     */
    #[Test]
    #[DataProvider('stockThatDoesNotRunOut')]
    public function aSecondCompletionOfTheSameOrderMarksItPaidAndTakesItsStockOnce(
        ?int $stock,
        array $variantAfter,
    ): void {
        $this->stockVariantOne($stock);
        $order = $this->first->checkout->createPendingOrder(
            [CommerceFactory::purchaseItem(1)],
            CommerceFactory::customer(),
        );
        $this->first->checkout->beginCheckout($order, 'https://example.test/thanks', 'https://example.test/cart');
        $this->gateway->completeSession('cs_fake_1', 'pi_once');
        $webhook = null;
        $this->gateway->beforeNextRetrieval(function () use (&$webhook): void {
            $webhook = $this->first->completion->completeFromCheckoutSession('cs_fake_1');
            $this->clock->moveTo('2026-08-20 10:05:00');
        });

        $thankYouPage = $this->second->completion->completeFromCheckoutSession('cs_fake_1');

        static::assertSame(
            [
                CompletionOutcome::Completed,
                CompletionOutcome::AlreadyCompleted,
                ['paid', '2026-08-20 10:00:00'],
                $variantAfter,
                [['pending -> paid @ 2026-08-20 10:00:00'], []],
            ],
            [
                $webhook instanceof CompletionResult ? $webhook->outcome : null,
                $thankYouPage->outcome,
                $this->orderRow(1),
                $this->variantRow(1),
                [$this->first->events->moves(), $this->second->events->moves()],
            ],
        );
    }

    #[Test]
    public function twoBuyersPayingForAnEditionAtOnceBothGetAUnitWhileStockLasts(): void
    {
        $this->holder->exec('UPDATE item_variant SET stock = 2 WHERE item_variant_id = 1');
        $firstOrder = $this->first->checkout->createPendingOrder(
            [CommerceFactory::purchaseItem(1)],
            CommerceFactory::customer(),
        );
        $this->first->checkout->beginCheckout($firstOrder, 'https://example.test/thanks', 'https://example.test/cart');
        $secondOrder = $this->second->checkout->createPendingOrder(
            [CommerceFactory::purchaseItem(1)],
            CommerceFactory::customer(),
        );
        $this->second->checkout->beginCheckout(
            $secondOrder,
            'https://example.test/thanks',
            'https://example.test/cart',
        );
        $this->gateway->completeSession('cs_fake_1', 'pi_first');
        $this->gateway->completeSession('cs_fake_2', 'pi_second');
        $first = null;
        $this->gateway->beforeNextRetrieval(function () use (&$first): void {
            $first = $this->first->completion->completeFromCheckoutSession('cs_fake_1');
        });

        $second = $this->second->completion->completeFromCheckoutSession('cs_fake_2');

        static::assertSame(
            [CompletionOutcome::Completed, CompletionOutcome::Completed, [], [0, '2026-08-20 10:00:00']],
            [
                $first instanceof CompletionResult ? $first->outcome : null,
                $second->outcome,
                $this->gateway->refunds,
                $this->variantRow(1),
            ],
        );
    }

    #[Test]
    public function twoBuyersPayingForTheLastUnitAtOnceSellItOnceAndRefundTheSecond(): void
    {
        $firstOrder = $this->first->checkout->createPendingOrder(
            [CommerceFactory::purchaseItem(1)],
            CommerceFactory::customer(),
        );
        $this->first->checkout->beginCheckout($firstOrder, 'https://example.test/thanks', 'https://example.test/cart');
        $secondOrder = $this->second->checkout->createPendingOrder(
            [CommerceFactory::purchaseItem(1)],
            CommerceFactory::customer(),
        );
        $this->second->checkout->beginCheckout(
            $secondOrder,
            'https://example.test/thanks',
            'https://example.test/cart',
        );
        $heldBySecond = $this->second->variants->find(1);
        $this->gateway->completeSession('cs_fake_1', 'pi_first');
        $this->gateway->completeSession('cs_fake_2', 'pi_second');
        $winner = null;
        $this->gateway->beforeNextRetrieval(function () use (&$winner): void {
            $winner = $this->first->completion->completeFromCheckoutSession('cs_fake_1');
        });

        $loser = $this->second->completion->completeFromCheckoutSession('cs_fake_2');

        static::assertSame(
            [
                1,
                CompletionOutcome::Completed,
                CompletionOutcome::RefundedRace,
                ['Headland, Dawn'],
                [[
                    'paymentIntentId' => 'pi_second',
                    'amount'          => null,
                    'idempotencyKey'  => 'contenir-commerce-race-refund-pi_second',
                ]],
                ['paid', 'refunded'],
                [0, '2026-08-20 10:00:00'],
            ],
            [
                $heldBySecond?->stock,
                $winner instanceof CompletionResult ? $winner->outcome : null,
                $loser->outcome,
                $loser->unavailableTitles,
                $this->gateway->refunds,
                [$this->orderStatus(1), $this->orderStatus(2)],
                $this->variantRow(1),
            ],
        );
    }

    #[Override]
    protected function setUp(): void
    {
        $dsn          = sprintf('sqlite:file:commerce-%s?mode=memory&cache=shared', bin2hex(random_bytes(8)));
        $this->holder = new PDO($dsn);
        $this->holder->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach (Schema::create() as $statement) {
            $this->holder->exec($statement);
        }

        $this->holder->exec(
            "INSERT INTO item (title, status) VALUES ('Headland, Dawn', 'listed'), ('Swan Bay Nocturne', 'listed')",
        );
        $this->holder->exec('INSERT INTO item_variant (item_id, price, stock) VALUES (1, 185000, 1), (2, 98000, 1)');

        $clock               = new MovableClock('2026-08-20 10:00:00');
        $this->clock         = $clock;
        $this->gateway       = new FakePaymentGateway();
        $this->directCharges = new FakeDirectChargeGateway();
        $this->first         = new CommerceProcess($dsn, $this->gateway, $this->directCharges, $clock);
        $this->second        = new CommerceProcess($dsn, $this->gateway, $this->directCharges, $clock);
    }

    #[Override]
    protected function tearDown(): void
    {
        unset($this->first, $this->second, $this->holder);
    }

    private function card(): CardDetails
    {
        return new CardDetails('Card Holder', '4111 1111 1111 1111', 12, 2030, '987');
    }

    /**
     * The order's status and when it was paid.
     *
     * @return list<mixed>
     */
    private function orderRow(int $orderId): array
    {
        $statement = $this->holder->prepare('SELECT status, paid_at FROM commerce_order WHERE order_id = :id');
        $statement->execute(['id' => $orderId]);

        $row = $statement->fetch(PDO::FETCH_NUM);

        return is_array($row) ? $row : [];
    }

    private function orderStatus(int $orderId): mixed
    {
        $statement = $this->holder->prepare('SELECT status FROM commerce_order WHERE order_id = :id');
        $statement->execute(['id' => $orderId]);

        return $statement->fetchColumn();
    }

    /**
     * The order's status, when it was paid, how much was refunded and when.
     *
     * @return list<mixed>
     */
    private function refundRow(int $orderId): array
    {
        $statement = $this->holder->prepare(
            'SELECT status, paid_at, refunded_amount, refunded_at FROM commerce_order WHERE order_id = :id',
        );
        $statement->execute(['id' => $orderId]);

        $row = $statement->fetch(PDO::FETCH_NUM);

        return is_array($row) ? $row : [];
    }

    private function stockVariantOne(?int $stock): void
    {
        $statement = $this->holder->prepare('UPDATE item_variant SET stock = :stock WHERE item_variant_id = 1');
        $statement->execute(['stock' => $stock]);
    }

    /**
     * @return list<mixed>
     */
    private function variantRow(int $itemVariantId): array
    {
        $statement = $this->holder->prepare('SELECT stock, updated FROM item_variant WHERE item_variant_id = :id');
        $statement->execute(['id' => $itemVariantId]);

        $row = $statement->fetch(PDO::FETCH_NUM);

        return is_array($row) ? $row : [];
    }
}
