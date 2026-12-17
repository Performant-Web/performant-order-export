<?php
/**
 * The export screen: WooCommerce → Order Export.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Admin;

use Performant\OrderExport\Lifecycle;
use Performant\OrderExport\Profile;
use Performant\OrderExport\Profiles;
use Performant\OrderExport\Query;

/**
 * Pick a profile and filters, preview, export, watch progress, cancel and download (SPEC F1, Decision 7).
 * The render reads the profiles option and nothing that grows with orders (SPEC §8); the script talks to
 * Admin\ExportRest.
 */
final class ExportScreen {

	public const SLUG   = 'perfexport';
	public const SCRIPT = 'perfexport-admin-export';

	/**
	 * The screen's hook suffix, once the menu is added.
	 *
	 * @var string
	 */
	private static string $hook = '';

	/**
	 * Hook the menu and the assets, in the admin only.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * The capability the screen needs (the same filter as the routes and the download).
	 */
	public static function capability(): string {
		return (string) apply_filters( 'perfexport_capability', 'manage_woocommerce' );
	}

	/**
	 * WooCommerce → Order Export.
	 */
	public static function add_menu(): void {
		$title      = __( 'Order Export', 'performant-order-export-for-woocommerce' );
		$hook       = add_submenu_page( 'woocommerce', $title, $title, self::capability(), self::SLUG, array( self::class, 'render' ) );
		self::$hook = is_string( $hook ) ? $hook : '';
	}

	/**
	 * The script and WooCommerce's product search, on this screen only.
	 *
	 * @param string $hook_suffix The current screen's hook suffix.
	 */
	public static function enqueue( string $hook_suffix ): void {
		if ( '' === self::$hook || $hook_suffix !== self::$hook ) {
			return;
		}
		if ( wp_script_is( 'wc-enhanced-select', 'registered' ) ) {
			wp_enqueue_script( 'wc-enhanced-select' );
			wp_enqueue_style( 'woocommerce_admin_styles' );
		}
		if ( self::is_profile_view() ) {
			ProfileEditor::enqueue();
			return;
		}
		if ( 'support' === self::view() ) {
			SupportView::enqueue();
			return;
		}
		wp_enqueue_script( self::SCRIPT, plugins_url( 'assets/js/admin-export.js', PERFEXPORT_FILE ), array( 'wp-api-fetch', 'wp-a11y', 'wp-i18n' ), PERFEXPORT_VERSION, true );
		wp_set_script_translations( self::SCRIPT, 'performant-order-export-for-woocommerce' );
	}

	/**
	 * Whether the URL asks for the profile editor (`view=profile`), a view of this page (Decision 7).
	 */
	public static function is_profile_view(): bool {
		return 'profile' === self::view();
	}

	/**
	 * The view the URL asks for: '', `profile` or `support` (Copy diagnostics).
	 */
	private static function view(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks which view to show.
		return isset( $_GET['view'] ) ? sanitize_key( wp_unslash( (string) $_GET['view'] ) ) : '';
	}

