<?php

declare(strict_types=1);

namespace Contenir\Commerce\Order;

use Contenir\Commerce\Exception\ConfigurationException;
use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Exception\OrderNotFoundException;
use Contenir\Commerce\Model\Entity\AbstractOrderEntity;
use Contenir\Commerce\Model\Entity\AbstractOrderItemEntity;
use Contenir\Commerce\Model\Repository\OrderItemRepository;
use Contenir\Commerce\Model\Repository\OrderRepository;
use Contenir\Db\Model\EntityManager;
use Contenir\Db\Model\Exception\ExceptionInterface as DbModelException;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Throwable;

use function array_map;

/**
 * Persistence and time for the order services: the EntityManager, the
 * order and line repositories, and the clock every recorded time comes
 * from.
 *
 * @mago-expect lint:too-many-methods One method per persistence step the order services take.
 *
 * @internal
 */
final readonly class OrderStore
{
    public function __construct(
        private EntityManager $em,
        private OrderRepository $orders,
        private OrderItemRepository $orderItems,
        private ClockInterface $clock,
    ) {}

    /**
     * Deletes the order and its lines, in one transaction.
     *
     * @throws OrderNotFoundException When the order has not been saved.
     * @throws Throwable Database errors, after rolling back.
     */
    public function deleteOrder(AbstractOrderEntity $order): void
    {
        $this->em->transactional(
            /**
             * @throws OrderNotFoundException
             * @throws DbModelException
             */
            function () use ($order): void {
                foreach ($this->orderItems->findByOrderId($order->getId()) as $line) {
                    $this->em->delete($line);
                }

                $this->em->delete($order);
            },
        );
    }

    /**
     * @throws DbModelException
     */
    public function findByCheckoutSession(string $sessionId): ?AbstractOrderEntity
    {
        return $this->orders->findOneByCheckoutSessionId($sessionId);
    }

    /**
     * Records the refund of a cancelled order in the database if it has
     * none yet, returning whether this call did. See
     * OrderRepository::markCancelledRefunded().
     *
     * @throws OrderNotFoundException When the order has not been saved.
     * @throws ConfigurationException When the order repository has no adapter.
     * @throws DbModelException
     */
    public function markCancelledRefunded(AbstractOrderEntity $order, DateTimeImmutable $at): bool
    {
        return $this->orders->markCancelledRefunded($order->getId(), $at);
    }

    /**
     * Moves the order to paid in the database if it is still pending,
     * returning whether this call did. See OrderRepository::markPaid().
     *
     * @throws OrderNotFoundException When the order has not been saved.
     * @throws ConfigurationException When the order repository has no adapter.
     * @throws DbModelException
     */
    public function markPaid(AbstractOrderEntity $order): bool
    {
        return $this->orders->markPaid($order->getId());
    }

    public function newLine(): AbstractOrderItemEntity
    {
        return $this->orderItems->newEntity();
    }

    public function newOrder(): AbstractOrderEntity
    {
        return $this->orders->newEntity();
    }

    public function now(): DateTimeImmutable
    {
        return $this->clock->now();
    }

    /**
     * The order's lines as purchase items, in the order they were added. A
     * line whose variant has since been deleted has variant id 0.
     *
     * @return list<PurchaseItem>
     *
     * @throws OrderNotFoundException When the order has not been saved.
     * @throws InvalidArgumentException When a stored price is negative.
     * @throws DbModelException
     */
    public function purchaseItemsFor(AbstractOrderEntity $order): array
    {
        return array_map(
            static fn(AbstractOrderItemEntity $line): PurchaseItem => new PurchaseItem(
                $line->itemVariantId ?? 0,
                $line->title,
                $line->getUnitPrice(),
                $line->quantity,
                $line->variantLabel,
                $line->description,
            ),
            $this->orderItems->findByOrderId($order->getId()),
        );
    }

    /**
     * Overwrites the entity with its stored values, discarding unsaved
     * changes.
     *
     * @throws DbModelException
     */
    public function refresh(object $entity): void
    {
        $this->em->refresh($entity);
    }

    /**
     * @throws DbModelException
     */
    public function save(object $entity): void
    {
        $this->em->save($entity);
    }

    /**
     * @template R
     *
     * @param callable(): R $work
     *
     * @return R
     *
     * @throws Throwable Whatever $work throws, after rolling back.
     */
    public function transactional(callable $work): mixed
    {
        return $this->em->transactional($work);
    }
}
