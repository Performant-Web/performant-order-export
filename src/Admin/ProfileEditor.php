<?php
/**
 * The profile editor: a view of the export screen.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Admin;

use Performant\OrderExport\Columns;
use Performant\OrderExport\Columns\TaxColumns;
use Performant\OrderExport\Profile;
use Performant\OrderExport\Profiles;
use Performant\OrderExport\Summary;

/**
 * Create, edit, duplicate and delete a profile: its columns (picked, ordered and renamed), layout, file
 * options and saved filters (SPEC F2–F5). Shown at `admin.php?page=perfexport&view=profile&profile=<id>`
 * (Decision 7); Admin\ProfileActions saves and deletes.
 */
final class ProfileEditor {

	public const SCRIPT = 'perfexport-admin-profile';

	/**
	 * The editor's script, on the editor view only (ExportScreen::enqueue() calls this).
	 */
	public static function enqueue(): void {
		wp_enqueue_script( self::SCRIPT, plugins_url( 'assets/js/admin-profile.js', PERFEXPORT_FILE ), array( 'wp-i18n' ), PERFEXPORT_VERSION, true );
		wp_set_script_translations( self::SCRIPT, 'performant-order-export-for-woocommerce' );
	}

	/**
	 * The editor. ExportScreen::render() has checked the capability.
	 */
	public static function render(): void {
		$draft   = ProfileActions::take_draft();
		$profile = $draft ?? self::requested();
		$saved   = '' !== $profile->id() && null !== Profiles::get( $profile->id() );
		$title   = $saved ? __( 'Edit profile', 'performant-order-export-for-woocommerce' ) : __( 'New profile', 'performant-order-export-for-woocommerce' );
		?>
		<div class="wrap perfexport-wrap" id="perfexport-profile-editor">
			<h1><?php echo esc_html( $title ); ?></h1>
			<?php
			if ( null !== $draft ) {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'Give the profile a name.', 'performant-order-export-for-woocommerce' ) . '</p></div>';
			}
			?>
			<form id="perfexport-profile-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( ProfileActions::SAVE ); ?>" />
				<input type="hidden" name="profile_id" value="<?php echo esc_attr( $profile->id() ); ?>" />
				<?php wp_nonce_field( ProfileActions::SAVE ); ?>
				<table class="form-table" role="presentation"><tbody>
					<tr><th scope="row"><label for="perfexport-name"><?php esc_html_e( 'Name', 'performant-order-export-for-woocommerce' ); ?></label></th>
					<td><input type="text" class="regular-text" id="perfexport-name" name="name" required maxlength="<?php echo esc_attr( (string) Profile::NAME_MAX ); ?>" value="<?php echo esc_attr( $profile->name() ); ?>" /></td></tr>
				</tbody></table>
				<h2><?php esc_html_e( 'Columns', 'performant-order-export-for-woocommerce' ); ?></h2>
				<?php
				$summary = 'summary' === ( $profile->layout()['per'] ?? '' );
				echo '<p id="perfexport-summary-note"' . ( $summary ? '' : ' hidden' ) . '>' . esc_html( self::fixed_columns_line() ) . '</p>';
				// Hidden, not removed, for a summary: the saved columns come back when the layout changes.
				echo '<div id="perfexport-columns-section"' . ( $summary ? ' hidden' : '' ) . '>';
				self::picker( $profile );
				self::chosen( $profile );
				echo '</div>';
				echo '<h2>' . esc_html__( 'Layout', 'performant-order-export-for-woocommerce' ) . '</h2>';
				ProfileOptions::layout( $profile->layout(), 'xlsx' === $profile->format() );
				echo '<h2>' . esc_html__( 'File', 'performant-order-export-for-woocommerce' ) . '</h2>';
				ProfileOptions::file( $profile->file() + array( 'format' => $profile->format() ) );
				ProfileOptions::excel_note( 'xlsx' === $profile->format() );
				echo '<h2>' . esc_html__( 'Saved filters', 'performant-order-export-for-woocommerce' ) . '</h2>';
				echo '<table class="form-table" role="presentation"><tbody>';
				FilterRows::render( self::filters( $profile ) );
				echo '</tbody></table>';
				?>
				<p class="submit">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Save profile', 'performant-order-export-for-woocommerce' ); ?></button>
					<?php if ( $saved ) : ?>
						<button type="submit" class="button" name="save_as_new" value="1"><?php esc_html_e( 'Save as new profile', 'performant-order-export-for-woocommerce' ); ?></button>
						<?php self::delete_link( $profile ); ?>
					<?php endif; ?>
					<a href="<?php echo esc_url( add_query_arg( 'page', ExportScreen::SLUG, admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Back to Order Export', 'performant-order-export-for-woocommerce' ); ?></a>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * What the Summary by product layout writes, in words.
	 */
	private static function fixed_columns_line(): string {
		/* translators: %s: the summary's column names, comma separated. */
		return sprintf( __( 'Summary by product has fixed columns: %s.', 'performant-order-export-for-woocommerce' ), implode( ', ', Summary::header() ) );
	}

