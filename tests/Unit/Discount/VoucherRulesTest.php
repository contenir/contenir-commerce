<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Unit\Discount;

use Contenir\Commerce\Discount\VoucherDiscountType;
use Contenir\Commerce\Discount\VoucherProblem;
use Contenir\Commerce\Discount\VoucherRules;
use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Money\Money;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use const PHP_INT_MAX;

#[Group('unit')]
final class VoucherRulesTest extends TestCase
{
    private const string NOW = '2026-08-20 10:00:00';

    /**
     * @return array<string, array{VoucherDiscountType, int, int, int}>
     */
    public static function discountProvider(): array
    {
        return [
            'an amount less than the items'    => [VoucherDiscountType::Amount, 2_000, 9_000, 2_000],
            'an amount equal to the items'     => [VoucherDiscountType::Amount, 9_000, 9_000, 9_000],
            'an amount more than the items'    => [VoucherDiscountType::Amount, 9_001, 9_000, 9_000],
            'ten percent'                      => [VoucherDiscountType::Percentage, 1_000, 194_000, 19_400],
            'a fractional percentage'          => [VoucherDiscountType::Percentage, 1_250, 9_999, 1_250],
            'just under half a cent, down'     => [VoucherDiscountType::Percentage, 1, 4_999, 0],
            'exactly half a cent, up'          => [VoucherDiscountType::Percentage, 1, 5_000, 1],
            'just over half a cent, up'        => [VoucherDiscountType::Percentage, 1, 5_001, 1],
            'a whole number of cents'          => [VoucherDiscountType::Percentage, 1, 10_000, 1],
            'everything'                       => [VoucherDiscountType::Percentage, 10_000, 12_345, 12_345],
            'everything, at the integer limit' => [VoucherDiscountType::Percentage, 10_000, PHP_INT_MAX, PHP_INT_MAX],
            'half, at the integer limit'       => [
                VoucherDiscountType::Percentage,
                5_000,
                PHP_INT_MAX,
                4_611_686_018_427_387_904,
            ],
            'nothing to take off'              => [VoucherDiscountType::Percentage, 1_000, 0, 0],
        ];
    }

    /**
     * @return array<string, array{VoucherDiscountType, int, ?int, ?string, ?string, string}>
     */
    public static function invalidProvider(): array
    {
        $value = 'A voucher takes off at least 1 cent or 0.01%, and at most 100%, got ';

        return [
            'no amount'               => [VoucherDiscountType::Amount, 0, null, null, null, "{$value}amount 0"],
            'no percentage'           => [VoucherDiscountType::Percentage, 0, null, null, null, "{$value}percentage 0"],
            'over a hundred percent'  => [
                VoucherDiscountType::Percentage,
                10_001,
                null,
                null,
                null,
                "{$value}percentage 10001",
            ],
            'a limit of none'         => [
                VoucherDiscountType::Amount,
                100,
                0,
                null,
                null,
                'A voucher may be used at least once, or any number of times, got a limit of 0',
            ],
            'ending as it starts'     => [
                VoucherDiscountType::Amount,
                100,
                null,
                self::NOW,
                self::NOW,
                'A voucher must end after it starts',
            ],
            'ending before it starts' => [
                VoucherDiscountType::Amount,
                100,
                null,
                self::NOW,
                '2026-08-20 09:59:59',
                'A voucher must end after it starts',
            ],
        ];
    }

