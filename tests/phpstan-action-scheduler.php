<?php
/**
 * PHPStan stubs for the Action Scheduler functions this plugin calls.
 *
 * php-stubs/woocommerce-stubs leaves out Action Scheduler (a separate library
 * bundled with WooCommerce), so its four functions are declared here. Scanned
 * only, never loaded.
 *
 * @package PerformantOrderExport
 */

// phpcs:ignoreFile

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

