<?php
/**
 * Running totals per product and currency for the summary report (SPEC F10).
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport;

use RuntimeException;

/**
 * Reads orders' stored item values, never recomputes them, and never adds across currencies
 * (Must never 5). Holds one entry per product and currency, not the orders (Must never 1).
 * The entries persist between batches in a private working file in the exports folder.
 */
final class Summary {

	/**
	 * The entries, keyed by product and currency.
	 *
	 * @var array<string, array{id: int, name: string, currency: string, qty: int, total: float, tax: float, rqty: int, ramt: float}>
	 */
	private array $entries = array();

	/**
	 * The summary saved for an export file, or an empty one when none is saved yet.
	 *
	 * @param string $file_id The export file's id from Files::new_id().
	 */
	public static function load( string $file_id ): Summary {
		$summary = new Summary();
		$path    = self::path( $file_id );
		if ( null === $path || ! is_file( $path ) ) {
			return $summary;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file of ours.
		$json = substr( (string) file_get_contents( $path ), strlen( Files::STUB ) );
		$data = json_decode( $json, true );
		if ( is_array( $data ) ) {
			$summary->entries = $data;
		}
		return $summary;
	}

	/**
	 * The header labels, in column order. No personal column exists (F10).
	 *
	 * @return list<string>
	 */
	public static function header(): array {
		return array(
			__( 'Product ID', 'performant-order-export-for-woocommerce' ),
			__( 'Product', 'performant-order-export-for-woocommerce' ),
			__( 'Currency', 'performant-order-export-for-woocommerce' ),
			__( 'Quantity sold', 'performant-order-export-for-woocommerce' ),
			__( 'Line total', 'performant-order-export-for-woocommerce' ),
			__( 'Line tax', 'performant-order-export-for-woocommerce' ),
			__( 'Refunded quantity', 'performant-order-export-for-woocommerce' ),
			__( 'Refunded amount', 'performant-order-export-for-woocommerce' ),
		);
	}

	/**
	 * Add one order's product lines and its refunds' product lines.
	 *
	 * @param \WC_Order $order The order.
	 */
	public function add_order( \WC_Order $order ): void {
		$currency = (string) $order->get_currency();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$entry           = &$this->entry( $item, $currency );
			$entry['qty']   += (int) $item->get_quantity();
			$entry['total'] += (float) $item->get_total();
			$entry['tax']   += (float) $item->get_total_tax();
			unset( $entry );
		}
		foreach ( $order->get_refunds() as $refund ) {
			foreach ( $refund->get_items( 'line_item' ) as $item ) {
				if ( ! $item instanceof \WC_Order_Item_Product ) {
					continue;
				}
				$entry          = &$this->entry( $item, $currency );
				$entry['rqty'] += (int) $item->get_quantity();
				$entry['ramt'] += (float) $item->get_total();
				unset( $entry );
			}
		}
	}

	/**
	 * Save the running totals to the working file.
	 *
	 * @param string $file_id The export file's id.
	 * @throws RuntimeException When the file cannot be written.
	 */
	public function save( string $file_id ): void {
		$path    = self::path( $file_id );
		$message = __( 'Could not save the running totals; nothing was exported.', 'performant-order-export-for-woocommerce' );
		if ( null === $path || null !== Files::ensure_dir() ) {
			throw new RuntimeException( esc_html( $message ) );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- A small private file in our own folder; the failure is reported by the exception.
		if ( false === @file_put_contents( $path, Files::STUB . wp_json_encode( $this->entries ) ) ) {
			throw new RuntimeException( esc_html( $message ) );
		}
	}

	/**
	 * Delete the working file.
	 *
	 * @param string $file_id The export file's id.
	 */
	public static function delete( string $file_id ): void {
		$path = self::path( $file_id );
		if ( null !== $path && is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * The final rows, by product name (natural, case-insensitive), then product id, then currency.
	 * Typed (Excel) rows hold money as floats and quantities and ids as ints; text rows use the layout's decimal.
	 *
	 * @param array<string, mixed> $layout The profile layout; its decimal separator is used for text rows.
	 * @param bool                 $typed  Excel cells, not CSV text.
	 * @return list<list<string|int|float>>
	 */
	public function rows( array $layout, bool $typed = false ): array {
		$decimal = (string) Rows::layout( $layout )['decimal'];
		$entries = array_values( $this->entries );
		usort(
			$entries,
			static fn( array $a, array $b ): int => array( strnatcasecmp( $a['name'], $b['name'] ), $a['id'], $a['currency'] )
				<=> array( 0, $b['id'], $b['currency'] )
		);
		return array_map(
			static fn( array $e ): array => $typed ? self::typed_cells( $e ) : self::text_cells( $e, $decimal ),
			$entries
		);
	}

	/**
	 * One entry as Excel cells: money as floats rounded to the store's decimals, quantities as ints.
	 *
	 * @param array{id: int, name: string, currency: string, qty: int, total: float, tax: float, rqty: int, ramt: float} $e The entry.
	 * @return list<string|int|float>
	 */
	private static function typed_cells( array $e ): array {
		$places = wc_get_price_decimals();
		return array(
			$e['id'],
			$e['name'],
			$e['currency'],
			$e['qty'],
			round( $e['total'], $places ),
			round( $e['tax'], $places ),
			$e['rqty'],
			round( $e['ramt'], $places ),
		);
	}

	/**
	 * One entry as CSV text cells, money with the store's decimals and the layout's separator.
	 *
	 * @param array{id: int, name: string, currency: string, qty: int, total: float, tax: float, rqty: int, ramt: float} $e       The entry.
	 * @param string                                                                                                     $decimal The decimal separator.
	 * @return list<string>
	 */
	private static function text_cells( array $e, string $decimal ): array {
		$places = wc_get_price_decimals();
		$money  = static fn( float $amount ): string => str_replace( '.', $decimal, number_format( $amount, $places, '.', '' ) );
		return array(
			(string) $e['id'],
			$e['name'],
			$e['currency'],
			(string) $e['qty'],
			$money( $e['total'] ),
			$money( $e['tax'] ),
			(string) $e['rqty'],
			$money( $e['ramt'] ),
		);
	}

	/**
	 * The entry for an item's product and the currency, created from the item's stored name.
	 *
	 * @param \WC_Order_Item_Product $item     The line.
	 * @param string                 $currency The order's currency.
	 * @return array{id: int, name: string, currency: string, qty: int, total: float, tax: float, rqty: int, ramt: float}
	 */
	private function &entry( \WC_Order_Item_Product $item, string $currency ): array {
		$id   = (int) $item->get_product_id();
		$name = (string) $item->get_name();
		// A deleted product (id 0) groups by its stored name.
		$key = $id . '|' . $currency . '|' . ( 0 === $id ? $name : '' );
		if ( ! isset( $this->entries[ $key ] ) ) {
			$this->entries[ $key ] = array(
				'id'       => $id,
				'name'     => $name,
				'currency' => $currency,
				'qty'      => 0,
				'total'    => 0.0,
				'tax'      => 0.0,
				'rqty'     => 0,
				'ramt'     => 0.0,
			);
		}
		return $this->entries[ $key ];
	}

	/**
	 * The working file's path.
	 *
	 * @param string $file_id The export file's id.
	 */
	private static function path( string $file_id ): ?string {
		$id = Files::totals_id( $file_id );
		return null === $id ? null : Files::path_for( $id );
	}
}
