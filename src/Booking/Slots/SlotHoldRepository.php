<?php
/**
 * Custom-table repository for mc_slot_holds supporting ordered hold locking and exact deletion without context locks (HOLD / IMP-019).
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

use DateTimeImmutable;
use InvalidArgumentException;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\UtcSessionGuard;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Uuid;

/**
 * Encapsulates mc_slot_holds ordered locking and exact deletion queries under verified UTC sessions.
 */
final class SlotHoldRepository {

	/**
	 * Allowlisted columns of mc_slot_holds.
	 *
	 * @var string
	 */
	public const SELECT_COLUMNS = '`slot_id`, `context_hash`, `hold_token_hash`, `issued_at`, `expires_at`';

	/**
	 * Queryable database connection.
	 *
	 * @var QueryableDatabaseConnectionInterface
	 */
	private QueryableDatabaseConnectionInterface $connection;

	/**
	 * Non-secret configuration resolving prefixed table names.
	 *
	 * @var NonSecretConfig
	 */
	private NonSecretConfig $config;

	/**
	 * UTC session guard.
	 *
	 * @var UtcSessionGuard
	 */
	private UtcSessionGuard $utc_guard;

	/**
	 * Constructor.
	 *
	 * @param QueryableDatabaseConnectionInterface $connection Active queryable connection.
	 * @param NonSecretConfig|null                 $config     Optional NonSecretConfig override.
	 * @param UtcSessionGuard|null                 $utc_guard  Optional UtcSessionGuard override.
	 */
	public function __construct(
		QueryableDatabaseConnectionInterface $connection,
		?NonSecretConfig $config = null,
		?UtcSessionGuard $utc_guard = null
	) {
		$this->connection = $connection;
		$this->config     = $config ?? new NonSecretConfig();
		$this->utc_guard  = $utc_guard ?? new UtcSessionGuard();
	}

	/**
	 * Deduplicates, sorts ascending by binary slot_id, and locks mc_slot_holds rows FOR UPDATE without touching mc_hold_contexts.
	 *
	 * @param string[] $slot_ids_binary 16-byte binary slot UUIDs.
	 * @return array<string, SlotHoldRecord> Locked holds keyed by 16-byte binary slot_id in ascending order.
	 * @throws SlotStateException When any slot ID is invalid.
	 */
	public function lock_holds_by_slot_ids( array $slot_ids_binary ): array {
		if ( [] === $slot_ids_binary ) {
			return [];
		}

		try {
			$sorted_ids = Uuid::sort_binary( $slot_ids_binary );
		} catch ( InvalidArgumentException $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
			throw new SlotStateException( $exception->getMessage(), 0, $exception );
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$placeholders = implode( ', ', array_fill( 0, count( $sorted_ids ), '?' ) );
		$table        = $this->config->table_name( 'mc_slot_holds' );
		$cols         = self::SELECT_COLUMNS;

		$rows = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `slot_id` IN ({$placeholders}) ORDER BY `slot_id` ASC FOR UPDATE",
			$sorted_ids
		);

		$holds = [];
		foreach ( $rows as $row ) {
			$record                             = SlotHoldRecord::from_row( $row );
			$holds[ $record->slot_id_binary() ] = $record;
		}

		return $holds;
	}

	/**
	 * Deletes one locked hold row by exact slot_id, context_hash, and hold_token_hash match without locking mc_hold_contexts.
	 *
	 * @param SlotHoldRecord $locked_hold Locked hold record returned under FOR UPDATE slot/hold locks.
	 * @return bool True when exactly one matching hold row was deleted.
	 */
	public function delete_exact_locked_hold( SlotHoldRecord $locked_hold ): bool {
		$this->utc_guard->verify_utc_session( $this->connection );

		$table    = $this->config->table_name( 'mc_slot_holds' );
		$affected = $this->connection->execute(
			"DELETE FROM `{$table}` WHERE `slot_id` = ? AND `context_hash` = ? AND `hold_token_hash` = ?",
			[
				$locked_hold->slot_id_binary(),
				$locked_hold->context_hash(),
				$locked_hold->hold_token_hash(),
			]
		);

		return 1 === $affected;
	}

