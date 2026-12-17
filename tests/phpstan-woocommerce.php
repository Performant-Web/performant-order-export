<?php
/**
 * The WooCommerce symbols our code calls, for PHPStan only (scanFiles: never loaded at runtime).
 *
 * Signatures follow WooCommerce 11.x. Add a method here when src/ starts calling it. A full stub
 * package (php-stubs/woocommerce-stubs) would replace this file, but it is a new dependency (AGENTS.md).
 *
 * @package Performant\OrderExport
 */

// phpcs:ignoreFile -- Declarations mirroring WooCommerce's own names.

class WC_DateTime extends DateTime {
	public function date( string $format ): string {}
}

abstract class WC_Data {
	public function get_id(): int {}
	/** @return mixed */
	public function get_meta( string $key = '', bool $single = true, string $context = 'view' ) {}
	public function meta_exists( string $key = '' ): bool {}
}

class WC_Order_Item extends WC_Data {
	public function get_name( string $context = 'view' ): string {}
}

class WC_Order_Item_Product extends WC_Order_Item {
	/** @return WC_Product|false */
	public function get_product() {}
	public function get_product_id( string $context = 'view' ): int {}
	public function get_variation_id( string $context = 'view' ): int {}
	public function get_quantity( string $context = 'view' ): int {}
	/** @return float|string */
	public function get_subtotal( string $context = 'view' ) {}
	/** @return float|string */
	public function get_total( string $context = 'view' ) {}
	/** @return float|string */
	public function get_total_tax( string $context = 'view' ) {}
}

class WC_Product extends WC_Data {
	public function get_sku( string $context = 'view' ): string {}
	public function get_parent_id( string $context = 'view' ): int {}
	/** @param string $attribute */
	public function get_attribute( $attribute ): string {}
	public function get_formatted_name(): string {}
}

class WC_Order_Item_Tax extends WC_Order_Item {
	public function get_rate_id( string $context = 'view' ): int {}
	/** @return float|string */
	public function get_tax_total( string $context = 'view' ) {}
	/** @return float|string */
	public function get_shipping_tax_total( string $context = 'view' ) {}
}

class WC_Tax {
	/** @param int|object $key_or_rate */
	public static function get_rate_label( $key_or_rate ): string {}
	/** @param int|object $key_or_rate */
	public static function get_rate_code( $key_or_rate ): string {}
	/** @return string[] */
	public static function get_tax_class_slugs(): array {}
	/** @return array<int, object{tax_rate_id: int|string}> */
	public static function get_rates_for_tax_class( string $tax_class ): array {}
}

abstract class WC_Abstract_Order extends WC_Data {
	/** @return array<int, WC_Order_Item_Tax> */
	public function get_taxes(): array {}
	/** @return array<int, WC_Order_Item> */
	public function get_items( string|array $types = 'line_item' ): array {}
	public function get_status( string $context = 'view' ): string {}
	public function get_currency( string $context = 'view' ): string {}
	public function get_date_created( string $context = 'view' ): ?WC_DateTime {}
	/** @return float|string */
	public function get_subtotal() {}
	/** @return float|string */
	public function get_discount_total( string $context = 'view' ) {}
	/** @return float|string */
	public function get_shipping_total( string $context = 'view' ) {}
	/** @return float|string */
	public function get_total_fees() {}
	/** @return float|string */
	public function get_total_tax( string $context = 'view' ) {}
	/** @return float|string */
	public function get_total( string $context = 'view' ) {}
	/** @return array<int, string> */
	public function get_coupon_codes(): array {}
}

class WC_Order_Refund extends WC_Abstract_Order {
	public function get_reason( string $context = 'view' ): string {}
}

class WC_Order extends WC_Abstract_Order {
	public function get_customer_id( string $context = 'view' ): int {}
	/** @return array<int, WC_Order_Refund> */
	public function get_refunds(): array {}
	public function get_order_number(): string {}
	public function get_date_paid( string $context = 'view' ): ?WC_DateTime {}
	public function get_date_completed( string $context = 'view' ): ?WC_DateTime {}
	public function get_payment_method( string $context = 'view' ): string {}
	public function get_payment_method_title( string $context = 'view' ): string {}
	public function get_customer_note( string $context = 'view' ): string {}
	/** @return float|string */
	public function get_total_refunded() {}
}

function wc_get_order_status_name( string $status ): string {}

function wc_get_price_decimals(): int {}

/**
 * @param mixed    $number
 * @param int|bool $dp
 * @return string
 */
function wc_format_decimal( $number, $dp = false, bool $trim_zeros = false ) {}

/**
 * @param mixed $the_product
 * @return WC_Product|null|false
 */
function wc_get_product( $the_product = false, array $deprecated = array() ) {}

/**
 * @param array<string, mixed> $args
 * @return mixed
 */
function wc_get_orders( array $args ) {}

/**
 * @param mixed $the_order
 * @return WC_Order|WC_Order_Refund|false
 */
function wc_get_order( $the_order = false ) {}

/** @param array<int|string, mixed> $args */
function as_enqueue_async_action( string $hook, array $args = array(), string $group = '', bool $unique = false, int $priority = 10 ): int {}

/** @param array<int|string, mixed> $args */
function as_unschedule_all_actions( string $hook, array $args = array(), string $group = '' ): void {}

/** @param array<int|string, mixed>|null $args */
function as_has_scheduled_action( string $hook, ?array $args = null, string $group = '' ): bool {}

/**
 * @param array<int|string, mixed>|null $args
 * @return int|bool
 */
function as_next_scheduled_action( string $hook, ?array $args = null, string $group = '' ) {}

/** @return string[] */
function wc_get_is_paid_statuses(): array {}

/** @return array<string, string> */
function wc_get_order_statuses(): array {}

/** @return array<string, string> */
function get_woocommerce_currencies(): array {}

function get_woocommerce_currency(): string {}
