<?php
/**
 * Storage contract for redacted diagnostic incident logs, independent of customer/booking tables.
 *
 * @package MahanClinic\Booking\Logging
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Logging;

use DateTimeImmutable;

/**
 * Persists, selects, and purges bounded redacted incident entries without touching booking/customer storage.
 */
interface IncidentStoreInterface {

	/**
	 * Appends a redacted incident entry to diagnostics storage.
	 *
	 * @param IncidentEntry $entry Redacted incident entry.
	 * @return bool True on persistence success.
	 */
	public function append( IncidentEntry $entry ): bool;

	/**
	 * Returns non-expired incident entries ordered newest-first up to the requested limit.
	 *
	 * @param int               $limit   Maximum number of entries to return (>= 1).
	 * @param DateTimeImmutable $now_utc Reference UTC timestamp for 30-day retention filtering.
	 * @return IncidentEntry[]
	 */
	public function select_recent( int $limit, DateTimeImmutable $now_utc ): array;

	/**
	 * Selects expired incident entries (expires_at_utc <= now_utc) in a bounded batch.
	 *
	 * @param DateTimeImmutable $now_utc     Reference UTC timestamp.
	 * @param int               $batch_limit Maximum entries to select (>= 1).
	 * @return IncidentEntry[]
	 */
	public function select_expired( DateTimeImmutable $now_utc, int $batch_limit = 100 ): array;

	/**
	 * Purges up to batch_limit expired incident entries (expires_at_utc <= now_utc).
	 *
	 * @param DateTimeImmutable $now_utc     Reference UTC timestamp.
	 * @param int               $batch_limit Maximum entries to purge (>= 1).
	 * @return int Number of purged entries.
	 */
	public function purge_expired( DateTimeImmutable $now_utc, int $batch_limit = 100 ): int;

	/**
	 * Counts currently active (non-expired) incident entries.
	 *
	 * @param DateTimeImmutable $now_utc Reference UTC timestamp.
	 * @return int
	 */
	public function count_active( DateTimeImmutable $now_utc ): int;
}
