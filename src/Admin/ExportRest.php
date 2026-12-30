<?php
/**
 * The REST routes behind the export screen.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Admin;

use Performant\OrderExport\Download;
use Performant\OrderExport\ExportColumns;
use Performant\OrderExport\ExportJob;
use Performant\OrderExport\Profile;
use Performant\OrderExport\Profiles;
use Performant\OrderExport\Query;
use Performant\OrderExport\Rows;
use Performant\OrderExport\Summary;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Start an export, read its progress, cancel it, and preview its first rows (SPEC §7, F1). Every route
 * needs the export capability; cookie auth needs the `wp_rest` nonce, which core checks.
 */
final class ExportRest {

	public const NAMESPACE = 'perfexport/v1';

	/**
	 * How many rows the preview shows, and how many orders it reads at most to find them.
	 */
	private const PREVIEW_ROWS   = 5;
	private const PREVIEW_ORDERS = 50;

	/**
	 * The filter keys a request may override, each with its sanitiser.
	 */
	private const OVERRIDES = array(
		'date_type'        => 'string',
		'from'             => 'string',
		'to'               => 'string',
		'statuses'         => 'strings',
		'currency'         => 'string',
		'payment_method'   => 'string',
		'product_id'       => 'int',
		'coupons'          => 'strings',
		'shipping_methods' => 'strings',
		'order_ids'        => 'ints',
	);

	/**
	 * Register the routes, on rest_api_init.
	 */
	public static function register(): void {
		$routes = array(
			'/exports'                      => array( array( 'POST', 'start' ) ),
			'/exports/current'              => array( array( 'GET', 'current' ) ),
			'/exports/(?P<id>[0-9a-f]{32})' => array( array( 'GET', 'status' ), array( 'DELETE', 'cancel' ) ),
			'/preview'                      => array( array( 'POST', 'preview' ) ),
		);
		foreach ( $routes as $route => $endpoints ) {
			$args = array();
			foreach ( $endpoints as list( $method, $callback ) ) {
				$args[] = array(
					'methods'             => $method,
					'callback'            => array( self::class, $callback ),
					'permission_callback' => array( self::class, 'can_export' ),
				);
			}
			register_rest_route( self::NAMESPACE, $route, $args );
		}
	}

	/**
	 * Whether the current user may export (the same filter as the download).
	 */
	public static function can_export(): bool {
		return current_user_can( (string) apply_filters( 'perfexport_capability', 'manage_woocommerce' ) );
	}

	/**
	 * POST /exports: start an export.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function start( WP_REST_Request $request ) {
		$profile = self::profile( $request );
		if ( is_wp_error( $profile ) ) {
			return $profile;
		}
		$id = ExportJob::start( $profile, self::overrides( $request ), get_current_user_id() );
		if ( is_wp_error( $id ) ) {
			return self::start_error( $id );
		}
		if ( $request->has_param( 'order_ids' ) ) {
			// The ticked orders are exported now; the export screen no longer needs them (SPEC F1).
			BulkExport::forget( get_current_user_id() );
		}
		return new WP_REST_Response( array( 'id' => $id ) + (array) ExportJob::status( $id ), 201 );
	}

	/**
	 * GET /exports/current: the running job, or 204 when none.
	 */
	public static function current(): WP_REST_Response {
		$id = ExportJob::current();
		if ( null === $id ) {
			return new WP_REST_Response( null, 204 );
		}
		return new WP_REST_Response( array( 'id' => $id ) + (array) ExportJob::status( $id ), 200 );
	}

	/**
	 * GET /exports/<id>: a job's progress, with the download link when done.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function status( WP_REST_Request $request ) {
		$id     = (string) $request['id'];
		$status = ExportJob::status( $id );
		if ( null === $status ) {
			return self::not_found();
		}
		if ( 'done' === $status['status'] ) {
			$status['download_url'] = Download::url( (string) $status['file_id'] );
		}
		return new WP_REST_Response( array( 'id' => $id ) + $status, 200 );
	}

	/**
	 * DELETE /exports/<id>: cancel a running job.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function cancel( WP_REST_Request $request ) {
		$id     = (string) $request['id'];
		$status = ExportJob::status( $id );
		if ( null === $status ) {
			return self::not_found();
		}
		if ( 'running' !== $status['status'] || ! ExportJob::cancel( $id ) ) {
			return new WP_Error( 'perfexport_not_running', __( 'This export is not running.', 'performant-order-export-for-woocommerce' ), array( 'status' => 409 ) );
		}
		return new WP_REST_Response( array( 'id' => $id ) + (array) ExportJob::status( $id ), 200 );
	}

	/**
	 * POST /preview: the header and the first rows, without a file or a job.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function preview( WP_REST_Request $request ) {
		$profile = self::profile( $request );
		if ( is_wp_error( $profile ) ) {
			return $profile;
		}
		$filters = array_merge( $profile->filters(), self::overrides( $request ) );
		try {
			$rows = self::preview_rows( $profile, $filters );
		} catch ( \InvalidArgumentException $e ) {
			return self::invalid_filters( $e->getMessage() );
		}
		$summary = 'summary' === Rows::layout( $profile->layout() )['per'];
		return new WP_REST_Response(
			array(
				'columns' => $summary ? Summary::header() : ExportColumns::header( $profile ),
				'rows'    => $rows,
				'summary' => $summary,
			),
			200
		);
	}

	/**
	 * Up to five rows, in ascending order id, reading at most 50 orders in pages of five.
	 *
	 * @param Profile              $profile The profile.
	 * @param array<string, mixed> $filters The filters.
	 * @return array<int, array<int, string>>
	 * @throws \InvalidArgumentException When the filters are invalid.
	 * @throws \RuntimeException When orders change too fast for the posts store (REST answers 500).
	 */
	private static function preview_rows( Profile $profile, array $filters ): array {
		$keys    = ExportColumns::column_keys( $profile );
		$summary = 'summary' === Rows::layout( $profile->layout() )['per'] ? new Summary() : null;
		$rows    = array();
		$after   = 0;
		$read    = 0;
		while ( true ) { // Ends at five rows, 50 orders, or the last page.
			$ids = Query::page( $filters, $after, self::PREVIEW_ROWS, $read );
			if ( ! $ids ) {
				break;
			}
			foreach ( $ids as $order_id ) {
				$after = $order_id;
				++$read;
				$order = wc_get_order( $order_id );
				if ( $order instanceof \WC_Order && Query::matches( $order, $filters ) ) {
					$summary ? $summary->add_order( $order ) : self::add_rows( $rows, $order, $keys, $profile );
				}
				if ( ( ! $summary && count( $rows ) >= self::PREVIEW_ROWS ) || $read >= self::PREVIEW_ORDERS ) {
					break 2;
				}
			}
		}
		if ( $summary ) {
			$rows = array_map( array( self::class, 'texts' ), $summary->rows( $profile->layout() ) );
		}
		return array_slice( $rows, 0, self::PREVIEW_ROWS );
	}

