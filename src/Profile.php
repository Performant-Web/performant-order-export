<?php
/**
 * One saved export profile.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport;

/**
 * A named set of columns, layout, filters and file options (SPEC F4). Immutable: with_*() return a copy.
 * from_array() cleans whatever it is given, so a profile is always one the export can run.
 */
final class Profile {

	public const NAME_MAX = 100;

	/**
	 * The filters a profile keeps: Query's, except order_ids (a one-off choice, never saved).
	 */
	private const FILTER_KEYS = array( 'date_type', 'from', 'to', 'statuses', 'currency', 'payment_method', 'product_id', 'coupons', 'shipping_methods' );

	/**
	 * The starter profile's columns, in SPEC F4's order.
	 */
	private const STARTER_COLUMNS = array( 'order_number', 'date_paid', 'status', 'currency', 'subtotal', 'discount_total', 'shipping_total', 'total_tax', 'total', 'total_refunded', 'payment_method' );

	/**
	 * Build a profile from already clean parts; use from_array() for anything stored or posted.
	 *
	 * @param string                $id      Unique slug; empty for a profile not saved yet.
	 * @param string                $name    Display name.
	 * @param array<int, mixed>     $columns Columns in order, each `{ key, label }`; an empty label means the registry's.
	 * @param array<string, string> $layout  Rows layout options.
	 * @param array<string, mixed>  $filters Query filters, without order_ids.
	 * @param array<string, mixed>  $file    CsvWriter options.
	 */
	private function __construct(
		private string $id,
		private string $name,
		/**
		 * Columns, each `{ key, label }`.
		 *
		 * @var list<array{key: string, label: string}>
		 */
		private array $columns,
		private array $layout,
		private array $filters,
		/**
		 * CsvWriter options.
		 *
		 * @var array{delimiter: string, bom: bool, eol: string, format: string}
		 */
		private array $file
	) {}

	/**
	 * A profile from stored or submitted data: unknown column keys are dropped, unknown layout and file
	 * values fall back to the defaults, filters keep only the keys Query knows. The name is trimmed and
	 * cut to 100 characters, and may be blank: Profiles::save() refuses that.
	 *
	 * @param array<string, mixed> $data id, name, columns, layout, filters, file.
	 */
	public static function from_array( array $data ): self {
		return new self(
			sanitize_title( (string) ( $data['id'] ?? '' ) ),
			mb_substr( trim( sanitize_text_field( (string) ( $data['name'] ?? '' ) ) ), 0, self::NAME_MAX ),
			self::clean_columns( is_array( $data['columns'] ?? null ) ? $data['columns'] : array() ),
			Rows::layout( is_array( $data['layout'] ?? null ) ? $data['layout'] : array() ),
			self::clean_filters( is_array( $data['filters'] ?? null ) ? $data['filters'] : array() ),
			self::clean_file( is_array( $data['file'] ?? null ) ? $data['file'] : array() )
		);
	}

	/**
	 * The file options: CsvWriter's, plus the format (`csv` or `xlsx`; anything else is `csv`).
	 *
	 * @param array<string, mixed> $file As stored or posted.
	 * @return array{delimiter: string, bom: bool, eol: string, format: string}
	 */
	private static function clean_file( array $file ): array {
		$format = $file['format'] ?? 'csv';
		return CsvWriter::options( $file ) + array( 'format' => 'xlsx' === $format ? 'xlsx' : 'csv' );
	}

	/**
	 * The starter profile, "Bookkeeping": money columns only, none personal (Decision 3), one row per
	 * order with refunds as columns.
	 */
	public static function starter(): self {
		return self::from_array(
			array(
				'id'      => 'bookkeeping',
				'name'    => __( 'Bookkeeping', 'performant-order-export-for-woocommerce' ),
				'columns' => array_map( static fn( string $key ): array => array( 'key' => $key ), self::STARTER_COLUMNS ),
				'layout'  => array(
					'per'     => 'order',
					'refunds' => 'columns',
				),
			)
		);
	}

