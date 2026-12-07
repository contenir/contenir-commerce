<?php

declare(strict_types=1);

namespace Contenir\Commerce\Payment;

/**
 * An approved direct charge. Its id is the provider's transaction id, which
 * the order records and refunds go through.
 *
 * @api
 */
final readonly class DirectCharge
{
    public function __construct(
        public string $id,
    ) {}
}
