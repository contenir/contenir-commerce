<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Unit\Cart;

use Contenir\Commerce\Cart\CartLineProblem;
use Contenir\Commerce\Exception\CartLineRejectedException;
use Contenir\Commerce\Exception\ExceptionInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
final class CartLineProblemTest extends TestCase
{
    /**
     * @return array<string, array{CartLineProblem, string}>
     */
    public static function problemProvider(): array
    {
        return [
            'unavailable'      => [CartLineProblem::Unavailable, 'Sorry, that is no longer available.'],
            'not enough stock' => [CartLineProblem::NotEnoughStock, 'Sorry, there are not that many left.'],
            'too many'         => [CartLineProblem::TooMany, 'That is more than can be ordered at once.'],
        ];
    }

    #[DataProvider('problemProvider')]
    #[Test]
    public function eachProblemHasASentenceForTheBuyer(CartLineProblem $problem, string $message): void
    {
        static::assertSame($message, $problem->message());
    }

    #[Test]
    public function theRejectionNamesTheVariantQuantityAndProblem(): void
    {
        $e = CartLineRejectedException::forProblem(7, 3, CartLineProblem::NotEnoughStock);

        static::assertSame(
            ['3 of variant 7 cannot be carted: not_enough_stock', 7, CartLineProblem::NotEnoughStock, true],
            [$e->getMessage(), $e->getItemVariantId(), $e->getProblem(), $e instanceof ExceptionInterface],
        );
    }
}
