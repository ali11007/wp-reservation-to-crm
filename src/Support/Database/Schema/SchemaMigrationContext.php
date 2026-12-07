<?php
/**
 * Execution context passed to each explicit schema migration.
 *
 * @package MahanClinic\Booking\Support\Database\Schema
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Database\Schema;

use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\NonSecretConfig;

/**
 * Provides connection, table-name resolution, validated utf8mb4 charset/collate clause, and schema introspector.
 */
final class SchemaMigrationContext {

	/**
	 * Active queryable database connection.
	 *
	 * @var QueryableDatabaseConnectionInterface
	 */
	private QueryableDatabaseConnectionInterface $connection;

	/**
	 * Non-secret plugin configuration.
	 *
	 * @var NonSecretConfig
	 */
	private NonSecretConfig $config;

	/**
	 * Schema introspector bound to the connection.
	 *
	 * @var SchemaIntrospector
	 */
	private SchemaIntrospector $introspector;

	/**
	 * Validated utf8mb4 collation name.
	 *
	 * @var string
	 */
	private string $collation;

	/**
	 * Constructor.
	 *
	 * @param QueryableDatabaseConnectionInterface $connection Active connection.
	 * @param NonSecretConfig                      $config     Non-secret config.
	 * @param string                               $collation  Validated utf8mb4 collation.
	 */
	public function __construct(
		QueryableDatabaseConnectionInterface $connection,
		NonSecretConfig $config,
		string $collation = SchemaPreflight::DEFAULT_UTF8MB4_COLLATION
	) {
		$this->connection   = $connection;
		$this->config       = $config;
		$this->introspector = new SchemaIntrospector( $connection );
		$this->collation    = $collation;
	}

	/**
	 * Returns the queryable database connection.
	 *
	 * @return QueryableDatabaseConnectionInterface
	 */
	public function connection(): QueryableDatabaseConnectionInterface {
		return $this->connection;
	}

	/**
	 * Returns the non-secret plugin config.
	 *
	 * @return NonSecretConfig
	 */
	public function config(): NonSecretConfig {
		return $this->config;
	}

	/**
	 * Returns the schema introspector.
	 *
	 * @return SchemaIntrospector
	 */
	public function introspector(): SchemaIntrospector {
		return $this->introspector;
	}

	/**
	 * Resolves a prefixed allowlisted plugin table name.
	 *
	 * @param string $table_suffix Allowlisted table suffix (e.g. 'mc_doctor_slots').
	 * @return string
	 */
	public function table( string $table_suffix ): string {
		return $this->config->table_name( $table_suffix );
	}

	/**
	 * Returns the validated utf8mb4 collation name.
	 *
	 * @return string
	 */
	public function collation(): string {
		return $this->collation;
	}

	/**
	 * Returns the SQL charset/collation table clause.
	 *
	 * @return string
	 */
	public function charset_collate_clause(): string {
		return 'DEFAULT CHARACTER SET utf8mb4 COLLATE ' . $this->collation;
	}
}