	/**
	 * The screen, the profile editor for `view=profile`, or Copy diagnostics for `view=support`.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to export orders.', 'performant-order-export-for-woocommerce' ), 403 );
		}
		if ( self::is_profile_view() ) {
			ProfileEditor::render();
			return;
		}
		if ( 'support' === self::view() ) {
			SupportView::render();
			return;
		}
		$profiles = Profiles::all();
		$profile  = self::selected( $profiles );
		$filters  = self::filters( $profile );
		$ticked   = self::ticked();
		?>
		<div class="wrap" id="perfexport-screen">
			<h1><?php esc_html_e( 'Order Export', 'performant-order-export-for-woocommerce' ); ?></h1>
			<?php
			self::saved_notice();
			if ( null === $ticked ) {
				echo '<div class="notice notice-info"><p>' . esc_html__( 'The ticked orders are no longer remembered. Tick them again in the Orders list.', 'performant-order-export-for-woocommerce' ) . '</p></div>';
			}
			?>
			<form id="perfexport-form" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>" />
				<table class="form-table" role="presentation"><tbody>
					<?php
					self::profile_row( $profiles, $profile );
					if ( ! $ticked ) {
						self::filter_rows( $filters );
					}
					?>
				</tbody></table>
				<?php
				if ( $ticked ) {
					self::ticked_fields( $ticked );
				}
				?>
				<p class="submit">
					<button type="button" class="button" id="perfexport-preview"><?php esc_html_e( 'Preview', 'performant-order-export-for-woocommerce' ); ?></button>
					<button type="button" class="button button-primary" id="perfexport-export"><?php esc_html_e( 'Export', 'performant-order-export-for-woocommerce' ); ?></button>
				</p>
			</form>
			<div id="perfexport-message" aria-live="polite"></div>
			<div id="perfexport-progress" hidden>
				<p><progress id="perfexport-bar" max="100" value="0"></progress> <span id="perfexport-count"></span></p>
				<p><button type="button" class="button" id="perfexport-cancel"><?php esc_html_e( 'Cancel', 'performant-order-export-for-woocommerce' ); ?></button></p>
			</div>
			<div id="perfexport-result"></div>
			<?php PastExports::render(); ?>
			<p><a href="<?php echo esc_url( add_query_arg( 'view', 'support', add_query_arg( 'page', self::SLUG, admin_url( 'admin.php' ) ) ) ); ?>"><?php esc_html_e( 'Copy diagnostics', 'performant-order-export-for-woocommerce' ); ?></a></p>
			<?php Lifecycle::render_keep_data(); ?>
		</div>
		<?php
	}

	/**
	 * The orders ticked in the Orders list (SPEC F1): their ids for `selection=1`, null when they are no
	 * longer remembered, or an empty array for the normal screen. `selection=0` forgets them.
	 *
	 * @return int[]|null
	 */
	private static function ticked(): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only reads; forgetting checks the nonce.
		$mode    = isset( $_GET['selection'] ) ? sanitize_key( wp_unslash( (string) $_GET['selection'] ) ) : '';
		$nonce   = isset( $_GET['_wpnonce'] ) ? sanitize_key( wp_unslash( (string) $_GET['_wpnonce'] ) ) : '';
		$user_id = get_current_user_id();
		if ( '0' === $mode && wp_verify_nonce( $nonce, 'perfexport_forget_selection' ) ) {
			BulkExport::forget( $user_id );
		}
		if ( '1' !== $mode ) {
			return array();
		}
		$ids = BulkExport::selection( $user_id );
		return $ids ? $ids : null;
	}

	/**
	 * What the ticked-orders mode says and sends: the ids and every status, since the owner chose
	 * these orders whatever their status.
	 *
	 * @param int[] $ids The ticked ids.
	 */
	private static function ticked_fields( array $ids ): void {
		$count = count( $ids );
		/* translators: %s: how many orders were ticked. */
		$text = sprintf( _n( 'Exporting the %s order you ticked in the Orders list.', 'Exporting the %s orders you ticked in the Orders list.', $count, 'performant-order-export-for-woocommerce' ), number_format_i18n( $count ) );
		$args = array(
			'page'      => self::SLUG,
			'selection' => '0',
		);
		$back = wp_nonce_url( add_query_arg( $args, admin_url( 'admin.php' ) ), 'perfexport_forget_selection' );
		echo '<p id="perfexport-ticked">' . esc_html( $text ) . ' <a href="' . esc_url( $back ) . '">' . esc_html__( 'Choose orders by filter instead', 'performant-order-export-for-woocommerce' ) . '</a></p>';
		foreach ( $ids as $id ) {
			echo '<input type="hidden" name="order_ids[]" value="' . esc_attr( (string) $id ) . '" />';
		}
		foreach ( array_keys( wc_get_order_statuses() ) as $status ) {
			echo '<input type="hidden" name="statuses[]" value="' . esc_attr( $status ) . '" />';
		}
	}

	/**
	 * "Profile saved.", "Profile deleted." or a past export's Delete notice after a redirect (no transient: the URL says it).
	 */
	private static function saved_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks which notice to show.
		$notice   = isset( $_GET['perfexport_notice'] ) ? sanitize_key( wp_unslash( (string) $_GET['perfexport_notice'] ) ) : '';
		$messages = array(
			'saved'          => __( 'Profile saved.', 'performant-order-export-for-woocommerce' ),
			'deleted'        => __( 'Profile deleted.', 'performant-order-export-for-woocommerce' ),
			'export_deleted' => __( 'Export deleted.', 'performant-order-export-for-woocommerce' ),
			'export_gone'    => __( 'That export was already deleted.', 'performant-order-export-for-woocommerce' ),
			'keep_saved'     => __( 'Saved.', 'performant-order-export-for-woocommerce' ),
		);
		if ( isset( $messages[ $notice ] ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html( $messages[ $notice ] ) . '</p></div>';
		}
	}

	/**
	 * The filter rows, shared with the profile editor: date type, From, To, statuses, currency, payment
	 * method and product.
	 *
	 * @param array<string, mixed> $filters The filters, as filters() gives them.
	 */
	public static function filter_rows( array $filters ): void {
		self::date_row( $filters );
		self::status_row( array_map( 'strval', (array) $filters['statuses'] ) );
		self::currency_row( (string) $filters['currency'] );
		self::payment_row( (string) $filters['payment_method'] );
		self::product_row( (int) $filters['product_id'] );
	}

	/**
	 * The profile the URL names, else the first.
	 *
	 * @param Profile[] $profiles Every profile.
	 */
	private static function selected( array $profiles ): Profile {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks which profile to show.
		$id = isset( $_GET['profile'] ) ? sanitize_title( wp_unslash( (string) $_GET['profile'] ) ) : '';
		foreach ( $profiles as $profile ) {
			if ( $profile->id() === $id ) {
				return $profile;
			}
		}
		return $profiles[0];
	}

	/**
	 * The profile's filters, with last month and the default statuses where it has none.
	 *
	 * @param Profile $profile The profile.
	 * @return array{date_type: string, from: string, to: string, statuses: string[], currency: string, payment_method: string, product_id: int}
	 */
	public static function filters( Profile $profile ): array {
		$saved = $profile->filters();
		$from  = (string) ( $saved['from'] ?? '' );
		$to    = (string) ( $saved['to'] ?? '' );
		if ( '' === $from && '' === $to ) {
			$first = new \DateTimeImmutable( 'first day of last month', wp_timezone() );
			$from  = $first->format( 'Y-m-d' );
			$to    = $first->modify( 'last day of this month' )->format( 'Y-m-d' );
		}
		$statuses = isset( $saved['statuses'] ) && is_array( $saved['statuses'] ) && $saved['statuses'] ? $saved['statuses'] : Query::default_statuses();
		return array(
			'date_type'      => (string) ( $saved['date_type'] ?? 'created' ),
			'from'           => $from,
			'to'             => $to,
			'statuses'       => array_map( 'strval', $statuses ),
			'currency'       => (string) ( $saved['currency'] ?? '' ),
			'payment_method' => (string) ( $saved['payment_method'] ?? '' ),
			'product_id'     => (int) ( $saved['product_id'] ?? 0 ),
		);
	}

	/**
	 * A form-table row.
	 *
	 * @param string   $label   The label.
	 * @param string   $control The control's id, or '' for a fieldset.
	 * @param callable $field   Echoes the control.
	 */
	private static function row( string $label, string $control, callable $field ): void {
		echo '<tr><th scope="row">';
		echo '' === $control ? esc_html( $label ) : '<label for="' . esc_attr( $control ) . '">' . esc_html( $label ) . '</label>';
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
	private static function select( string $id, array $options, string $selected ): void {
		echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $id ) . '">';
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( (string) $value, $selected, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * The profile select.
	 *
	 * @param Profile[] $profiles Every profile.
	 * @param Profile   $current  The selected one.
	 */
	private static function profile_row( array $profiles, Profile $current ): void {
		$options = array();
		foreach ( $profiles as $profile ) {
			$options[ $profile->id() ] = $profile->name();
		}
		$field = static function () use ( $options, $current ): void {
			self::select( 'profile', $options, $current->id() );
			$base = array(
				'page' => self::SLUG,
				'view' => 'profile',
			);
			echo ' <a class="button" id="perfexport-edit-profile" href="' . esc_url( add_query_arg( $base + array( 'profile' => $current->id() ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Edit profile', 'performant-order-export-for-woocommerce' ) . '</a>';
			echo ' <a class="button" href="' . esc_url( add_query_arg( $base + array( 'profile' => 'new' ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'New profile', 'performant-order-export-for-woocommerce' ) . '</a>';
		};
		self::row( __( 'Profile', 'performant-order-export-for-woocommerce' ), 'profile', $field );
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
		$gateways = function_exists( 'WC' ) && WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		foreach ( $gateways as $id => $gateway ) {
			$title                   = is_object( $gateway ) && method_exists( $gateway, 'get_method_title' ) ? (string) $gateway->get_method_title() : '';
			$options[ (string) $id ] = '' !== $title ? wp_strip_all_tags( $title ) : (string) $id;
		}
		self::row( __( 'Payment method', 'performant-order-export-for-woocommerce' ), 'payment_method', static fn() => self::select( 'payment_method', $options, $selected ) );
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
}
