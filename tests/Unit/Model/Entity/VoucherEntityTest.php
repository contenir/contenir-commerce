<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Unit\Model\Entity;

use Contenir\Commerce\Discount\VoucherDiscountType;
use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Model\Entity\VoucherEntity;
use Contenir\Commerce\Tests\TestAsset\Factory\CommerceFactory;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
final class VoucherEntityTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function codeProvider(): array
    {
        return [
            'as stored'        => ['WINTER10', 'WINTER10'],
            'lower case'       => ['winter10', 'WINTER10'],
            'spaces around it' => ["  Winter10 \n", 'WINTER10'],
            'spaces inside it' => ['WINTER 10', 'WINTER 10'],
        ];
    }

    #[DataProvider('codeProvider')]
    #[Test]
    public function aCodeIsNormalisedForStoringAndLookingUp(string $typed, string $stored): void
    {
        static::assertSame($stored, VoucherEntity::normaliseCode($typed));
    }

    #[Test]
    public function aNewVoucherTakesTheColumnDefaults(): void
    {
        $voucher = new VoucherEntity();

        static::assertSame(
            [null, '', VoucherDiscountType::Amount, 0, null, null, null, null, 0],
            [
                $voucher->voucherId,
                $voucher->code,
                $voucher->discountType,
                $voucher->discountValue,
                $voucher->minimumSpend,
                $voucher->startsAt,
                $voucher->endsAt,
                $voucher->usageLimit,
                $voucher->timesUsed,
            ],
        );
    }

    #[Test]
    public function itsRulesAreItsStoredColumns(): void
    {
        $starts = new DateTimeImmutable('2026-12-01 00:00:00');
        $ends   = new DateTimeImmutable('2027-01-01 00:00:00');
        $rules  = CommerceFactory::voucher(
            type: VoucherDiscountType::Percentage,
            value: 1_500,
            minimumSpend: 10_000,
            usageLimit: 1,
            startsAt: $starts,
            endsAt: $ends,
        )->rules();

        static::assertSame(
            [VoucherDiscountType::Percentage, 1_500, 10_000, $starts, $ends, 1],
            [
                $rules->type,
                $rules->value,
                $rules->minimumSpend?->amount,
                $rules->startsAt,
                $rules->endsAt,
                $rules->usageLimit,
            ],
        );
    }

    #[Test]
    public function storedRulesThatCannotWorkAreRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        CommerceFactory::voucher(value: 0)->rules();
    }

    #[Test]
    public function withoutAMinimumSpendItsRulesHaveNone(): void
    {
        static::assertNull(CommerceFactory::voucher()->rules()->minimumSpend);
    }
}
