<?php
/**
 * The Site Health → Info section.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport;

/**
 * Adds the Diagnostics facts to Site Health → Info, so they and the Copy diagnostics block never drift
 * (SPEC F8, CORE C8). In the admin only.
 */
final class SiteHealth {

	public const SECTION = 'performant-order-export';

	/**
	 * Hook core's debug_information filter.
	 */
	public static function register(): void {
		add_filter( 'debug_information', array( self::class, 'add' ) );
	}

	/**
	 * Add our section: every fact as a field, keyed by its label in snake case, numbered on repeats.
	 *
	 * @param mixed $info Site Health's sections.
	 * @return mixed
	 */
	public static function add( $info ) {
		if ( ! is_admin() || ! is_array( $info ) ) {
			return $info;
		}
		$fields = array();
		foreach ( Diagnostics::facts() as $facts ) {
			foreach ( $facts as $fact ) {
				$key  = trim( (string) preg_replace( '/[^a-z0-9]+/', '_', strtolower( $fact[0] ) ), '_' );
				$base = $key;
				for ( $n = 2; isset( $fields[ $key ] ); ++$n ) {
					$key = $base . '_' . $n;
				}
				$fields[ $key ] = array(
					'label' => $fact[0],
					'value' => $fact[1],
				);
			}
		}
		$info[ self::SECTION ] = array(
			'label'  => 'Performant Order Export',
			'fields' => $fields,
		);
		return $info;
	}
}
