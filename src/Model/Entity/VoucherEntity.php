<?php

declare(strict_types=1);

namespace Contenir\Commerce\Model\Entity;

use Contenir\Commerce\Discount\VoucherDiscountType;
use Contenir\Commerce\Discount\VoucherRules;
use Contenir\Commerce\Exception\InvalidArgumentException;
use Contenir\Commerce\Money\Money;
use Contenir\Db\Model\Mapping\Column;
use Contenir\Db\Model\Mapping\Id;
use Contenir\Db\Model\Mapping\Table;
use DateTimeImmutable;

use function strtoupper;
use function trim;

/**
 * A voucher: a code a buyer enters for a discount off the items, kept by
 * staff in the CMS. Store its code through normaliseCode(), which is how
 * codes are looked up. timesUsed counts the paid orders that used it, and
 * is only changed by VoucherRepository::redeemFor().
 *
 * @api
 *
 * @mago-expect lint:too-many-properties One property per column of the commerce_voucher table.
 */
#[Table('commerce_voucher')]
final class VoucherEntity
{
    #[Id(generated: true)]
    #[Column('voucher_id')]
    public ?int $voucherId = null;

    #[Column]
    public string $code = '';

    #[Column('discount_type')]
    public VoucherDiscountType $discountType = VoucherDiscountType::Amount;

    /**
     * Cents for an amount; hundredths of a percent for a percentage (1,250 is 12.5%).
     */
    #[Column('discount_value')]
    public int $discountValue = 0;

    /**
     * The least the items must cost, in cents; null for no minimum.
     */
    #[Column('minimum_spend')]
    public ?int $minimumSpend = null;

    /**
     * The first moment the voucher can be used; null for no start.
     */
    #[Column('starts_at')]
    public ?DateTimeImmutable $startsAt = null;

    /**
     * The moment the voucher stops working; null for no end.
     */
    #[Column('ends_at')]
    public ?DateTimeImmutable $endsAt = null;

    /**
     * How many paid orders may use the voucher; null for any number.
     */
    #[Column('usage_limit')]
    public ?int $usageLimit = null;

    #[Column('times_used')]
    public int $timesUsed = 0;

    #[Column]
    public ?DateTimeImmutable $created = null;

    #[Column]
    public ?DateTimeImmutable $updated = null;

    /**
     * A code as it is stored and looked up: without surrounding spaces, in
     * upper case, so that buyers may type it in any case.
     */
    public static function normaliseCode(string $code): string
    {
        return strtoupper(trim($code));
    }

    /**
     * @throws InvalidArgumentException When the stored rules are not valid.
     */
    public function rules(): VoucherRules
    {
        return new VoucherRules(
            $this->discountType,
            $this->discountValue,
            null === $this->minimumSpend ? null : Money::fromCents($this->minimumSpend),
            $this->startsAt,
            $this->endsAt,
            $this->usageLimit,
        );
    }
}
