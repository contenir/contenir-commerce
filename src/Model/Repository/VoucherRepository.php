<?php

declare(strict_types=1);

namespace Contenir\Commerce\Model\Repository;

use Contenir\Commerce\Discount\VoucherProblem;
use Contenir\Commerce\Discount\VoucherRedemption;
use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Exception\OrderNotFoundException;
use Contenir\Commerce\Exception\VoucherRejectedException;
use Contenir\Commerce\Model\Entity\AbstractOrderEntity;
use Contenir\Commerce\Model\Entity\VoucherEntity;
use Contenir\Db\Model\EntityManager;
use Contenir\Db\Model\Exception\ExceptionInterface as DbModelException;
use Contenir\Db\Model\Exception\PersistenceException;
use Contenir\Db\Model\Repository;
use Contenir\Db\Model\Type\TypeRegistry;
use DateTimeImmutable;
use PhpDb\Adapter\AdapterInterface;
use PhpDb\Sql\AbstractPreparableSql;
use PhpDb\Sql\Argument;
use PhpDb\Sql\Expression;
use PhpDb\Sql\Sql;

/**
 * Finders for vouchers by code, and the atomic redemption that uses a
 * voucher up for a paid order.
 *
 * The adapter must be the one the EntityManager runs on (contenir-db-model's
 * "contenir_db_model.adapter" service), so that a redemption joins the
 * EntityManager's transaction, and the type registry the one it converts
 * values with.
 *
 * @extends Repository<VoucherEntity>
 *
 * @api
 */
final class VoucherRepository extends Repository
{
    /**
     * @throws DbModelException When the entity mapping is invalid.
     */
    public function __construct(
        EntityManager $em,
        private readonly AdapterInterface $adapter,
        private readonly TypeRegistry $types,
    ) {
        parent::__construct($em, VoucherEntity::class);
    }

    /**
     * The voucher with the code, typed in any case and with spaces around
     * it, as stored now (re-read when the EntityManager already holds it),
     * or null.
     *
     * @throws DbModelException
     */
    public function findOneByCode(string $code): ?VoucherEntity
    {
        $voucher = $this->findOneBy(['code' => VoucherEntity::normaliseCode($code)]);
        if (null !== $voucher) {
            $this->em->refresh($voucher);
        }

        return $voucher;
    }

    /**
     * @throws VoucherRejectedException When no voucher has the code (VoucherProblem::Unknown).
     * @throws DbModelException
     */
    public function getByCode(string $code): VoucherEntity
    {
        return (
            $this->findOneByCode($code)
                ?? throw VoucherRejectedException::forProblem(
                    VoucherEntity::normaliseCode($code),
                    VoucherProblem::Unknown,
                )
        );
    }

    public function newEntity(): VoucherEntity
    {
        return new VoucherEntity();
    }

    /**
     * Uses the order's voucher once, for its completed payment, if the
     * voucher's limit allows, with conditional UPDATEs whose affected-row
     * counts decide, so it is safe under concurrency on SQLite, MySQL and
     * PostgreSQL alike:
     *
     * 1. the order's voucher_redeemed_at is set where it is still null, so
     *    that two completions of one order use the voucher once
     *    (AlreadyRedeemed for the second);
     * 2. the voucher's times_used goes up by one where it is below the
     *    voucher's usage_limit (or there is none), so that of two orders
     *    racing for the last use exactly one gets it (Redeemed);
     * 3. when the voucher is used up or gone, step 1 is undone (Lost).
     *
     * Run it inside the EntityManager's transaction, so that rolling back
     * returns the use. The order entity is not changed: set its
     * voucherRedeemedAt when Redeemed is returned, before saving it.
     *
     * @throws InvalidArgumentException When the order has no voucher.
     * @throws OrderNotFoundException When the order has not been saved.
     * @throws DbModelException
     */
    public function redeemFor(AbstractOrderEntity $order, DateTimeImmutable $at): VoucherRedemption
    {
        $voucherId = $order->voucherId ?? throw new InvalidArgumentException(
            'Only an order with a voucher can redeem it',
        );
        $orders   = $this->em->queryContext()->metadata->getMetadataFor($order::class);
        $orderId  = $orders->getField('orderId');
        $redeemed = $orders->getField('voucherRedeemedAt');
        $sql      = new Sql($this->adapter);

        $mark = $sql->update($orders->getTableIdentifier())->set([
            $redeemed->columnName => $this->types->toDatabase($redeemed, $at),
        ]);
        $mark
            ->where
            ->equalTo(Argument::identifier($orderId->columnName), Argument::value($order->getId()))
            ->isNull(Argument::identifier($redeemed->columnName));
        if (! $this->changesOneRow($sql, $mark)) {
            return VoucherRedemption::AlreadyRedeemed;
        }

        if ($this->use($sql, $voucherId, $at)) {
            return VoucherRedemption::Redeemed;
        }

        $unmark = $sql->update($orders->getTableIdentifier())->set([$redeemed->columnName => null]);
        $unmark->where->equalTo(Argument::identifier($orderId->columnName), Argument::value($order->getId()));
        $this->changesOneRow($sql, $unmark);

        return VoucherRedemption::Lost;
    }

    /**
     * @throws DbModelException
     */
    private function changesOneRow(Sql $sql, AbstractPreparableSql $statement): bool
    {
        $result = $sql->prepareStatementForSqlObject($statement)->execute() ?? throw PersistenceException::noResult();

        return 1 === $result->getAffectedRows();
    }

    /**
     * @throws DbModelException
     */
    private function use(Sql $sql, int $voucherId, DateTimeImmutable $at): bool
    {
        $id      = $this->metadata->getField('voucherId');
        $used    = $this->metadata->getField('timesUsed');
        $limit   = $this->metadata->getField('usageLimit');
        $updated = $this->metadata->getField('updated');
        $use     = $sql->update($this->metadata->getTableIdentifier())->set([
            $used->columnName    => new Expression('? + 1', [Argument::identifier($used->columnName)]),
            $updated->columnName => $this->types->toDatabase($updated, $at),
        ]);
        $use
            ->where
            ->equalTo(Argument::identifier($id->columnName), Argument::value($voucherId))
            ->expression('(? IS NULL OR ? < ?)', [
                Argument::identifier($limit->columnName),
                Argument::identifier($used->columnName),
                Argument::identifier($limit->columnName),
            ]);

        return $this->changesOneRow($sql, $use);
    }
}
