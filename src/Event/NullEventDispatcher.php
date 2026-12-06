<?php

declare(strict_types=1);

namespace Contenir\Commerce\Event;

use Override;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * The PSR-14 dispatcher the order services use when the container has no
 * EventDispatcherInterface: it hands every event back without calling any
 * listener.
 *
 * @api
 */
final class NullEventDispatcher implements EventDispatcherInterface
{
    #[Override]
    public function dispatch(object $event): object
    {
        return $event;
    }
}
