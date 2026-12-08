<?php

declare(strict_types=1);

namespace Contenir\Commerce\Tests\TestAsset\Database;

/**
 * The commerce tables in SQLite form, with the columns the entities map.
 * Four extra columns (item.medium, item_variant.frame,
 * commerce_order.gift_message and commerce_order_item.edition_note) stand
 * for a site's own columns; only the site entities in TestAsset\Entity map
 * them.
 *
 * The item table and the two child tables carry an index on (a filter
 * column, a text column), as a production schema might, so that an
 * unordered lookup returns rows in index order rather than id order: the
 * finders' explicit ordering is then observable. The shipping tables do
 * the same: zones and classes are indexed on (sequence, name), so rows of
 * one sequence come back by name unless ordered by id; a zone's countries
 * come back in the order they were added unless ordered by code; and a
 * zone's rates by first-item price unless ordered by class. The queued
 * order emails waiting to be sent come back by kind unless ordered by id.
 */
final class Schema
{
    /**
     * @return list<string>
     */
    public static function create(): array
    {
        return [
            'CREATE TABLE item (
                item_id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT, description TEXT,
                status TEXT NOT NULL DEFAULT \'listed\', created TEXT, updated TEXT, medium TEXT
            )',
            'CREATE INDEX item_status ON item (status, title)',
            'CREATE TABLE item_variant (
                item_variant_id INTEGER PRIMARY KEY AUTOINCREMENT, item_id INTEGER NOT NULL, label TEXT, sku TEXT,
                price INTEGER NOT NULL DEFAULT 0, stock INTEGER, shipping_class_id INTEGER,
                sequence INTEGER NOT NULL DEFAULT 0, created TEXT, updated TEXT, frame TEXT
            )',
            'CREATE INDEX item_variant_item ON item_variant (item_id, label)',
            'CREATE TABLE commerce_order (
                order_id INTEGER PRIMARY KEY AUTOINCREMENT, order_ref TEXT NOT NULL, customer_name TEXT,
                customer_email TEXT, customer_phone TEXT, delivery_name TEXT, delivery_address_1 TEXT,
                delivery_address_2 TEXT, delivery_suburb TEXT, delivery_state TEXT, delivery_postcode TEXT,
                delivery_country TEXT, billing_name TEXT, billing_address_1 TEXT, billing_address_2 TEXT,
                billing_suburb TEXT, billing_state TEXT, billing_postcode TEXT, billing_country TEXT,
                newsletter_opt_in INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT \'pending\',
                total INTEGER NOT NULL DEFAULT 0, shipping_charge INTEGER NOT NULL DEFAULT 0,
                discount INTEGER NOT NULL DEFAULT 0, voucher_id INTEGER, voucher_code TEXT, voucher_redeemed_at TEXT,
                gst_amount INTEGER NOT NULL DEFAULT 0, tax_rate INTEGER NOT NULL DEFAULT 0,
                refunded_amount INTEGER NOT NULL DEFAULT 0,
                stripe_checkout_session_id TEXT, stripe_payment_intent_id TEXT, direct_charge_id TEXT, customer_notes TEXT,
                staff_notes TEXT, carrier TEXT, tracking_number TEXT, paid_at TEXT, dispatched_at TEXT,
                delivered_at TEXT, collected_at TEXT, refunded_at TEXT, cancelled_at TEXT,
                created TEXT, updated TEXT, gift_message TEXT
            )',
            'CREATE TABLE commerce_order_item (
                order_item_id INTEGER PRIMARY KEY AUTOINCREMENT, order_id INTEGER NOT NULL, item_id INTEGER,
                item_variant_id INTEGER, title TEXT NOT NULL, variant_label TEXT, description TEXT,
                unit_price INTEGER NOT NULL DEFAULT 0, quantity INTEGER NOT NULL DEFAULT 1, created TEXT,
                edition_note TEXT
            )',
            'CREATE INDEX commerce_order_item_order ON commerce_order_item (order_id, title)',
            'CREATE TABLE shipping_zone (
                shipping_zone_id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL,
                sequence INTEGER NOT NULL DEFAULT 0, created TEXT, updated TEXT
            )',
            'CREATE INDEX shipping_zone_sequence ON shipping_zone (sequence, name)',
            'CREATE TABLE shipping_zone_country (
                shipping_zone_country_id INTEGER PRIMARY KEY AUTOINCREMENT, shipping_zone_id INTEGER NOT NULL,
                country_code TEXT NOT NULL UNIQUE
            )',
            'CREATE INDEX shipping_zone_country_zone ON shipping_zone_country (shipping_zone_id)',
            'CREATE TABLE shipping_class (
                shipping_class_id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, weight INTEGER,
                height INTEGER, width INTEGER, depth INTEGER, sequence INTEGER NOT NULL DEFAULT 0,
                created TEXT, updated TEXT
            )',
            'CREATE INDEX shipping_class_sequence ON shipping_class (sequence, name)',
            'CREATE TABLE shipping_rate (
                shipping_rate_id INTEGER PRIMARY KEY AUTOINCREMENT, shipping_class_id INTEGER NOT NULL,
                shipping_zone_id INTEGER NOT NULL, first_item INTEGER NOT NULL DEFAULT 0,
                each_additional INTEGER NOT NULL DEFAULT 0, created TEXT, updated TEXT,
                UNIQUE (shipping_class_id, shipping_zone_id)
            )',
            'CREATE INDEX shipping_rate_zone ON shipping_rate (shipping_zone_id, first_item)',
            'CREATE TABLE commerce_voucher (
                voucher_id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL UNIQUE,
                discount_type TEXT NOT NULL DEFAULT \'amount\', discount_value INTEGER NOT NULL DEFAULT 0,
                minimum_spend INTEGER, starts_at TEXT, ends_at TEXT, usage_limit INTEGER,
                times_used INTEGER NOT NULL DEFAULT 0, created TEXT, updated TEXT
            )',
            'CREATE TABLE commerce_order_email_queue (
                queued_email_id INTEGER PRIMARY KEY AUTOINCREMENT, order_id INTEGER NOT NULL, email TEXT NOT NULL,
                refund_amount INTEGER, refund_full INTEGER NOT NULL DEFAULT 0, queued_at TEXT, handled_at TEXT
            )',
            'CREATE INDEX commerce_order_email_queue_waiting ON commerce_order_email_queue (handled_at, email)',
            'CREATE TABLE email_log (
                email_log_id INTEGER PRIMARY KEY AUTOINCREMENT, order_id INTEGER, recipient TEXT NOT NULL,
                subject TEXT NOT NULL, message_class TEXT, status TEXT NOT NULL, error TEXT, created TEXT
            )',
        ];
    }
}
