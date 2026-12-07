<?php
/**
 * Custom-table persistence repository for mc_scheduling_settings and synchronized global/doctor revision updates (IMP-015).
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\UtcSessionGuard;
use MahanClinic\Booking\Support\NonSecretConfig;

/**
 * Encapsulates mc_scheduling_settings reads/locks/updates and atomic calendar-revision synchronization.
 */
final class SchedulingSettingsRepository {

	/**
	 * Allowlisted columns of mc_scheduling_settings.
	 *
	 * @var string
	 */
	public const SELECT_COLUMNS = '`settings_id`, `duration_minutes`, `day_start`, `day_end`, `site_timezone`, `revision`, `created_at`, `updated_at`';

	/**
	 * Queryable database connection.
	 *
	 * @var QueryableDatabaseConnectionInterface
	 */
	private QueryableDatabaseConnectionInterface $connection;

	/**
	 * Non-secret configuration resolving table prefixes.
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
	 * Loads the singleton mc_scheduling_settings row without locking, or null if uninitialized.
	 *
	 * @return SchedulingSettingsRecord|null
	 */
	public function get(): ?SchedulingSettingsRecord {
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->config->table_name( 'mc_scheduling_settings' );
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `settings_id` = ?",
			[ SchedulingSettingsRecord::SETTINGS_ID ]
		);

