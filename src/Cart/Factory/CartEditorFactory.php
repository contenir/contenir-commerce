<?php

declare(strict_types=1);

namespace Contenir\Commerce\Cart\Factory;

use Contenir\Commerce\Cart\CartEditor;
use Contenir\Commerce\Config\ConfigReader;
use Contenir\Commerce\Container\ServiceLocator;
use Contenir\Commerce\Exception\ConfigurationException;
use Contenir\Commerce\Model\Repository\ItemRepository;
use Contenir\Commerce\Model\Repository\ItemVariantRepository;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;

/**
 * Builds the CartEditor, with the most units of one variant a cart line
 * may hold from "contenir_commerce.cart_max_quantity" (99 by default).
 *
 * @api
 */
final class CartEditorFactory
{
    /**
     * @throws ConfigurationException When a service has the wrong type, or the maximum is not an integer of at least 1.
     * @throws ContainerExceptionInterface
     */
    public function __invoke(ContainerInterface $container): CartEditor
    {
        $maxQuantity = ConfigReader::fromContainer($container)->integer(
            'cart_max_quantity',
            CartEditor::DEFAULT_MAX_QUANTITY,
        );

        if ($maxQuantity < 1) {
            throw ConfigurationException::invalidSetting(
                ConfigReader::SECTION . '.cart_max_quantity',
                'at least 1',
                $maxQuantity,
            );
        }

        return new CartEditor(
            ServiceLocator::get($container, ItemRepository::class),
            ServiceLocator::get($container, ItemVariantRepository::class),
            $maxQuantity,
        );
    }
}
