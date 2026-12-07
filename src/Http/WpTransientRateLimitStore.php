<?php
/**
 * WordPress transient-backed rate-limit counter store.
 *
 * @package MahanClinic\Booking\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Http;

/**
 * Persists fixed-window rate-limit counters in WordPress transients under hashed bucket keys.
 */
final class WpTransientRateLimitStore implements RateLimitStoreInterface {

	/**
	 * Increments the transient-backed counter for a hashed bucket key.
	 *
	 * @param string $bucket_key     Hashed bucket key.
	 * @param int    $window_seconds Window duration in seconds.
	 * @param int    $now_unix       Current UTC Unix timestamp.
	 * @return array{count:int,reset_at:int}
	 */
	public function increment_window( string $bucket_key, int $window_seconds, int $now_unix ): array {
		if ( ! function_exists( 'get_transient' ) || ! function_exists( 'set_transient' ) ) {
			return [
				'count'    => 1,
				'reset_at' => $now_unix + $window_seconds,
			];
		}

		$existing = get_transient( $bucket_key );
		if (
			! is_array( $existing )
			|| ! isset( $existing['count'], $existing['reset_at'] )
			|| ! is_int( $existing['count'] )
			|| ! is_int( $existing['reset_at'] )
			|| $existing['reset_at'] <= $now_unix
		) {
			$entry = [
				'count'    => 1,
				'reset_at' => $now_unix + $window_seconds,
			];
			set_transient( $bucket_key, $entry, $window_seconds );

			return $entry;
		}

		$ttl   = max( 1, $existing['reset_at'] - $now_unix );
		$entry = [
			'count'    => $existing['count'] + 1,
			'reset_at' => $existing['reset_at'],
		];
		set_transient( $bucket_key, $entry, $ttl );

		return $entry;
	}
}
