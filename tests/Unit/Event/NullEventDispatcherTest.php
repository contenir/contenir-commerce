<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Unit\Event;

use Contenir\Commerce\Event\NullEventDispatcher;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;

#[Group('unit')]
final class NullEventDispatcherTest extends TestCase
{
    #[Test]
    public function handsTheEventBackUntouched(): void
    {
        $event = new stdClass();

        static::assertSame($event, (new NullEventDispatcher())->dispatch($event));
    }
}
