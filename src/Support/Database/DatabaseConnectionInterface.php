<?php
/**
 * Database connection abstraction for UTC session enforcement and explicit transactions.
 *
 * @package MahanClinic\Booking\Support\Database
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Database;

/**
 * Minimal database connection contract shared across WordPress $wpdb and mysqli test connections.
 */
interface DatabaseConnectionInterface {

	/**
	 * Executes a SQL statement on the active connection.
	 *
	 * @param string $sql Complete SQL statement.
	 * @return int|bool Affected row count or true on success.
	 * @throws DatabaseQueryException When execution fails.
	 */
	public function query( string $sql );

	/**
	 * Executes a SQL query returning a single scalar value or null.
	 *
	 * @param string $sql Complete SQL statement.
	 * @return string|null Scalar value as string, or null when no row/value exists.
	 * @throws DatabaseQueryException When execution fails.
	 */
	public function get_var( string $sql ): ?string;

	/**
	 * Toggles database error output suppression for optional capability checks and returns the prior state.
	 *
	 * @param bool $suppress Whether to suppress error output.
	 * @return bool Prior suppression state.
	 */
	public function suppress_errors( bool $suppress ): bool;
}
