<?php
/**
 * The profile store.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests;

use Performant\OrderExport\Columns;
use Performant\OrderExport\Profile;
use Performant\OrderExport\Profiles;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers Profile and Profiles (SPEC F4, §7; Decisions 2 and 3).
 */
class ProfilesTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		delete_option( Profiles::OPTION );
	}

	/**
	 * A profile as the editor would submit it.
	 *
	 * @param string               $name  The name.
	 * @param array<string, mixed> $extra Other fields.
	 */
	private function profile( string $name, array $extra = array() ): Profile {
		return Profile::from_array(
			$extra + array(
				'name'    => $name,
				'columns' => array(
					array(
						'key'   => 'order_number',
						'label' => 'Invoice',
					),
					array( 'key' => 'total' ),
				),
			)
		);
	}

	public function test_with_no_option_the_only_profile_is_the_bookkeeping_starter() {
		$all = Profiles::all();

		$this->assertCount( 1, $all );
		$this->assertSame( 'bookkeeping', $all[0]->id() );
		$this->assertSame( 'Bookkeeping', $all[0]->name() );
		$this->assertSame(
			array( 'order_number', 'date_paid', 'status', 'currency', 'subtotal', 'discount_total', 'shipping_total', 'total_tax', 'total', 'total_refunded', 'payment_method' ),
			$all[0]->column_keys()
		);
		foreach ( $all[0]->column_keys() as $key ) {
			$this->assertFalse( Columns::get( $key )->is_personal(), $key . ' is personal' );
		}
		$this->assertSame( 'order', $all[0]->layout()['per'] );
		$this->assertSame( 'columns', $all[0]->layout()['refunds'] );
	}

	public function test_a_profile_is_saved_reloaded_and_deleted() {
		$saved = Profiles::save( $this->profile( 'Monthly VAT', array( 'layout' => array( 'per' => 'item' ) ) ) );

		$this->assertInstanceOf( Profile::class, $saved );
		$this->assertSame( 'monthly-vat', $saved->id() );
		$this->assertSame( array( 'bookkeeping', 'monthly-vat' ), array_map( static fn( Profile $p ) => $p->id(), Profiles::all() ) );

		$reloaded = Profiles::get( 'monthly-vat' );
		$this->assertSame( $saved->to_array(), $reloaded->to_array() );
		$this->assertSame( 'Invoice', $reloaded->columns()[0]['label'] );
		$this->assertSame( '', $reloaded->columns()[1]['label'] );
		$this->assertSame( 'item', $reloaded->layout()['per'] );

		$this->assertTrue( Profiles::delete( 'monthly-vat' ) );
		$this->assertNull( Profiles::get( 'monthly-vat' ) );
		$this->assertFalse( Profiles::delete( 'monthly-vat' ) );
	}

	public function test_coupon_and_shipping_filters_are_saved_normalised() {
		$saved   = Profiles::save(
			Profile::from_array(
				array(
					'name'    => 'Promo',
					'columns' => array( 'order_number' ),
					'filters' => array(
						'coupons'          => ' Spring, VIP ,spring,',
						'shipping_methods' => array( 'Flat_Rate', 'flat_rate', 'gone_method' ),
					),
				)
			)
		);
		$filters = Profiles::get( $saved->id() )->filters();
		$this->assertSame( array( 'spring', 'vip' ), $filters['coupons'] );
		$this->assertSame( array( 'flat_rate', 'gone_method' ), $filters['shipping_methods'] );

		$empty = Profile::from_array(
			array(
				'name'    => 'Empty',
				'columns' => array( 'order_number' ),
				'filters' => array(
					'coupons'          => ' , ',
					'shipping_methods' => array(),
				),
			)
		);
		$this->assertArrayNotHasKey( 'coupons', $empty->filters() );
		$this->assertArrayNotHasKey( 'shipping_methods', $empty->filters() );
	}

	public function test_the_starter_can_be_renamed_and_keeps_its_id() {
		$renamed = Profiles::save( Profiles::get( 'bookkeeping' )->with_name( 'Accounts' ) );

		$this->assertSame( 'bookkeeping', $renamed->id() );
		$this->assertCount( 1, Profiles::all() );
		$this->assertSame( 'Accounts', Profiles::get( 'bookkeeping' )->name() );
	}

	public function test_deleting_the_last_profile_brings_the_starter_back() {
		Profiles::save( $this->profile( 'Mine' ) );
		Profiles::delete( 'bookkeeping' );
		$this->assertSame( array( 'mine' ), array_map( static fn( Profile $p ) => $p->id(), Profiles::all() ) );

		$this->assertTrue( Profiles::delete( 'mine' ) );

		$all = Profiles::all();
		$this->assertCount( 1, $all );
		$this->assertSame( 'bookkeeping', $all[0]->id() );
		$this->assertSame( 11, count( $all[0]->columns() ) );
	}

	public function test_an_unknown_column_key_is_dropped() {
		$profile = Profile::from_array(
			array(
				'name'    => 'Gone',
				'columns' => array( array( 'key' => 'from_a_removed_filter' ), array( 'key' => 'total' ), array( 'key' => '' ) ),
			)
		);

		$this->assertSame( array( 'total' ), $profile->column_keys() );
	}

	public function test_unknown_layout_and_file_values_fall_back_to_the_defaults() {
		$profile = Profile::from_array(
			array(
				'name'    => 'Odd',
				'layout'  => array(
					'per'     => 'customer',
					'decimal' => ',',
				),
				'file'    => array(
					'delimiter' => '|',
					'eol'       => "\r",
					'bom'       => false,
				),
				'filters' => array(
					'statuses'  => array( 'wc-completed' ),
					'order_ids' => array( 1, 2 ),
					'nonsense'  => 'x',
				),
			)
		);

		$this->assertSame( 'order', $profile->layout()['per'] );
		$this->assertSame( ',', $profile->layout()['decimal'] );
		$this->assertSame(
			array(
				'delimiter' => ',',
				'bom'       => false,
				'eol'       => "\r\n",
			),
			$profile->file()
		);
		$this->assertSame( array( 'statuses' => array( 'wc-completed' ) ), $profile->filters() );
	}

	public function test_a_blank_name_is_refused() {
		$result = Profiles::save( $this->profile( '   ' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfexport_profile_name', $result->get_error_code() );
		$this->assertFalse( get_option( Profiles::OPTION ) );
	}

	public function test_a_duplicate_name_gets_a_number() {
		$first  = Profiles::save( $this->profile( 'Monthly' ) );
		$second = Profiles::save( $this->profile( 'Monthly' ) );
		$third  = Profiles::save( $this->profile( 'monthly' ) );

		$this->assertSame( 'Monthly', $first->name() );
		$this->assertSame( 'Monthly (2)', $second->name() );
		$this->assertSame( 'monthly (3)', $third->name() );
		$this->assertSame( array( 'monthly', 'monthly-2', 'monthly-3' ), array( $first->id(), $second->id(), $third->id() ) );

		$resaved = Profiles::save( $first );
		$this->assertSame( 'Monthly', $resaved->name(), 'saving a profile again does not number its own name' );
	}

	public function test_the_option_is_not_autoloaded() {
		Profiles::save( $this->profile( 'Mine' ) );
		Profiles::save( Profiles::get( 'mine' )->with_name( 'Mine again' ) );
		wp_cache_delete( 'alloptions', 'options' );

		$this->assertIsArray( get_option( Profiles::OPTION ) );
		$this->assertArrayNotHasKey( Profiles::OPTION, wp_load_alloptions() );
	}

	public function test_the_file_format_defaults_to_csv_and_xlsx_round_trips() {
		$this->assertSame( 'csv', $this->profile( 'Old' )->format() );
		$this->assertSame( 'csv', $this->profile( 'Pdf', array( 'file' => array( 'format' => 'pdf' ) ) )->format() );
		$this->assertSame( 'csv', Profile::starter()->format() );

		$saved    = Profiles::save( $this->profile( 'Sheet', array( 'file' => array( 'format' => 'xlsx' ) ) ) );
		$reloaded = Profiles::get( $saved->id() );
		$this->assertSame( 'xlsx', $reloaded->format() );
		$this->assertSame( 'xlsx', $reloaded->to_array()['file']['format'] );
		$this->assertArrayNotHasKey( 'format', $reloaded->file() );
	}
}
