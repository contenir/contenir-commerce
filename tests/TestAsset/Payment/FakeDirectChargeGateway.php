<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\TestAsset\Payment;

use Contenir\Commerce\Exception\PaymentDeclinedException;
use Contenir\Commerce\Exception\PaymentFailedException;
use Contenir\Commerce\Money\Money;
use Contenir\Commerce\Payment\DirectCharge;
use Contenir\Commerce\Payment\DirectChargeGatewayInterface;
use Contenir\Commerce\Payment\DirectChargeRequest;
use Contenir\Commerce\Payment\RefundResult;
use Override;
use RuntimeException;
use SensitiveParameter;

use function count;
use function sprintf;

/**
 * Scriptable in-memory direct-charge gateway. Approved charges are numbered
 * txn_fake_1, txn_fake_2, ... It keeps what a real gateway may keep of a
 * request, and of the card only its last four digits.
 */
final class FakeDirectChargeGateway implements DirectChargeGatewayInterface
{
    /**
     * Every charge asked for, approved or not, by idempotency key.
     *
     * @var list<string>
     */
    public array $attempts = [];

    /**
     * @var list<array{
     *     amount: int,
     *     currency: string,
     *     reference: string,
     *     lastFour: string,
     *     idempotencyKey: string,
     *     customerEmail: ?string,
     *     metadata: array<string, string>
     * }>
     */
    public array $charges = [];

    /**
     * @var list<array{chargeId: string, amount: ?int, idempotencyKey: ?string}>
     */
    public array $refunds = [];

    /**
     * @var array{string, string}|null
     */
    private ?array $declineNext = null;

    private bool $failNext = false;

    /**
     * @throws PaymentDeclinedException When a decline is scripted.
     * @throws PaymentFailedException When a failure is scripted.
     */
    #[Override]
    public function charge(#[SensitiveParameter] DirectChargeRequest $request): DirectCharge
    {
        $this->attempts[]  = $request->idempotencyKey;
        $decline           = $this->declineNext;
        $fail              = $this->failNext;
        $this->declineNext = null;
        $this->failNext    = false;
        if (null !== $decline) {
            throw PaymentDeclinedException::withReason(...$decline);
        }

        if ($fail) {
            throw PaymentFailedException::fromProvider('charge the card', new RuntimeException('timed out'));
        }

        $this->charges[] = [
            'amount'         => $request->amount->amount,
            'currency'       => $request->currency,
            'reference'      => $request->reference,
            'lastFour'       => $request->card->lastFour(),
            'idempotencyKey' => $request->idempotencyKey,
            'customerEmail'  => $request->customerEmail,
            'metadata'       => $request->metadata,
        ];

        return new DirectCharge(sprintf('txn_fake_%d', count($this->charges)));
    }

    /**
     * Decline the next charge with the provider's code and reason.
     */
    public function declineNext(string $code, string $reason): void
    {
        $this->declineNext = [$code, $reason];
    }

    /**
     * Fail the next charge as a provider whose answer never arrived.
     */
    public function failNext(): void
    {
        $this->failNext = true;
    }

    #[Override]
    public function refund(string $chargeId, ?Money $amount = null, ?string $idempotencyKey = null): RefundResult
    {
        $this->refunds[] = [
            'chargeId'       => $chargeId,
            'amount'         => $amount?->amount,
            'idempotencyKey' => $idempotencyKey,
        ];

        return new RefundResult(sprintf('rf_fake_%d', count($this->refunds)), 'succeeded');
    }
}
