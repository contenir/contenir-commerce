<?php

declare(strict_types=1);

namespace Contenir\Commerce\Model\Repository;

use Contenir\Commerce\Model\Entity\QueuedOrderEmailEntity;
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
 * The order emails waiting to be sent, and the atomic claim that takes one,
 * so that two senders running at once never send the same email twice.
 *
 * The adapter must be the one the EntityManager runs on, and the type
 * registry the one it converts values with.
 *
 * @extends Repository<QueuedOrderEmailEntity>
 *
 * @api
 */
final class QueuedOrderEmailRepository extends Repository
{
    /**
     * @throws DbModelException When the entity mapping is invalid.
     */
    public function __construct(
        EntityManager $em,
        private readonly AdapterInterface $adapter,
        private readonly TypeRegistry $types,
    ) {
        parent::__construct($em, QueuedOrderEmailEntity::class);
    }

    /**
     * Marks the email handled at $at, unless another sender has already
     * done so, and says whether this call took it. A taken email is never
     * offered again, so take it just before sending it.
     *
     * @throws DbModelException
     */
    public function claim(QueuedOrderEmailEntity $email, DateTimeImmutable $at): bool
    {
        $id      = $this->metadata->getField('queuedEmailId');
        $handled = $this->metadata->getField('handledAt');
        $sql     = new Sql($this->adapter);
        $claim   = $sql->update($this->metadata->getTableIdentifier())->set([
            $handled->columnName => $this->types->toDatabase($handled, $at),
        ]);
        $claim
            ->where
            ->equalTo(Argument::identifier($id->columnName), Argument::value($email->queuedEmailId))
            ->isNull(Argument::identifier($handled->columnName));

        $result = $sql->prepareStatementForSqlObject($claim)->execute() ?? throw PersistenceException::noResult();
        if (1 !== $result->getAffectedRows()) {
            return false;
        }

        $email->handledAt = $at;

        return true;
    }

    /**
     * The emails no sender has taken yet, oldest first, at most $limit of them.
     *
     * @return list<QueuedOrderEmailEntity>
     *
     * @throws DbModelException
     */
    public function findWaiting(int $limit): array
    {
        return $this->findBy(['handledAt' => null], ['queuedEmailId' => 'ASC'], $limit);
    }
}
