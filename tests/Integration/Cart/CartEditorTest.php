<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Integration\Cart;

use Contenir\Commerce\Cart\Cart;
use Contenir\Commerce\Cart\CartEditor;
use Contenir\Commerce\Cart\CartLine;
use Contenir\Commerce\Cart\CartLineProblem;
use Contenir\Commerce\Exception\CartLineRejectedException;
use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Model\Repository\ItemRepository;
use Contenir\Commerce\Tests\Trait\OrderServicesTrait;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Changing a cart against the stored variants, in a fresh in-memory database per test.
 */
#[Group('integration')]
final class CartEditorTest extends TestCase
{
    use OrderServicesTrait;

    private CartEditor $editor;

    /**
     * @return array<string, array{string, int, int, list<CartLine>}>
     */
    public static function acceptedChangeProvider(): array
    {
        return [
            'adding a new variant'         => [
                'add',
                3,
                2,
                [new CartLine(1, 1), new CartLine(3, 4), new CartLine(4, 2)],
            ],
            'adding to a line'             => [
                'add',
                4,
                3,
                [new CartLine(1, 1), new CartLine(3, 2), new CartLine(4, 5)],
            ],
            'adding a variant to the end'  => [
                'add',
                2,
                1,
                [new CartLine(1, 1), new CartLine(3, 2), new CartLine(4, 2), new CartLine(2, 1)],
            ],
            'adding up to the stock'       => [
                'add',
                3,
                8,
                [new CartLine(1, 1), new CartLine(3, 10), new CartLine(4, 2)],
            ],
            'adding up to the most'        => [
                'add',
                4,
                10,
                [new CartLine(1, 1), new CartLine(3, 2), new CartLine(4, 12)],
            ],
            'updating a line'              => [
                'update',
                3,
                5,
                [new CartLine(1, 1), new CartLine(3, 5), new CartLine(4, 2)],
            ],
            'updating a line to zero'      => ['update', 3, 0, [new CartLine(1, 1), new CartLine(4, 2)]],
            'updating a gone line to zero' => [
                'update',
                404,
                0,
                [new CartLine(1, 1), new CartLine(3, 2), new CartLine(4, 2)],
            ],
        ];
    }

    /**
     * @return array<string, array{string, int, int, CartLineProblem}>
     */
    public static function refusedChangeProvider(): array
    {
        return [
            'adding past the stock'               => ['add', 1, 1, CartLineProblem::NotEnoughStock],
            'updating past the stock'             => ['update', 3, 11, CartLineProblem::NotEnoughStock],
            'adding past the most'                => ['add', 4, 11, CartLineProblem::TooMany],
            'updating past the most'              => ['update', 4, 13, CartLineProblem::TooMany],
            'adding an unlisted item'             => ['add', 5, 1, CartLineProblem::Unavailable],
            'adding a variant that is gone'       => ['add', 404, 1, CartLineProblem::Unavailable],
            'adding a variant whose item is gone' => ['add', 6, 1, CartLineProblem::Unavailable],
        ];
    }

    private static function cart(): Cart
    {
        return Cart::empty()->add(1, 1)->add(3, 2)->add(4, 2);
    }

    #[Test]
    public function addingNoneIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->editor->add(self::cart(), 3, 0);
    }

    #[Test]
    public function aLineHoldsNinetyNineUnitsByDefault(): void
    {
        $editor = new CartEditor(new ItemRepository($this->em), $this->variants);

        static::assertSame(99, $editor->add(Cart::empty(), 4, 99)->quantityOf(4));
    }

    #[Test]
    public function aLineOfAHundredUnitsIsRefusedByDefault(): void
    {
        $editor = new CartEditor(new ItemRepository($this->em), $this->variants);

        $this->expectExceptionObject(CartLineRejectedException::forProblem(4, 100, CartLineProblem::TooMany));

        $editor->add(Cart::empty(), 4, 100);
    }

    /**
     * @param list<CartLine> $expected
     */
    #[DataProvider('acceptedChangeProvider')]
    #[Test]
    public function itMakesAChangeTheStoredVariantAllows(
        string $change,
        int $itemVariantId,
        int $quantity,
        array $expected,
    ): void {
        $cart = $this->change($change, $this->editor, self::cart(), $itemVariantId, $quantity);

        static::assertEquals($expected, $cart->lines());
    }

    #[Test]
    public function itReadsTheStockAsStoredNow(): void
    {
        $this->editor->add(Cart::empty(), 3, 10);
        $this->updateBehindTheManager('UPDATE item_variant SET stock = 2 WHERE item_variant_id = 3');

        $this->expectExceptionObject(CartLineRejectedException::forProblem(3, 3, CartLineProblem::NotEnoughStock));

        $this->editor->add(Cart::empty(), 3, 3);
    }

    #[DataProvider('refusedChangeProvider')]
    #[Test]
    public function itRefusesAChangeTheStoredVariantDoesNotAllow(
        string $change,
        int $itemVariantId,
        int $quantity,
        CartLineProblem $expected,
    ): void {
        try {
            $this->change($change, $this->editor, self::cart(), $itemVariantId, $quantity);
            static::fail('The change was made');
        } catch (CartLineRejectedException $e) {
            static::assertSame([$expected, $itemVariantId], [$e->getProblem(), $e->getItemVariantId()]);
        }
    }

    #[Test]
    public function oneUnitIsAllowedWhenTheMostIsOne(): void
    {
        $editor = new CartEditor(new ItemRepository($this->em), $this->variants, 1);

        static::assertSame(1, $editor->add(Cart::empty(), 4, 1)->quantityOf(4));
    }

    #[Test]
    public function theMostUnitsOfALineMustBeAtLeastOne(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The most units in a cart line must be at least 1, got 0');

        new CartEditor(new ItemRepository($this->em), $this->variants, 0);
    }

    #[Test]
    public function updatingToANegativeQuantityIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->editor->update(self::cart(), 3, -1);
    }

    #[Override]
    protected function setUp(): void
    {
        $this->setUpOrderServices();
        $this->seedCatalogue();
        $this->editor = new CartEditor(new ItemRepository($this->em), $this->variants, 12);
    }

    private function change(string $change, CartEditor $editor, Cart $cart, int $itemVariantId, int $quantity): Cart
    {
        return 'add' === $change
            ? $editor->add($cart, $itemVariantId, $quantity)
            : $editor->update($cart, $itemVariantId, $quantity);
    }

    /**
     * Beside the trait's items 1 and 2 (one unit each): variant 3, an A3 print of 10; variant 4, untracked; variant 5,
     * of an unlisted item; and variant 6, whose item is gone.
     */
    private function seedCatalogue(): void
    {
        foreach ([
            ['Swan Bay (print)', 'listed'],
            ['Gift card',        'listed'],
            ['Withdrawn',        'unlisted'],
        ] as [$title, $status]) {
            $this->insert('item', ['title' => $title, 'status' => $status]);
        }

        foreach ([
            [3,  'A3', 4_500, 10],
            [4,  null, 5_000, null],
            [5,  null, 1_000, 5],
            [99, null, 700,   5],
        ] as [
            $item,
            $label,
            $price,
            $stock,
        ]) {
            $this->insert('item_variant', [
                'item_id' => $item,
                'label'   => $label,
                'price'   => $price,
                'stock'   => $stock,
            ]);
        }
    }
}
