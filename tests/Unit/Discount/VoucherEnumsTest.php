<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Unit\Discount;

use Contenir\Commerce\Discount\VoucherDiscountType;
use Contenir\Commerce\Discount\VoucherProblem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
final class VoucherEnumsTest extends TestCase
{
    /**
     * @return array<string, array{VoucherDiscountType, string}>
     */
    public static function labelProvider(): array
    {
        return [
            'an amount'    => [VoucherDiscountType::Amount, 'Amount'],
            'a percentage' => [VoucherDiscountType::Percentage, 'Percentage'],
        ];
    }

    /**
     * @return array<string, array{VoucherProblem, string}>
     */
    public static function messageProvider(): array
    {
        return [
            'unknown'             => [VoucherProblem::Unknown, 'Sorry, that code is not valid.'],
            'not started'         => [VoucherProblem::NotStarted, 'Sorry, that code cannot be used yet.'],
            'expired'             => [VoucherProblem::Expired, 'Sorry, that code has expired.'],
            'used up'             => [VoucherProblem::UsedUp, 'Sorry, that code has already been used.'],
            'below minimum spend' => [VoucherProblem::BelowMinimumSpend, 'That code needs a larger order.'],
        ];
    }

    #[DataProvider('labelProvider')]
    #[Test]
    public function eachDiscountTypeHasALabel(VoucherDiscountType $type, string $label): void
    {
        static::assertSame($label, $type->label());
    }

    #[DataProvider('messageProvider')]
    #[Test]
    public function eachProblemHasASentenceForTheBuyer(VoucherProblem $problem, string $message): void
    {
        static::assertSame($message, $problem->message());
    }
}
