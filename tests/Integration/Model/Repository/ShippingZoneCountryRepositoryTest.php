<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Integration\Model\Repository;

use Contenir\Commerce\Model\Entity\ShippingZoneCountryEntity;
use Contenir\Commerce\Model\Repository\ShippingZoneCountryRepository;
use Contenir\Commerce\Tests\Trait\RateTableTrait;
use Contenir\Commerce\Tests\Trait\SqliteDatabaseTrait;
use Override;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_map;

#[Group('integration')]
#[Group('repository')]
final class ShippingZoneCountryRepositoryTest extends TestCase
{
    use RateTableTrait;
    use SqliteDatabaseTrait;

    private ShippingZoneCountryRepository $repository;

    /**
     * @return array<string, array{string, int}>
     */
    public static function countryProvider(): array
    {
        return [
            'upper case' => ['NZ', 2],
            'lower case' => ['nz', 2],
            'mixed case' => ['Au', 1],
        ];
    }

    #[Test]
    public function aCountryBelongsToOneZoneAtMost(): void
    {
        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('UNIQUE constraint failed: shipping_zone_country.country_code');

        $this->insert('shipping_zone_country', ['shipping_zone_id' => 1, 'country_code' => 'NZ']);
    }

    #[Test]
    public function aCountryInNoZoneIsNotFound(): void
    {
        static::assertNull($this->repository->findOneByCountryCode('US'));
    }

    #[Test]
    public function findsEveryCountryByCode(): void
    {
        static::assertSame(['AU', 'GB', 'NZ'], $this->codes($this->repository->findAllOrdered()));
    }

    #[Test]
    public function findsTheCountriesOfAZoneByCode(): void
    {
        static::assertSame(['GB', 'NZ'], $this->codes($this->repository->findByZoneId(2)));
    }

    #[DataProvider('countryProvider')]
    #[Test]
    public function findsTheZoneOfACountryInAnyCase(string $country, int $zone): void
    {
        static::assertSame($zone, $this->repository->findOneByCountryCode($country)?->shippingZoneId);
    }

    #[Test]
    public function mapsEveryColumn(): void
    {
        $country = $this->repository->find(2);

        static::assertSame([2, 2, 'NZ'], [
            $country?->shippingZoneCountryId,
            $country?->shippingZoneId,
            $country?->countryCode,
        ]);
    }

    #[Test]
    public function newEntitiesAreZoneCountries(): void
    {
        static::assertInstanceOf(ShippingZoneCountryEntity::class, $this->repository->newEntity());
    }

    #[Override]
    protected function setUp(): void
    {
        $this->setUpDatabase();
        $this->seedRateTable();
        $this->repository = new ShippingZoneCountryRepository($this->em);
    }

    /**
     * @param list<ShippingZoneCountryEntity> $countries
     *
     * @return list<string>
     */
    private function codes(array $countries): array
    {
        return array_map(static fn(ShippingZoneCountryEntity $country): string => $country->countryCode, $countries);
    }
}
