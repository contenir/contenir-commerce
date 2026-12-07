<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Integration\Model\Repository;

use Contenir\Commerce\Discount\VoucherProblem;
use Contenir\Commerce\Discount\VoucherRedemption;
use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Exception\OrderNotFoundException;
use Contenir\Commerce\Exception\VoucherRejectedException;
use Contenir\Commerce\Model\Entity\AbstractOrderEntity;
use Contenir\Commerce\Model\Entity\OrderEntity;
use Contenir\Commerce\Model\Entity\VoucherEntity;
use Contenir\Commerce\Model\Repository\OrderRepository;
use Contenir\Commerce\Model\Repository\VoucherRepository;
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

/**
 * Voucher 1, WINTER, may be used once and has not been; voucher 2, SPRING,
 * has no limit and has been used five times; voucher 3, AUTUMN, has used
 * both its uses. Orders 1 and 2 carry WINTER, order 3 SPRING, order 4
 * AUTUMN, and order 5 a voucher since deleted.
 */
#[Group('integration')]
#[Group('repository')]
final class VoucherRepositoryTest extends TestCase
{
    use SqliteDatabaseTrait;

    private const string AT = '2026-08-20 10:20:00';

    private VoucherRepository $repository;

    #[Test]
    public function aCodeIsFoundHoweverItIsTyped(): void
    {
        static::assertSame(1, $this->repository->findOneByCode(" winter \n")?->voucherId);
    }

    #[Test]
    public function aDeletedVoucherIsLostAndLeavesTheOrderUnredeemed(): void
    {
        static::assertSame(
            [VoucherRedemption::Lost, null],
            [$this->redeem(5), $this->column('commerce_order', 'voucher_redeemed_at', 'order_id', 5)],
        );
    }

    #[Test]
    public function aFoundVoucherIsReadAsStoredNow(): void
    {
        $held = $this->repository->find(1);
        $this->updateBehindTheManager('UPDATE commerce_voucher SET times_used = 1 WHERE voucher_id = 1');

        $found = $this->repository->findOneByCode('WINTER');

        static::assertSame([true, 1], [$found === $held, $found?->timesUsed]);
    }

    #[Test]
    public function aKnownCodeIsGot(): void
    {
        static::assertSame(2, $this->repository->getByCode('spring')->voucherId);
    }

    #[Test]
    public function anOrderIsCountedOnceHoweverOftenItsVoucherIsRedeemed(): void
    {
        static::assertSame(
            [VoucherRedemption::Redeemed, VoucherRedemption::AlreadyRedeemed, 6],
            [$this->redeem(3), $this->redeem(3), $this->column('commerce_voucher', 'times_used', 'voucher_id', 2)],
        );
    }

    #[Test]
    public function anOrderWithoutAVoucherCannotRedeemOne(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Only an order with a voucher can redeem it');

        $this->repository->redeemFor(new OrderEntity(), new DateTimeImmutable(self::AT));
    }

    #[Test]
    public function anUnknownCodeFindsNothing(): void
    {
        static::assertNull($this->repository->findOneByCode('SUMMER'));
    }

    #[Test]
    public function anUnknownCodeIsRejectedAsTyped(): void
    {
        $this->expectExceptionObject(VoucherRejectedException::forProblem('SUMMER', VoucherProblem::Unknown));

        $this->repository->getByCode(' summer');
    }

    #[Test]
    public function anUnsavedOrderCannotRedeemItsVoucher(): void
    {
        $order            = new OrderEntity();
        $order->voucherId = 1;

        $this->expectException(OrderNotFoundException::class);

        $this->repository->redeemFor($order, new DateTimeImmutable(self::AT));
    }

    #[Test]
    public function aRedemptionTheDriverReturnsNoResultForIsAnError(): void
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

        (new VoucherRepository($this->em, $adapter, TypeRegistry::withDefaults()))->redeemFor(
            $this->order(1),
            new DateTimeImmutable(self::AT),
        );
    }

    #[Test]
    public function aVoucherAtItsLimitIsLostAndKeepsItsCount(): void
    {
        static::assertSame(
            [VoucherRedemption::Lost, 2, null],
            [
                $this->redeem(4),
                $this->column('commerce_voucher', 'times_used', 'voucher_id', 3),
                $this->column('commerce_order', 'voucher_redeemed_at', 'order_id', 4),
            ],
        );
    }

    #[Test]
    public function aVoucherWithoutALimitIsRedeemedEveryTime(): void
    {
        static::assertSame(
            [VoucherRedemption::Redeemed, 6],
            [$this->redeem(3), $this->column('commerce_voucher', 'times_used', 'voucher_id', 2)],
        );
    }

    #[Test]
    public function newEntitiesAreVouchers(): void
    {
        static::assertInstanceOf(VoucherEntity::class, $this->repository->newEntity());
    }

    #[Test]
    public function redeemingUsesTheVoucherAndMarksOnlyItsOrder(): void
    {
        $order = $this->order(1);

        static::assertSame(
            [
                VoucherRedemption::Redeemed,
                ['times_used' => 1, 'updated' => self::AT],
                [self::AT, null],
                [5, null],
                null,
            ],
            [
                $this->repository->redeemFor($order, new DateTimeImmutable(self::AT)),
                $this->usage(1),
                [
                    $this->column('commerce_order', 'voucher_redeemed_at', 'order_id', 1),
                    $this->column('commerce_order', 'voucher_redeemed_at', 'order_id', 2),
                ],
                [$this->usage(2)['times_used'], $this->usage(2)['updated']],
                $order->voucherRedeemedAt,
            ],
        );
    }

    #[Test]
    public function theLastUseGoesToOneOrderAndTheOtherLosesIt(): void
    {
        static::assertSame(
            [VoucherRedemption::Redeemed, VoucherRedemption::Lost, 1, [self::AT, null]],
            [
                $this->redeem(1),
                $this->redeem(2),
                $this->column('commerce_voucher', 'times_used', 'voucher_id', 1),
                [
                    $this->column('commerce_order', 'voucher_redeemed_at', 'order_id', 1),
                    $this->column('commerce_order', 'voucher_redeemed_at', 'order_id', 2),
                ],
            ],
        );
    }

    #[Override]
    protected function setUp(): void
    {
        $this->setUpDatabase();
        $this->repository = new VoucherRepository($this->em, $this->adapter, TypeRegistry::withDefaults());

        foreach ([['WINTER', 1, 0], ['SPRING', null, 5], ['AUTUMN', 2, 2]] as [$code, $limit, $used]) {
            $this->insert('commerce_voucher', [
                'code'           => $code,
                'discount_value' => 2_000,
                'usage_limit'    => $limit,
                'times_used'     => $used,
            ]);
        }

        foreach ([1, 1, 2, 3, 99] as $voucherId) {
            $this->insert('commerce_order', ['order_ref' => 'ORD', 'voucher_id' => $voucherId, 'voucher_code' => 'X']);
        }
    }

    private function order(int $orderId): AbstractOrderEntity
    {
        return (new OrderRepository($this->em))->find($orderId) ?? throw OrderNotFoundException::unsaved();
    }

    private function redeem(int $orderId): VoucherRedemption
    {
        return $this->repository->redeemFor($this->order($orderId), new DateTimeImmutable(self::AT));
    }

    /**
     * @return array<string, mixed>
     */
    private function usage(int $voucherId): array
    {
        $row = $this->row('commerce_voucher', 'voucher_id', $voucherId);

        return ['times_used' => $row['times_used'], 'updated' => $row['updated']];
    }
}
