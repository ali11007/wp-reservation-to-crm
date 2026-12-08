<?php
/**
 * Immutable terminal tombstone repository for mc_booked_tombstones (BR-020 / DB / TZ §5 / IMP-020).
 *
 * @package MahanClinic\Booking\Booking\Catalog
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Catalog;

use DateTimeImmutable;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRecord;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\UtcSessionGuard;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Uuid;

/**
 * Encapsulates creation-once immutable terminal tombstones, active admin reads, and post-end UTC batch cleanup.
 */
final class BookedTombstoneRepository {

	/**
	 * Allowlisted columns of mc_booked_tombstones matching MigrationV1Baseline.
	 *
	 * @var string
	 */
	public const SELECT_COLUMNS = '`tombstone_id`, `slot_id`, `doctor_id`, `service_id`, `doctor_name_fa`, `doctor_name_ar`, `doctor_name_en`, `service_name_fa`, `service_name_ar`, `service_name_en`, `starts_at_utc`, `ends_at_utc`, `terminal_state`, `created_at`';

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
	 * UTC session guard ensuring @@session.time_zone='+00:00'.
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
	 * Returns the prefixed mc_booked_tombstones table name.
	 *
	 * @return string
	 */
	public function table_name(): string {
		return $this->config->table_name( 'mc_booked_tombstones' );
	}

	/**
	 * Finds a tombstone by 16-byte binary tombstone_id.
	 *
	 * @param string $tombstone_id_binary 16-byte binary tombstone UUID.
	 * @return BookedTombstoneRecord|null
	 * @throws CatalogValidationException When UUID is invalid.
	 */
	public function find_by_id( string $tombstone_id_binary ): ?BookedTombstoneRecord {
		if ( ! Uuid::is_valid_binary( $tombstone_id_binary ) ) {
			throw new CatalogValidationException( 'Tombstone ID must be a 16-byte binary UUID.' );
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->table_name();
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `tombstone_id` = ?",
			[ $tombstone_id_binary ]
		);

		return [] === $rows ? null : BookedTombstoneRecord::from_row( $rows[0] );
	}

	/**
	 * Finds a tombstone by 16-byte binary slot_id.
	 *
	 * @param string $slot_id_binary 16-byte binary slot UUID.
	 * @return BookedTombstoneRecord|null
	 * @throws CatalogValidationException When UUID is invalid.
	 */
	public function find_by_slot_id( string $slot_id_binary ): ?BookedTombstoneRecord {
		if ( ! Uuid::is_valid_binary( $slot_id_binary ) ) {
			throw new CatalogValidationException( 'Slot ID must be a 16-byte binary UUID.' );
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->table_name();
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `slot_id` = ?",
			[ $slot_id_binary ]
		);

		return [] === $rows ? null : BookedTombstoneRecord::from_row( $rows[0] );
	}

	/**
	 * Lists active unended tombstones (ends_at_utc > UTC_TIMESTAMP(6)) for administrator visibility.
	 *
	 * @return BookedTombstoneRecord[]
	 */
	public function list_active_for_admin(): array {
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->table_name();
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `ends_at_utc` > UTC_TIMESTAMP(6) ORDER BY `starts_at_utc` ASC, `tombstone_id` ASC"
		);

		return array_map(
			static function ( array $row ): BookedTombstoneRecord {
				return BookedTombstoneRecord::from_row( $row );
			},
			$rows
		);
	}

	/**
	 * Persists an immutable terminal tombstone for a deleted doctor's future booked or needs_review_locked slot.
	 *
	 * Never updates or overwrites an existing tombstone row for the same slot_id.
	 *
	 * @param DoctorRecord     $doctor Locked doctor record.
	 * @param DoctorSlotRecord $slot   Locked future terminal slot record.
	 * @return BookedTombstoneRecord
	 * @throws CatalogValidationException When slot state is not booked/needs_review_locked or insert fails.
	 */
	public function insert_immutable_for_doctor_deletion( DoctorRecord $doctor, DoctorSlotRecord $slot ): BookedTombstoneRecord {
		if ( ! SlotState::is_terminal_tombstone_state( $slot->state() ) ) {
			throw new CatalogValidationException( 'Tombstones may be created only for booked or needs_review_locked slots.' );
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->table_name();
		$cols  = self::SELECT_COLUMNS;

		$existing_rows = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `slot_id` = ? FOR UPDATE",
			[ $slot->slot_id_binary() ]
		);

		if ( [] !== $existing_rows ) {
			return BookedTombstoneRecord::from_row( $existing_rows[0] );
		}

		$tombstone_id = Uuid::generate_v4_binary();
		$inserted     = $this->connection->execute(
			"INSERT INTO `{$table}` (`tombstone_id`, `slot_id`, `doctor_id`, `service_id`, `doctor_name_fa`, `doctor_name_ar`, `doctor_name_en`, `service_name_fa`, `service_name_ar`, `service_name_en`, `starts_at_utc`, `ends_at_utc`, `terminal_state`, `created_at`) VALUES (?, ?, ?, NULL, ?, ?, ?, NULL, NULL, NULL, ?, ?, ?, UTC_TIMESTAMP(6))",
			[
				$tombstone_id,
				$slot->slot_id_binary(),
				$doctor->doctor_id_binary(),
				$doctor->names()->fa(),
				$doctor->names()->ar(),
				$doctor->names()->en(),
				InstantCodec::format_db_utc( $slot->starts_at_utc() ),
				InstantCodec::format_db_utc( $slot->ends_at_utc() ),
				$slot->state(),
			]
		);

		if ( 1 !== $inserted ) {
			throw new CatalogValidationException( 'Failed to insert immutable terminal tombstone.' );
		}

		$loaded = $this->find_by_slot_id( $slot->slot_id_binary() );
		if ( null === $loaded ) {
			throw new CatalogValidationException( 'Newly inserted tombstone could not be loaded.' );
		}

		return $loaded;
	}

	/**
	 * Deletes up to batch_limit expired tombstones strictly where ends_at_utc <= UTC now.
	 *
	 * Never deletes future tombstones where ends_at_utc > UTC now or infers pastness from local_date.
	 *
	 * @param int                    $batch_limit      Bounded cleanup batch size (>= 1).
	 * @param DateTimeImmutable|null $captured_utc_now Optional UTC instant override (defaults to SQL UTC_TIMESTAMP(6)).
	 * @return int Number of deleted tombstone rows.
	 * @throws CatalogValidationException When batch_limit < 1.
	 */
	public function delete_past_tombstones_batch( int $batch_limit = 100, ?DateTimeImmutable $captured_utc_now = null ): int {
		if ( $batch_limit < 1 ) {
			throw new CatalogValidationException( 'Tombstone cleanup batch limit must be at least 1.' );
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->table_name();

		if ( null === $captured_utc_now ) {
			return $this->connection->execute(
				"DELETE FROM `{$table}` WHERE `ends_at_utc` <= UTC_TIMESTAMP(6) ORDER BY `ends_at_utc` ASC LIMIT ?",
				[ $batch_limit ]
			);
		}

		return $this->connection->execute(
			"DELETE FROM `{$table}` WHERE `ends_at_utc` <= ? ORDER BY `ends_at_utc` ASC LIMIT ?",
			[ InstantCodec::format_db_utc( $captured_utc_now ), $batch_limit ]
		);
	}
}
