<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Integration\Model\Repository;

use Contenir\Commerce\Model\Entity\ShippingClassEntity;
use Contenir\Commerce\Model\Repository\ShippingClassRepository;
use Contenir\Commerce\Tests\Trait\SqliteDatabaseTrait;
use DateTimeImmutable;
use Override;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_map;

#[Group('integration')]
#[Group('repository')]
final class ShippingClassRepositoryTest extends TestCase
{
    use SqliteDatabaseTrait;

    private ShippingClassRepository $repository;

    #[Test]
    public function findsEveryClassBySequenceThenId(): void
    {
        $this->insert('shipping_class', ['name' => 'Print', 'sequence' => 2]);
        $this->insert('shipping_class', ['name' => 'Book', 'sequence' => 2]);
        $this->insert('shipping_class', ['name' => 'Merch', 'sequence' => 1]);

        static::assertSame(
            ['Merch', 'Print', 'Book'],
            array_map(
                static fn(ShippingClassEntity $class): string => $class->name,
                $this->repository->findAllOrdered(),
            ),
        );
    }

    #[Test]
    public function mapsEveryColumn(): void
    {
        $this->insert('shipping_class', [
            'shipping_class_id' => 6,
            'name'              => 'Large print',
            'weight'            => 2_000,
            'height'            => 520,
            'width'             => 620,
            'depth'             => 30,
            'sequence'          => 4,
            'created'           => '2026-08-01 09:00:00',
            'updated'           => '2026-08-02 09:00:00',
        ]);

        $class = $this->repository->find(6);

        static::assertEquals(
            [
                6,
                'Large print',
                2_000,
                520,
                620,
                30,
                4,
                new DateTimeImmutable('2026-08-01 09:00:00'),
                new DateTimeImmutable('2026-08-02 09:00:00'),
            ],
            [
                $class?->shippingClassId,
                $class?->name,
                $class?->weight,
                $class?->height,
                $class?->width,
                $class?->depth,
                $class?->sequence,
                $class?->created,
                $class?->updated,
            ],
        );
    }

    #[Test]
    public function newEntitiesAreShippingClasses(): void
    {
        static::assertInstanceOf(ShippingClassEntity::class, $this->repository->newEntity());
    }

    #[Override]
    protected function setUp(): void
    {
        $this->setUpDatabase();
        $this->repository = new ShippingClassRepository($this->em);
    }
}
