<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\TestAsset\Event;

use Override;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;

/**
 * A PSR-14 dispatcher standing in for a listener that fails on every event.
 */
final class ThrowingEventDispatcher implements EventDispatcherInterface
{
    #[Override]
    public function dispatch(object $event): object
    {
        throw new RuntimeException('listener failed');
    }
}
