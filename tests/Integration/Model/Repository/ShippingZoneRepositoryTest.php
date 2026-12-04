<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Integration\Model\Repository;

use Contenir\Commerce\Model\Entity\ShippingZoneEntity;
use Contenir\Commerce\Model\Repository\ShippingZoneRepository;
use Contenir\Commerce\Tests\Trait\SqliteDatabaseTrait;
use DateTimeImmutable;
use Override;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_map;

#[Group('integration')]
#[Group('repository')]
final class ShippingZoneRepositoryTest extends TestCase
{
    use SqliteDatabaseTrait;

    private ShippingZoneRepository $repository;

    #[Test]
    public function findsEveryZoneBySequenceThenId(): void
    {
        $this->insert('shipping_zone', ['name' => 'Rest of world', 'sequence' => 2]);
        $this->insert('shipping_zone', ['name' => 'Overseas', 'sequence' => 2]);
        $this->insert('shipping_zone', ['name' => 'Domestic', 'sequence' => 1]);

        static::assertSame(
            ['Domestic', 'Rest of world', 'Overseas'],
            array_map(static fn(ShippingZoneEntity $zone): string => $zone->name, $this->repository->findAllOrdered()),
        );
    }

    #[Test]
    public function mapsEveryColumn(): void
    {
        $this->insert('shipping_zone', [
            'shipping_zone_id' => 4,
            'name'             => 'Domestic',
            'sequence'         => 3,
            'created'          => '2026-08-01 09:00:00',
            'updated'          => '2026-08-02 09:00:00',
        ]);

        $zone = $this->repository->find(4);

        static::assertEquals(
            [
                4,
                'Domestic',
                3,
                new DateTimeImmutable('2026-08-01 09:00:00'),
                new DateTimeImmutable('2026-08-02 09:00:00'),
            ],
            [$zone?->shippingZoneId, $zone?->name, $zone?->sequence, $zone?->created, $zone?->updated],
        );
    }

    #[Test]
    public function newEntitiesAreShippingZones(): void
    {
        static::assertInstanceOf(ShippingZoneEntity::class, $this->repository->newEntity());
    }

    #[Override]
    protected function setUp(): void
    {
        $this->setUpDatabase();
        $this->repository = new ShippingZoneRepository($this->em);
    }
}
