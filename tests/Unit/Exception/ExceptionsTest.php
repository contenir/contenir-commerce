<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Unit\Exception;

use Contenir\Commerce\Discount\VoucherProblem;
use Contenir\Commerce\Exception\ConfigurationException;
use Contenir\Commerce\Exception\ExceptionInterface;
use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Exception\InvalidTransitionException;
use Contenir\Commerce\Exception\ItemUnavailableException;
use Contenir\Commerce\Exception\OrderNotFoundException;
use Contenir\Commerce\Exception\OverflowException;
use Contenir\Commerce\Exception\PaymentDeclinedException;
use Contenir\Commerce\Exception\PaymentFailedException;
use Contenir\Commerce\Exception\PurchaseItemMismatchException;
use Contenir\Commerce\Exception\SensitiveDataException;
use Contenir\Commerce\Exception\UnshippableException;
use Contenir\Commerce\Exception\VoucherRejectedException;
use Contenir\Commerce\Money\Money;
use Contenir\Commerce\Order\OrderStatus;
use Contenir\Commerce\Order\PurchaseItem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

#[Group('unit')]
final class ExceptionsTest extends TestCase
{
    /**
     * @return array<string, array{Throwable, string}>
     */
    public static function messageProvider(): array
    {
        return [
            'unavailable titles'     => [
                ItemUnavailableException::forTitles(['Rip Tide', 'Moonah Study']),
                'No longer available: Rip Tide, Moonah Study',
            ],
            'invalid service'        => [
                ConfigurationException::invalidService('svc', 'Foo', 42),
                'Service "svc" must be a Foo, got int',
            ],
            'invalid entity class'   => [
                ConfigurationException::invalidEntityClass('contenir_commerce.order_entity', 'Foo', 'Bar'),
                'Config "contenir_commerce.order_entity" must name an existing subclass of Bar, got "Foo"',
            ],
            'unknown repository'     => [
                ConfigurationException::unknownRepository('Foo'),
                'No repository "Foo" is built by this factory',
            ],
            'invalid string setting' => [
                ConfigurationException::invalidSetting('contenir_commerce.currency', 'a currency code', 'AU'),
                'Config "contenir_commerce.currency" must be a currency code, got "AU"',
            ],
            'invalid number setting' => [
                ConfigurationException::invalidSetting('contenir_commerce.tax_rate', 'a percentage', 12.5),
                'Config "contenir_commerce.tax_rate" must be a percentage, got 12.5',
            ],
            'invalid value'          => [
                ConfigurationException::invalidValue('stripe.secret_key', 'a string', null),
                'Config "stripe.secret_key" must be a string, got null',
            ],
            'transition'             => [
                InvalidTransitionException::between(OrderStatus::Collected, OrderStatus::Pending),
                'Order cannot move from "collected" to "pending"',
            ],
            'checkout already begun' => [
                InvalidTransitionException::checkoutAlreadyStarted('LR-2026-0001'),
                'Checkout has already begun for order "LR-2026-0001"; create a new pending order to check out again',
            ],
            'checkout not pending'   => [
                InvalidTransitionException::checkoutNotPending(OrderStatus::Paid),
                'Checkout can only begin for a pending order, not a "paid" one',
            ],
            'order for session'      => [
                OrderNotFoundException::forCheckoutSession('cs_1'),
                'No order for checkout session "cs_1"',
            ],
            'unsaved order'          => [
                OrderNotFoundException::unsaved(),
                'The order has no id; save it first',
            ],
            'overflow'               => [
                OverflowException::forOperation('addition'),
                'Money addition overflows the integer range of cents',
            ],
            'provider failure'       => [
                PaymentFailedException::fromProvider('refund Stripe payment', new RuntimeException('x')),
                'Unable to refund Stripe payment',
            ],
            'nothing to refund'      => [
                PaymentFailedException::nothingToRefund('LR-2026-0001'),
                'Order "LR-2026-0001" has no Stripe payment to refund',
            ],
            'not configured'         => [
                PaymentFailedException::notConfigured(),
                'Stripe is not configured: set stripe.secret_key in local configuration',
            ],
            'charge unfinished'      => [
                PaymentFailedException::chargeUnfinished('LR-2026-0001'),
                'Order "LR-2026-0001" is claimed by a direct charge that never finished; check the provider before charging again',
            ],
            'no direct charges'      => [
                PaymentFailedException::directChargeNotConfigured(),
                'No direct-charge gateway is configured: register a DirectChargeGatewayInterface service',
            ],
            'declined'               => [
                PaymentDeclinedException::withReason('05', 'Do Not Honour'),
                'The card was declined: Do Not Honour',
            ],
            'missing adapter'        => [
                ConfigurationException::missingAdapter('Foo'),
                'Foo needs the database adapter the EntityManager runs on',
            ],
            'not serialisable'       => [
                SensitiveDataException::notSerializable('Foo'),
                'Foo holds card details and is never serialised',
            ],
            'mispriced item'         => [
                PurchaseItemMismatchException::forPrice(
                    new PurchaseItem(7, 'Rip Tide', Money::fromCents(1_000)),
                    Money::fromCents(185_000),
                ),
                '"Rip Tide" (variant 7) is priced $1,850.00, not $10.00',
            ],
            'mistitled item'         => [
                PurchaseItemMismatchException::forTitle(
                    new PurchaseItem(7, 'Rip-tide', Money::fromCents(1_000)),
                    'Rip Tide',
                ),
                'The item of variant 7 is titled "Rip Tide", not "Rip-tide"',
            ],
            'mislabelled item'       => [
                PurchaseItemMismatchException::forLabel(
                    new PurchaseItem(7, 'Rip Tide', Money::fromCents(1_000), variantLabel: 'A2'),
                    'A3',
                ),
                'Variant 7 of "Rip Tide" is labelled "A3", not "A2"',
            ],
            'unlabelled item'        => [
                PurchaseItemMismatchException::forLabel(new PurchaseItem(7, 'Rip Tide', Money::fromCents(1_000)), 'A3'),
                'Variant 7 of "Rip Tide" is labelled "A3", not ""',
            ],
            'unshippable titles'     => [
                UnshippableException::forTitles('NZ', ['Tote bag', 'Rip Tide']),
                'Cannot be shipped to NZ: Tote bag, Rip Tide',
            ],
            'invalid argument'       => [
                new InvalidArgumentException('bad'),
                'bad',
            ],
            'rejected voucher'       => [
                VoucherRejectedException::forProblem('WINTER', VoucherProblem::Expired),
                'Voucher "WINTER" cannot be used: expired',
            ],
        ];
    }

