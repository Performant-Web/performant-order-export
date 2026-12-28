<?php
/**
 * The export screen's filter rows.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Admin;

/**
 * The form-table rows for the filters (date, statuses, currency, payment method, product), used by the
 * export screen and the profile editor, so both show the same controls.
 */
final class FilterRows {

	/**
	 * The filter rows, shared by the export screen and the profile editor: date type, From, To, statuses, currency, payment
	 * method, product, coupon codes and shipping methods.
	 *
	 * @param array<string, mixed> $filters The filters, as ExportScreen::filters() gives them.
	 */
	public static function render( array $filters ): void {
		self::date_row( $filters );
		self::status_row( array_map( 'strval', (array) $filters['statuses'] ) );
		self::currency_row( (string) $filters['currency'] );
		self::payment_row( (string) $filters['payment_method'] );
		self::product_row( (int) $filters['product_id'] );
		self::coupons_row( (string) ( $filters['coupons'] ?? '' ) );
		self::shipping_row( array_map( 'strval', (array) ( $filters['shipping_methods'] ?? array() ) ) );
	}

	/**
	 * A form-table row.
	 *
	 * @param string   $label   The label.
	 * @param string   $control The control's id, or '' for a fieldset.
	 * @param callable $field   Echoes the control.
	 */
	public static function row( string $label, string $control, callable $field ): void {
		echo '<tr><th scope="row">';
		echo '' === $control ? esc_html( $label ) : '<label id="' . esc_attr( self::label_id( $control ) ) . '" for="' . esc_attr( $control ) . '">' . esc_html( $label ) . '</label>';
		echo '</th><td>';
		$field();
		echo '</td></tr>';
	}