    /**
     * @return array<string, array{VoucherRules, int, int, ?VoucherProblem}>
     */
    public static function problemProvider(): array
    {
        $now    = new DateTimeImmutable(self::NOW);
        $before = new DateTimeImmutable('2026-08-20 09:59:59');
        $after  = new DateTimeImmutable('2026-08-20 10:00:01');

        return [
            'no rules'                           => [self::rules(), 0, 0, null],
            'starting now'                       => [self::rules(startsAt: $now), 9_000, 0, null],
            'starting a second from now'         => [
                self::rules(startsAt: $after),
                9_000,
                0,
                VoucherProblem::NotStarted,
            ],
            'ending a second from now'           => [self::rules(endsAt: $after), 9_000, 0, null],
            'ending now'                         => [self::rules(endsAt: $now), 9_000, 0, VoucherProblem::Expired],
            'ended a second ago'                 => [
                self::rules(endsAt: $now->modify('-1 second')),
                9_000,
                0,
                VoucherProblem::Expired,
            ],
            'one use left'                       => [self::rules(usageLimit: 2), 9_000, 1, null],
            'no uses left'                       => [self::rules(usageLimit: 2), 9_000, 2, VoucherProblem::UsedUp],
            'used more than its limit'           => [self::rules(usageLimit: 2), 9_000, 3, VoucherProblem::UsedUp],
            'no limit'                           => [self::rules(), 9_000, 1_000, null],
            'exactly the minimum spend'          => [self::rules(minimumSpend: 9_000), 9_000, 0, null],
            'a cent short of the minimum spend'  => [
                self::rules(minimumSpend: 9_000),
                8_999,
                0,
                VoucherProblem::BelowMinimumSpend,
            ],
            'not started outranks used up'       => [
                self::rules(
                    usageLimit: 1,
                    startsAt: $after,
                ),
                9_000,
                1,
                VoucherProblem::NotStarted,
            ],
            'expired outranks used up'           => [
                self::rules(
                    usageLimit: 1,
                    startsAt: $before,
                    endsAt: $now,
                ),
                9_000,
                1,
                VoucherProblem::Expired,
            ],
            'used up outranks the minimum spend' => [
                self::rules(
                    minimumSpend: 9_000,
                    usageLimit: 1,
                ),
                100,
                1,
                VoucherProblem::UsedUp,
            ],
        ];
    }

    private static function rules(
        ?int $minimumSpend = null,
        ?int $usageLimit = null,
        ?DateTimeImmutable $startsAt = null,
        ?DateTimeImmutable $endsAt = null,
    ): VoucherRules {
        return new VoucherRules(
            VoucherDiscountType::Amount,
            500,
            null === $minimumSpend ? null : Money::fromCents($minimumSpend),
            $startsAt,
            $endsAt,
            $usageLimit,
        );
    }

    /**
     * @mago-expect lint:excessive-parameter-list One parameter per rule a case varies.
     */
    #[DataProvider('invalidProvider')]
    #[Test]
    public function rulesThatCannotWorkAreRefused(
        VoucherDiscountType $type,
        int $value,
        ?int $usageLimit,
        ?string $startsAt,
        ?string $endsAt,
        string $message,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new VoucherRules(
            $type,
            $value,
            null,
            null === $startsAt ? null : new DateTimeImmutable($startsAt),
            null === $endsAt ? null : new DateTimeImmutable($endsAt),
            $usageLimit,
        );
    }

    #[DataProvider('discountProvider')]
    #[Test]
    public function theDiscountComesOffTheItemsRoundedHalfUp(
        VoucherDiscountType $type,
        int $value,
        int $items,
        int $discount,
    ): void {
        static::assertSame($discount, (new VoucherRules($type, $value))->discountOn(Money::fromCents($items))->amount);
    }

    #[Test]
    public function theLimitsOfValidRulesAreAccepted(): void
    {
        $rules = new VoucherRules(
            VoucherDiscountType::Percentage,
            10_000,
            Money::fromCents(1),
            new DateTimeImmutable('2026-08-20 09:59:59'),
            new DateTimeImmutable(self::NOW),
            1,
        );

        static::assertSame(
            [10_000, 1, 1],
            [$rules->value, $rules->minimumSpend?->amount, $rules->usageLimit],
        );
    }

    #[DataProvider('problemProvider')]
    #[Test]
    public function theRulesSayWhyAVoucherCannotBeUsed(
        VoucherRules $rules,
        int $items,
        int $timesUsed,
        ?VoucherProblem $problem,
    ): void {
        static::assertSame(
            $problem,
            $rules->problemFor(Money::fromCents($items), $timesUsed, new DateTimeImmutable(self::NOW)),
        );
    }
}
