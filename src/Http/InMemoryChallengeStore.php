<?php
/**
 * In-memory single-use challenge store for deterministic unit tests.
 *
 * @package MahanClinic\Booking\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Http;

/**
 * Implements single-use consume semantics with injected UTC clock support.
 */
final class InMemoryChallengeStore implements ChallengeStoreInterface {

	/**
	 * Stored records keyed by hashed storage key.
	 *
	 * @var array<string, array{record:array<string,mixed>,expires_at:int}>
	 */
	private array $records = [];

	/**
	 * Clock callable returning current UTC Unix timestamp.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Constructor.
	 *
	 * @param callable|null $clock Optional UTC Unix timestamp provider.
	 */
	public function __construct( ?callable $clock = null ) {
		$this->clock = $clock ?? static function (): int {
			return time();
		};
	}

	/**
	 * Stores a challenge record until expiration.
	 *
	 * @param string               $storage_key Hashed storage key.
	 * @param array<string, mixed> $record      Challenge record.
	 * @param int                  $ttl_seconds Time-to-live in seconds.
	 * @return bool
	 */
	public function put( string $storage_key, array $record, int $ttl_seconds ): bool {
		if ( '' === $storage_key || $ttl_seconds < 1 ) {
			return false;
		}

		$now                           = (int) ( $this->clock )();
		$this->records[ $storage_key ] = [
			'record'     => $record,
			'expires_at' => $now + $ttl_seconds,
		];

		return true;
	}

	/**
	 * Retrieves and deletes a challenge record in one operation.
	 *
	 * @param string $storage_key Hashed storage key.
	 * @return array<string, mixed>|null
	 */
	public function consume( string $storage_key ): ?array {
		if ( ! isset( $this->records[ $storage_key ] ) ) {
			return null;
		}

		$entry = $this->records[ $storage_key ];
		unset( $this->records[ $storage_key ] );

		$now = (int) ( $this->clock )();
		if ( $entry['expires_at'] < $now ) {
			return null;
		}

		return $entry['record'];
	}
}
