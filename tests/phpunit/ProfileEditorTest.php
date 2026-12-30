<?php
/**
 * The profile editor, its save and its delete.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests;

use Performant\OrderExport\Admin\ExportScreen;
use Performant\OrderExport\Admin\ProfileActions;
use Performant\OrderExport\Columns;
use Performant\OrderExport\Profile;
use Performant\OrderExport\Profiles;
use Performant\OrderExport\XlsxWriter;
use RuntimeException;
use WP_UnitTestCase;

// phpcs:disable WordPress.Security.EscapeOutput -- The tests throw to stop wp_die() and redirects, never to show anything.

/**
 * Covers Admin\ProfileEditor, Admin\ProfileOptions and Admin\ProfileActions (SPEC F2–F5, Must never 2).
 */
class ProfileEditorTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		add_filter( 'wp_die_handler', array( self::class, 'throw_die' ) );
		add_filter( 'wp_redirect', array( self::class, 'throw_redirect' ) );
		$_GET['view'] = 'profile';
	}

	public function tear_down() {
		remove_filter( 'wp_die_handler', array( self::class, 'throw_die' ) );
		remove_filter( 'wp_redirect', array( self::class, 'throw_redirect' ) );
		delete_option( Profiles::OPTION );
		unset( $_GET['view'], $_GET['profile'], $_GET['_wpnonce'], $_POST, $_REQUEST['_wpnonce'] );
		$_POST = array();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Replaces wp_die() with a throw whose code is the HTTP status.
	 *
	 * @param callable $default_handler Unused.
	 */
	public static function throw_die( $default_handler ): callable {
		return static function ( $message, $title = '', $args = array() ): void {
			throw new RuntimeException( (string) $message, (int) ( $args['response'] ?? 500 ) );
		};
	}

	/**
	 * Stops the handler at its redirect, before exit; the message is the URL.
	 *
	 * @param string $location The redirect.
	 * @throws RuntimeException Always.
	 */
	public static function throw_redirect( $location ): string {
		throw new RuntimeException( (string) $location, 302 );
	}

	private function as_admin(): void {
		$admin = new \WP_User( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$admin->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $admin->ID );
	}

	private function render(): string {
		ob_start();
		ExportScreen::render();
		return (string) ob_get_clean();
	}

	/**
	 * Run a handler and return what stopped it: [ status, message or URL ].
	 *
	 * @param callable $handler The handler.
	 * @return array{0: int, 1: string}
	 */
	private function run_handler( callable $handler ): array {
		try {
			$handler();
		} catch ( RuntimeException $e ) {
			return array( $e->getCode(), $e->getMessage() );
		}
		return array( 0, '' );
	}

	/**
	 * Post a form to the save handler with a nonce for the current user.
	 *
	 * @param array<string, mixed> $form The form fields.
	 * @param string|null          $nonce The nonce, or null for a valid one.
	 * @return array{0: int, 1: string}
	 */
	private function post_save( array $form, ?string $nonce = null ): array {
		$_POST                = $form;
		$_REQUEST['_wpnonce'] = $nonce ?? wp_create_nonce( ProfileActions::SAVE );
		return $this->run_handler( array( ProfileActions::class, 'handle_save' ) );
	}

	public function test_render_lists_every_group_with_its_columns_and_marks_personal_ones_only(): void {
		$this->as_admin();
		$_GET['profile'] = 'new';
		$html            = $this->render();

		foreach ( Columns::groups() as $group => $label ) {
			$this->assertStringContainsString( 'data-group="' . $group . '"><legend><strong>' . esc_html( $label ) . '</strong>', $html );
		}
		$this->assertStringContainsString( 'value="tax_rate:all"', $html );
		foreach ( Columns::all() as $key => $column ) {
			$found = preg_match( '#value="' . preg_quote( esc_attr( $key ), '#' ) . '"[^>]*/> ' . preg_quote( esc_html( $column->label() ), '#' ) . '( <span class="perfexport-personal">\(Personal data\)</span>)?</label>#', $html, $match );
			$this->assertSame( 1, $found, $key );
			$this->assertSame( $column->is_personal(), isset( $match[1] ), $key . ' is marked personal only when it is' );
		}
		foreach ( array( 'Order meta key', 'Product attribute', 'Product meta key' ) as $typed ) {
			$this->assertStringContainsString( '>' . $typed . '</label>', $html );
		}
		$this->assertStringContainsString( 'One row per line item', $html );
		$this->assertStringContainsString( 'Add a BOM (Excel on Windows needs it)', $html );
	}

	public function test_summary_layout_offers_fixed_columns_and_keeps_the_saved_ones(): void {
		$this->as_admin();
		Profiles::save(
			Profile::from_array(
				array(
					'name'    => 'Sums',
					'columns' => array( 'order_number', 'billing_email' ),
					'layout'  => array( 'per' => 'summary' ),
				)
			)
		);
		$_GET['profile'] = 'sums';
		$html            = $this->render();
		$this->assertStringContainsString( 'Summary by product', $html );
		$this->assertMatchesRegularExpression( '#<input type="radio" name="layout\[per\]" value="summary" checked#', $html );
		$this->assertStringContainsString( '<div id="perfexport-columns-section" hidden>', $html );
		$this->assertMatchesRegularExpression( '#<tr id="perfexport-layout-refunds" hidden>#', $html );
		$this->assertStringContainsString( '<p id="perfexport-summary-note">Summary by product has fixed columns: Product ID, Product, Currency, Quantity sold, Line total, Line tax, Refunded quantity, Refunded amount.</p>', $html );

		$this->assertSame( array( 'order_number', 'billing_email' ), Profiles::get( 'sums' )->column_keys() );
		$profile = Profiles::get( 'sums' )->to_array();
		Profiles::save( Profile::from_array( array( 'layout' => array( 'per' => 'order' ) ) + $profile ) );
		$html = $this->render();
		$this->assertStringContainsString( '<div id="perfexport-columns-section">', $html );
		$this->assertStringContainsString( '<p id="perfexport-summary-note" hidden>', $html );
		$this->assertMatchesRegularExpression( '#value="billing_email"[^>]* checked#', $html );
	}

	public function test_bookkeeping_lists_its_eleven_columns_in_its_order(): void {
		$this->as_admin();
		$_GET['profile'] = 'bookkeeping';
		$html            = $this->render();

		preg_match_all( '#class="perfexport-key" name="columns\[\d+\]\[key\]" value="([^"]+)"#', $html, $keys );
		$this->assertSame( Profile::starter()->column_keys(), $keys[1] );
		$this->assertCount( 11, $keys[1] );
		$this->assertStringContainsString( 'Save as new profile', $html );
		$this->assertStringContainsString( 'id="perfexport-delete"', $html );
	}

	public function test_coupons_and_shipping_methods_are_saved_and_shown_again(): void {
		$this->as_admin();
		[ $status ] = $this->post_save(
			array(
				'profile_id'       => '',
				'name'             => 'Filtered',
				'pick'             => array( 'order_number' ),
				'coupons'          => 'SPRING, summer',
				'shipping_methods' => array( 'flat_rate', 'free_shipping' ),
			)
		);
		$this->assertSame( 302, $status );
		$filters = Profiles::get( 'filtered' )->filters();
		$this->assertSame( array( 'spring', 'summer' ), $filters['coupons'] );
		$this->assertSame( array( 'flat_rate', 'free_shipping' ), $filters['shipping_methods'] );

		$_GET['profile'] = 'filtered';
		$html            = $this->render();
		$this->assertStringContainsString( 'name="coupons" value="spring, summer"', $html );
		$this->assertMatchesRegularExpression( '#value="flat_rate" checked=\'checked\'#', $html );
		$this->assertMatchesRegularExpression( '#value="free_shipping" checked=\'checked\'#', $html );
	}

	public function test_save_stores_exactly_the_posted_profile(): void {
		$this->as_admin();
		[ $status, $url ] = $this->post_save(
			array(
				'profile_id' => '',
				'name'       => 'Per item',
				'pick'       => array( 'order_number', 'total', 'billing_email' ),
				'columns'    => array(
					array(
						'key'   => 'total',
						'label' => 'Amount',
					),
					array(
						'key'   => 'order_number',
						'label' => '',
					),
					array(
						'key'   => 'meta:_my_key',
						'label' => '',
					),
				),
				'add_attr'   => ' pa_color ',
				'layout'     => array(
					'per'              => 'item',
					'order_columns_on' => 'first',
				),
				'file'       => array(
					'delimiter' => ';',
					'eol'       => 'crlf',
					'bom'       => '0',
				),
				'statuses'   => array( 'wc-completed' ),
				'order_ids'  => array( 1, 2 ),
			)
		);

		$this->assertSame( 302, $status );
		$this->assertStringContainsString( 'page=perfexport', $url );
		$this->assertStringContainsString( 'profile=per-item', $url );
		$this->assertStringContainsString( 'perfexport_notice=saved', $url );
		$saved = Profiles::get( 'per-item' );
		$this->assertNotNull( $saved );
		$this->assertSame(
			array(
				array(
					'key'   => 'total',
					'label' => 'Amount',
				),
				array(
					'key'   => 'order_number',
					'label' => '',
				),
				array(
					'key'   => 'meta:_my_key',
					'label' => '',
				),
				array(
					'key'   => 'billing_email',
					'label' => '',
				),
				array(
					'key'   => 'attr:pa_color',
					'label' => '',
				),
			),
			$saved->columns()
		);
		$this->assertSame( 'item', $saved->layout()['per'] );
		$this->assertSame( 'first', $saved->layout()['order_columns_on'] );
		$this->assertSame(
			array(
				'delimiter' => ';',
				'bom'       => false,
				'eol'       => "\r\n",
			),
			$saved->file()
		);
		$this->assertSame( array( 'statuses' => array( 'wc-completed' ) ), $saved->filters() );
	}

	private function zip_class( string $name ): void {
		$property = new \ReflectionProperty( XlsxWriter::class, 'zip_class' );
		$property->setAccessible( true );
		$property->setValue( null, $name );
	}

	private function render_editor( string $profile = '' ): string {
		$this->as_admin();
		if ( '' !== $profile ) {
			$_GET['profile'] = $profile;
		}
		return $this->render();
	}

	public function test_the_format_row_renders_with_csv_checked_for_the_starter(): void {
		$html = $this->render_editor();
		$this->assertStringContainsString( 'id="perfexport-file-format"', $html );
		$this->assertMatchesRegularExpression( '/name="file\[format\]" value="csv" checked/', $html );
		$this->assertMatchesRegularExpression( '/name="file\[format\]" value="xlsx"(?! checked)/', $html );
		$this->assertDoesNotMatchRegularExpression( '/id="perfexport-file-delimiter" hidden/', $html );
	}

	public function test_saving_excel_keeps_the_csv_options_and_renders_them_hidden(): void {
		$this->as_admin();
		$this->post_save(
			array(
				'name' => 'Excel one',
				'pick' => array( 'order_number' ),
				'file' => array(
					'format'    => 'xlsx',
					'delimiter' => ';',
					'eol'       => 'lf',
					'bom'       => '1',
				),
			)
		);
		$saved = Profiles::get( 'excel-one' );
		$this->assertNotNull( $saved );
		$this->assertSame( 'xlsx', $saved->format() );
		$this->assertSame( ';', $saved->file()['delimiter'] );
		$this->assertSame( "\n", $saved->file()['eol'] );
		$this->assertTrue( $saved->file()['bom'] );

		$html = $this->render_editor( 'excel-one' );
		foreach ( array( 'file-delimiter', 'file-eol', 'file-bom', 'layout-decimal', 'layout-date_format' ) as $id ) {
			$this->assertStringContainsString( 'id="perfexport-' . $id . '" hidden', $html );
		}
		$this->assertDoesNotMatchRegularExpression( '/id="perfexport-file-excel-note" class="description" hidden/', $html );
	}

	public function test_an_unknown_format_is_csv(): void {
		$this->as_admin();
		$this->post_save(
			array(
				'name' => 'Odd',
				'pick' => array( 'order_number' ),
				'file' => array( 'format' => 'pdf' ),
			)
		);
		$this->assertSame( 'csv', Profiles::get( 'odd' )->format() );
	}

	public function test_without_the_zip_extension_excel_is_not_offered_and_the_line_appears(): void {
		$this->zip_class( 'Performant\\OrderExport\\Tests\\NoSuchZipArchive' );
		try {
			$html = $this->render_editor();
		} finally {
			$this->zip_class( 'ZipArchive' );
		}
		$this->assertStringNotContainsString( 'value="xlsx"', $html );
		$this->assertStringContainsString( 'Excel needs PHP&#039;s zip extension (ZipArchive), which this server doesn&#039;t have. Ask your host to enable it.', $html );
	}

	public function test_an_excel_profile_without_zip_keeps_its_format(): void {
		$this->as_admin();
		$this->post_save(
			array(
				'name' => 'Kept',
				'pick' => array( 'order_number' ),
				'file' => array( 'format' => 'xlsx' ),
			)
		);
		$this->zip_class( 'Performant\\OrderExport\\Tests\\NoSuchZipArchive' );
		try {
			$html = $this->render_editor( 'kept' );
		} finally {
			$this->zip_class( 'ZipArchive' );
		}
		$this->assertStringContainsString( 'name="file[format]" value="xlsx"', $html );
		$this->assertStringContainsString( 'perfexport-file-nozip', $html );
	}

	public function test_an_unticked_column_is_dropped_from_the_list(): void {
		$this->as_admin();
		$this->post_save(
			array(
				'name'    => 'Short',
				'pick'    => array( 'total' ),
				'columns' => array( array( 'key' => 'order_number' ), array( 'key' => 'total' ) ),
			)
		);
		$this->assertSame( array( 'total' ), Profiles::get( 'short' )->column_keys() );
	}

	public function test_a_blank_name_stores_nothing_and_the_editor_shows_what_was_typed(): void {
		$this->as_admin();
		[ $status, $url ] = $this->post_save(
			array(
				'name' => '  ',
				'pick' => array( 'billing_email' ),
			)
		);

		$this->assertSame( 302, $status );
		$this->assertStringContainsString( 'view=profile', $url );
		$this->assertFalse( get_option( Profiles::OPTION ) );

		$_GET['profile'] = 'new';
		$html            = $this->render();
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'Give the profile a name.', $html );
		$this->assertStringContainsString( 'name="columns[0][key]" value="billing_email"', $html );
		$this->assertStringNotContainsString( 'notice-error', $this->render(), 'the draft is shown once' );
	}

	public function test_a_refused_save_as_new_leaves_the_original_alone_and_the_editor_opens_a_new_profile(): void {
		$this->as_admin();
		Profiles::save( Profile::starter() );
		$original = Profiles::get( 'bookkeeping' )->column_keys();

		[ $status ] = $this->post_save(
			array(
				'profile_id'  => 'bookkeeping',
				'name'        => '  ',
				'pick'        => array( 'total' ),
				'save_as_new' => '1',
			)
		);
		$this->assertSame( 302, $status );

		$_GET['profile'] = 'bookkeeping';
		$html            = $this->render();
		$this->assertStringContainsString( '<h1>New profile</h1>', $html );
		$this->assertStringContainsString( 'name="profile_id" value=""', $html );

		[ $status ] = $this->post_save(
			array(
				'profile_id' => '',
				'name'       => 'Copy',
				'pick'       => array( 'total' ),
			)
		);
		$this->assertSame( 302, $status );
		$this->assertCount( 2, Profiles::all() );
		$this->assertSame( 'Bookkeeping', Profiles::get( 'bookkeeping' )->name() );
		$this->assertSame( $original, Profiles::get( 'bookkeeping' )->column_keys() );
	}

	public function test_a_refused_plain_save_keeps_the_profile_id_and_the_edit_title(): void {
		$this->as_admin();
		Profiles::save( Profile::starter() );

		$this->post_save(
			array(
				'profile_id' => 'bookkeeping',
				'name'       => '  ',
				'pick'       => array( 'total' ),
			)
		);

		$_GET['profile'] = 'bookkeeping';
		$html            = $this->render();
		$this->assertStringContainsString( '<h1>Edit profile</h1>', $html );
		$this->assertStringContainsString( 'name="profile_id" value="bookkeeping"', $html );
	}

	public function test_a_typed_key_that_sanitises_to_nothing_is_dropped_and_the_rest_is_saved(): void {
		$this->as_admin();
		$this->post_save(
			array(
				'name'     => 'Tags',
				'pick'     => array( 'total', 'order_number' ),
				'columns'  => array( array( 'key' => 'total' ), array( 'key' => 'order_number' ) ),
				'add_meta' => '<b></b>',
			)
		);

		$this->assertSame( array( 'total', 'order_number' ), Profiles::get( 'tags' )->column_keys() );
	}

	public function test_a_wrong_nonce_and_a_subscriber_get_403(): void {
		$this->as_admin();
		$form = array(
			'name' => 'Nope',
			'pick' => array( 'total' ),
		);
		$this->assertSame( 403, $this->post_save( $form, 'wrong' )[0] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->post_save( $form )[0] );

		$_GET['profile']      = 'bookkeeping';
		$_REQUEST['_wpnonce'] = wp_create_nonce( ProfileActions::DELETE . '_bookkeeping' );
		$this->assertSame( 403, $this->run_handler( array( ProfileActions::class, 'handle_delete' ) )[0] );
		$this->assertFalse( get_option( Profiles::OPTION ) );
	}

	public function test_save_as_new_adds_a_copy_and_delete_removes_it_then_bookkeeping_returns(): void {
		$this->as_admin();
		Profiles::save( Profile::starter() );
		$form = array(
			'profile_id'  => 'bookkeeping',
			'name'        => 'Bookkeeping',
			'pick'        => array( 'total' ),
			'save_as_new' => '1',
		);

		[ $status, $url ] = $this->post_save( $form );
		$this->assertSame( 302, $status );
		$this->assertCount( 2, Profiles::all() );
		$copy = Profiles::all()[1];
		$this->assertSame( 'Bookkeeping (2)', $copy->name() );
		$this->assertStringContainsString( 'profile=' . $copy->id(), $url );

		foreach ( array( $copy->id(), 'bookkeeping' ) as $id ) {
			$_GET['profile']      = $id;
			$_REQUEST['_wpnonce'] = wp_create_nonce( ProfileActions::DELETE . '_' . $id );
			[ $status, $url ]     = $this->run_handler( array( ProfileActions::class, 'handle_delete' ) );
			$this->assertSame( 302, $status );
			$this->assertStringContainsString( 'perfexport_notice=deleted', $url );
		}
		$this->assertNull( Profiles::get( $copy->id() ) );
		$this->assertFalse( get_option( Profiles::OPTION ) );
		$this->assertSame( array( 'bookkeeping' ), array_map( static fn( Profile $p ): string => $p->id(), Profiles::all() ) );
	}

	public function test_the_export_screen_links_to_the_editor_and_shows_the_saved_notice(): void {
		$this->as_admin();
		unset( $_GET['view'] );
		$_GET['perfexport_notice'] = 'saved';
		$html                      = $this->render();
		unset( $_GET['perfexport_notice'] );
		$this->assertStringContainsString( 'Profile saved.', $html );
		$this->assertStringContainsString( 'view=profile&#038;profile=bookkeeping', $html );
		$this->assertStringContainsString( 'view=profile&#038;profile=new', $html );
	}
}
