<?php
/**
 * Counter storage interface for internal rate limiting.
 *
 * @package MahanClinic\Booking\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Http;

/**
 * Increments and returns fixed-window request counters keyed by privacy-safe hashed bucket IDs.
 */
interface RateLimitStoreInterface {

	/**
	 * Increments the counter for a hashed bucket key within a fixed window.
	 *
	 * @param string $bucket_key     Hashed rate-limit bucket key.
	 * @param int    $window_seconds Window duration in seconds.
	 * @param int    $now_unix       Current UTC Unix timestamp.
	 * @return array{count:int,reset_at:int} Updated hit count and window reset Unix timestamp.
	 */
	public function increment_window( string $bucket_key, int $window_seconds, int $now_unix ): array;
}
