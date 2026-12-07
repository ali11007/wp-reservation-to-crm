<?php
/**
 * Non-autoloaded WordPress option incident diagnostics store independent of customer/booking tables.
 *
 * @package MahanClinic\Booking\Logging
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Logging;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Stores a bounded ring buffer of redacted diagnostic incident records in a non-autoloaded WordPress option.
 */
final class WpOptionIncidentStore implements IncidentStoreInterface {

	/**
	 * Default non-autoloaded option name for diagnostic incident logs.
	 *
	 * @var string
	 */
	public const OPTION_NAME = 'mc_incident_diagnostics_log';

	/**
	 * Default maximum entries retained in the bounded ring buffer.
	 *
	 * @var int
	 */
	public const DEFAULT_MAX_ENTRIES = 200;

	/**
	 * WordPress option key.
	 *
	 * @var string
	 */
	private string $option_name;

	/**
	 * Maximum retained entries.
	 *
	 * @var int
	 */
	private int $max_entries;

	/**
	 * Optional option reader callable: (string $name, mixed $default): mixed.
	 *
	 * @var callable|null
	 */
	private $option_reader;

	/**
	 * Optional option writer callable: (string $name, mixed $value, bool $autoload): bool.
	 *
	 * @var callable|null
	 */
	private $option_writer;

	/**
	 * Constructor.
	 *
	 * @param string        $option_name   Non-autoloaded option name.
	 * @param int           $max_entries   Maximum retained entries (>= 1).
	 * @param callable|null $option_reader Optional option reader override for tests.
	 * @param callable|null $option_writer Optional option writer override for tests.
	 * @throws InvalidArgumentException When option_name is empty or max_entries < 1.
	 */
	public function __construct(
		string $option_name = self::OPTION_NAME,
		int $max_entries = self::DEFAULT_MAX_ENTRIES,
		?callable $option_reader = null,
		?callable $option_writer = null
	) {
		$trimmed = trim( $option_name );
		if ( '' === $trimmed ) {
			throw new InvalidArgumentException( 'Incident log option name cannot be empty.' );
		}

		if ( $max_entries < 1 ) {
			throw new InvalidArgumentException( 'Max entries must be at least 1.' );
		}

		$this->option_name   = $trimmed;
		$this->max_entries   = $max_entries;
		$this->option_reader = $option_reader;
		$this->option_writer = $option_writer;
	}

	/**
	 * Appends a redacted incident entry into the non-autoloaded bounded option buffer.
	 *
	 * @param IncidentEntry $entry Redacted incident entry.
	 * @return bool
	 */
	public function append( IncidentEntry $entry ): bool {
		$entries                          = $this->load_entries();
		$entries[ $entry->incident_id() ] = $entry;

		if ( count( $entries ) > $this->max_entries ) {
			$entries = array_slice( $entries, -$this->max_entries, null, true );
		}

		return $this->save_entries( $entries );
	}

	/**
	 * Returns non-expired incident entries ordered newest-first up to the requested limit.
	 *
	 * @param int               $limit   Maximum entries to return.
	 * @param DateTimeImmutable $now_utc Reference UTC instant.
	 * @return IncidentEntry[]
	 */
	public function select_recent( int $limit, DateTimeImmutable $now_utc ): array {
		if ( $limit < 1 ) {
			return [];
		}

		$active = array_values(
			array_filter(
				$this->load_entries(),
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
	 * Selects expired incident entries (expires_at_utc <= now_utc) ordered oldest-first up to batch_limit.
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
				$this->load_entries(),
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
	 * Purges up to batch_limit expired incident entries and persists only when changes occur.
	 *
	 * @param DateTimeImmutable $now_utc     Reference UTC instant.
	 * @param int               $batch_limit Maximum entries to purge.
	 * @return int
	 */
	public function purge_expired( DateTimeImmutable $now_utc, int $batch_limit = 100 ): int {
		if ( $batch_limit < 1 ) {
			return 0;
		}

		$entries = $this->load_entries();
		$expired = array_values(
			array_filter(
				$entries,
				static function ( IncidentEntry $entry ) use ( $now_utc ): bool {
					return $entry->is_expired( $now_utc );
				}
			)
		);

		if ( [] === $expired ) {
			return 0;
		}

		usort(
			$expired,
			static function ( IncidentEntry $left, IncidentEntry $right ): int {
				return $left->expires_at_utc() <=> $right->expires_at_utc();
			}
		);

		$targets = array_slice( $expired, 0, $batch_limit );
		$purged  = 0;

		foreach ( $targets as $entry ) {
			if ( isset( $entries[ $entry->incident_id() ] ) ) {
				unset( $entries[ $entry->incident_id() ] );
				++$purged;
			}
		}

		if ( $purged > 0 ) {
			$this->save_entries( $entries );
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

		foreach ( $this->load_entries() as $entry ) {
			if ( ! $entry->is_expired( $now_utc ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Loads and validates persisted incident entries from the non-autoloaded option.
	 *
	 * @return array<string, IncidentEntry>
	 */
	private function load_entries(): array {
		$raw = $this->read_option();
		if ( ! is_array( $raw ) ) {
			return [];
		}

		$entries = [];
		foreach ( $raw as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$entry = IncidentEntry::from_array( $item );
			if ( null !== $entry ) {
				$entries[ $entry->incident_id() ] = $entry;
			}
		}

		return $entries;
	}

	/**
	 * Saves entries as plain arrays with autoload explicitly disabled (false).
	 *
	 * @param array<string, IncidentEntry> $entries Incident entries.
	 * @return bool
	 */
	private function save_entries( array $entries ): bool {
		$payload = [];
		foreach ( $entries as $entry ) {
			$payload[] = $entry->to_array();
		}

		return $this->write_option( $payload );
	}

	/**
	 * Reads the configured option value.
	 *
	 * @return mixed
	 */
	private function read_option() {
		if ( null !== $this->option_reader ) {
			return ( $this->option_reader )( $this->option_name, [] );
		}

		if ( function_exists( 'get_option' ) ) {
			return get_option( $this->option_name, [] );
		}

		return [];
	}

	/**
	 * Writes the configured option value with autoload=false.
	 *
	 * @param array<int, array<string, mixed>> $payload Serialized entries.
	 * @return bool
	 */
	private function write_option( array $payload ): bool {
		if ( null !== $this->option_writer ) {
			return (bool) ( $this->option_writer )( $this->option_name, $payload, false );
		}

		if ( function_exists( 'update_option' ) ) {
			return (bool) update_option( $this->option_name, $payload, false );
		}

		return false;
	}
}
