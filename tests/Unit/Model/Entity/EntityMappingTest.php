<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\Unit\Model\Entity;

use Contenir\Commerce\Model\Entity\EmailLogEntity;
use Contenir\Commerce\Model\Entity\ItemEntity;
use Contenir\Commerce\Model\Entity\ItemVariantEntity;
use Contenir\Commerce\Model\Entity\OrderEntity;
use Contenir\Commerce\Model\Entity\OrderItemEntity;
use Contenir\Commerce\Model\Entity\QueuedOrderEmailEntity;
use Contenir\Commerce\Model\Entity\ShippingClassEntity;
use Contenir\Commerce\Model\Entity\ShippingRateEntity;
use Contenir\Commerce\Model\Entity\ShippingZoneCountryEntity;
use Contenir\Commerce\Model\Entity\ShippingZoneEntity;
use Contenir\Commerce\Model\Entity\VoucherEntity;
use Contenir\Db\Model\Metadata\AttributeMetadataFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_keys;

#[Group('unit')]
final class EntityMappingTest extends TestCase
{
    /**
     * @return array<string, array{class-string, string, list<string>}>
     */
    public static function entityProvider(): array
    {
        return [
            'item'                  => [
                ItemEntity::class,
                'item',
                ['item_id', 'title', 'description', 'status', 'created', 'updated'],
            ],
            'item variant'          => [
                ItemVariantEntity::class,
                'item_variant',
                [
                    'item_variant_id',
                    'item_id',
                    'label',
                    'sku',
                    'price',
                    'stock',
                    'shipping_class_id',
                    'sequence',
                    'created',
                    'updated',
                ],
            ],
            'order'                 => [
                OrderEntity::class,
                'commerce_order',
                [
                    'order_id',
                    'order_ref',
                    'customer_name',
                    'customer_email',
                    'customer_phone',
                    'delivery_name',
                    'delivery_address_1',
                    'delivery_address_2',
                    'delivery_suburb',
                    'delivery_state',
                    'delivery_postcode',
                    'delivery_country',
                    'billing_name',
                    'billing_address_1',
                    'billing_address_2',
                    'billing_suburb',
                    'billing_state',
                    'billing_postcode',
                    'billing_country',
                    'newsletter_opt_in',
                    'status',
                    'total',
                    'shipping_charge',
                    'discount',
                    'voucher_id',
                    'voucher_code',
                    'voucher_redeemed_at',
                    'gst_amount',
                    'tax_rate',
                    'refunded_amount',
                    'stripe_checkout_session_id',
                    'stripe_payment_intent_id',
                    'direct_charge_id',
                    'customer_notes',
                    'staff_notes',
                    'carrier',
                    'tracking_number',
                    'paid_at',
                    'dispatched_at',
                    'delivered_at',
                    'collected_at',
                    'refunded_at',
                    'cancelled_at',
                    'created',
                    'updated',
                ],
            ],
            'order item'            => [
                OrderItemEntity::class,
                'commerce_order_item',
                [
                    'order_item_id',
                    'order_id',
                    'item_id',
                    'item_variant_id',
                    'title',
                    'variant_label',
                    'description',
                    'unit_price',
                    'quantity',
                    'created',
                ],
            ],
            'email log'             => [
                EmailLogEntity::class,
                'email_log',
                [
                    'email_log_id',
                    'order_id',
                    'recipient',
                    'subject',
                    'message_class',
                    'status',
                    'error',
                    'created',
                ],
            ],
            'shipping zone'         => [
                ShippingZoneEntity::class,
                'shipping_zone',
                ['shipping_zone_id', 'name', 'sequence', 'created', 'updated'],
            ],
            'shipping zone country' => [
                ShippingZoneCountryEntity::class,
                'shipping_zone_country',
                ['shipping_zone_country_id', 'shipping_zone_id', 'country_code'],
            ],
            'shipping class'        => [
                ShippingClassEntity::class,
                'shipping_class',
                [
                    'shipping_class_id',
                    'name',
                    'weight',
                    'height',
                    'width',
                    'depth',
                    'sequence',
                    'created',
                    'updated',
                ],
            ],
            'voucher'               => [
                VoucherEntity::class,
                'commerce_voucher',
                [
                    'voucher_id',
                    'code',
                    'discount_type',
                    'discount_value',
                    'minimum_spend',
                    'starts_at',
                    'ends_at',
                    'usage_limit',
                    'times_used',
                    'created',
                    'updated',
                ],
            ],
            'queued order email'    => [
                QueuedOrderEmailEntity::class,
                'commerce_order_email_queue',
                [
                    'queued_email_id',
                    'order_id',
                    'email',
                    'refund_amount',
                    'refund_full',
                    'queued_at',
                    'handled_at',
                ],
            ],
            'shipping rate'         => [
                ShippingRateEntity::class,
                'shipping_rate',
                [
                    'shipping_rate_id',
                    'shipping_class_id',
                    'shipping_zone_id',
                    'first_item',
                    'each_additional',
                    'created',
                    'updated',
                ],
            ],
        ];
    }

    /**
     * @param class-string $entityClass
     * @param list<string> $columns
     */
    #[DataProvider('entityProvider')]
    #[Test]
    public function mapsEveryColumnOfItsTable(string $entityClass, string $table, array $columns): void
    {
        $metadata = (new AttributeMetadataFactory())->getMetadataFor($entityClass);

        static::assertSame(
            [$table, $columns],
            [$metadata->table, $metadata->getColumnNames()],
        );
    }

    #[Test]
    public function theToManyRelationsAreDeclared(): void
    {
        $factory = new AttributeMetadataFactory();

        static::assertSame(
            [['items'], ['variants']],
            [
                array_keys($factory->getMetadataFor(OrderEntity::class)->relations),
                array_keys($factory->getMetadataFor(ItemEntity::class)->relations),
            ],
        );
    }
}
