<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Integration\Model\Repository;

use Contenir\Commerce\Model\Entity\QueuedOrderEmailEntity;
use Contenir\Commerce\Model\Repository\QueuedOrderEmailRepository;
use Contenir\Commerce\Order\Email\QueuedEmailKind;
use Contenir\Commerce\Tests\Trait\SqliteDatabaseTrait;
use Contenir\Db\Model\Exception\PersistenceException;
use Contenir\Db\Model\Type\TypeRegistry;
use DateTimeImmutable;
use Override;
use PhpDb\Adapter\AdapterInterface;
use PhpDb\Adapter\Driver\DriverInterface;
use PhpDb\Adapter\Driver\StatementInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_map;

/**
 * Emails 1, 2 and 4 wait to be sent, oldest first; email 3 was handled.
 * Email 2 is a partial refund of $25.50 on order 8.
 */
#[Group('integration')]
#[Group('repository')]
final class QueuedOrderEmailRepositoryTest extends TestCase
{
    use SqliteDatabaseTrait;

    private const string AT = '2026-12-08 09:30:00';

    private QueuedOrderEmailRepository $repository;

    #[Test]
    public function aClaimMarksTheEmailHandled(): void
    {
        $email = $this->waiting(1);

        static::assertSame(
            [true, self::AT, self::AT],
            [
                $this->repository->claim($email, new DateTimeImmutable(self::AT)),
                $email->handledAt?->format('Y-m-d H:i:s'),
                $this->column('commerce_order_email_queue', 'handled_at', 'queued_email_id', 1),
            ],
        );
    }

    #[Test]
    public function aClaimThatReturnsNoResultFails(): void
    {
        $statement = static::createStub(StatementInterface::class);
        $statement->method('execute')->willReturn(null);
        $driver = static::createStub(DriverInterface::class);
        $driver->method('createStatement')->willReturn($statement);
        $adapter = static::createStub(AdapterInterface::class);
        $adapter->method('getDriver')->willReturn($driver);
        $adapter->method('getPlatform')->willReturn($this->adapter->getPlatform());

        $this->expectException(PersistenceException::class);
        $this->expectExceptionMessage('The database driver returned no result for a write statement');

        (new QueuedOrderEmailRepository($this->em, $adapter, TypeRegistry::withDefaults()))->claim(
            $this->waiting(1),
            new DateTimeImmutable(self::AT),
        );
    }

    #[Test]
    public function anEmailAnotherSenderTookIsNotTakenAgain(): void
    {
        $email = $this->waiting(1);
        $this->updateBehindTheManager(
            "UPDATE commerce_order_email_queue SET handled_at = '2026-12-08 09:29:00' WHERE queued_email_id = 1",
        );

        static::assertSame(
            [false, null, '2026-12-08 09:29:00'],
            [
                $this->repository->claim($email, new DateTimeImmutable(self::AT)),
                $email->handledAt,
                $this->column('commerce_order_email_queue', 'handled_at', 'queued_email_id', 1),
            ],
        );
    }

    #[Test]
    public function aRefundIsReadWithItsAmountAndWhetherItWasInFull(): void
    {
        $email = $this->waiting(2);

        static::assertSame(
            [8, QueuedEmailKind::Refunded, 2_550, false],
            [$email->orderId, $email->email, $email->getRefundAmount()->amount, $email->refundFull],
        );
    }

    #[Test]
    public function onlyAsManyAsAskedForAreFound(): void
    {
        static::assertSame([1, 2], $this->ids($this->repository->findWaiting(2)));
    }

    #[Test]
    public function theEmailsWaitingAreFoundOldestFirst(): void
    {
        static::assertSame([1, 2, 4], $this->ids($this->repository->findWaiting(10)));
    }

    #[Override]
    protected function setUp(): void
    {
        $this->setUpDatabase();
        $this->repository = new QueuedOrderEmailRepository($this->em, $this->adapter, TypeRegistry::withDefaults());

        $rows = [
            [7, 'dispatched', null,  0, null],
            [8, 'refunded',   2_550, 0, null],
            [8, 'refunded',   4_000, 1, '2026-12-08 09:00:00'],
            [9, 'dispatched', null,  0, null],
        ];
        foreach ($rows as [$order, $email, $amount, $full, $handled]) {
            $this->insert('commerce_order_email_queue', [
                'order_id'      => $order,
                'email'         => $email,
                'refund_amount' => $amount,
                'refund_full'   => $full,
                'queued_at'     => '2026-12-08 08:00:00',
                'handled_at'    => $handled,
            ]);
        }
    }

    /**
     * @param list<QueuedOrderEmailEntity> $emails
     *
     * @return list<int|null>
     */
    private function ids(array $emails): array
    {
        return array_map(static fn(QueuedOrderEmailEntity $email): ?int => $email->queuedEmailId, $emails);
    }

    private function waiting(int $id): QueuedOrderEmailEntity
    {
        $email = $this->repository->find($id);
        static::assertNotNull($email);

        return $email;
    }
}
