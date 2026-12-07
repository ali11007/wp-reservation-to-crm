<?php
/**
 * Persistence repository for mc_service_doctors M:N assignments and public eligibility joins (IMP-013 / DB).
 *
 * @package MahanClinic\Booking\Booking\Catalog
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Catalog;

use MahanClinic\Booking\Support\Database\DatabaseQueryException;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\UtcSessionGuard;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Uuid;

/**
 * Encapsulates mc_service_doctors integrity, locking, and active-service/active-doctor eligibility queries.
 */
final class ServiceDoctorAssignmentRepository {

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
	 * Checks whether a (service_id, doctor_id) assignment exists (optionally acquiring FOR UPDATE lock).
	 *
	 * @param string $service_id_binary 16-byte binary service UUID.
	 * @param string $doctor_id_binary  16-byte binary doctor UUID.
	 * @param bool   $for_update        Whether to append FOR UPDATE.
	 * @return bool
	 */
	public function is_assigned( string $service_id_binary, string $doctor_id_binary, bool $for_update = false ): bool {
		$this->assert_binary_pair( $service_id_binary, $doctor_id_binary );
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->config->table_name( 'mc_service_doctors' );
		$lock  = $for_update ? ' FOR UPDATE' : '';
		$rows  = $this->connection->get_rows(
			"SELECT `service_id`, `doctor_id` FROM `{$table}` WHERE `service_id` = ? AND `doctor_id` = ?{$lock}",
			[ $service_id_binary, $doctor_id_binary ]
		);

		return [] !== $rows;
	}

	/**
	 * Inserts one unique (service_id, doctor_id) assignment row, rejecting duplicates.
	 *
	 * @param string $service_id_binary 16-byte binary service UUID.
	 * @param string $doctor_id_binary  16-byte binary doctor UUID.
	 * @return void
	 * @throws CatalogValidationException When assignment already exists or insert fails.
	 * @throws DatabaseQueryException     When a non-1062 database query error occurs.
	 */
	public function insert_assignment( string $service_id_binary, string $doctor_id_binary ): void {
		$this->assert_binary_pair( $service_id_binary, $doctor_id_binary );
		$this->utc_guard->verify_utc_session( $this->connection );

		if ( $this->is_assigned( $service_id_binary, $doctor_id_binary, true ) ) {
			throw new CatalogValidationException( 'Doctor is already assigned to this service.' );
		}

		$table = $this->config->table_name( 'mc_service_doctors' );

		try {
			$affected = $this->connection->execute(
				"INSERT INTO `{$table}` (`service_id`, `doctor_id`, `created_at`, `updated_at`) VALUES (?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))",
				[ $service_id_binary, $doctor_id_binary ]
			);
		} catch ( DatabaseQueryException $exception ) {
			if ( 1062 === $exception->getCode() ) {
				throw new CatalogValidationException(
					'Doctor is already assigned to this service.',
					0,
					$exception // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
				);
			}

			throw $exception;
		}

		if ( 1 !== $affected ) {
			throw new CatalogValidationException( 'Failed to insert service-doctor assignment.' );
		}
	}

	/**
	 * Deletes one (service_id, doctor_id) assignment row and returns whether a row was removed.
	 *
	 * @param string $service_id_binary 16-byte binary service UUID.
	 * @param string $doctor_id_binary  16-byte binary doctor UUID.
	 * @return bool
	 */
	public function delete_assignment( string $service_id_binary, string $doctor_id_binary ): bool {
		$this->assert_binary_pair( $service_id_binary, $doctor_id_binary );
		$this->utc_guard->verify_utc_session( $this->connection );

		$table    = $this->config->table_name( 'mc_service_doctors' );
		$affected = $this->connection->execute(
			"DELETE FROM `{$table}` WHERE `service_id` = ? AND `doctor_id` = ?",
			[ $service_id_binary, $doctor_id_binary ]
		);

		return 1 === $affected;
	}

