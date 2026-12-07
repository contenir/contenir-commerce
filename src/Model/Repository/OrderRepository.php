<?php

declare(strict_types=1);

namespace Contenir\Commerce\Model\Repository;

use Contenir\Commerce\Exception\ConfigurationException;
use Contenir\Commerce\Model\Entity\AbstractOrderEntity;
use Contenir\Commerce\Model\Entity\OrderEntity;
use Contenir\Commerce\Order\OrderStatus;
use Contenir\Db\Model\EntityManager;
use Contenir\Db\Model\Exception\ExceptionInterface as DbModelException;
use Contenir\Db\Model\Exception\PersistenceException;
use Contenir\Db\Model\Repository;
use Contenir\Db\Model\Type\TypeRegistry;
use DateTimeImmutable;
use PhpDb\Adapter\AdapterInterface;
use PhpDb\Sql\Argument;
use PhpDb\Sql\Sql;

/**
 * The adapter, needed by claimForCharge(), markPaid() and
 * markCancelledRefunded(), must be the one the EntityManager runs on, so
 * that their updates join its transaction. The type registry converts the
 * time markCancelledRefunded() writes; without one, contenir-db-model's
 * defaults are used.
 *
 * @extends Repository<AbstractOrderEntity>
 *
 * @api
 */
final class OrderRepository extends Repository
{
    /**
     * @param class-string<AbstractOrderEntity> $entityClass
     *
     * @throws DbModelException When the entity mapping is invalid.
     */
    public function __construct(
        EntityManager $em,
        string $entityClass = OrderEntity::class,
        private readonly ?AdapterInterface $adapter = null,
        private readonly ?TypeRegistry $types = null,
    ) {
        parent::__construct($em, $entityClass);
    }

    /**
     * Claims a pending order for one attempt to charge it: sets its direct
     * charge id to the attempt if, and only if, the order is still pending
     * and unclaimed, in one conditional UPDATE whose affected-row count says
     * whether it was. Run inside the EntityManager's transaction, so that
     * rolling back releases the claim: the database holds the row until the
     * transaction ends, so of two requests paying for the same order at once
     * the second waits, then finds it paid (or, if the first rolled back,
     * claims it in turn). An entity of this order the EntityManager already
     * holds is not updated.
     *
     * @throws ConfigurationException When the repository was built without the adapter.
     * @throws DbModelException
     */
    public function claimForCharge(int $orderId, string $attempt): bool
    {
        $adapter = $this->adapter ?? throw ConfigurationException::missingAdapter(self::class);
        $id      = $this->metadata->getField('orderId');
        $status  = $this->metadata->getField('status');
        $charge  = $this->metadata->getField('directChargeId');
        $sql     = new Sql($adapter);
        $claim   = $sql->update($this->metadata->getTableIdentifier())->set([$charge->columnName => $attempt]);
        $claim
            ->where
            ->equalTo(Argument::identifier($id->columnName), Argument::value($orderId))
            ->equalTo(Argument::identifier($status->columnName), Argument::value(OrderStatus::Pending->value))
            ->isNull(Argument::identifier($charge->columnName));

        $result = $sql->prepareStatementForSqlObject($claim)->execute() ?? throw PersistenceException::noResult();

        return 1 === $result->getAffectedRows();
    }

    /**
     * Orders in one status, newest first.
     *
     * @return list<AbstractOrderEntity>
     *
     * @throws DbModelException
     */
    public function findByStatus(OrderStatus $status): array
    {
        return $this->findBy(['status' => $status], ['orderId' => 'DESC']);
    }

    /**
     * @throws DbModelException
     */
    public function findOneByCheckoutSessionId(string $sessionId): ?AbstractOrderEntity
    {
        return $this->findOneBy(['stripeCheckoutSessionId' => $sessionId]);
    }

    /**
     * @throws DbModelException
     */
    public function findOneByOrderRef(string $orderRef): ?AbstractOrderEntity
    {
        return $this->findOneBy(['orderRef' => $orderRef]);
    }

    /**
     * Records that a cancelled order's late payment has been refunded, by
     * setting its refundedAt if, and only if, the order is cancelled and not
     * yet refunded, in one conditional UPDATE whose affected-row count says
     * whether this call did. Run inside the EntityManager's transaction,
     * before the refund: of two completions of the same cancelled order at
     * once the second waits, then finds it refunded (or, if the first rolled
     * back, records it in turn). An entity of this order the EntityManager
     * already holds is not updated.
     *
     * @throws ConfigurationException When the repository was built without the adapter.
     * @throws DbModelException
     */
    public function markCancelledRefunded(int $orderId, DateTimeImmutable $at): bool
    {
        $adapter  = $this->adapter ?? throw ConfigurationException::missingAdapter(self::class);
        $types    = $this->types ?? TypeRegistry::withDefaults();
        $id       = $this->metadata->getField('orderId');
        $status   = $this->metadata->getField('status');
        $refunded = $this->metadata->getField('refundedAt');
        $sql      = new Sql($adapter);
        $mark     = $sql->update($this->metadata->getTableIdentifier())->set([
            $refunded->columnName => $types->toDatabase($refunded, $at),
        ]);
        $mark
            ->where
            ->equalTo(Argument::identifier($id->columnName), Argument::value($orderId))
            ->equalTo(Argument::identifier($status->columnName), Argument::value(OrderStatus::Cancelled->value))
            ->isNull(Argument::identifier($refunded->columnName));

        $result = $sql->prepareStatementForSqlObject($mark)->execute() ?? throw PersistenceException::noResult();

        return 1 === $result->getAffectedRows();
    }

    /**
     * Moves an order to paid if, and only if, it is still pending, in one
     * conditional UPDATE whose affected-row count says whether this call
     * did. Run inside the EntityManager's transaction, before anything else
     * the completion writes: the database holds the row until the
     * transaction ends, so of two completions of the same order at once the
     * second waits, then finds it no longer pending (or, if the first rolled
     * back, moves it in turn). An entity of this order the EntityManager
     * already holds is not updated.
     *
     * @throws ConfigurationException When the repository was built without the adapter.
     * @throws DbModelException
     */
    public function markPaid(int $orderId): bool
    {
        $adapter = $this->adapter ?? throw ConfigurationException::missingAdapter(self::class);
        $id      = $this->metadata->getField('orderId');
        $status  = $this->metadata->getField('status');
        $sql     = new Sql($adapter);
        $mark    = $sql->update($this->metadata->getTableIdentifier())->set([
            $status->columnName => OrderStatus::Paid->value,
        ]);
        $mark
            ->where
            ->equalTo(Argument::identifier($id->columnName), Argument::value($orderId))
            ->equalTo(Argument::identifier($status->columnName), Argument::value(OrderStatus::Pending->value));

        $result = $sql->prepareStatementForSqlObject($mark)->execute() ?? throw PersistenceException::noResult();

        return 1 === $result->getAffectedRows();
    }

    /**
     * A new, unsaved entity of the class this repository hydrates.
     */
    public function newEntity(): AbstractOrderEntity
    {
        return new $this->metadata->className();
    }
}
