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
}
