<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\TestAsset\Event;

use Contenir\Commerce\Order\Event\OrderStatusChanged;
use Contenir\Commerce\Order\Event\RefundRecorded;
use Override;
use Psr\EventDispatcher\EventDispatcherInterface;

use function array_map;
use function sprintf;

/**
 * A PSR-14 dispatcher that keeps every event it is given, in order.
 */
final class RecordingEventDispatcher implements EventDispatcherInterface
{
    /**
     * @var list<object>
     */
    public array $events = [];

    #[Override]
    public function dispatch(object $event): object
    {
        $this->events[] = $event;

        return $event;
    }

    /**
     * Each recorded status change as "from -> to @ time" and each refund as
     * "refund cents full|partial @ time", for compact assertions.
     *
     * @return list<string>
     */
    public function moves(): array
    {
        return array_map(
            static fn(object $event): string => match (true) {
                $event instanceof OrderStatusChanged => sprintf(
                    '%s -> %s @ %s',
                    $event->from->value,
                    $event->to->value,
                    $event->at->format('Y-m-d H:i:s'),
                ),
                $event instanceof RefundRecorded => sprintf(
                    'refund %d %s @ %s',
                    $event->amount->amount,
                    $event->full ? 'full' : 'partial',
                    $event->at->format('Y-m-d H:i:s'),
                ),
                default => $event::class,
            },
            $this->events,
        );
    }
}
