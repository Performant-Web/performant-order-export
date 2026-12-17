<?php
/**
 * One export column.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport;

/**
 * A column's key, label, group, whether it holds personal data, its scope, and how to read it.
 * The registry (Columns) hands these to Rows and the column picker, so both read one shape.
 * An `order` column reads the order; an `item` column reads one line item of it.
 */
final class Column {

	public const SCOPE_ORDER = 'order';
	public const SCOPE_ITEM  = 'item';

	/**
	 * Reads the value: fn( \WC_Order ) for an order column, fn( \WC_Order_Item_Product, \WC_Order ) for an item column.
	 *
	 * @var callable
	 */
	private $reader;

	/**
	 * `order` or `item`.
	 *
	 * @var string
	 */
	private string $scope;

	/**
	 * Create a column.
	 *
	 * @param string   $key      Stable key, e.g. `date_paid` or `meta:<meta_key>`.
	 * @param string   $label    Translated label.
	 * @param string   $group    Group key (Columns::groups()).
	 * @param bool     $personal Whether the value is personal data (Must never 2).
	 * @param callable $reader   fn( \WC_Order ): string|int|float|\WC_DateTime|null, or for an item column
	 *                           fn( \WC_Order_Item_Product, \WC_Order ); null means an empty cell.
	 * @param string   $scope    Column::SCOPE_ORDER (default) or Column::SCOPE_ITEM.
	 */
	public function __construct(
		private string $key,
		private string $label,
		private string $group,
		private bool $personal,
		callable $reader,
		string $scope = self::SCOPE_ORDER
	) {
		$this->reader = $reader;
		$this->scope  = self::SCOPE_ITEM === $scope ? self::SCOPE_ITEM : self::SCOPE_ORDER;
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
	 * `order` or `item`: whether the value comes from the order or from one of its line items.
	 */
	public function scope(): string {
		return $this->scope;
	}

	/**
	 * The value: money as a float, dates as WC_DateTime (Rows formats them), null when empty. An item
	 * column needs the line item; without one it is empty.
	 *
	 * @param \WC_Order                   $order The order.
	 * @param \WC_Order_Item_Product|null $item  The line item, for an item column.
	 * @return string|int|float|\WC_DateTime|null
	 */
	public function read( \WC_Order $order, ?\WC_Order_Item_Product $item = null ) {
		if ( self::SCOPE_ITEM === $this->scope ) {
			return null === $item ? null : ( $this->reader )( $item, $order );
		}
		return ( $this->reader )( $order );
	}
}
