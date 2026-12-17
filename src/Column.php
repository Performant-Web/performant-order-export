<?php
/**
 * One export column.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport;

/**
 * A column's key, label, group, whether it holds personal data, and how to read it from an order.
 * The registry (Columns) hands these to Rows and the column picker, so both read one shape.
 */
final class Column {

	/**
	 * Reads the value from an order.
	 *
	 * @var callable(\WC_Order): (string|int|float|\WC_DateTime|null)
	 */
	private $reader;

	/**
	 * Create a column.
	 *
	 * @param string   $key      Stable key, e.g. `date_paid` or `meta:<meta_key>`.
	 * @param string   $label    Translated label.
	 * @param string   $group    Group key (Columns::groups()).
	 * @param bool     $personal Whether the value is personal data (Must never 2).
	 * @param callable $reader   fn( \WC_Order ): string|int|float|\WC_DateTime|null; null means an empty cell.
	 *
	 * @phpstan-param callable(\WC_Order): (string|int|float|\WC_DateTime|null) $reader
	 */
	public function __construct(
		private string $key,
		private string $label,
		private string $group,
		private bool $personal,
		callable $reader
	) {
		$this->reader = $reader;
	}

	/**
	 * The stable key.
	 */
	public function key(): string {
		return $this->key;
	}

	/**
	 * The translated label.
	 */
	public function label(): string {
		return $this->label;
	}

	/**
	 * The group key.
	 */
	public function group(): string {
		return $this->group;
	}

	/**
	 * Whether the column holds personal data, so the picker marks it and no default profile includes it.
	 */
	public function is_personal(): bool {
		return $this->personal;
	}

	/**
	 * The value for an order: money as a float, dates as WC_DateTime (Rows formats them), null when empty.
	 *
	 * @param \WC_Order $order The order.
	 * @return string|int|float|\WC_DateTime|null
	 */
	public function read( \WC_Order $order ) {
		return ( $this->reader )( $order );
	}
}