	/**
	 * Returns a binary-slot-ID lookup set of unexpired active holds without exposing context hashes or tokens.
	 *
	 * @param string[]               $slot_ids_binary  Candidate 16-byte binary slot UUIDs.
	 * @param DateTimeImmutable|null $captured_utc_now Optional captured UTC instant (defaults to SQL UTC_TIMESTAMP(6)).
	 * @return array<string, bool> Map keyed by 16-byte binary slot_id => true for active holds.
	 * @throws SlotStateException When any candidate slot ID is invalid.
	 */
	public function find_active_held_slot_id_set( array $slot_ids_binary, ?DateTimeImmutable $captured_utc_now = null ): array {
		if ( [] === $slot_ids_binary ) {
			return [];
		}

		try {
			$sorted_ids = Uuid::sort_binary( $slot_ids_binary );
		} catch ( InvalidArgumentException $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
			throw new SlotStateException( $exception->getMessage(), 0, $exception );
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$placeholders = implode( ', ', array_fill( 0, count( $sorted_ids ), '?' ) );
		$table        = $this->config->table_name( 'mc_slot_holds' );

		if ( null === $captured_utc_now ) {
			$rows = $this->connection->get_rows(
				"SELECT `slot_id` FROM `{$table}` WHERE `slot_id` IN ({$placeholders}) AND `expires_at` > UTC_TIMESTAMP(6)",
				$sorted_ids
			);
		} else {
			$rows = $this->connection->get_rows(
				"SELECT `slot_id` FROM `{$table}` WHERE `slot_id` IN ({$placeholders}) AND `expires_at` > ?",
				array_merge( $sorted_ids, [ InstantCodec::format_db_utc( $captured_utc_now ) ] )
			);
		}

		$held = [];
		foreach ( $rows as $row ) {
			if ( isset( $row['slot_id'] ) && is_string( $row['slot_id'] ) ) {
				$held[ $row['slot_id'] ] = true;
			}
		}

		return $held;
	}

	/**
	 * Returns hold expiry UTC instants keyed by binary slot_id without exposing context hashes or hold tokens.
	 *
	 * @param string[] $slot_ids_binary Candidate 16-byte binary slot UUIDs.
	 * @return array<string, DateTimeImmutable> Map keyed by 16-byte binary slot_id => UTC expires_at.
	 * @throws SlotStateException When any candidate slot ID is invalid.
	 */
	public function find_hold_expiries_by_slot_ids( array $slot_ids_binary ): array {
		if ( [] === $slot_ids_binary ) {
			return [];
		}

		try {
			$sorted_ids = Uuid::sort_binary( $slot_ids_binary );
		} catch ( InvalidArgumentException $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
			throw new SlotStateException( $exception->getMessage(), 0, $exception );
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$placeholders = implode( ', ', array_fill( 0, count( $sorted_ids ), '?' ) );
		$table        = $this->config->table_name( 'mc_slot_holds' );

		$rows = $this->connection->get_rows(
			"SELECT `slot_id`, `expires_at` FROM `{$table}` WHERE `slot_id` IN ({$placeholders}) ORDER BY `slot_id` ASC",
			$sorted_ids
		);

		$expiries = [];
		foreach ( $rows as $row ) {
			if ( isset( $row['slot_id'], $row['expires_at'] ) && is_string( $row['slot_id'] ) && is_string( $row['expires_at'] ) ) {
				$expiries[ $row['slot_id'] ] = InstantCodec::parse_db_utc( $row['expires_at'] );
			}
		}

		return $expiries;
	}

	/**
	 * Loads one mc_slot_holds row by binary slot_id without changing lock state.
	 *
	 * @param string $slot_id_binary 16-byte binary slot UUID.
	 * @return SlotHoldRecord|null
	 * @throws SlotStateException When slot_id_binary is invalid.
	 */
	public function find_by_slot_id( string $slot_id_binary ): ?SlotHoldRecord {
		if ( ! Uuid::is_valid_binary( $slot_id_binary ) ) {
			throw new SlotStateException( 'Hold slot_id must be a 16-byte binary UUID.' );
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->config->table_name( 'mc_slot_holds' );
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `slot_id` = ?",
			[ $slot_id_binary ]
		);

		return [] === $rows ? null : SlotHoldRecord::from_row( $rows[0] );
	}

	/**
	 * Inserts one new mc_slot_holds lease using the captured DB UTC clock and 10-minute lease interval.
	 *
	 * @param string            $slot_id_binary    16-byte binary slot UUID.
	 * @param string            $context_hash      32-byte binary context_hash.
	 * @param string            $hold_token_hash   32-byte binary SHA-256 hold token hash.
	 * @param DateTimeImmutable $issued_at_db_utc  Database UTC_TIMESTAMP(6) instant.
	 * @param int               $ttl_minutes       Lease duration in minutes (default 10).
	 * @return SlotHoldRecord
	 * @throws SlotStateException When inputs are invalid or insert fails to affect one row.
	 */
	public function insert_hold(
		string $slot_id_binary,
		string $context_hash,
		string $hold_token_hash,
		DateTimeImmutable $issued_at_db_utc,
		int $ttl_minutes = NonSecretConfig::HOLD_DURATION_MINUTES
	): SlotHoldRecord {
		if ( ! Uuid::is_valid_binary( $slot_id_binary ) ) {
			throw new SlotStateException( 'Hold slot_id must be a 16-byte binary UUID.' );
		}

		if ( Crypto::DIGEST_BINARY_LENGTH !== strlen( $context_hash ) || Crypto::DIGEST_BINARY_LENGTH !== strlen( $hold_token_hash ) ) {
			throw new SlotStateException( 'Hold context_hash and hold_token_hash must be 32-byte binary hashes.' );
		}

		if ( $ttl_minutes < 1 ) {
			throw new SlotStateException( 'Hold TTL must be at least 1 minute.' );
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$now_str  = InstantCodec::format_db_utc( $issued_at_db_utc );
		$table    = $this->config->table_name( 'mc_slot_holds' );
		$affected = $this->connection->execute(
			"INSERT INTO `{$table}` (`slot_id`, `context_hash`, `hold_token_hash`, `issued_at`, `expires_at`) VALUES (?, ?, ?, ?, DATE_ADD(?, INTERVAL ? MINUTE))",
			[
				$slot_id_binary,
				$context_hash,
				$hold_token_hash,
				$now_str,
				$now_str,
				$ttl_minutes,
			]
		);

		if ( 1 !== $affected ) {
			throw new SlotStateException( 'Expected exactly one inserted mc_slot_holds row.' );
		}

		$loaded = $this->find_by_slot_id( $slot_id_binary );
		if ( null === $loaded ) {
			throw new SlotStateException( 'Newly inserted mc_slot_holds row could not be loaded.' );
		}

		return $loaded;
	}

	/**
	 * Atomically moves one valid unexpired hold row to a different locked slot in a single UPDATE statement.
	 *
	 * Never deletes/re-inserts or creates a temporary second hold row (HOLD step 5).
	 *
	 * @param SlotHoldRecord    $locked_old_hold     Locked valid old hold record.
	 * @param string            $new_slot_id_binary  Target 16-byte binary slot UUID.
	 * @param string            $new_hold_token_hash Newly generated 32-byte binary SHA-256 token hash.
	 * @param DateTimeImmutable $issued_at_db_utc    Database UTC_TIMESTAMP(6) instant.
	 * @param int               $ttl_minutes         Lease duration in minutes (default 10).
	 * @return SlotHoldRecord|null Reloaded updated record, or null when exact unexpired match failed.
	 * @throws SlotStateException When inputs are invalid.
	 */
	public function replace_locked_hold(
		SlotHoldRecord $locked_old_hold,
		string $new_slot_id_binary,
		string $new_hold_token_hash,
		DateTimeImmutable $issued_at_db_utc,
		int $ttl_minutes = NonSecretConfig::HOLD_DURATION_MINUTES
	): ?SlotHoldRecord {
		if ( ! Uuid::is_valid_binary( $new_slot_id_binary ) ) {
			throw new SlotStateException( 'Target replacement slot_id must be a 16-byte binary UUID.' );
		}

		if ( Crypto::DIGEST_BINARY_LENGTH !== strlen( $new_hold_token_hash ) ) {
			throw new SlotStateException( 'Replacement hold_token_hash must be a 32-byte binary hash.' );
		}

		if ( $ttl_minutes < 1 ) {
			throw new SlotStateException( 'Hold TTL must be at least 1 minute.' );
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$now_str  = InstantCodec::format_db_utc( $issued_at_db_utc );
		$table    = $this->config->table_name( 'mc_slot_holds' );
		$affected = $this->connection->execute(
			"UPDATE `{$table}` SET `slot_id` = ?, `hold_token_hash` = ?, `issued_at` = ?, `expires_at` = DATE_ADD(?, INTERVAL ? MINUTE) WHERE `slot_id` = ? AND `context_hash` = ? AND `hold_token_hash` = ? AND `expires_at` > ?",
			[
				$new_slot_id_binary,
				$new_hold_token_hash,
				$now_str,
				$now_str,
				$ttl_minutes,
				$locked_old_hold->slot_id_binary(),
				$locked_old_hold->context_hash(),
				$locked_old_hold->hold_token_hash(),
				$now_str,
			]
		);

		if ( 1 !== $affected ) {
			return null;
		}

		$loaded = $this->find_by_slot_id( $new_slot_id_binary );
		if ( null === $loaded ) {
			throw new SlotStateException( 'Replaced mc_slot_holds row could not be loaded.' );
		}

		return $loaded;
	}

	/**
	 * Deletes an expired hold row under its locked slot without locking or updating its owning context row.
	 *
	 * @param SlotHoldRecord    $locked_hold Locked expired hold record.
	 * @param DateTimeImmutable $utc_now     Captured DB UTC_TIMESTAMP(6) instant.
	 * @return bool True when exactly one expired row was deleted.
	 */
	public function delete_expired_hold_under_slot_lock( SlotHoldRecord $locked_hold, DateTimeImmutable $utc_now ): bool {
		$this->utc_guard->verify_utc_session( $this->connection );

		$now_str  = InstantCodec::format_db_utc( $utc_now );
		$table    = $this->config->table_name( 'mc_slot_holds' );
		$affected = $this->connection->execute(
			"DELETE FROM `{$table}` WHERE `slot_id` = ? AND `context_hash` = ? AND `expires_at` <= ?",
			[
				$locked_hold->slot_id_binary(),
				$locked_hold->context_hash(),
				$now_str,
			]
		);

		return 1 === $affected;
	}

	/**
	 * Deletes a hold row only when slot_id, context_hash, and hold_token_hash all match (HOLD exact release).
	 *
	 * Ensures stale release tokens affect zero rows and cannot remove a newer replacement or another context's hold.
	 *
	 * @param string $slot_id_binary  16-byte binary slot UUID.
	 * @param string $context_hash    32-byte binary context_hash.
	 * @param string $hold_token_hash 32-byte binary SHA-256 hold token hash.
	 * @return int Number of deleted rows (0 or 1).
	 * @throws SlotStateException When binary inputs have invalid lengths.
	 */
	public function delete_by_slot_context_and_token_hash(
		string $slot_id_binary,
		string $context_hash,
		string $hold_token_hash
	): int {
		if ( ! Uuid::is_valid_binary( $slot_id_binary ) ) {
			throw new SlotStateException( 'Hold slot_id must be a 16-byte binary UUID.' );
		}

		if ( Crypto::DIGEST_BINARY_LENGTH !== strlen( $context_hash ) || Crypto::DIGEST_BINARY_LENGTH !== strlen( $hold_token_hash ) ) {
			throw new SlotStateException( 'Hold context_hash and hold_token_hash must be 32-byte binary hashes.' );
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->config->table_name( 'mc_slot_holds' );

		return $this->connection->execute(
			"DELETE FROM `{$table}` WHERE `slot_id` = ? AND `context_hash` = ? AND `hold_token_hash` = ?",
			[
				$slot_id_binary,
				$context_hash,
				$hold_token_hash,
			]
		);
	}

	/**
	 * Selects up to batch_limit binary slot_ids of expired holds using the expiry index (IMP-025).
	 *
	 * @param int                    $batch_limit      Bounded batch size (>= 1).
	 * @param DateTimeImmutable|null $captured_utc_now Optional UTC instant override (defaults to SQL UTC_TIMESTAMP(6)).
	 * @return string[] List of 16-byte binary slot_id values.
	 * @throws SlotStateException When batch_limit < 1.
	 */
	public function find_expired_hold_slot_ids( int $batch_limit = 100, ?DateTimeImmutable $captured_utc_now = null ): array {
		if ( $batch_limit < 1 ) {
			throw new SlotStateException( 'Hold cleanup batch limit must be at least 1.' );
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->config->table_name( 'mc_slot_holds' );

		if ( null === $captured_utc_now ) {
			$rows = $this->connection->get_rows(
				"SELECT `slot_id` FROM `{$table}` WHERE `expires_at` <= UTC_TIMESTAMP(6) ORDER BY `expires_at` ASC, `slot_id` ASC LIMIT ?",
				[ $batch_limit ]
			);
		} else {
			$rows = $this->connection->get_rows(
				"SELECT `slot_id` FROM `{$table}` WHERE `expires_at` <= ? ORDER BY `expires_at` ASC, `slot_id` ASC LIMIT ?",
				[ InstantCodec::format_db_utc( $captured_utc_now ), $batch_limit ]
			);
		}

		$slot_ids = [];
		foreach ( $rows as $row ) {
			if ( isset( $row['slot_id'] ) && is_string( $row['slot_id'] ) && Uuid::is_valid_binary( $row['slot_id'] ) ) {
				$slot_ids[] = $row['slot_id'];
			}
		}

		return $slot_ids;
	}

	/**
	 * Returns context_hash lookup set for candidate contexts that currently have a hold row (IMP-025).
	 *
	 * Preserves HoldContext -> SlotHold lock ordering when $for_update is true.
	 *
	 * @param string[] $context_hashes 32-byte binary context hashes.
	 * @param bool     $for_update     Whether to acquire FOR UPDATE row locks on matching hold rows.
	 * @return array<string, bool> Map keyed by 32-byte binary context_hash => true.
	 * @throws SlotStateException When any context_hash is invalid.
	 */
	public function find_context_hashes_with_holds( array $context_hashes, bool $for_update = false ): array {
		if ( [] === $context_hashes ) {
			return [];
		}

		$unique = [];
		foreach ( $context_hashes as $context_hash ) {
			if ( ! is_string( $context_hash ) || Crypto::DIGEST_BINARY_LENGTH !== strlen( $context_hash ) ) {
				throw new SlotStateException( 'Hold context_hash must be a 32-byte binary hash.' );
			}
			$unique[ $context_hash ] = true;
		}

		$sorted = array_keys( $unique );
		sort( $sorted, SORT_STRING );

		$this->utc_guard->verify_utc_session( $this->connection );

		$placeholders = implode( ', ', array_fill( 0, count( $sorted ), '?' ) );
		$table        = $this->config->table_name( 'mc_slot_holds' );
		$lock_clause  = $for_update ? ' FOR UPDATE' : '';

		$rows = $this->connection->get_rows(
			"SELECT `context_hash` FROM `{$table}` WHERE `context_hash` IN ({$placeholders}) ORDER BY `context_hash` ASC{$lock_clause}",
			$sorted
		);

		$held = [];
		foreach ( $rows as $row ) {
			if ( isset( $row['context_hash'] ) && is_string( $row['context_hash'] ) ) {
				$held[ $row['context_hash'] ] = true;
			}
		}

		return $held;
	}
}
