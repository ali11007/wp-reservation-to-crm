<?php
/**
 * In-memory rate-limit counter store for deterministic unit testing.
 *
 * @package MahanClinic\Booking\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Http;

/**
 * Tracks fixed-window rate-limit counts in memory using the supplied Unix timestamp.
 */
final class InMemoryRateLimitStore implements RateLimitStoreInterface {

	/**
	 * Bucket state map.
	 *
	 * @var array<string, array{count:int,reset_at:int}>
	 */
	private array $buckets = [];

	/**
	 * Increments the bucket counter, resetting when the current window has expired.
	 *
	 * @param string $bucket_key     Hashed bucket key.
	 * @param int    $window_seconds Window duration in seconds.
	 * @param int    $now_unix       Current UTC Unix timestamp.
	 * @return array{count:int,reset_at:int}
	 */
	public function increment_window( string $bucket_key, int $window_seconds, int $now_unix ): array {
		$current = $this->buckets[ $bucket_key ] ?? null;

		if ( null === $current || $current['reset_at'] <= $now_unix ) {
			$entry                        = [
				'count'    => 1,
				'reset_at' => $now_unix + $window_seconds,
			];
			$this->buckets[ $bucket_key ] = $entry;

			return $entry;
		}

		$current['count']             = $current['count'] + 1;
		$this->buckets[ $bucket_key ] = $current;

		return $current;
	}
}
