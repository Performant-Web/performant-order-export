<?php
/**
 * The Site Health → Info section.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests;

use Performant\OrderExport\Diagnostics;
use Performant\OrderExport\SiteHealth;
use WP_UnitTestCase;

/**
 * Covers SiteHealth (SPEC F8, CORE C8).
 */
class SiteHealthTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
	}

	public function tear_down() {
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_the_admin_gets_one_field_per_fact_with_unique_keys(): void {
		set_current_screen( 'site-health' );
		SiteHealth::register();

		$info = apply_filters( 'debug_information', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter.

		$this->assertArrayHasKey( SiteHealth::SECTION, $info );
		$section = $info[ SiteHealth::SECTION ];
		$this->assertSame( 'Performant Order Export', $section['label'] );
		$facts = array_merge( ...array_values( Diagnostics::facts() ) );
		$this->assertCount( count( $facts ), $section['fields'] );
		$this->assertSame( array_column( $facts, 0 ), array_column( $section['fields'], 'label' ) );
		$this->assertSame( array_column( $facts, 1 ), array_column( $section['fields'], 'value' ) );
		$this->assertArrayHasKey( 'hpos', $section['fields'] );
		foreach ( $section['fields'] as $key => $field ) {
			$this->assertMatchesRegularExpression( '/^[a-z0-9_]+$/', (string) $key );
			$this->assertArrayNotHasKey( 'private', $field );
		}
	}

	public function test_nothing_is_added_outside_the_admin(): void {
		$this->assertSame( array(), SiteHealth::add( array() ) );
	}
}
