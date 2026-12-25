<?php
/**
 * Persistence repository for mc_doctors, paired mc_calendar_revisions initialization, and deletion tombstones.
 *
 * @package MahanClinic\Booking\Booking\Catalog
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Catalog;

use MahanClinic\Booking\Booking\Slots\DoctorSlotRecord;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\UtcSessionGuard;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Uuid;

/**
 * Encapsulates mc_doctors queries, calendar-revision creation, and doctor-deletion tombstone persistence.
 */
final class DoctorRepository {

	/**
	 * Allowlisted columns of mc_doctors.
	 *
	 * @var string
	 */
	public const SELECT_COLUMNS = '`doctor_id`, `name_fa`, `name_ar`, `name_en`, `is_active`, `thumbnail_id`, `created_at`, `updated_at`';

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
	 * Finds a doctor by 16-byte binary UUID without locking.
	 *
	 * @param string $doctor_id_binary 16-byte binary UUID.
	 * @return DoctorRecord|null
	 */
	public function find_by_id( string $doctor_id_binary ): ?DoctorRecord {
		$this->assert_doctor_binary( $doctor_id_binary );
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->config->table_name( 'mc_doctors' );
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `doctor_id` = ?",
			[ $doctor_id_binary ]
		);

		return [] === $rows ? null : DoctorRecord::from_row( $rows[0] );
	}

	/**
	 * Locks one doctor row FOR UPDATE.
	 *
	 * @param string $doctor_id_binary 16-byte binary UUID.
	 * @return DoctorRecord|null
	 */
	public function lock_by_id( string $doctor_id_binary ): ?DoctorRecord {
		$this->assert_doctor_binary( $doctor_id_binary );
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->config->table_name( 'mc_doctors' );
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `doctor_id` = ? FOR UPDATE",
			[ $doctor_id_binary ]
		);

		return [] === $rows ? null : DoctorRecord::from_row( $rows[0] );
	}

	/**
	 * Lists all doctors (active and inactive) for administration.
	 *
	 * @return DoctorRecord[]
	 */
	public function list_all(): array {
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->config->table_name( 'mc_doctors' );
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` ORDER BY `created_at` ASC, `doctor_id` ASC"
		);

		return array_map(
			static function ( array $row ): DoctorRecord {
				return DoctorRecord::from_row( $row );
			},
			$rows
		);
	}

	/**
	 * Lists only active doctors eligible for booking.
	 *
	 * @return DoctorRecord[]
	 */
	public function list_active(): array {
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->config->table_name( 'mc_doctors' );
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `is_active` = 1 ORDER BY `created_at` ASC, `doctor_id` ASC"
		);

		return array_map(
			static function ( array $row ): DoctorRecord {
				return DoctorRecord::from_row( $row );
			},
			$rows
		);
	}

	/**
	 * Inserts a doctor row together with its required mc_calendar_revisions row in the active transaction.
	 *
	 * @param string           $doctor_id_binary   16-byte binary UUID.
	 * @param LocalizedNameSet $names              Explicit three-locale names.
	 * @param bool             $is_active          Initial active flag.
	 * @param int|null         $updated_by_user_id Optional acting WordPress admin user ID.
	 * @param int|null         $thumbnail_id       Optional WordPress image attachment ID.
	 * @return DoctorRecord
	 * @throws CatalogValidationException When insert fails.
	 */
	public function insert_with_calendar_revision(
		string $doctor_id_binary,
		LocalizedNameSet $names,
		bool $is_active = true,
		?int $updated_by_user_id = null,
		?int $thumbnail_id = null
	): DoctorRecord {
		$this->assert_doctor_binary( $doctor_id_binary );
		$this->utc_guard->verify_utc_session( $this->connection );

		$doctors_table = $this->config->table_name( 'mc_doctors' );
		$inserted      = $this->connection->execute(
			"INSERT INTO `{$doctors_table}` (`doctor_id`, `name_fa`, `name_ar`, `name_en`, `is_active`, `thumbnail_id`, `created_at`, `updated_at`) VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))",
			[
				$doctor_id_binary,
				$names->fa(),
				$names->ar(),
				$names->en(),
				$is_active ? 1 : 0,
				$thumbnail_id,
			]
		);

		if ( 1 !== $inserted ) {
			throw new CatalogValidationException( 'Failed to insert doctor record.' );
		}

		$scheduling_rev = $this->read_current_scheduling_revision();
		$rev_table      = $this->config->table_name( 'mc_calendar_revisions' );
		$rev_inserted   = $this->connection->execute(
			"INSERT INTO `{$rev_table}` (`doctor_id`, `revision`, `scheduling_revision`, `updated_by_user_id`, `updated_at`) VALUES (?, 1, ?, ?, UTC_TIMESTAMP(6))",
			[
				$doctor_id_binary,
				$scheduling_rev,
				$updated_by_user_id,
			]
		);

		if ( 1 !== $rev_inserted ) {
			throw new CatalogValidationException( 'Failed to initialize doctor calendar revision row.' );
		}

		$loaded = $this->find_by_id( $doctor_id_binary );
		if ( null === $loaded ) {
			throw new CatalogValidationException( 'Newly created doctor record could not be loaded.' );
		}

		return $loaded;
	}

	/**
	 * Updates a doctor's localized names, active flag, and thumbnail attachment ID.
	 *
	 * @param string           $doctor_id_binary 16-byte binary UUID.
	 * @param LocalizedNameSet $names            Explicit three-locale names.
	 * @param bool             $is_active        Active flag.
	 * @param int|null         $thumbnail_id     Optional WordPress image attachment ID.
	 * @return DoctorRecord
	 * @throws CatalogValidationException When doctor does not exist.
	 */
	public function update_doctor(
		string $doctor_id_binary,
		LocalizedNameSet $names,
		bool $is_active,
		?int $thumbnail_id = null
	): DoctorRecord {
		$this->assert_doctor_binary( $doctor_id_binary );
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->config->table_name( 'mc_doctors' );
		$this->connection->execute(
			"UPDATE `{$table}` SET `name_fa` = ?, `name_ar` = ?, `name_en` = ?, `is_active` = ?, `thumbnail_id` = ?, `updated_at` = UTC_TIMESTAMP(6) WHERE `doctor_id` = ?",
			[
				$names->fa(),
				$names->ar(),
				$names->en(),
				$is_active ? 1 : 0,
				$thumbnail_id,
				$doctor_id_binary,
			]
		);

		$loaded = $this->find_by_id( $doctor_id_binary );
		if ( null === $loaded ) {
			throw new CatalogValidationException( 'Doctor record not found.' );
		}

		return $loaded;
	}

	/**
	 * Increments a live doctor's calendar revision inside the active transaction.
	 *
	 * @param string   $doctor_id_binary   16-byte binary UUID.
	 * @param int|null $updated_by_user_id Optional acting admin user ID.
	 * @return void
	 */
	public function increment_calendar_revision( string $doctor_id_binary, ?int $updated_by_user_id = null ): void {
		$this->assert_doctor_binary( $doctor_id_binary );
		$this->utc_guard->verify_utc_session( $this->connection );

		$rev_table = $this->config->table_name( 'mc_calendar_revisions' );
		$this->connection->execute(
			"UPDATE `{$rev_table}` SET `revision` = `revision` + 1, `updated_by_user_id` = ?, `updated_at` = UTC_TIMESTAMP(6) WHERE `doctor_id` = ?",
			[ $updated_by_user_id, $doctor_id_binary ]
		);
	}

	/**
	 * Finds the doctor's mc_calendar_revisions row without locking.
	 *
	 * @param string $doctor_id_binary 16-byte binary UUID.
	 * @return array{doctor_id:string,revision:int,scheduling_revision:int}|null
	 */
	public function find_calendar_revision( string $doctor_id_binary ): ?array {
		$this->assert_doctor_binary( $doctor_id_binary );
		$this->utc_guard->verify_utc_session( $this->connection );

		$rev_table = $this->config->table_name( 'mc_calendar_revisions' );
		$rows      = $this->connection->get_rows(
			"SELECT `doctor_id`, `revision`, `scheduling_revision` FROM `{$rev_table}` WHERE `doctor_id` = ?",
			[ $doctor_id_binary ]
		);

		if ( [] === $rows ) {
			return null;
		}

		return [
			'doctor_id'           => (string) $rows[0]['doctor_id'],
			'revision'            => (int) $rows[0]['revision'],
			'scheduling_revision' => (int) $rows[0]['scheduling_revision'],
		];
	}

	/**
	 * Locks the doctor's mc_calendar_revisions row FOR UPDATE.
	 *
	 * @param string $doctor_id_binary 16-byte binary UUID.
	 * @return array{doctor_id:string,revision:int,scheduling_revision:int}|null
	 */
	public function lock_calendar_revision( string $doctor_id_binary ): ?array {
		$this->assert_doctor_binary( $doctor_id_binary );
		$this->utc_guard->verify_utc_session( $this->connection );

		$rev_table = $this->config->table_name( 'mc_calendar_revisions' );
		$rows      = $this->connection->get_rows(
			"SELECT `doctor_id`, `revision`, `scheduling_revision` FROM `{$rev_table}` WHERE `doctor_id` = ? FOR UPDATE",
			[ $doctor_id_binary ]
		);

		if ( [] === $rows ) {
			return null;
		}

		return [
			'doctor_id'           => (string) $rows[0]['doctor_id'],
			'revision'            => (int) $rows[0]['revision'],
			'scheduling_revision' => (int) $rows[0]['scheduling_revision'],
		];
	}

	/**
	 * Persists an immutable terminal tombstone for a future booked or needs_review_locked slot before doctor deletion.
	 *
	 * @param DoctorRecord     $doctor Locked doctor record.
	 * @param DoctorSlotRecord $slot   Locked future terminal slot record.
	 * @return void
	 * @throws CatalogValidationException When slot is not booked/needs_review_locked.
	 */
	public function insert_doctor_deletion_tombstone( DoctorRecord $doctor, DoctorSlotRecord $slot ): void {
		if ( ! SlotState::is_terminal_tombstone_state( $slot->state() ) ) {
			throw new CatalogValidationException( 'Tombstones may be created only for booked or needs_review_locked slots.' );
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$table    = $this->config->table_name( 'mc_booked_tombstones' );
		$existing = $this->connection->get_rows(
			"SELECT `tombstone_id` FROM `{$table}` WHERE `slot_id` = ? FOR UPDATE",
			[ $slot->slot_id_binary() ]
		);

		if ( [] !== $existing ) {
			return;
		}

		$this->connection->execute(
			"INSERT INTO `{$table}` (`tombstone_id`, `slot_id`, `doctor_id`, `service_id`, `doctor_name_fa`, `doctor_name_ar`, `doctor_name_en`, `service_name_fa`, `service_name_ar`, `service_name_en`, `starts_at_utc`, `ends_at_utc`, `terminal_state`, `created_at`) VALUES (?, ?, ?, NULL, ?, ?, ?, NULL, NULL, NULL, ?, ?, ?, UTC_TIMESTAMP(6))",
			[
				Uuid::generate_v4_binary(),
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
	}

	/**
	 * Deletes all doctor-owned slots, assignments, drafts, calendar revision, and doctor configuration row.
	 *
	 * @param string $doctor_id_binary 16-byte binary UUID.
	 * @return bool True when the doctor row existed and was deleted.
	 */
	public function delete_doctor_and_configuration_rows( string $doctor_id_binary ): bool {
		$this->assert_doctor_binary( $doctor_id_binary );
		$this->utc_guard->verify_utc_session( $this->connection );

		$slots_table       = $this->config->table_name( 'mc_doctor_slots' );
		$assignments_table = $this->config->table_name( 'mc_service_doctors' );
		$drafts_table      = $this->config->table_name( 'mc_calendar_drafts' );
		$revisions_table   = $this->config->table_name( 'mc_calendar_revisions' );
		$doctors_table     = $this->config->table_name( 'mc_doctors' );

		$this->connection->execute(
			"DELETE FROM `{$slots_table}` WHERE `doctor_id` = ?",
			[ $doctor_id_binary ]
		);
		$this->connection->execute(
			"DELETE FROM `{$assignments_table}` WHERE `doctor_id` = ?",
			[ $doctor_id_binary ]
		);
		$this->connection->execute(
			"DELETE FROM `{$drafts_table}` WHERE `doctor_id` = ?",
			[ $doctor_id_binary ]
		);
		$this->connection->execute(
			"DELETE FROM `{$revisions_table}` WHERE `doctor_id` = ?",
			[ $doctor_id_binary ]
		);

		$deleted = $this->connection->execute(
			"DELETE FROM `{$doctors_table}` WHERE `doctor_id` = ?",
			[ $doctor_id_binary ]
		);

		return 1 === $deleted;
	}

	/**
	 * Reads current global scheduling revision (defaults to 1 before global settings row is initialized).
	 *
	 * @return int
	 */
	private function read_current_scheduling_revision(): int {
		$table = $this->config->table_name( 'mc_scheduling_settings' );
		$rows  = $this->connection->get_rows(
			"SELECT `revision` FROM `{$table}` WHERE `settings_id` = 1"
		);

		if ( [] === $rows || ! isset( $rows[0]['revision'] ) ) {
			return 1;
		}

		$rev = (int) $rows[0]['revision'];

		return $rev >= 1 ? $rev : 1;
	}

	/**
	 * Validates 16-byte binary UUID.
	 *
	 * @param string $doctor_id_binary Binary UUID.
	 * @return void
	 * @throws CatalogValidationException When UUID is not 16 bytes.
	 */
	private function assert_doctor_binary( string $doctor_id_binary ): void {
		if ( ! Uuid::is_valid_binary( $doctor_id_binary ) ) {
			throw new CatalogValidationException( 'Doctor ID must be a 16-byte binary UUID.' );
		}
	}
}
