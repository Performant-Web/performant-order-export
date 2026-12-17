<?php
/**
 * The saved export profiles.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport;

use WP_Error;

/**
 * Stores profiles in one option, `perfexport_profiles`, never autoloaded (SPEC F4, §7). Saved profiles
 * are free and unlimited (Decision 2). There is always one to export with: while nothing is saved,
 * or after the last is deleted, the list is the starter "Bookkeeping" (F1 "pick a profile").
 *
 * No capability check here: the screen, REST and CLI callers check manage_woocommerce.
 */
final class Profiles {

	public const OPTION = 'perfexport_profiles';

	/**
	 * Every profile, in saved order.
	 *
	 * @return list<Profile>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION );
		if ( ! is_array( $stored ) || array() === $stored ) {
			return array( Profile::starter() );
		}
		$profiles = array();
		foreach ( $stored as $data ) {
			if ( is_array( $data ) ) {
				$profiles[] = Profile::from_array( $data );
			}
		}
		return $profiles ? $profiles : array( Profile::starter() );
	}

	/**
	 * One profile by id.
	 *
	 * @param string $id The profile's id.
	 */
	public static function get( string $id ): ?Profile {
		foreach ( self::all() as $profile ) {
			if ( $profile->id() === $id ) {
				return $profile;
			}
		}
		return null;
	}

	/**
	 * Add a profile, or replace the one with its id. A new profile gets a unique slug of its name; a name
	 * another profile has gets " (2)", " (3)"… The id stays the same when a profile is renamed.
	 *
	 * @param Profile $profile The profile, cleaned by Profile::from_array().
	 * @return Profile|WP_Error The profile as saved, or `perfexport_profile_name` when the name is blank.
	 */
	public static function save( Profile $profile ) {
		if ( '' === $profile->name() ) {
			return new WP_Error( 'perfexport_profile_name', __( 'Give the profile a name.', 'performant-order-export-for-woocommerce' ) );
		}

		$profiles = self::all();
		$others   = array_values( array_filter( $profiles, static fn( Profile $p ): bool => $p->id() !== $profile->id() ) );
		$profile  = $profile->with_name( self::unique_name( $profile->name(), $others ) );
		$is_new   = count( $others ) === count( $profiles );
		if ( $is_new ) {
			$profile    = $profile->with_id( self::unique_id( $profile->name(), $others ) );
			$profiles[] = $profile;
		} else {
			$profiles = array_map( static fn( Profile $p ): Profile => $p->id() === $profile->id() ? $profile : $p, $profiles );
		}

		self::store( $profiles );
		return $profile;
	}

	/**
	 * Delete a profile. Deleting the last one brings the starter back.
	 *
	 * @param string $id The profile's id.
	 * @return bool Whether a profile had that id.
	 */
	public static function delete( string $id ): bool {
		$profiles = self::all();
		$kept     = array_values( array_filter( $profiles, static fn( Profile $p ): bool => $p->id() !== $id ) );
		if ( count( $kept ) === count( $profiles ) ) {
			return false;
		}
		if ( array() === $kept ) {
			delete_option( self::OPTION );
			return true;
		}
		self::store( $kept );
		return true;
	}

	/**
	 * Write the list, not autoloaded: it is read only on our screens and during an export.
	 *
	 * @param Profile[] $profiles The profiles in order.
	 */
	private static function store( array $profiles ): void {
		update_option( self::OPTION, array_map( static fn( Profile $p ): array => $p->to_array(), $profiles ), false );
	}

	/**
	 * The name, or the name with " (n)" when another profile already has it.
	 *
	 * @param string    $name   The wanted name.
	 * @param Profile[] $others The other profiles.
	 */
	private static function unique_name( string $name, array $others ): string {
		$taken = array_map( static fn( Profile $p ): string => mb_strtolower( $p->name() ), $others );
		$base  = mb_substr( $name, 0, Profile::NAME_MAX - 6 );
		$try   = $name;
		$n     = 1;
		while ( in_array( mb_strtolower( $try ), $taken, true ) ) {
			$try = sprintf( '%s (%d)', $base, ++$n );
		}
		return $try;
	}

	/**
	 * A slug of the name no other profile uses.
	 *
	 * @param string    $name   The profile's name.
	 * @param Profile[] $others The other profiles.
	 */
	private static function unique_id( string $name, array $others ): string {
		$taken = array_map( static fn( Profile $p ): string => $p->id(), $others );
		$base  = sanitize_title( $name );
		$base  = '' === $base ? 'profile' : $base;
		$try   = $base;
		$n     = 1;
		while ( in_array( $try, $taken, true ) ) {
			$try = $base . '-' . ( ++$n );
		}
		return $try;
	}
}
