<?php
/**
 * The profile editor's smaller controls.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Admin;

/**
 * Layout and file options, the typed-key inputs and one row of "Columns in your file", kept out of
 * Admin\ProfileEditor to keep it short (SPEC F2, F3, F5).
 */
final class ProfileOptions {

	/**
	 * The layout radio groups, in SPEC F3's words.
	 *
	 * @param array<string, string> $layout The profile's layout, from Rows::layout().
	 */
	public static function layout( array $layout ): void {
		$groups = array(
			'per'              => array(
				__( 'Rows', 'performant-order-export-for-woocommerce' ),
				array(
					'order'   => __( 'One row per order', 'performant-order-export-for-woocommerce' ),
					'item'    => __( 'One row per line item', 'performant-order-export-for-woocommerce' ),
					'summary' => __( 'Summary by product', 'performant-order-export-for-woocommerce' ),
				),
			),
			'order_columns_on' => array(
				__( 'Order columns (one row per line item)', 'performant-order-export-for-woocommerce' ),
				array(
					'every' => __( 'Order columns on every item row', 'performant-order-export-for-woocommerce' ),
					'first' => __( 'Order columns on the first item row only', 'performant-order-export-for-woocommerce' ),
				),
			),
			'refunds'          => array(
				__( 'Refunds', 'performant-order-export-for-woocommerce' ),
				array(
					'rows'    => __( 'Refunds as their own rows (negative amounts)', 'performant-order-export-for-woocommerce' ),
					'columns' => __( 'Refunds as columns on the order', 'performant-order-export-for-woocommerce' ),
				),
			),
			'decimal'          => array(
				__( 'Decimal separator', 'performant-order-export-for-woocommerce' ),
				array(
					'.' => '.',
					',' => ',',
				),
			),
			'date_format'      => array(
				__( 'Dates', 'performant-order-export-for-woocommerce' ),
				array(
					'iso'  => __( 'ISO 8601 (2026-03-31)', 'performant-order-export-for-woocommerce' ),
					'site' => __( "The site's date format", 'performant-order-export-for-woocommerce' ),
				),
			),
		);
		echo '<table class="form-table" role="presentation"><tbody>';
		$summary = 'summary' === ( $layout['per'] ?? '' );
		foreach ( $groups as $name => $group ) {
			// A summary has fixed rows, so the per-item and refund choices don't apply (SPEC F10).
			$hidden = $summary && in_array( $name, array( 'order_columns_on', 'refunds' ), true );
			self::radios( 'layout[' . $name . ']', $group[0], $group[1], (string) ( $layout[ $name ] ?? '' ), 'perfexport-layout-' . $name, $hidden );
		}
		echo '</tbody></table>';
	}

	/**
	 * Delimiter, BOM and line endings, as CsvWriter::options() takes them.
	 *
	 * @param array{delimiter: string, bom: bool, eol: string} $file The profile's file options.
	 */
	public static function file( array $file ): void {
		echo '<table class="form-table" role="presentation"><tbody>';
		$delimiters = array(
			','   => __( 'Comma', 'performant-order-export-for-woocommerce' ),
			';'   => __( 'Semicolon', 'performant-order-export-for-woocommerce' ),
			'tab' => __( 'Tab', 'performant-order-export-for-woocommerce' ),
		);
		self::radios( 'file[delimiter]', __( 'Delimiter', 'performant-order-export-for-woocommerce' ), $delimiters, "\t" === $file['delimiter'] ? 'tab' : $file['delimiter'], 'perfexport-file-delimiter' );
		$eols = array(
			'crlf' => __( 'Windows (CRLF)', 'performant-order-export-for-woocommerce' ),
			'lf'   => __( 'Unix (LF)', 'performant-order-export-for-woocommerce' ),
		);
		self::radios( 'file[eol]', __( 'Line endings', 'performant-order-export-for-woocommerce' ), $eols, "\n" === $file['eol'] ? 'lf' : 'crlf', 'perfexport-file-eol' );
		echo '<tr><th scope="row">' . esc_html__( 'BOM', 'performant-order-export-for-woocommerce' ) . '</th><td><label><input type="hidden" name="file[bom]" value="0" /><input type="checkbox" name="file[bom]" value="1"' . checked( $file['bom'], true, false ) . ' /> ' . esc_html__( 'Add a BOM (Excel on Windows needs it)', 'performant-order-export-for-woocommerce' ) . '</label></td></tr>';
		echo '</tbody></table>';
	}

