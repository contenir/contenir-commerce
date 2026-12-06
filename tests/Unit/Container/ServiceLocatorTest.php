<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Unit\Container;

use Contenir\Commerce\Clock\SystemClock;
use Contenir\Commerce\Container\ServiceLocator;
use Contenir\Commerce\Exception\ConfigurationException;
use Contenir\Commerce\Tests\TestAsset\Container\ArrayContainer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use stdClass;

#[Group('unit')]
final class ServiceLocatorTest extends TestCase
{
    #[Test]
    public function anOptionalServiceOfAnotherTypeIsRejected(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(
            'Service "Psr\Clock\ClockInterface" must be a Psr\Clock\ClockInterface, got stdClass',
        );

        ServiceLocator::optional(new ArrayContainer([ClockInterface::class => new stdClass()]), ClockInterface::class);
    }

    #[Test]
    public function anOptionalServiceTheContainerHasIsReturned(): void
    {
        $clock = new SystemClock();

        static::assertSame(
            $clock,
            ServiceLocator::optional(new ArrayContainer([ClockInterface::class => $clock]), ClockInterface::class),
        );
    }

    #[Test]
    public function anOptionalServiceTheContainerLacksIsNull(): void
    {
        static::assertNull(ServiceLocator::optional(new ArrayContainer(), ClockInterface::class));
    }

    #[Test]
    public function rejectsAServiceOfAnotherType(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(
            'Service "Psr\Clock\ClockInterface" must be a Psr\Clock\ClockInterface, got stdClass',
        );

        ServiceLocator::get(new ArrayContainer([ClockInterface::class => new stdClass()]), ClockInterface::class);
    }

    #[Test]
    public function returnsAServiceOfTheRequestedType(): void
    {
        $clock = new SystemClock();

        static::assertSame(
            $clock,
            ServiceLocator::get(new ArrayContainer([ClockInterface::class => $clock]), ClockInterface::class),
        );
    }
}
