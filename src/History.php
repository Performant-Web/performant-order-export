<?php
/**
 * The last 10 finished exports.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport;

/**
 * The past exports list (SPEC F6, §7): one option, `perfexport_history`, not autoloaded, holding at most
 * MAX entries, newest first by `finished`. An entry that falls off the list takes its file with it, since
 * no screen could download or delete it any more (Must never 4).
 */
final class History {

	public const OPTION = 'perfexport_history';

	/**
	 * How many exports are kept.
	 */
	public const MAX = 10;

	/**
	 * Add a finished job (SPEC F6). The size is what the download sends, without the stub.
	 *
	 * @param array<string, mixed> $state The job state.
	 */
	public static function record_job( array $state ): void {
		$path  = Files::path_for( (string) $state['file_id'] );
		$bytes = null !== $path && is_file( $path ) ? (int) filesize( $path ) - strlen( Files::STUB ) : 0;
		self::record(
			array(
				'file_id'      => $state['file_id'],
				'profile_id'   => $state['profile']['id'] ?? '',
				'profile_name' => $state['profile']['name'] ?? '',
				'started'      => $state['started'],
				'finished'     => $state['finished'],
				'orders'       => $state['written'],
				'rows'         => $state['rows'],
				'bytes'        => max( 0, $bytes ),
				'user_id'      => $state['user_id'],
			)
		);
	}

	/**
	 * Add a finished export; the oldest beyond MAX is dropped and its file deleted.
	 *
	 * @param array<string, mixed> $entry file_id, profile_id, profile_name, started, finished, orders, rows, bytes, user_id.
	 */
	public static function record( array $entry ): void {
		$entries   = self::all();
		$entries[] = self::clean( $entry );
		usort( $entries, static fn( array $a, array $b ): int => $b['finished'] <=> $a['finished'] );
		foreach ( array_slice( $entries, self::MAX ) as $dropped ) {
			self::delete_file( $dropped['file_id'] );
		}
		self::save( array_slice( $entries, 0, self::MAX ) );
	}

	/**
	 * Every entry, newest first.
	 *
	 * @return array<int, array{file_id: string, profile_id: string, profile_name: string, started: int, finished: int, orders: int, rows: int, bytes: int, user_id: int}>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? array_values( array_map( array( self::class, 'clean' ), array_filter( $stored, 'is_array' ) ) ) : array();
	}

	/**
	 * Delete an entry and its file.
	 *
	 * @param string $file_id The entry's file id.
	 * @return bool False when no entry has that id.
	 */
	public static function delete( string $file_id ): bool {
		$entries = self::all();
		$kept    = array_values( array_filter( $entries, static fn( array $entry ): bool => $entry['file_id'] !== $file_id ) );
		if ( count( $kept ) === count( $entries ) ) {
			return false;
		}
		self::delete_file( $file_id );
		self::save( $kept );
		return true;
	}

	/**
	 * An entry with every field, typed.
	 *
	 * @param array<string, mixed> $entry A stored or new entry.
	 * @return array{file_id: string, profile_id: string, profile_name: string, started: int, finished: int, orders: int, rows: int, bytes: int, user_id: int}
	 */
	private static function clean( array $entry ): array {
		return array(
			'file_id'      => (string) ( $entry['file_id'] ?? '' ),
			'profile_id'   => (string) ( $entry['profile_id'] ?? '' ),
			'profile_name' => (string) ( $entry['profile_name'] ?? '' ),
			'started'      => (int) ( $entry['started'] ?? 0 ),
			'finished'     => (int) ( $entry['finished'] ?? 0 ),
			'orders'       => (int) ( $entry['orders'] ?? 0 ),
			'rows'         => (int) ( $entry['rows'] ?? 0 ),
			'bytes'        => (int) ( $entry['bytes'] ?? 0 ),
			'user_id'      => (int) ( $entry['user_id'] ?? 0 ),
		);
	}

	/**
	 * Delete an export's file, when it is one of ours and still there.
	 *
	 * @param string $file_id The file id.
	 */
	private static function delete_file( string $file_id ): void {
		$path = Files::path_for( $file_id );
		if ( null !== $path && is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Store the list, autoload off.
	 *
	 * @param array<int, array<string, mixed>> $entries The entries.
	 */
	private static function save( array $entries ): void {
		update_option( self::OPTION, $entries, false );
	}
}