	/**
	 * A typed key: a text input and an Add button. The script adds the column to the list; without it
	 * the key is added when the form is saved.
	 *
	 * @param string $name   The input's name.
	 * @param string $prefix The column key's prefix.
	 * @param string $label  The input's label.
	 */
	public static function typed( string $name, string $prefix, string $label ): void {
		$id = 'perfexport-' . str_replace( '_', '-', $name );
		echo '<p class="perfexport-typed"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label> ';
		echo '<input type="text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" data-prefix="' . esc_attr( $prefix ) . '" /> ';
		echo '<button type="button" class="button perfexport-add" data-input="' . esc_attr( $id ) . '">' . esc_html__( 'Add', 'performant-order-export-for-woocommerce' ) . '</button> ';
		echo '<span class="perfexport-typed-error" role="alert" hidden>' . esc_html__( "That key can't be used as a column.", 'performant-order-export-for-woocommerce' ) . '</span></p>';
	}

	/**
	 * One row of "Columns in your file".
	 *
	 * @param int    $n       The row's position.
	 * @param string $key     The column key.
	 * @param string $fallback The registry's label, the placeholder.
	 * @param string $label   The profile's own label, '' for the registry's.
	 */
	public static function chosen_row( int $n, string $key, string $fallback, string $label ): void {
		$field = 'columns[' . $n . ']';
		echo '<li class="perfexport-chosen-row" data-key="' . esc_attr( $key ) . '">';
		echo '<input type="hidden" class="perfexport-key" name="' . esc_attr( $field . '[key]' ) . '" value="' . esc_attr( $key ) . '" />';
		echo '<label><span class="perfexport-default">' . esc_html( $fallback ) . '</span> ';
		echo '<input type="text" class="perfexport-label" name="' . esc_attr( $field . '[label]' ) . '" value="' . esc_attr( $label ) . '" placeholder="' . esc_attr( $fallback ) . '" /></label> ';
		foreach ( array(
			'up'     => __( 'Move up', 'performant-order-export-for-woocommerce' ),
			'down'   => __( 'Move down', 'performant-order-export-for-woocommerce' ),
			'remove' => __( 'Remove', 'performant-order-export-for-woocommerce' ),
		) as $move => $text ) {
			echo '<button type="button" class="button button-small perfexport-' . esc_attr( $move ) . '">' . esc_html( $text ) . '</button> ';
		}
		echo '</li>';
	}

	/**
	 * A form-table row of radio buttons in a fieldset.
	 *
	 * @param string                $name     The inputs' name.
	 * @param string                $legend   The row's label.
	 * @param array<string, string> $options  Value → label.
	 * @param string                $selected The checked value.
	 * @param string                $id       The row's id.
	 * @param bool                  $hidden   Whether the row starts hidden.
	 */
	private static function radios( string $name, string $legend, array $options, string $selected, string $id, bool $hidden = false ): void {
		echo '<tr id="' . esc_attr( $id ) . '"' . ( $hidden ? ' hidden' : '' ) . '><th scope="row">' . esc_html( $legend ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html( $legend ) . '</legend>';
		foreach ( $options as $value => $label ) {
			echo '<label style="margin-right:1.5em"><input type="radio" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '"' . checked( (string) $value, $selected, false ) . ' /> ' . esc_html( $label ) . '</label> ';
		}
		echo '</fieldset></td></tr>';
	}
}
