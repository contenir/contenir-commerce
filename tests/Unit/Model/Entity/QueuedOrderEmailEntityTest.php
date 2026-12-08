<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Unit\Model\Entity;

use Contenir\Commerce\Model\Entity\QueuedOrderEmailEntity;
use Contenir\Commerce\Order\Email\QueuedEmailKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
final class QueuedOrderEmailEntityTest extends TestCase
{
    /**
     * @return array<string, array{int|null, int}>
     */
    public static function refundProvider(): array
    {
        return [
            'a refund'         => [2_550, 2_550],
            'no refund at all' => [null, 0],
        ];
    }

    #[Test]
    public function aNewEmailTakesTheColumnDefaults(): void
    {
        $email = new QueuedOrderEmailEntity();

        static::assertSame(
            [null, 0, QueuedEmailKind::Dispatched, null, false, null, null],
            [
                $email->queuedEmailId,
                $email->orderId,
                $email->email,
                $email->refundAmount,
                $email->refundFull,
                $email->queuedAt,
                $email->handledAt,
            ],
        );
    }

    #[DataProvider('refundProvider')]
    #[Test]
    public function theRefundIsReadAsMoney(?int $stored, int $cents): void
    {
        $email               = new QueuedOrderEmailEntity();
        $email->refundAmount = $stored;

        static::assertSame($cents, $email->getRefundAmount()->amount);
    }
}
