<?php
/**
 * Database schema introspection helper using information_schema (MySQL 5.7+ / MariaDB 10.3+ compatible).
 *
 * @package MahanClinic\Booking\Support\Database\Schema
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Database\Schema;

use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\NonSecretConfig;

/**
 * Queries information_schema for tables, engines, collations, columns, and ordered index definitions without dbDelta().
 */
final class SchemaIntrospector {

	/**
	 * Queryable database connection.
	 *
	 * @var QueryableDatabaseConnectionInterface
	 */
	private QueryableDatabaseConnectionInterface $connection;

	/**
	 * Constructor.
	 *
	 * @param QueryableDatabaseConnectionInterface $connection Active queryable database connection.
	 */
	public function __construct( QueryableDatabaseConnectionInterface $connection ) {
		$this->connection = $connection;
	}

	/**
	 * Checks whether a prefixed table exists in the current database schema.
	 *
	 * @param string $prefixed_table Prefixed table name.
	 * @return bool
	 */
	public function has_table( string $prefixed_table ): bool {
		return null !== $this->table_metadata( $prefixed_table );
	}

	/**
	 * Returns engine and collation metadata for a table in the active schema, or null if absent.
	 *
	 * @param string $prefixed_table Prefixed table name.
	 * @return array{engine:string,collation:string}|null
	 */
	public function table_metadata( string $prefixed_table ): ?array {
		$rows = $this->connection->get_rows(
			'SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
			[ $prefixed_table ]
		);

		if ( [] === $rows ) {
			return null;
		}

		$row = array_change_key_case( $rows[0], CASE_UPPER );

		return [
			'engine'    => (string) ( $row['ENGINE'] ?? '' ),
			'collation' => (string) ( $row['TABLE_COLLATION'] ?? '' ),
		];
	}

	/**
	 * Returns engine and collation metadata for all existing allowlisted plugin tables.
	 *
	 * @param NonSecretConfig $config Non-secret config supplying table prefix and allowlist.
	 * @return array<string, array{engine:string,collation:string}> Keyed by unprefixed table suffix.
	 */
	public function list_plugin_tables_metadata( NonSecretConfig $config ): array {
		$suffixes     = NonSecretConfig::allowed_table_suffixes();
		$placeholders = implode( ', ', array_fill( 0, count( $suffixes ), '?' ) );
		$table_to_sfx = [];
		$params       = [];

		foreach ( $suffixes as $suffix ) {
			$prefixed                  = $config->table_name( $suffix );
			$table_to_sfx[ $prefixed ] = $suffix;
			$params[]                  = $prefixed;
		}

		$rows = $this->connection->get_rows(
			"SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$placeholders})",
			$params
		);

		$metadata = [];
		foreach ( $rows as $raw_row ) {
			$row        = array_change_key_case( $raw_row, CASE_UPPER );
			$table_name = (string) ( $row['TABLE_NAME'] ?? '' );
			if ( isset( $table_to_sfx[ $table_name ] ) ) {
				$metadata[ $table_to_sfx[ $table_name ] ] = [
					'engine'    => (string) ( $row['ENGINE'] ?? '' ),
					'collation' => (string) ( $row['TABLE_COLLATION'] ?? '' ),
				];
			}
		}

		return $metadata;
	}

	/**
	 * Checks whether a column exists on the given prefixed table.
	 *
	 * @param string $prefixed_table Prefixed table name.
	 * @param string $column_name    Column name.
	 * @return bool
	 */
	public function has_column( string $prefixed_table, string $column_name ): bool {
		$columns = $this->column_definitions( $prefixed_table );

		return isset( $columns[ $column_name ] );
	}

	/**
	 * Returns column definitions keyed by column name for a table in the active schema.
	 *
	 * @param string $prefixed_table Prefixed table name.
	 * @return array<string, array{type:string,nullable:bool,default:?string,key:string}>
	 */
	public function column_definitions( string $prefixed_table ): array {
		$rows = $this->connection->get_rows(
			'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_KEY FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION ASC',
			[ $prefixed_table ]
		);

		$columns = [];
		foreach ( $rows as $raw_row ) {
			$row  = array_change_key_case( $raw_row, CASE_UPPER );
			$name = (string) ( $row['COLUMN_NAME'] ?? '' );
			if ( '' === $name ) {
				continue;
			}

			$columns[ $name ] = [
				'type'     => strtolower( (string) ( $row['COLUMN_TYPE'] ?? '' ) ),
				'nullable' => 'YES' === strtoupper( (string) ( $row['IS_NULLABLE'] ?? 'NO' ) ),
				'default'  => array_key_exists( 'COLUMN_DEFAULT', $row ) && null !== $row['COLUMN_DEFAULT']
					? (string) $row['COLUMN_DEFAULT']
					: null,
				'key'      => strtoupper( (string) ( $row['COLUMN_KEY'] ?? '' ) ),
			];
		}

		return $columns;
	}

	/**
	 * Checks whether an index exists on the given prefixed table.
	 *
	 * @param string $prefixed_table Prefixed table name.
	 * @param string $index_name     Index name (e.g. 'PRIMARY', 'public', 'expiry').
	 * @return bool
	 */
	public function has_index( string $prefixed_table, string $index_name ): bool {
		$indexes = $this->index_definitions( $prefixed_table );

		return isset( $indexes[ $index_name ] );
	}

	/**
	 * Returns index definitions (uniqueness and ordered columns) keyed by index name.
	 *
	 * @param string $prefixed_table Prefixed table name.
	 * @return array<string, array{unique:bool,columns:string[]}>
	 */
	public function index_definitions( string $prefixed_table ): array {
		$rows = $this->connection->get_rows(
			'SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME ASC, SEQ_IN_INDEX ASC',
			[ $prefixed_table ]
		);

		$indexes = [];
		foreach ( $rows as $raw_row ) {
			$row   = array_change_key_case( $raw_row, CASE_UPPER );
			$index = (string) ( $row['INDEX_NAME'] ?? '' );
			$col   = (string) ( $row['COLUMN_NAME'] ?? '' );
			if ( '' === $index || '' === $col ) {
				continue;
			}

			if ( ! isset( $indexes[ $index ] ) ) {
				$indexes[ $index ] = [
					'unique'  => 0 === (int) ( $row['NON_UNIQUE'] ?? 1 ),
					'columns' => [],
				];
			}

			$indexes[ $index ]['columns'][] = $col;
		}

		return $indexes;
	}
}