	/**
	 * The profile as stored.
	 *
	 * @return array{id: string, name: string, columns: list<array{key: string, label: string}>, layout: array<string, string>, filters: array<string, mixed>, file: array{delimiter: string, bom: bool, eol: string, format: string}}
	 */
	public function to_array(): array {
		return array(
			'id'      => $this->id,
			'name'    => $this->name,
			'columns' => $this->columns,
			'layout'  => $this->layout,
			'filters' => $this->filters,
			'file'    => $this->file,
		);
	}

	/**
	 * A copy with another id.
	 *
	 * @param string $id The new id.
	 */
	public function with_id( string $id ): self {
		$copy     = clone $this;
		$copy->id = $id;
		return $copy;
	}

	/**
	 * A copy with another name.
	 *
	 * @param string $name The new name.
	 */
	public function with_name( string $name ): self {
		$copy       = clone $this;
		$copy->name = $name;
		return $copy;
	}

	/**
	 * The unique slug.
	 */
	public function id(): string {
		return $this->id;
	}

	/**
	 * The display name.
	 */
	public function name(): string {
		return $this->name;
	}

	/**
	 * The columns in order, each `{ key, label }`; an empty label means the registry's label.
	 *
	 * @return list<array{key: string, label: string}>
	 */
	public function columns(): array {
		return $this->columns;
	}

	/**
	 * The column keys in order, as Rows::for_order() takes them.
	 *
	 * @return list<string>
	 */
	public function column_keys(): array {
		return array_column( $this->columns, 'key' );
	}

	/**
	 * The Rows layout options.
	 *
	 * @return array<string, string>
	 */
	public function layout(): array {
		return $this->layout;
	}

	/**
	 * The Query filters.
	 *
	 * @return array<string, mixed>
	 */
	public function filters(): array {
		return $this->filters;
	}

	/**
	 * The CsvWriter options.
	 *
	 * @return array{delimiter: string, bom: bool, eol: string}
	 */
	public function file(): array {
		return CsvWriter::options( $this->file );
	}

	/**
	 * The file format: `csv` or `xlsx`.
	 */
	public function format(): string {
		return $this->file['format'];
	}

	/**
	 * Columns the registry knows, as `{ key, label }`. A key whose column is gone (a removed
	 * perfexport_columns filter added it) is dropped.
	 *
	 * @param array<int|string, mixed> $columns Entries `{ key, label }`, or bare keys.
	 * @return list<array{key: string, label: string}>
	 */
	private static function clean_columns( array $columns ): array {
		$clean = array();
		foreach ( $columns as $column ) {
			$column = is_array( $column ) ? $column : array( 'key' => $column );
			$key    = is_scalar( $column['key'] ?? null ) ? (string) $column['key'] : '';
			if ( '' === $key || null === Columns::get( $key ) ) {
				continue;
			}
			$label   = is_scalar( $column['label'] ?? null ) ? sanitize_text_field( (string) $column['label'] ) : '';
			$clean[] = array(
				'key'   => $key,
				'label' => $label,
			);
		}
		return $clean;
	}

	/**
	 * The filters Query takes, without order_ids or empty values.
	 *
	 * @param array<string, mixed> $filters The filters as given.
	 * @return array<string, mixed>
	 */
	private static function clean_filters( array $filters ): array {
		$clean = array();
		foreach ( self::FILTER_KEYS as $key ) {
			$value = $filters[ $key ] ?? null;
			if ( null === $value || '' === $value || array() === $value ) {
				continue;
			}
			if ( in_array( $key, array( 'coupons', 'shipping_methods' ), true ) ) {
				$list = 'coupons' === $key ? Query::coupon_codes( $value ) : Query::shipping_method_ids( $value );
				if ( $list ) {
					$clean[ $key ] = $list;
				}
				continue;
			}
			$clean[ $key ] = match ( $key ) {
				'statuses'   => array_values( array_map( static fn( $status ): string => sanitize_key( (string) $status ), array_filter( (array) $value, 'is_scalar' ) ) ),
				'product_id' => absint( $value ),
				default      => sanitize_text_field( is_scalar( $value ) ? (string) $value : '' ),
			};
		}
		return $clean;
	}
}
