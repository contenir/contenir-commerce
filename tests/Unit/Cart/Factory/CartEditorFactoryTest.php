<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Unit\Cart\Factory;

use Contenir\Commerce\Cart\Factory\CartEditorFactory;
use Contenir\Commerce\Exception\ConfigurationException;
use Contenir\Commerce\Tests\TestAsset\Container\ArrayContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
final class CartEditorFactoryTest extends TestCase
{
    /**
     * @return array<string, array{mixed, string}>
     */
    public static function invalidMaximumProvider(): array
    {
        return [
            'a string' => ['5', 'Config "contenir_commerce.cart_max_quantity" must be an integer, got string'],
            'a float'  => [5.0, 'Config "contenir_commerce.cart_max_quantity" must be an integer, got float'],
            'zero'     => [0, 'Config "contenir_commerce.cart_max_quantity" must be at least 1, got 0'],
        ];
    }

    #[DataProvider('invalidMaximumProvider')]
    #[Test]
    public function aMaximumThatIsNotAPositiveIntegerIsRefused(mixed $value, string $message): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage($message);

        (new CartEditorFactory())(new ArrayContainer([
            'config' => ['contenir_commerce' => ['cart_max_quantity' => $value]],
        ]));
    }
}