	/**
	 * Append an order's rows to the preview.
	 *
	 * @param array<int, array<int, string>> $rows    The preview rows so far.
	 * @param \WC_Order                      $order   The order.
	 * @param array<int, string>             $keys    Column keys.
	 * @param Profile                        $profile The profile.
	 */
	private static function add_rows( array &$rows, \WC_Order $order, array $keys, Profile $profile ): void {
		foreach ( Rows::for_order( $order, $keys, $profile->layout() ) as $row ) {
			$rows[] = self::texts( $row );
		}
	}

	/**
	 * A row's cells as text.
	 *
	 * @param array<int, mixed> $row The row.
	 * @return list<string>
	 */
	private static function texts( array $row ): array {
		return array_map( array( self::class, 'text' ), array_values( $row ) );
	}

	/**
	 * A cell as text, as it would be written before the formula guard.
	 *
	 * @param mixed $cell The cell.
	 */
	private static function text( $cell ): string {
		return is_scalar( $cell ) ? (string) $cell : '';
	}

	/**
	 * The profile the request names.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return Profile|WP_Error
	 */
	private static function profile( WP_REST_Request $request ) {
		$profile = Profiles::get( sanitize_title( (string) $request->get_param( 'profile' ) ) );
		if ( null === $profile ) {
			return new WP_Error( 'perfexport_profile_not_found', __( 'That profile does not exist. Reload the page and pick another.', 'performant-order-export-for-woocommerce' ), array( 'status' => 404 ) );
		}
		return $profile;
	}

	/**
	 * The filter overrides the request gives, sanitised; keys it leaves out keep the profile's value.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array<string, mixed>
	 */
	private static function overrides( WP_REST_Request $request ): array {
		$overrides = array();
		foreach ( self::OVERRIDES as $key => $type ) {
			if ( ! $request->has_param( $key ) ) {
				continue;
			}
			$value = $request->get_param( $key );
			switch ( $type ) {
				case 'int':
					$overrides[ $key ] = absint( $value );
					break;
				case 'ints':
					$overrides[ $key ] = array_values( array_filter( array_map( 'absint', (array) $value ) ) );
					break;
				case 'strings':
					$overrides[ $key ] = array_values( array_filter( array_map( static fn( $status ): string => sanitize_text_field( (string) $status ), array_filter( (array) $value, 'is_scalar' ) ) ) );
					break;
				default:
					$overrides[ $key ] = is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
			}
		}
		return $overrides;
	}

	/**
	 * ExportJob::start()'s error as a REST error with its status.
	 *
	 * @param WP_Error $error The error.
	 */
	private static function start_error( WP_Error $error ): WP_Error {
		switch ( $error->get_error_code() ) {
			case 'perfexport_busy':
				return new WP_Error( 'perfexport_busy', $error->get_error_message(), array( 'status' => 409 ) );
			case 'perfexport_no_zip':
				return new WP_Error( 'perfexport_no_zip', $error->get_error_message(), array( 'status' => 400 ) );
			case 'perfexport_bad_filters':
				return self::invalid_filters( $error->get_error_message() );
			default:
				return new WP_Error( (string) $error->get_error_code(), $error->get_error_message(), array( 'status' => 500 ) );
		}
	}

	/**
	 * A 400 for filters Query refused, with its message.
	 *
	 * @param string $message Query's message.
	 */
	private static function invalid_filters( string $message ): WP_Error {
		return new WP_Error( 'perfexport_invalid_filters', $message, array( 'status' => 400 ) );
	}

	/**
	 * A 404 for an unknown job.
	 */
	private static function not_found(): WP_Error {
		return new WP_Error( 'perfexport_export_not_found', __( 'That export was not found. It may have expired.', 'performant-order-export-for-woocommerce' ), array( 'status' => 404 ) );
	}
}
