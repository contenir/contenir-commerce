<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Unit\Payment;

use Contenir\Commerce\Exception\PaymentFailedException;
use Contenir\Commerce\Money\Money;
use Contenir\Commerce\Payment\CardDetails;
use Contenir\Commerce\Payment\DirectChargeRequest;
use Contenir\Commerce\Payment\UnconfiguredDirectChargeGateway;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
final class UnconfiguredDirectChargeGatewayTest extends TestCase
{
    /**
     * @return array<string, array{callable(UnconfiguredDirectChargeGateway): mixed}>
     */
    public static function operationProvider(): array
    {
        return [
            'charge' => [
                static fn(UnconfiguredDirectChargeGateway $gateway): mixed => $gateway->charge(new DirectChargeRequest(
                    Money::fromCents(3_500),
                    'AUD',
                    'ORD-2026-0001',
                    new CardDetails('Avery Buyer', '4111111111111111', 12, 2030, '123'),
                    'contenir-commerce-charge-ORD-2026-0001-a',
                )),
            ],
            'refund' => [
                static fn(UnconfiguredDirectChargeGateway $gateway): mixed => $gateway->refund('txn_1'),
            ],
        ];
    }

    /**
     * @param callable(UnconfiguredDirectChargeGateway): mixed $operation
     */
    #[DataProvider('operationProvider')]
    #[Test]
    public function everyOperationFailsCatchably(callable $operation): void
    {
        $this->expectException(PaymentFailedException::class);
        $this->expectExceptionMessage(
            'No direct-charge gateway is configured: register a DirectChargeGatewayInterface service',
        );

        $operation(new UnconfiguredDirectChargeGateway());
    }
}
