<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Integration\Model\Repository;

use Contenir\Commerce\Model\Entity\ShippingRateEntity;
use Contenir\Commerce\Model\Repository\ShippingRateRepository;
use Contenir\Commerce\Tests\Trait\RateTableTrait;
use Contenir\Commerce\Tests\Trait\SqliteDatabaseTrait;
use DateTimeImmutable;
use Override;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_map;

#[Group('integration')]
#[Group('repository')]
final class ShippingRateRepositoryTest extends TestCase
{
    use RateTableTrait;
    use SqliteDatabaseTrait;

    private ShippingRateRepository $repository;

    #[Test]
    public function aClassHasOneRatePerZoneAtMost(): void
    {
        $this->expectException(PDOException::class);
        $this->expectExceptionMessage(
            'UNIQUE constraint failed: shipping_rate.shipping_class_id, shipping_rate.shipping_zone_id',
        );

        $this->insert('shipping_rate', ['shipping_class_id' => 1, 'shipping_zone_id' => 1, 'first_item' => 1]);
    }

    #[Test]
    public function aClassWithoutARateForTheZoneHasNone(): void
    {
        static::assertNull($this->repository->findOneByClassAndZone(3, 2));
    }

    #[Test]
    public function findsTheRateOfAClassForAZone(): void
    {
        $rate = $this->repository->findOneByClassAndZone(1, 2);

        static::assertSame([1, 2, 3_000, 1_500], [
            $rate?->shippingClassId,
            $rate?->shippingZoneId,
            $rate?->firstItem,
            $rate?->eachAdditional,
        ]);
    }

    #[Test]
    public function findsTheRatesOfAZoneByClass(): void
    {
        $this->insert('shipping_class', ['name' => 'Poster']);
        $this->insert('shipping_rate', ['shipping_class_id' => 4, 'shipping_zone_id' => 1, 'first_item' => 1_200]);
        $this->insert('shipping_rate', ['shipping_class_id' => 4, 'shipping_zone_id' => 2, 'first_item' => 0]);

        static::assertSame(
            [[1, 3_000], [2, 6_000], [4, 0]],
            array_map(
                static fn(ShippingRateEntity $rate): array => [$rate->shippingClassId, $rate->firstItem],
                $this->repository->findByZoneId(2),
            ),
        );
    }

    #[Test]
    public function mapsEveryColumn(): void
    {
        $this->updateBehindTheManager(
            "UPDATE shipping_rate SET created = '2026-08-01 09:00:00', updated = '2026-08-02 09:00:00'",
        );

        $rate = $this->repository->find(2);

        static::assertEquals(
            [
                2,
                1,
                2,
                3_000,
                1_500,
                new DateTimeImmutable('2026-08-01 09:00:00'),
                new DateTimeImmutable('2026-08-02 09:00:00'),
            ],
            [
                $rate?->shippingRateId,
                $rate?->shippingClassId,
                $rate?->shippingZoneId,
                $rate?->firstItem,
                $rate?->eachAdditional,
                $rate?->created,
                $rate?->updated,
            ],
        );
    }

    #[Test]
    public function newEntitiesAreShippingRates(): void
    {
        static::assertInstanceOf(ShippingRateEntity::class, $this->repository->newEntity());
    }

    #[Override]
    protected function setUp(): void
    {
        $this->setUpDatabase();
        $this->seedRateTable();
        $this->repository = new ShippingRateRepository($this->em);
    }
}
