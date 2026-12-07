<?php
/**
 * Storage abstraction for single-use CAPTCHA challenge records.
 *
 * @package MahanClinic\Booking\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Http;

/**
 * Stores short-lived hashed challenge bindings and consumes each record at most once.
 */
interface ChallengeStoreInterface {

	/**
	 * Persists a challenge record under a hashed storage key for a bounded TTL.
	 *
	 * @param string               $storage_key Hashed storage key.
	 * @param array<string, mixed> $record      Challenge metadata (no raw tokens/secrets).
	 * @param int                  $ttl_seconds Time-to-live in seconds.
	 * @return bool True on success.
	 */
	public function put( string $storage_key, array $record, int $ttl_seconds ): bool;

	/**
	 * Atomically retrieves and removes a challenge record so it can be consumed at most once.
	 *
	 * @param string $storage_key Hashed storage key.
	 * @return array<string, mixed>|null Stored record, or null when missing/already consumed/expired.
	 */
	public function consume( string $storage_key ): ?array;
}
