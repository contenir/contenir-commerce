<?php

declare(strict_types=1);

namespace Contenir\Commerce\Exception;

use LogicException;

use function sprintf;

/**
 * Sensitive data (a card, say) was about to be kept somewhere it must never
 * be.
 *
 * @api
 */
final class SensitiveDataException extends LogicException implements ExceptionInterface
{
    public static function notSerializable(string $className): self
    {
        return new self(sprintf('%s holds card details and is never serialised', $className));
    }
}