		return [] === $rows ? null : SchedulingSettingsRecord::from_row( $rows[0] );
	}

	/**
	 * Locks the singleton mc_scheduling_settings row FOR UPDATE inside the active transaction.
	 *
	 * @return SchedulingSettingsRecord|null
	 */
	public function lock_for_update(): ?SchedulingSettingsRecord {
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->config->table_name( 'mc_scheduling_settings' );
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `settings_id` = ? FOR UPDATE",
			[ SchedulingSettingsRecord::SETTINGS_ID ]
		);

		return [] === $rows ? null : SchedulingSettingsRecord::from_row( $rows[0] );
	}

	/**
	 * Inserts the initial singleton mc_scheduling_settings row with revision 1.
	 *
	 * @param GridConfiguration $grid          Validated grid configuration.
	 * @param string            $site_timezone Validated canonical IANA timezone identifier.
	 * @return SchedulingSettingsRecord
	 * @throws SchedulingSettingsException When insert fails.
	 */
	public function insert_initial( GridConfiguration $grid, string $site_timezone ): SchedulingSettingsRecord {
		$this->utc_guard->verify_utc_session( $this->connection );

		$table    = $this->config->table_name( 'mc_scheduling_settings' );
		$affected = $this->connection->execute(
			"INSERT INTO `{$table}` (`settings_id`, `duration_minutes`, `day_start`, `day_end`, `site_timezone`, `revision`, `created_at`, `updated_at`) VALUES (?, ?, ?, ?, ?, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))",
			[
				SchedulingSettingsRecord::SETTINGS_ID,
				$grid->duration_minutes(),
				$grid->day_start_sql(),
				$grid->day_end_sql(),
				trim( $site_timezone ),
			]
		);

		if ( 1 !== $affected ) {
			throw new SchedulingSettingsException( 'Failed to initialize global scheduling settings.' );
		}

		$loaded = $this->get();
		if ( null === $loaded ) {
			throw new SchedulingSettingsException( 'Newly initialized scheduling settings could not be loaded.' );
		}

		return $loaded;
	}

	/**
	 * Updates global grid settings and increments mc_scheduling_settings.revision atomically.
	 *
	 * @param GridConfiguration $grid Validated new grid configuration.
	 * @return SchedulingSettingsRecord
	 * @throws SchedulingSettingsException When singleton row does not exist.
	 */
	public function update_grid_and_increment_revision( GridConfiguration $grid ): SchedulingSettingsRecord {
		$this->utc_guard->verify_utc_session( $this->connection );

		$table    = $this->config->table_name( 'mc_scheduling_settings' );
		$affected = $this->connection->execute(
			"UPDATE `{$table}` SET `duration_minutes` = ?, `day_start` = ?, `day_end` = ?, `revision` = `revision` + 1, `updated_at` = UTC_TIMESTAMP(6) WHERE `settings_id` = ?",
			[
				$grid->duration_minutes(),
				$grid->day_start_sql(),
				$grid->day_end_sql(),
				SchedulingSettingsRecord::SETTINGS_ID,
			]
		);

		if ( 1 !== $affected ) {
			throw new SchedulingSettingsException( 'Failed to update global scheduling settings.' );
		}

		$loaded = $this->get();
		if ( null === $loaded ) {
			throw new SchedulingSettingsException( 'Updated scheduling settings could not be loaded.' );
		}

		return $loaded;
	}

	/**
	 * Updates mc_scheduling_settings.site_timezone mirror and increments revision atomically during controlled migration (TZ §4).
	 *
	 * @param string $site_timezone Validated canonical new WordPress IANA timezone identifier.
	 * @return SchedulingSettingsRecord
	 * @throws SchedulingSettingsException When singleton row does not exist or reload fails.
	 */
	public function update_timezone_mirror_and_increment_revision( string $site_timezone ): SchedulingSettingsRecord {
		$this->utc_guard->verify_utc_session( $this->connection );

		$table    = $this->config->table_name( 'mc_scheduling_settings' );
		$affected = $this->connection->execute(
			"UPDATE `{$table}` SET `site_timezone` = ?, `revision` = `revision` + 1, `updated_at` = UTC_TIMESTAMP(6) WHERE `settings_id` = ?",
			[
				trim( $site_timezone ),
				SchedulingSettingsRecord::SETTINGS_ID,
			]
		);

		if ( 1 !== $affected ) {
			throw new SchedulingSettingsException( 'Failed to update scheduling timezone mirror and revision.' );
		}

		$loaded = $this->get();
		if ( null === $loaded ) {
			throw new SchedulingSettingsException( 'Migrated scheduling settings could not be loaded.' );
		}

		return $loaded;
	}

	/**
	 * Locks all live doctor calendar revision rows in ascending binary doctor_id order FOR UPDATE.
	 *
	 * Must be called after locking mc_scheduling_settings and before locking mc_doctor_slots.
	 *
	 * @return array<string, array{doctor_id:string,revision:int,scheduling_revision:int}>
	 */
	public function lock_all_calendar_revisions(): array {
		$this->utc_guard->verify_utc_session( $this->connection );

		$rev_table = $this->config->table_name( 'mc_calendar_revisions' );
		$rows      = $this->connection->get_rows(
			"SELECT `doctor_id`, `revision`, `scheduling_revision` FROM `{$rev_table}` ORDER BY `doctor_id` ASC FOR UPDATE"
		);

		$map = [];
		foreach ( $rows as $row ) {
			$doc_id         = (string) $row['doctor_id'];
			$map[ $doc_id ] = [
				'doctor_id'           => $doc_id,
				'revision'            => (int) $row['revision'],
				'scheduling_revision' => (int) $row['scheduling_revision'],
			];
		}

		return $map;
	}

	/**
	 * Synchronizes scheduling_revision across live doctors and increments calendar revision once for affected doctors.
	 *
	 * @param int      $new_scheduling_revision    Newly committed global scheduling revision.
	 * @param string[] $affected_doctor_ids_binary Affected binary doctor UUIDs (increment revision + 1 once).
	 * @param string[] $other_doctor_ids_binary    Unaffected binary doctor UUIDs (sync scheduling_revision only).
	 * @param int|null $updated_by_user_id         Optional acting admin user ID.
	 * @return void
	 */
	public function apply_global_revision_to_calendar_revisions(
		int $new_scheduling_revision,
		array $affected_doctor_ids_binary,
		array $other_doctor_ids_binary,
		?int $updated_by_user_id = null
	): void {
		$this->utc_guard->verify_utc_session( $this->connection );
		$rev_table = $this->config->table_name( 'mc_calendar_revisions' );

		foreach ( $affected_doctor_ids_binary as $doctor_id_binary ) {
			$this->connection->execute(
				"UPDATE `{$rev_table}` SET `revision` = `revision` + 1, `scheduling_revision` = ?, `updated_by_user_id` = ?, `updated_at` = UTC_TIMESTAMP(6) WHERE `doctor_id` = ?",
				[ $new_scheduling_revision, $updated_by_user_id, $doctor_id_binary ]
			);
		}

		foreach ( $other_doctor_ids_binary as $doctor_id_binary ) {
			$this->connection->execute(
				"UPDATE `{$rev_table}` SET `scheduling_revision` = ?, `updated_by_user_id` = ?, `updated_at` = UTC_TIMESTAMP(6) WHERE `doctor_id` = ?",
				[ $new_scheduling_revision, $updated_by_user_id, $doctor_id_binary ]
			);
		}
	}
}
