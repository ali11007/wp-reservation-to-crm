<?php
/**
 * Persistence repository for mc_services.
 *
 * @package MahanClinic\Booking\Booking\Catalog
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Catalog;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\UtcSessionGuard;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Uuid;

/**
 * Encapsulates mc_services reads, inserts, updates, and deletions with UTC session enforcement.
 */
final class ServiceRepository {

	/**
	 * Allowlisted columns of mc_services.
	 *
	 * @var string
	 */
	public const SELECT_COLUMNS = '`service_id`, `name_fa`, `name_ar`, `name_en`, `is_active`, `thumbnail_id`, `gender_rule`, `min_age`, `max_age`, `fields_json`, `created_at`, `updated_at`';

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
	 * Finds a service by 16-byte binary UUID.
	 *
	 * @param string $service_id_binary 16-byte binary UUID.
	 * @return ServiceRecord|null
	 */
	public function find_by_id( string $service_id_binary ): ?ServiceRecord {
		$this->assert_service_binary( $service_id_binary );
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->config->table_name( 'mc_services' );
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `service_id` = ?",
			[ $service_id_binary ]
		);

		return [] === $rows ? null : ServiceRecord::from_row( $rows[0] );
	}

	/**
	 * Locks one service row FOR UPDATE.
	 *
	 * @param string $service_id_binary 16-byte binary UUID.
	 * @return ServiceRecord|null
	 */
	public function lock_by_id( string $service_id_binary ): ?ServiceRecord {
		$this->assert_service_binary( $service_id_binary );
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->config->table_name( 'mc_services' );
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `service_id` = ? FOR UPDATE",
			[ $service_id_binary ]
		);

		return [] === $rows ? null : ServiceRecord::from_row( $rows[0] );
	}

	/**
	 * Lists all services (active and inactive) for administration.
	 *
	 * @return ServiceRecord[]
	 */
	public function list_all(): array {
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->config->table_name( 'mc_services' );
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` ORDER BY `created_at` ASC, `service_id` ASC"
		);

		return array_map(
			static function ( array $row ): ServiceRecord {
				return ServiceRecord::from_row( $row );
			},
			$rows
		);
	}

	/**
	 * Lists only active services eligible for public selection.
	 *
	 * @return ServiceRecord[]
	 */
	public function list_active(): array {
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->config->table_name( 'mc_services' );
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `is_active` = 1 ORDER BY `created_at` ASC, `service_id` ASC"
		);

		return array_map(
			static function ( array $row ): ServiceRecord {
				return ServiceRecord::from_row( $row );
			},
			$rows
		);
	}

	/**
	 * Inserts a new validated service configuration record.
	 *
	 * @param string              $service_id_binary 16-byte binary UUID.
	 * @param LocalizedNameSet    $names             Localized names.
	 * @param bool                $is_active         Active flag.
	 * @param string              $gender_rule       Gender rule.
	 * @param int|null            $min_age           Inclusive min age or null.
	 * @param int|null            $max_age           Inclusive max age or null.
	 * @param ServiceExtraField[] $extras            Canonical extra field definitions.
	 * @param int|null            $thumbnail_id      Optional WordPress image attachment ID.
	 * @return ServiceRecord
	 * @throws CatalogValidationException When insert fails.
	 */
	public function insert(
		string $service_id_binary,
		LocalizedNameSet $names,
		bool $is_active,
		string $gender_rule,
		?int $min_age,
		?int $max_age,
		array $extras,
		?int $thumbnail_id = null
	): ServiceRecord {
		$now_utc = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$record  = new ServiceRecord(
			$service_id_binary,
			$names,
			$is_active,
			$gender_rule,
			$min_age,
			$max_age,
			$extras,
			$now_utc,
			$now_utc,
			$thumbnail_id
		);

		$this->utc_guard->verify_utc_session( $this->connection );

		$table    = $this->config->table_name( 'mc_services' );
		$affected = $this->connection->execute(
			"INSERT INTO `{$table}` (`service_id`, `name_fa`, `name_ar`, `name_en`, `is_active`, `thumbnail_id`, `gender_rule`, `min_age`, `max_age`, `fields_json`, `created_at`, `updated_at`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))",
			[
				$record->service_id_binary(),
				$record->names()->fa(),
				$record->names()->ar(),
				$record->names()->en(),
				$record->is_active() ? 1 : 0,
				$record->thumbnail_id(),
				$record->gender_rule(),
				$record->min_age(),
				$record->max_age(),
				$record->serialize_fields_json(),
			]
		);

		if ( 1 !== $affected ) {
			throw new CatalogValidationException( 'Failed to insert service record.' );
		}

		return $this->find_by_id( $service_id_binary ) ?? $record;
	}

	/**
	 * Updates an existing validated service configuration record.
	 *
	 * @param string              $service_id_binary 16-byte binary UUID.
	 * @param LocalizedNameSet    $names             Localized names.
	 * @param bool                $is_active         Active flag.
	 * @param string              $gender_rule       Gender rule.
	 * @param int|null            $min_age           Inclusive min age or null.
	 * @param int|null            $max_age           Inclusive max age or null.
	 * @param ServiceExtraField[] $extras            Canonical extra field definitions.
	 * @param int|null            $thumbnail_id      Optional WordPress image attachment ID.
	 * @return ServiceRecord
	 * @throws CatalogValidationException When service does not exist.
	 */
	public function update(
		string $service_id_binary,
		LocalizedNameSet $names,
		bool $is_active,
		string $gender_rule,
		?int $min_age,
		?int $max_age,
		array $extras,
		?int $thumbnail_id = null
	): ServiceRecord {
		$now_utc = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$record  = new ServiceRecord(
			$service_id_binary,
			$names,
			$is_active,
			$gender_rule,
			$min_age,
			$max_age,
			$extras,
			$now_utc,
			$now_utc,
			$thumbnail_id
		);

		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->config->table_name( 'mc_services' );
		$this->connection->execute(
			"UPDATE `{$table}` SET `name_fa` = ?, `name_ar` = ?, `name_en` = ?, `is_active` = ?, `thumbnail_id` = ?, `gender_rule` = ?, `min_age` = ?, `max_age` = ?, `fields_json` = ?, `updated_at` = UTC_TIMESTAMP(6) WHERE `service_id` = ?",
			[
				$record->names()->fa(),
				$record->names()->ar(),
				$record->names()->en(),
				$record->is_active() ? 1 : 0,
				$record->thumbnail_id(),
				$record->gender_rule(),
				$record->min_age(),
				$record->max_age(),
				$record->serialize_fields_json(),
				$record->service_id_binary(),
			]
		);

		$loaded = $this->find_by_id( $service_id_binary );
		if ( null === $loaded ) {
			throw new CatalogValidationException( 'Service record not found.' );
		}

		return $loaded;
	}

	/**
	 * Deletes a service row and its assignment links.
	 *
	 * @param string $service_id_binary 16-byte binary UUID.
	 * @return bool
	 */
	public function delete_with_assignments( string $service_id_binary ): bool {
		$this->assert_service_binary( $service_id_binary );
		$this->utc_guard->verify_utc_session( $this->connection );

		$assignments_table = $this->config->table_name( 'mc_service_doctors' );
		$services_table    = $this->config->table_name( 'mc_services' );

		$this->connection->execute(
			"DELETE FROM `{$assignments_table}` WHERE `service_id` = ?",
			[ $service_id_binary ]
		);

		$deleted = $this->connection->execute(
			"DELETE FROM `{$services_table}` WHERE `service_id` = ?",
			[ $service_id_binary ]
		);

		return 1 === $deleted;
	}

	/**
	 * Validates 16-byte binary UUID.
	 *
	 * @param string $service_id_binary Binary UUID.
	 * @return void
	 * @throws CatalogValidationException When UUID is invalid.
	 */
	private function assert_service_binary( string $service_id_binary ): void {
		if ( ! Uuid::is_valid_binary( $service_id_binary ) ) {
			throw new CatalogValidationException( 'Service ID must be a 16-byte binary UUID.' );
		}
	}
}
