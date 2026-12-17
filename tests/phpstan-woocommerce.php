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

class WC_DateTime extends DateTime {}

abstract class WC_Data {
	public function get_id(): int {}
	/** @return mixed */
	public function get_meta( string $key = '', bool $single = true, string $context = 'view' ) {}
	public function meta_exists( string $key = '' ): bool {}
}

class WC_Order_Item extends WC_Data {
	public function get_name( string $context = 'view' ): string {}
}

abstract class WC_Abstract_Order extends WC_Data {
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

class WC_Order extends WC_Abstract_Order {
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