	/**
	 * A select with its options.
	 *
	 * @param string                $id       The id and name.
	 * @param array<string, string> $options  Value → label.
	 * @param string                $selected The selected value.
	 */
	public static function select( string $id, array $options, string $selected ): void {
		echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $id ) . '">';
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( (string) $value, $selected, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * Date type, From and To.
	 *
	 * @param array<string, mixed> $filters The filters.
	 */
	private static function date_row( array $filters ): void {
		$types = array(
			'created'   => __( 'Date created', 'performant-order-export-for-woocommerce' ),
			'paid'      => __( 'Date paid', 'performant-order-export-for-woocommerce' ),
			'completed' => __( 'Date completed', 'performant-order-export-for-woocommerce' ),
		);
		self::row( __( 'Date', 'performant-order-export-for-woocommerce' ), 'date_type', static fn() => self::select( 'date_type', $types, (string) $filters['date_type'] ) );
		$ends = array(
			'from' => __( 'From', 'performant-order-export-for-woocommerce' ),
			'to'   => __( 'To', 'performant-order-export-for-woocommerce' ),
		);
		foreach ( $ends as $key => $label ) {
			self::row(
				$label,
				$key,
				static function () use ( $key, $filters ): void {
					echo '<input type="date" id="' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" value="' . esc_attr( (string) $filters[ $key ] ) . '" />';
				}
			);
		}
	}

	/**
	 * A checkbox per order status.
	 *
	 * @param string[] $checked The checked statuses.
	 */
	private static function status_row( array $checked ): void {
		$field = static function () use ( $checked ): void {
			echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Statuses', 'performant-order-export-for-woocommerce' ) . '</legend>';
			foreach ( wc_get_order_statuses() as $key => $label ) {
				echo '<label style="margin-right:1em"><input type="checkbox" name="statuses[]" value="' . esc_attr( $key ) . '"' . checked( in_array( $key, $checked, true ), true, false ) . ' /> ' . esc_html( $label ) . '</label> ';
			}
			echo '</fieldset>';
		};
		self::row( __( 'Statuses', 'performant-order-export-for-woocommerce' ), '', $field );
	}

	/**
	 * Any currency, then the store's first, then the rest.
	 *
	 * @param string $selected The selected currency.
	 */
	private static function currency_row( string $selected ): void {
		$all     = get_woocommerce_currencies();
		$store   = get_woocommerce_currency();
		$options = array( '' => __( 'Any currency', 'performant-order-export-for-woocommerce' ) );
		if ( isset( $all[ $store ] ) ) {
			$options[ $store ] = $all[ $store ];
		}
		$options += $all;
		self::row( __( 'Currency', 'performant-order-export-for-woocommerce' ), 'currency', static fn() => self::select( 'currency', $options, $selected ) );
	}

	/**
	 * Any payment method, then every gateway, enabled or not.
	 *
	 * @param string $selected The selected gateway id.
	 */
	private static function payment_row( string $selected ): void {
		$options  = array( '' => __( 'Any payment method', 'performant-order-export-for-woocommerce' ) );
		$gateways = function_exists( 'WC' ) ? WC()->payment_gateways()->payment_gateways() : array();
		foreach ( $gateways as $id => $gateway ) {
			$title                   = is_object( $gateway ) && method_exists( $gateway, 'get_method_title' ) ? (string) $gateway->get_method_title() : '';
			$options[ (string) $id ] = '' !== $title ? wp_strip_all_tags( $title ) : (string) $id;
		}
		self::row( __( 'Payment method', 'performant-order-export-for-woocommerce' ), 'payment_method', static fn() => self::select( 'payment_method', $options, $selected ) );
	}

	/**
	 * The id of a row's label, which the product search's combobox names itself by.
	 *
	 * @param string $control The control's id.
	 */
	private static function label_id( string $control ): string {
		return 'perfexport-' . $control . '-label';
	}

	/**
	 * Names WooCommerce's product search box after its label. select2 draws the box as a span with
	 * role=combobox and no name of its own; the label points at the hidden select, so it never reaches it.
	 */
	public static function name_product_search(): void {
		// Runs when select2 has drawn the box (on load, and again when WooCommerce re-initialises it).
		$script = '( function () { var name = function () {'
			. ' var box = document.getElementById( "select2-product_id-container" );'
			. ' if ( box ) { box.setAttribute( "aria-labelledby", "' . self::label_id( 'product_id' ) . '" ); }'
			. ' }; jQuery( name ); jQuery( document.body ).on( "wc-enhanced-select-init", name ); } )();';
		wp_add_inline_script( 'wc-enhanced-select', $script );
	}

	/**
	 * WooCommerce's product search, one product or none.
	 *
	 * @param int $product_id The selected product, or 0.
	 */
	private static function product_row( int $product_id ): void {
		$field = static function () use ( $product_id ): void {
			$product = $product_id ? wc_get_product( $product_id ) : null;
			echo '<select class="wc-product-search" style="width:25em" id="product_id" name="product_id" data-allow_clear="true" data-placeholder="' . esc_attr__( 'Any product', 'performant-order-export-for-woocommerce' ) . '" data-action="woocommerce_json_search_products_and_variations">';
			if ( $product ) {
				echo '<option value="' . esc_attr( (string) $product_id ) . '" selected="selected">' . esc_html( wp_strip_all_tags( $product->get_formatted_name() ) ) . '</option>';
			}
			echo '</select>';
		};
		self::row( __( 'Product', 'performant-order-export-for-woocommerce' ), 'product_id', $field );
	}

	/**
	 * Coupon codes, typed and comma-separated; never listed, so it costs no query.
	 *
	 * @param string $codes The saved codes, joined.
	 */
	private static function coupons_row( string $codes ): void {
		$field = static function () use ( $codes ): void {
			echo '<input type="text" class="regular-text" id="coupons" name="coupons" value="' . esc_attr( $codes ) . '" aria-describedby="coupons-description" />';
			echo '<p class="description" id="coupons-description">' . esc_html__( 'Orders that used any of these codes, separated by commas.', 'performant-order-export-for-woocommerce' ) . '</p>';
		};
		self::row( __( 'Coupon codes', 'performant-order-export-for-woocommerce' ), 'coupons', $field );
	}

	/**
	 * A checkbox per registered shipping method, then any saved one WooCommerce no longer registers.
	 *
	 * @param string[] $checked The saved method ids.
	 */
	private static function shipping_row( array $checked ): void {
		$methods = function_exists( 'WC' ) ? WC()->shipping()->get_shipping_methods() : array();
		$field   = static function () use ( $checked, $methods ): void {
			echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Shipping methods', 'performant-order-export-for-woocommerce' ) . '</legend>';
			$labels = array();
			foreach ( $methods as $id => $method ) {
				$title                  = (string) $method->get_method_title();
				$labels[ (string) $id ] = '' !== $title ? wp_strip_all_tags( $title ) : (string) $id;
			}
			foreach ( $checked as $id ) {
				if ( ! isset( $labels[ $id ] ) ) {
					/* translators: %s: a shipping method id WooCommerce no longer registers. */
					$labels[ $id ] = sprintf( __( '%s (unavailable)', 'performant-order-export-for-woocommerce' ), $id );
				}
			}
			foreach ( $labels as $id => $label ) {
				echo '<label style="margin-right:1em"><input type="checkbox" name="shipping_methods[]" value="' . esc_attr( (string) $id ) . '"' . checked( in_array( (string) $id, $checked, true ), true, false ) . ' /> ' . esc_html( $label ) . '</label> ';
			}
			echo '</fieldset>';
		};
		self::row( __( 'Shipping methods', 'performant-order-export-for-woocommerce' ), '', $field );
	}
}
