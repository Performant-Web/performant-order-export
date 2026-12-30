<?php
/**
 * The profile editor's save and delete.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Admin;

use Performant\OrderExport\Columns;
use Performant\OrderExport\Profile;
use Performant\OrderExport\Profiles;
use WP_Error;

/**
 * The admin-post actions `perfexport_save_profile` and `perfexport_delete_profile` (SPEC F4). Each needs
 * its nonce and the `perfexport_capability` capability, else 403.
 */
final class ProfileActions {

	public const SAVE   = 'perfexport_save_profile';
	public const DELETE = 'perfexport_delete_profile';

	/**
	 * How long a form refused for a blank name is kept for the editor to show again.
	 */
	private const DRAFT_SECONDS = 300;

	/**
	 * Hook both actions.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::SAVE, array( self::class, 'handle_save' ) );
		add_action( 'admin_post_' . self::DELETE, array( self::class, 'handle_delete' ) );
	}

	/**
	 * Save the posted profile, or a copy of it for "Save as new profile", then go back to the export
	 * screen with it selected. A blank name goes back to the editor with what was typed.
	 */
	public static function handle_save(): void {
		self::guard( self::SAVE );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked the nonce.
		$saved = self::save( wp_unslash( $_POST ) );
		if ( is_wp_error( $saved ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked the nonce.
			set_transient( self::draft_key(), self::form_profile( wp_unslash( $_POST ) )->to_array(), self::DRAFT_SECONDS );
			self::redirect(
				array(
					'view'    => 'profile',
					'profile' => 'new',
				)
			);
			return;
		}
		self::redirect(
			array(
				'profile'           => $saved->id(),
				'perfexport_notice' => 'saved',
			)
		);
	}

	/**
	 * Delete the profile; deleting the last brings Bookkeeping back (Profiles::delete()).
	 */
	public static function handle_delete(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- guard() checks the nonce for this id.
		$id = isset( $_GET['profile'] ) ? sanitize_title( wp_unslash( (string) $_GET['profile'] ) ) : '';
		self::guard( self::DELETE . '_' . $id );
		Profiles::delete( $id );
		self::redirect( array( 'perfexport_notice' => 'deleted' ) );
	}

	/**
	 * Save a posted form.
	 *
	 * @param array<string, mixed> $post The form, unslashed.
	 * @return Profile|WP_Error The profile as saved, or `perfexport_profile_name`.
	 */
	public static function save( array $post ) {
		return Profiles::save( self::form_profile( $post ) );
	}

	/**
	 * The posted form as the profile to store or to redraw. "Save as new" drops the id, so the editor
	 * opens a new profile and the original is never overwritten.
	 *
	 * @param array<string, mixed> $post The form, unslashed.
	 */
	private static function form_profile( array $post ): Profile {
		$profile = self::from_post( $post );
		return empty( $post['save_as_new'] ) ? $profile : $profile->with_id( '' );
	}

	/**
	 * The profile a posted form describes. The list keeps its order: rows whose checkbox was unticked
	 * are dropped, ticked columns not in the list yet go at the end, then any typed key not added yet.
	 *
	 * @param array<string, mixed> $post The form, unslashed.
	 */
	public static function from_post( array $post ): Profile {
		$picked  = array_map( 'strval', array_filter( (array) ( $post['pick'] ?? array() ), 'is_scalar' ) );
		$columns = array();
		foreach ( (array) ( $post['columns'] ?? array() ) as $row ) {
			$key = is_array( $row ) && is_scalar( $row['key'] ?? null ) ? (string) $row['key'] : '';
			if ( '' !== $key && ( in_array( $key, $picked, true ) || ! self::has_checkbox( $key ) ) ) {
				$columns[ $key ] = array(
					'key'   => $key,
					'label' => is_scalar( $row['label'] ?? null ) ? (string) $row['label'] : '',
				);
			}
		}
		$typed = array(
			'add_meta'  => 'meta:',
			'add_attr'  => 'attr:',
			'add_pmeta' => 'pmeta:',
		);
		foreach ( $typed as $field => $prefix ) {
			$name = is_scalar( $post[ $field ] ?? null ) ? trim( sanitize_text_field( (string) $post[ $field ] ) ) : '';
			if ( '' !== $name ) {
				$picked[] = $prefix . $name;
			}
		}
		foreach ( $picked as $key ) {
			$columns[ $key ] = $columns[ $key ] ?? array(
				'key'   => $key,
				'label' => '',
			);
		}
		$file = is_array( $post['file'] ?? null ) ? $post['file'] : array();
		return Profile::from_array(
			array(
				'id'      => (string) ( $post['profile_id'] ?? '' ),
				'name'    => (string) ( $post['name'] ?? '' ),
				'columns' => array_values( $columns ),
				'layout'  => is_array( $post['layout'] ?? null ) ? $post['layout'] : array(),
				'filters' => $post,
				'file'    => array(
					'delimiter' => 'tab' === ( $file['delimiter'] ?? '' ) ? "\t" : ( $file['delimiter'] ?? ',' ),
					'eol'       => 'lf' === ( $file['eol'] ?? '' ) ? "\n" : "\r\n",
					'bom'       => ! empty( $file['bom'] ),
					'format'    => 'xlsx' === ( $file['format'] ?? '' ) ? 'xlsx' : 'csv',
				),
			)
		);
	}

	/**
	 * The form refused for a blank name, once, for the editor to show again.
	 */
	public static function take_draft(): ?Profile {
		$draft = get_transient( self::draft_key() );
		if ( ! is_array( $draft ) ) {
			return null;
		}
		delete_transient( self::draft_key() );
		return Profile::from_array( $draft );
	}

	/**
	 * Whether the picker shows a checkbox for the key (typed keys have none, so only Remove drops them).
	 *
	 * @param string $key Column key.
	 */
	private static function has_checkbox( string $key ): bool {
		return 'tax_rate:all' === $key || isset( Columns::all()[ $key ] );
	}

	/**
	 * The current user's draft key.
	 */
	private static function draft_key(): string {
		return 'perfexport_profile_draft_' . get_current_user_id();
	}

	/**
	 * 403 unless the nonce is right and the user may export.
	 *
	 * @param string $action The nonce action.
	 */
	private static function guard( string $action ): void {
		$nonce = isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, $action ) || ! current_user_can( ExportScreen::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change export profiles.', 'performant-order-export-for-woocommerce' ), 403 );
		}
	}

	/**
	 * Back to the export screen with these query arguments, and stop.
	 *
	 * @param array<string, string> $args Query arguments.
	 */
	private static function redirect( array $args ): void {
		wp_safe_redirect( add_query_arg( array( 'page' => ExportScreen::SLUG ) + $args, admin_url( 'admin.php' ) ) );
		exit;
	}
}
