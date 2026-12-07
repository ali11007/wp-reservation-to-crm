<?php
/**
 * WordPress transient-backed single-use challenge store.
 *
 * @package MahanClinic\Booking\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Http;

/**
 * Stores short-lived challenge bindings in WordPress transients and requires delete_transient() success on consume.
 */
final class WpTransientChallengeStore implements ChallengeStoreInterface {

	/**
	 * Stores a challenge record via WordPress set_transient().
	 *
	 * @param string               $storage_key Hashed storage key.
	 * @param array<string, mixed> $record      Challenge record.
	 * @param int                  $ttl_seconds Time-to-live in seconds.
	 * @return bool
	 */
	public function put( string $storage_key, array $record, int $ttl_seconds ): bool {
		if ( '' === $storage_key || $ttl_seconds < 1 || ! function_exists( 'set_transient' ) ) {
			return false;
		}

		return (bool) set_transient( $storage_key, $record, $ttl_seconds );
	}

	/**
	 * Reads and consumes a transient record only if delete_transient() succeeds (blocking concurrent replays).
	 *
	 * @param string $storage_key Hashed storage key.
	 * @return array<string, mixed>|null
	 */
	public function consume( string $storage_key ): ?array {
		if ( '' === $storage_key || ! function_exists( 'get_transient' ) || ! function_exists( 'delete_transient' ) ) {
			return null;
		}

		$record = get_transient( $storage_key );
		if ( ! is_array( $record ) ) {
			return null;
		}

		if ( ! delete_transient( $storage_key ) ) {
			return null;
		}

		return $record;
	}
}
