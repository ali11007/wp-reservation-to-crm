<?php
/**
 * Custom-table repository for mc_hold_contexts serializing per-context hold operations (HOLD / IMP-022).
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

use DateTimeImmutable;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\UtcSessionGuard;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Uuid;

/**
 * Encapsulates mc_hold_contexts row upsert, FOR UPDATE locking, and current_slot_id pointer updates.
 */
final class HoldContextRepository {

	/**
	 * Allowlisted columns of mc_hold_contexts.
	 *
	 * @var string
	 */
	public const SELECT_COLUMNS = '`context_hash`, `current_slot_id`, `created_at`, `updated_at`';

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
	 * Atomically ensures the HoldContext row exists and locks it FOR UPDATE (step 1 of HOLD protocol).
	 *
	 * @param string $context_hash 32-byte binary context digest.
	 * @return HoldContextRecord
	 * @throws SlotStateException When context_hash is invalid or locked row cannot be retrieved.
	 */
	public function ensure_and_lock_context( string $context_hash ): HoldContextRecord {
		$this->assert_context_hash( $context_hash );
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->config->table_name( 'mc_hold_contexts' );
		$cols  = self::SELECT_COLUMNS;

		$this->connection->execute(
			"INSERT INTO `{$table}` (`context_hash`, `current_slot_id`, `created_at`, `updated_at`) VALUES (?, NULL, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE `updated_at` = `updated_at`",
			[ $context_hash ]
		);

		$rows = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `context_hash` = ? FOR UPDATE",
			[ $context_hash ]
		);

		if ( [] === $rows ) {
			throw new SlotStateException( 'Failed to lock mc_hold_contexts row.' );
		}

		return HoldContextRecord::from_row( $rows[0] );
	}

	/**
	 * Locks an existing HoldContext row FOR UPDATE without inserting if absent.
	 *
	 * @param string $context_hash 32-byte binary context digest.
	 * @return HoldContextRecord|null
	 */
	public function lock_existing_context( string $context_hash ): ?HoldContextRecord {
		$this->assert_context_hash( $context_hash );
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->config->table_name( 'mc_hold_contexts' );
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `context_hash` = ? FOR UPDATE",
			[ $context_hash ]
		);

		return [] === $rows ? null : HoldContextRecord::from_row( $rows[0] );
	}

	/**
	 * Updates current_slot_id on a locked HoldContext row, optionally verifying the expected previous pointer.
	 *
	 * @param string            $context_hash             32-byte binary context digest.
	 * @param string|null       $new_slot_id_binary       New 16-byte binary slot UUID, or null to clear pointer.
	 * @param string|null       $expected_old_slot_binary Expected current_slot_id when $match_expected is true.
	 * @param DateTimeImmutable $utc_now                  Database UTC timestamp for updated_at.
	 * @param bool              $match_expected           Whether to enforce current_slot_id match in WHERE clause.
	 * @return bool True when exactly one row was updated.
	 * @throws SlotStateException When binary inputs are invalid.
	 */
	public function update_current_slot_id(
		string $context_hash,
		?string $new_slot_id_binary,
		?string $expected_old_slot_binary,
		DateTimeImmutable $utc_now,
		bool $match_expected = true
	): bool {
		$this->assert_context_hash( $context_hash );

		if ( null !== $new_slot_id_binary && ! Uuid::is_valid_binary( $new_slot_id_binary ) ) {
			throw new SlotStateException( 'New current_slot_id must be a 16-byte binary UUID or null.' );
		}

		if ( null !== $expected_old_slot_binary && ! Uuid::is_valid_binary( $expected_old_slot_binary ) ) {
			throw new SlotStateException( 'Expected old current_slot_id must be a 16-byte binary UUID or null.' );
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$table   = $this->config->table_name( 'mc_hold_contexts' );
		$now_str = InstantCodec::format_db_utc( $utc_now );

		if ( ! $match_expected ) {
			$affected = $this->connection->execute(
				"UPDATE `{$table}` SET `current_slot_id` = ?, `updated_at` = ? WHERE `context_hash` = ?",
				[ $new_slot_id_binary, $now_str, $context_hash ]
			);

			return 1 === $affected;
		}

		if ( null === $expected_old_slot_binary ) {
			$affected = $this->connection->execute(
				"UPDATE `{$table}` SET `current_slot_id` = ?, `updated_at` = ? WHERE `context_hash` = ? AND `current_slot_id` IS NULL",
				[ $new_slot_id_binary, $now_str, $context_hash ]
			);

			return 1 === $affected;
		}

		$affected = $this->connection->execute(
			"UPDATE `{$table}` SET `current_slot_id` = ?, `updated_at` = ? WHERE `context_hash` = ? AND `current_slot_id` = ?",
			[ $new_slot_id_binary, $now_str, $context_hash, $expected_old_slot_binary ]
		);

		return 1 === $affected;
	}

	/**
	 * Validates 32-byte binary context_hash length.
	 *
	 * @param string $context_hash 32-byte binary context digest.
	 * @return void
	 * @throws SlotStateException When context_hash is not 32 binary bytes.
	 */
	private function assert_context_hash( string $context_hash ): void {
		if ( Crypto::DIGEST_BINARY_LENGTH !== strlen( $context_hash ) ) {
			throw new SlotStateException( 'Hold context_hash must be a 32-byte binary hash.' );
		}
	}
}
