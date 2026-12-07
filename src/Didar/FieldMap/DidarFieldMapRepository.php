<?php
/**
 * Custom-table repository for mc_didar_field_map enforcing unique local_key/didar_key and UTC session discipline.
 *
 * @package MahanClinic\Booking\Didar\FieldMap
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\FieldMap;

use DateTimeImmutable;
use MahanClinic\Booking\Support\Database\DatabaseQueryException;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\UtcSessionGuard;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\InstantCodec;

/**
 * Encapsulates mc_didar_field_map persistence without making external Didar requests.
 */
final class DidarFieldMapRepository {

	/**
	 * Allowlisted columns of mc_didar_field_map.
	 *
	 * @var string
	 */
	public const SELECT_COLUMNS = '`local_key`, `didar_key`, `expected_type`, `is_required`, `verified_at`, `created_at`, `updated_at`';

	/**
	 * Queryable database connection.
	 *
	 * @var QueryableDatabaseConnectionInterface
	 */
	private QueryableDatabaseConnectionInterface $connection;

	/**
	 * Non-secret configuration.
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
	 * Lists all stored field maps indexed by local_key in deterministic order.
	 *
	 * @return array<string, DidarFieldMapRecord>
	 */
	public function list_all(): array {
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->config->table_name( 'mc_didar_field_map' );
		$cols  = self::SELECT_COLUMNS;
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` ORDER BY `local_key` ASC"
		);

		$indexed = [];
		foreach ( $rows as $row ) {
			$record                          = DidarFieldMapRecord::from_row( $row );
			$indexed[ $record->local_key() ] = $record;
		}

		return $indexed;
	}

	/**
	 * Finds one map by local_key with optional FOR UPDATE lock.
	 *
	 * @param string $local_key  Canonical local field key.
	 * @param bool   $for_update Whether to lock the row FOR UPDATE.
	 * @return DidarFieldMapRecord|null
	 * @throws DidarFieldMapException When local_key syntax is invalid.
	 */
	public function find_by_local_key( string $local_key, bool $for_update = false ): ?DidarFieldMapRecord {
		$norm_local = DidarFieldMapRecord::validate_local_key( $local_key );
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->config->table_name( 'mc_didar_field_map' );
		$cols  = self::SELECT_COLUMNS;
		$lock  = $for_update ? ' FOR UPDATE' : '';
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `local_key` = ?{$lock}",
			[ $norm_local ]
		);

		return [] === $rows ? null : DidarFieldMapRecord::from_row( $rows[0] );
	}

	/**
	 * Finds one map by Didar technical field key with optional FOR UPDATE lock.
	 *
	 * @param string $didar_key  Didar technical field key.
	 * @param bool   $for_update Whether to lock the row FOR UPDATE.
	 * @return DidarFieldMapRecord|null
	 * @throws DidarFieldMapException When didar_key syntax is invalid.
	 */
	public function find_by_didar_key( string $didar_key, bool $for_update = false ): ?DidarFieldMapRecord {
		$norm_didar = DidarFieldMapRecord::validate_didar_key( $didar_key );
		$this->utc_guard->verify_utc_session( $this->connection );

		$table = $this->config->table_name( 'mc_didar_field_map' );
		$cols  = self::SELECT_COLUMNS;
		$lock  = $for_update ? ' FOR UPDATE' : '';
		$rows  = $this->connection->get_rows(
			"SELECT {$cols} FROM `{$table}` WHERE `didar_key` = ?{$lock}",
			[ $norm_didar ]
		);

		return [] === $rows ? null : DidarFieldMapRecord::from_row( $rows[0] );
	}

	/**
	 * Upserts a validated field map inside the active transaction while enforcing didar_key uniqueness.
	 *
	 * @param string            $local_key     Canonical local key.
	 * @param string            $didar_key     Didar technical field key.
	 * @param string            $expected_type Expected ControlType.
	 * @param bool              $is_required   Required flag.
	 * @param DateTimeImmutable $verified_at   UTC verification timestamp.
	 * @return DidarFieldMapRecord
	 * @throws DidarFieldMapException When inputs fail validation or didar_key is already mapped to another local_key.
	 * @throws DatabaseQueryException When a non-1062 database query failure occurs.
	 */
	public function upsert_map(
		string $local_key,
		string $didar_key,
		string $expected_type,
		bool $is_required,
		DateTimeImmutable $verified_at
	): DidarFieldMapRecord {
		$norm_local   = DidarFieldMapRecord::validate_local_key( $local_key );
		$norm_didar   = DidarFieldMapRecord::validate_didar_key( $didar_key );
		$norm_type    = DidarFieldMapRecord::validate_expected_type( $expected_type );
		$verified_str = InstantCodec::format_db_utc( $verified_at );

		$this->utc_guard->verify_utc_session( $this->connection );

		$existing_didar = $this->find_by_didar_key( $norm_didar, true );
		if ( null !== $existing_didar && $existing_didar->local_key() !== $norm_local ) {
			throw new DidarFieldMapException( 'Didar custom field key is already assigned to another local field.' );
		}

		$table = $this->config->table_name( 'mc_didar_field_map' );

		try {
			$this->connection->execute(
				"INSERT INTO `{$table}` (`local_key`, `didar_key`, `expected_type`, `is_required`, `verified_at`, `created_at`, `updated_at`) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE `didar_key` = VALUES(`didar_key`), `expected_type` = VALUES(`expected_type`), `is_required` = VALUES(`is_required`), `verified_at` = VALUES(`verified_at`), `updated_at` = UTC_TIMESTAMP(6)",
				[
					$norm_local,
					$norm_didar,
					$norm_type,
					$is_required ? 1 : 0,
					$verified_str,
				]
			);
		} catch ( DatabaseQueryException $exception ) {
			if ( 1062 === $exception->getCode() ) {
				throw new DidarFieldMapException(
					'Didar custom field key must be unique across local fields.',
					0,
					$exception // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
				);
			}

			throw $exception;
		}

		$loaded = $this->find_by_local_key( $norm_local );
		if ( null === $loaded ) {
			throw new DidarFieldMapException( 'Failed to load persisted Didar field map.' );
		}

		return $loaded;
	}

	/**
	 * Deletes one mapping row by local_key.
	 *
	 * @param string $local_key Canonical local key.
	 * @return bool True when a row existed and was deleted.
	 * @throws DidarFieldMapException When local_key syntax is invalid.
	 */
	public function delete_by_local_key( string $local_key ): bool {
		$norm_local = DidarFieldMapRecord::validate_local_key( $local_key );
		$this->utc_guard->verify_utc_session( $this->connection );

		$table    = $this->config->table_name( 'mc_didar_field_map' );
		$affected = $this->connection->execute(
			"DELETE FROM `{$table}` WHERE `local_key` = ?",
			[ $norm_local ]
		);

		return 1 === $affected;
	}
}