    #[Test]
    public function aDeclineCarriesTheProvidersCode(): void
    {
        static::assertSame('05', PaymentDeclinedException::withReason('05', 'Do Not Honour')->getDeclineCode());
    }

    #[Test]
    public function aMismatchedItemExceptionNamesTheVariant(): void
    {
        static::assertSame(
            [7, 7, 7],
            [
                PurchaseItemMismatchException::forPrice(
                    new PurchaseItem(7, 'Rip Tide', Money::fromCents(1_000)),
                    Money::fromCents(2_000),
                )->getItemVariantId(),
                PurchaseItemMismatchException::forTitle(
                    new PurchaseItem(7, 'Rip Tide', Money::fromCents(1_000)),
                    'Rip-tide',
                )->getItemVariantId(),
                PurchaseItemMismatchException::forLabel(
                    new PurchaseItem(7, 'Rip Tide', Money::fromCents(1_000)),
                    'A3',
                )->getItemVariantId(),
            ],
        );
    }

    #[Test]
    public function anUnavailableItemExceptionCarriesTheTitles(): void
    {
        static::assertSame(
            ['Rip Tide', 'Moonah Study'],
            ItemUnavailableException::forTitles(['Rip Tide', 'Moonah Study'])->getTitles(),
        );
    }

    #[Test]
    public function anUnshippableExceptionCarriesTheCountryAndTitles(): void
    {
        $exception = UnshippableException::forTitles('NZ', ['Tote bag', 'Rip Tide']);

        static::assertSame(['NZ', ['Tote bag', 'Rip Tide']], [$exception->getCountry(), $exception->getTitles()]);
    }

    #[Test]
    public function aProviderFailureKeepsTheProviderErrorAsItsPrevious(): void
    {
        $previous = new RuntimeException('card_declined');

        $exception = PaymentFailedException::fromProvider('refund Stripe payment', $previous);

        static::assertSame([$previous, 0], [$exception->getPrevious(), $exception->getCode()]);
    }

    #[Test]
    public function aRejectedVoucherCarriesItsCodeAndProblem(): void
    {
        $exception = VoucherRejectedException::forProblem('WINTER', VoucherProblem::UsedUp);

        static::assertSame(['WINTER', VoucherProblem::UsedUp], [
            $exception->getVoucherCode(),
            $exception->getProblem(),
        ]);
    }

    #[DataProvider('messageProvider')]
    #[Test]
    public function everyExceptionIsMarkedAndExplainsItself(Throwable $exception, string $message): void
    {
        static::assertSame(
            [true, $message],
            [$exception instanceof ExceptionInterface, $exception->getMessage()],
        );
    }
}