	/**
	 * Returns all assigned 16-byte binary doctor IDs for a service, optionally locked FOR UPDATE in ascending binary order.
	 *
	 * @param string $service_id_binary 16-byte binary service UUID.
	 * @param bool   $for_update        Whether to acquire row locks in ascending doctor_id order.
	 * @return string[]
	 * @throws CatalogValidationException When service ID is not a 16-byte binary UUID.
	 */
	public function list_assigned_doctor_ids( string $service_id_binary, bool $for_update = false ): array {
		if ( ! Uuid::is_valid_binary( $service_id_binary ) ) {
			throw new CatalogValidationException( 'Service ID must be a 16-byte binary UUID.' );
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->config->table_name( 'mc_service_doctors' );
		$lock  = $for_update ? ' FOR UPDATE' : '';
		$rows  = $this->connection->get_rows(
			"SELECT `doctor_id` FROM `{$table}` WHERE `service_id` = ? ORDER BY `doctor_id` ASC{$lock}",
			[ $service_id_binary ]
		);

		$ids = [];
		foreach ( $rows as $row ) {
			if ( isset( $row['doctor_id'] ) && is_string( $row['doctor_id'] ) ) {
				$ids[] = $row['doctor_id'];
			}
		}

		return $ids;
	}

	/**
	 * Lists all doctors (active and inactive) assigned to a service for administration.
	 *
	 * @param string $service_id_binary 16-byte binary service UUID.
	 * @return DoctorRecord[]
	 * @throws CatalogValidationException When service ID is not a 16-byte binary UUID.
	 */
	public function list_doctors_for_service_admin( string $service_id_binary ): array {
		if ( ! Uuid::is_valid_binary( $service_id_binary ) ) {
			throw new CatalogValidationException( 'Service ID must be a 16-byte binary UUID.' );
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$doctors_table = $this->config->table_name( 'mc_doctors' );
		$assign_table  = $this->config->table_name( 'mc_service_doctors' );

		$rows = $this->connection->get_rows(
			"SELECT d.`doctor_id`, d.`name_fa`, d.`name_ar`, d.`name_en`, d.`is_active`, d.`created_at`, d.`updated_at` FROM `{$doctors_table}` d INNER JOIN `{$assign_table}` sd ON sd.`doctor_id` = d.`doctor_id` WHERE sd.`service_id` = ? ORDER BY d.`created_at` ASC, d.`doctor_id` ASC",
			[ $service_id_binary ]
		);

		return array_map(
			static function ( array $row ): DoctorRecord {
				return DoctorRecord::from_row( $row );
			},
			$rows
		);
	}

	/**
	 * Lists all services (active and inactive) assigned to a doctor for administration.
	 *
	 * @param string $doctor_id_binary 16-byte binary doctor UUID.
	 * @return ServiceRecord[]
	 * @throws CatalogValidationException When doctor ID is not a 16-byte binary UUID.
	 */
	public function list_services_for_doctor_admin( string $doctor_id_binary ): array {
		if ( ! Uuid::is_valid_binary( $doctor_id_binary ) ) {
			throw new CatalogValidationException( 'Doctor ID must be a 16-byte binary UUID.' );
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$services_table = $this->config->table_name( 'mc_services' );
		$assign_table   = $this->config->table_name( 'mc_service_doctors' );

		$rows = $this->connection->get_rows(
			"SELECT s.`service_id`, s.`name_fa`, s.`name_ar`, s.`name_en`, s.`is_active`, s.`gender_rule`, s.`min_age`, s.`max_age`, s.`fields_json`, s.`created_at`, s.`updated_at` FROM `{$services_table}` s INNER JOIN `{$assign_table}` sd ON sd.`service_id` = s.`service_id` WHERE sd.`doctor_id` = ? ORDER BY s.`created_at` ASC, s.`service_id` ASC",
			[ $doctor_id_binary ]
		);

		return array_map(
			static function ( array $row ): ServiceRecord {
				return ServiceRecord::from_row( $row );
			},
			$rows
		);
	}

	/**
	 * Public eligibility query: returns only active doctors assigned to an active service (FR-002 / FR-003).
	 *
	 * @param string $service_id_binary 16-byte binary service UUID.
	 * @return DoctorRecord[]
	 * @throws CatalogValidationException When service ID is not a 16-byte binary UUID.
	 */
	public function list_active_doctors_for_active_service( string $service_id_binary ): array {
		if ( ! Uuid::is_valid_binary( $service_id_binary ) ) {
			throw new CatalogValidationException( 'Service ID must be a 16-byte binary UUID.' );
		}

		$this->utc_guard->verify_utc_session( $this->connection );

		$doctors_table  = $this->config->table_name( 'mc_doctors' );
		$services_table = $this->config->table_name( 'mc_services' );
		$assign_table   = $this->config->table_name( 'mc_service_doctors' );

		$rows = $this->connection->get_rows(
			"SELECT d.`doctor_id`, d.`name_fa`, d.`name_ar`, d.`name_en`, d.`is_active`, d.`created_at`, d.`updated_at` FROM `{$doctors_table}` d INNER JOIN `{$assign_table}` sd ON sd.`doctor_id` = d.`doctor_id` INNER JOIN `{$services_table}` s ON s.`service_id` = sd.`service_id` WHERE s.`service_id` = ? AND s.`is_active` = 1 AND d.`is_active` = 1 ORDER BY d.`created_at` ASC, d.`doctor_id` ASC",
			[ $service_id_binary ]
		);

		return array_map(
			static function ( array $row ): DoctorRecord {
				return DoctorRecord::from_row( $row );
			},
			$rows
		);
	}

	/**
	 * Public eligibility check: returns true only when service is active, doctor is active, and assignment exists.
	 *
	 * @param string $service_id_binary 16-byte binary service UUID.
	 * @param string $doctor_id_binary  16-byte binary doctor UUID.
	 * @return bool
	 */
	public function is_pair_eligible_for_public_booking( string $service_id_binary, string $doctor_id_binary ): bool {
		$this->assert_binary_pair( $service_id_binary, $doctor_id_binary );
		$this->utc_guard->verify_utc_session( $this->connection );

		$doctors_table  = $this->config->table_name( 'mc_doctors' );
		$services_table = $this->config->table_name( 'mc_services' );
		$assign_table   = $this->config->table_name( 'mc_service_doctors' );

		$rows = $this->connection->get_rows(
			"SELECT d.`doctor_id` FROM `{$assign_table}` sd INNER JOIN `{$services_table}` s ON s.`service_id` = sd.`service_id` INNER JOIN `{$doctors_table}` d ON d.`doctor_id` = sd.`doctor_id` WHERE sd.`service_id` = ? AND sd.`doctor_id` = ? AND s.`is_active` = 1 AND d.`is_active` = 1",
			[ $service_id_binary, $doctor_id_binary ]
		);

		return [] !== $rows;
	}

	/**
	 * Validates both 16-byte binary UUIDs.
	 *
	 * @param string $service_id_binary 16-byte binary service UUID.
	 * @param string $doctor_id_binary  16-byte binary doctor UUID.
	 * @return void
	 * @throws CatalogValidationException When either UUID is invalid.
	 */
	private function assert_binary_pair( string $service_id_binary, string $doctor_id_binary ): void {
		if ( ! Uuid::is_valid_binary( $service_id_binary ) || ! Uuid::is_valid_binary( $doctor_id_binary ) ) {
			throw new CatalogValidationException( 'Service and doctor IDs must be 16-byte binary UUIDs.' );
		}
	}
}
