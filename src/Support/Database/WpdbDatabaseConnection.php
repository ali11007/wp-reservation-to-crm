<?php
/**
 * WordPress $wpdb adapter implementing DatabaseConnectionInterface.
 *
 * @package MahanClinic\Booking\Support\Database
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Database;

use mysqli;
use mysqli_sql_exception;

/**
 * Wraps WordPress $wpdb with exception-based error reporting and MySQL error-code extraction.
 */
final class WpdbDatabaseConnection implements DatabaseConnectionInterface {

	/**
	 * WordPress $wpdb instance or compatible test stub.
	 *
	 * @var object
	 */
	private object $wpdb;

	/**
	 * Local suppression state when the wrapped stub has no suppress_errors() method.
	 *
	 * @var bool
	 */
	private bool $suppressed = false;

	/**
	 * Constructor.
	 *
	 * @param object|null $wpdb Optional $wpdb instance; defaults to global $wpdb.
	 * @throws DatabaseQueryException When no valid $wpdb object is available.
	 */
	public function __construct( ?object $wpdb = null ) {
		$resolved = $wpdb ?? ( $GLOBALS['wpdb'] ?? null );

		if ( ! is_object( $resolved ) || ! method_exists( $resolved, 'query' ) || ! method_exists( $resolved, 'get_var' ) ) {
			throw new DatabaseQueryException( 'WordPress database connection ($wpdb) is unavailable.' );
		}

		$this->wpdb = $resolved;
	}

	/**
	 * Executes a SQL statement via $wpdb->query().
	 *
	 * @param string $sql Complete SQL statement.
	 * @return int|bool
	 * @throws DatabaseQueryException When $wpdb reports failure or throws mysqli_sql_exception.
	 */
	public function query( string $sql ) {
		if ( property_exists( $this->wpdb, 'last_error' ) ) {
			$this->wpdb->last_error = '';
		}

		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Adapter executes pre-prepared or session/transaction SQL statements.
			$result = $this->wpdb->query( $sql );
		} catch ( mysqli_sql_exception $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal database metadata passed into non-output exception.
			throw new DatabaseQueryException(
				'Database query failed.',
				(int) $exception->getCode(),
				$exception->getSqlState(),
				$exception
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		if ( false === $result ) {
			throw $this->build_query_exception( 'Database query failed.' );
		}

		return $result;
	}

	/**
	 * Executes a scalar SQL query via $wpdb->get_var().
	 *
	 * @param string $sql Complete SQL statement.
	 * @return string|null
	 * @throws DatabaseQueryException When $wpdb reports an error or throws mysqli_sql_exception.
	 */
	public function get_var( string $sql ): ?string {
		if ( property_exists( $this->wpdb, 'last_error' ) ) {
			$this->wpdb->last_error = '';
		}

		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Adapter executes pre-prepared or session/transaction SQL statements.
			$result = $this->wpdb->get_var( $sql );
		} catch ( mysqli_sql_exception $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal database metadata passed into non-output exception.
			throw new DatabaseQueryException(
				'Database scalar query failed.',
				(int) $exception->getCode(),
				$exception->getSqlState(),
				$exception
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$last_error = ( property_exists( $this->wpdb, 'last_error' ) && is_string( $this->wpdb->last_error ) )
			? $this->wpdb->last_error
			: '';

		if ( null === $result && '' !== $last_error ) {
			throw $this->build_query_exception( 'Database scalar query failed.' );
		}

		if ( null === $result ) {
			return null;
		}

		return (string) $result;
	}

	/**
	 * Sets error suppression on $wpdb when supported.
	 *
	 * @param bool $suppress Whether to suppress error output.
	 * @return bool Previous suppression state.
	 */
	public function suppress_errors( bool $suppress ): bool {
		if ( method_exists( $this->wpdb, 'suppress_errors' ) ) {
			return (bool) $this->wpdb->suppress_errors( $suppress );
		}

		$previous         = $this->suppressed;
		$this->suppressed = $suppress;

		return $previous;
	}

	/**
	 * Returns the underlying $wpdb object.
	 *
	 * @return object
	 */
	public function wpdb(): object {
		return $this->wpdb;
	}

	/**
	 * Extracts MySQL errno/SQLSTATE from $wpdb->dbh or $wpdb->last_error into a DatabaseQueryException.
	 *
	 * @param string $fallback_message Safe base message when $wpdb has no detail.
	 * @return DatabaseQueryException
	 */
	private function build_query_exception( string $fallback_message ): DatabaseQueryException {
		$error_code = 0;
		$sql_state  = '';
		$message    = $fallback_message;

		if ( property_exists( $this->wpdb, 'dbh' ) && $this->wpdb->dbh instanceof mysqli ) {
			$error_code = (int) $this->wpdb->dbh->errno;
			$sql_state  = (string) $this->wpdb->dbh->sqlstate;
		}

		if ( property_exists( $this->wpdb, 'last_error' ) && is_string( $this->wpdb->last_error ) && '' !== $this->wpdb->last_error ) {
			$message = $this->wpdb->last_error;
		}

		return new DatabaseQueryException( $message, $error_code, $sql_state );
	}
}
