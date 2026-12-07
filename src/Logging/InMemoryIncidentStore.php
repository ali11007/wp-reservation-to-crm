<?php
/**
 * In-memory redacted incident store for deterministic unit testing.
 *
 * @package MahanClinic\Booking\Logging
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Logging;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Bounded in-memory incident log supporting 30-day retention selection and idempotent batch purging.
 */
final class InMemoryIncidentStore implements IncidentStoreInterface {

	/**
	 * Default maximum entries retained in the bounded ring buffer.
	 *
	 * @var int
	 */
	public const DEFAULT_MAX_ENTRIES = 200;

	/**
	 * Stored incident entries keyed by incident_id.
	 *
	 * @var array<string, IncidentEntry>
	 */
	private array $entries = [];

	/**
	 * Maximum retained entries.
	 *
	 * @var int
	 */
	private int $max_entries;

	/**
	 * Constructor.
	 *
	 * @param int $max_entries Maximum number of entries to retain (>= 1).
	 * @throws InvalidArgumentException When max_entries is less than 1.
	 */
	public function __construct( int $max_entries = self::DEFAULT_MAX_ENTRIES ) {
		if ( $max_entries < 1 ) {
			throw new InvalidArgumentException( 'Max entries must be at least 1.' );
		}

		$this->max_entries = $max_entries;
	}

	/**
	 * Appends a redacted incident entry while enforcing bounded storage capacity.
	 *
	 * @param IncidentEntry $entry Redacted incident entry.
	 * @return bool
	 */
	public function append( IncidentEntry $entry ): bool {
		$this->entries[ $entry->incident_id() ] = $entry;

		if ( count( $this->entries ) > $this->max_entries ) {
			$this->entries = array_slice( $this->entries, -$this->max_entries, null, true );
		}

		return true;
	}

	/**
	 * Returns non-expired entries ordered newest-first up to the requested limit.
	 *
	 * @param int               $limit   Maximum number of entries.
	 * @param DateTimeImmutable $now_utc Reference UTC instant.
	 * @return IncidentEntry[]
	 */
	public function select_recent( int $limit, DateTimeImmutable $now_utc ): array {
		if ( $limit < 1 ) {
			return [];
		}

		$active = array_values(
			array_filter(
				$this->entries,
				static function ( IncidentEntry $entry ) use ( $now_utc ): bool {
					return ! $entry->is_expired( $now_utc );
				}
			)
		);

		usort(
			$active,
			static function ( IncidentEntry $left, IncidentEntry $right ): int {
				return $right->occurred_at_utc() <=> $left->occurred_at_utc();
			}
		);

		return array_slice( $active, 0, $limit );
	}

	/**
	 * Selects expired entries (expires_at_utc <= now_utc) ordered oldest-first up to batch_limit.
	 *
	 * @param DateTimeImmutable $now_utc     Reference UTC instant.
	 * @param int               $batch_limit Maximum entries to select.
	 * @return IncidentEntry[]
	 */
	public function select_expired( DateTimeImmutable $now_utc, int $batch_limit = 100 ): array {
		if ( $batch_limit < 1 ) {
			return [];
		}

		$expired = array_values(
			array_filter(
				$this->entries,
				static function ( IncidentEntry $entry ) use ( $now_utc ): bool {
					return $entry->is_expired( $now_utc );
				}
			)
		);

		usort(
			$expired,
			static function ( IncidentEntry $left, IncidentEntry $right ): int {
				return $left->expires_at_utc() <=> $right->expires_at_utc();
			}
		);

		return array_slice( $expired, 0, $batch_limit );
	}

	/**
	 * Purges up to batch_limit expired entries and returns the exact deleted count.
	 *
	 * @param DateTimeImmutable $now_utc     Reference UTC instant.
	 * @param int               $batch_limit Maximum entries to delete.
	 * @return int
	 */
	public function purge_expired( DateTimeImmutable $now_utc, int $batch_limit = 100 ): int {
		$targets = $this->select_expired( $now_utc, $batch_limit );
		$purged  = 0;

		foreach ( $targets as $entry ) {
			if ( isset( $this->entries[ $entry->incident_id() ] ) ) {
				unset( $this->entries[ $entry->incident_id() ] );
				++$purged;
			}
		}

		return $purged;
	}

	/**
	 * Counts non-expired incident entries.
	 *
	 * @param DateTimeImmutable $now_utc Reference UTC instant.
	 * @return int
	 */
	public function count_active( DateTimeImmutable $now_utc ): int {
		$count = 0;

		foreach ( $this->entries as $entry ) {
			if ( ! $entry->is_expired( $now_utc ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Returns all stored entries regardless of expiry (test inspection helper).
	 *
	 * @return IncidentEntry[]
	 */
	public function all_entries(): array {
		return array_values( $this->entries );
	}
}