	/**
	 * The profile the URL names; `new`, or an unknown id, is a new one with no columns.
	 */
	private static function requested(): Profile {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks which profile to show.
		$id      = isset( $_GET['profile'] ) ? sanitize_title( wp_unslash( (string) $_GET['profile'] ) ) : '';
		$profile = 'new' === $id || '' === $id ? null : Profiles::get( $id );
		return $profile ?? Profile::from_array( array() );
	}

	/**
	 * The export screen's filter values, but with the profile's own dates: blank dates stay blank, so
	 * the export screen keeps offering last month instead of a date fixed at save time.
	 *
	 * @param Profile $profile The profile.
	 * @return array<string, mixed>
	 */
	private static function filters( Profile $profile ): array {
		$saved = $profile->filters();
		return array_merge(
			ExportScreen::filters( $profile ),
			array(
				'from' => (string) ( $saved['from'] ?? '' ),
				'to'   => (string) ( $saved['to'] ?? '' ),
			)
		);
	}

	/**
	 * One fieldset per group, a checkbox per column; personal columns say so in words (Must never 2).
	 *
	 * @param Profile $profile The profile.
	 */
	private static function picker( Profile $profile ): void {
		$chosen  = $profile->column_keys();
		$columns = Columns::all();
		echo '<div id="perfexport-picker">';
		foreach ( Columns::groups() as $group => $group_label ) {
			$in_group = array_filter( $columns, static fn( $column ): bool => $column->group() === $group );
			if ( 'taxes' === $group ) {
				$in_group = array( TaxColumns::ALL => Columns::get( TaxColumns::ALL ) );
			}
			echo '<fieldset class="perfexport-group" data-group="' . esc_attr( $group ) . '"><legend><strong>' . esc_html( $group_label ) . '</strong></legend>';
			foreach ( $in_group as $key => $column ) {
				if ( null === $column ) {
					continue;
				}
				echo '<label style="display:inline-block;margin:0 1.5em .5em 0"><input type="checkbox" name="pick[]" value="' . esc_attr( (string) $key ) . '" data-label="' . esc_attr( $column->label() ) . '"' . checked( in_array( (string) $key, $chosen, true ), true, false ) . ' /> ' . esc_html( $column->label() );
				if ( $column->is_personal() ) {
					echo ' <span class="perfexport-personal">(' . esc_html__( 'Personal data', 'performant-order-export-for-woocommerce' ) . ')</span>';
				}
				echo '</label>';
			}
			if ( 'meta' === $group ) {
				ProfileOptions::typed( 'add_meta', 'meta:', __( 'Order meta key', 'performant-order-export-for-woocommerce' ) );
			}
			if ( 'items' === $group ) {
				ProfileOptions::typed( 'add_attr', 'attr:', __( 'Product attribute', 'performant-order-export-for-woocommerce' ) );
				ProfileOptions::typed( 'add_pmeta', 'pmeta:', __( 'Product meta key', 'performant-order-export-for-woocommerce' ) );
			}
			echo '</fieldset>';
		}
		echo '</div>';
	}

	/**
	 * "Columns in your file": the chosen columns in order, each with a label and Move up, Move down and
	 * Remove buttons. Without JS the list still submits in this order.
	 *
	 * @param Profile $profile The profile.
	 */
	private static function chosen( Profile $profile ): void {
		echo '<h3 id="perfexport-chosen-title">' . esc_html__( 'Columns in your file', 'performant-order-export-for-woocommerce' ) . '</h3>';
		echo '<ol id="perfexport-chosen" aria-labelledby="perfexport-chosen-title">';
		foreach ( $profile->columns() as $n => $entry ) {
			$column = Columns::get( $entry['key'] );
			if ( null !== $column ) {
				ProfileOptions::chosen_row( (int) $n, $entry['key'], $column->label(), $entry['label'] );
			}
		}
		echo '</ol>';
		echo '<template id="perfexport-chosen-template">';
		ProfileOptions::chosen_row( 0, '', '', '' );
		echo '</template>';
	}

	/**
	 * The Delete link, with the confirm text for the script.
	 *
	 * @param Profile $profile The saved profile.
	 */
	private static function delete_link( Profile $profile ): void {
		$url = wp_nonce_url(
			add_query_arg(
				array(
					'action'  => ProfileActions::DELETE,
					'profile' => $profile->id(),
				),
				admin_url( 'admin-post.php' )
			),
			ProfileActions::DELETE . '_' . $profile->id()
		);
		/* translators: %s: the profile's name. */
		$confirm = sprintf( __( 'Delete the profile "%s"? Past exports are not affected.', 'performant-order-export-for-woocommerce' ), $profile->name() );
		echo '<a class="button button-link-delete" id="perfexport-delete" href="' . esc_url( $url ) . '" data-confirm="' . esc_attr( $confirm ) . '">' . esc_html__( 'Delete profile', 'performant-order-export-for-woocommerce' ) . '</a> ';
	}
}
