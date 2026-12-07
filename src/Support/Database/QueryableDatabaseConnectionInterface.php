<?php
/**
 * Extended database connection contract supporting parameterized row queries and statements.
 *
 * @package MahanClinic\Booking\Support\Database
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Database;

/**
 * Adds parameterized row retrieval and statement execution without breaking existing DatabaseConnectionInterface stubs.
 */
interface QueryableDatabaseConnectionInterface extends DatabaseConnectionInterface {

	/**
	 * Executes a SQL query returning associative rows.
	 *
	 * @param string            $sql    SQL query using optional positional '?' placeholders.
	 * @param array<int, mixed> $params Positional scalar/null parameters matching '?' placeholders.
	 * @return array<int, array<string, mixed>>
	 * @throws DatabaseQueryException When execution fails.
	 */
	public function get_rows( string $sql, array $params = [] ): array;

	/**
	 * Executes a parameterized DML/DDL statement and returns affected row count (or 0 for DDL).
	 *
	 * @param string            $sql    SQL statement using optional positional '?' placeholders.
	 * @param array<int, mixed> $params Positional scalar/null parameters matching '?' placeholders.
	 * @return int
	 * @throws DatabaseQueryException When execution fails.
	 */
	public function execute( string $sql, array $params = [] ): int;
}
