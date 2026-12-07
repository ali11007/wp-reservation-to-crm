<?php
/**
 * WordPress $wpdb adapter implementing DatabaseConnectionInterface.
 *
 * @package MahanClinic\Booking\Support\Database
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Database;

use InvalidArgumentException;
use mysqli;
use mysqli_sql_exception;

/**
 * Wraps WordPress $wpdb with exception-based error reporting and MySQL error-code extraction.
 */
final class WpdbDatabaseConnection implements QueryableDatabaseConnectionInterface {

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
	 * Executes a SQL query returning associative rows.
	 *
	 * @param string            $sql    SQL query using optional positional '?' placeholders.
	 * @param array<int, mixed> $params Positional scalar/null parameters.
	 * @return array<int, array<string, mixed>>
	 * @throws DatabaseQueryException When execution fails.
	 */
	public function get_rows( string $sql, array $params = [] ): array {
		$prepared = $this->prepare_sql( $sql, $params );

		if ( property_exists( $this->wpdb, 'last_error' ) ) {
			$this->wpdb->last_error = '';
		}

		if ( ! method_exists( $this->wpdb, 'get_results' ) ) {
			throw new DatabaseQueryException( 'WordPress database connection does not support get_results().' );
		}

		$output_type = defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A';

		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared via prepare_sql() above when parameters exist.
			$rows = $this->wpdb->get_results( $prepared, $output_type );
		} catch ( mysqli_sql_exception $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal database metadata passed into non-output exception.
			throw new DatabaseQueryException(
				'Database row query failed.',
				(int) $exception->getCode(),
				$exception->getSqlState(),
				$exception
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$last_error = ( property_exists( $this->wpdb, 'last_error' ) && is_string( $this->wpdb->last_error ) )
			? $this->wpdb->last_error
			: '';

		if ( null === $rows || '' !== $last_error || ! is_array( $rows ) ) {
			throw $this->build_query_exception( 'Database row query failed.' );
		}

		return array_values( $rows );
	}

	/**
	 * Executes a parameterized DML/DDL statement and returns affected row count.
	 *
	 * @param string            $sql    SQL statement using optional positional '?' placeholders.
	 * @param array<int, mixed> $params Positional scalar/null parameters.
	 * @return int
	 * @throws DatabaseQueryException When execution fails.
	 */
	public function execute( string $sql, array $params = [] ): int {
		$prepared = $this->prepare_sql( $sql, $params );
		$result   = $this->query( $prepared );

		if ( is_int( $result ) ) {
			return max( 0, $result );
		}

		return 0;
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

	/**
	 * Binds positional '?' placeholders using $wpdb->prepare() when parameters are provided.
	 *
	 * @param string            $sql    SQL template.
	 * @param array<int, mixed> $params Positional parameters.
	 * @return string Prepared SQL statement.
	 * @throws InvalidArgumentException When placeholder count or parameter type is invalid.
	 * @throws DatabaseQueryException When $wpdb->prepare() is unavailable or fails.
	 */
	private function prepare_sql( string $sql, array $params ): string {
		if ( [] === $params ) {
			return $sql;
		}

		$values       = array_values( $params );
		$param_index  = 0;
		$prepare_args = [];

		$converted = preg_replace_callback(
			"/'(?:\\\\.|[^'])*'|\\?/",
			static function ( array $matches ) use ( $values, &$param_index, &$prepare_args ): string {
				if ( '?' !== $matches[0] ) {
					return str_replace( '%', '%%', $matches[0] );
				}

				if ( ! array_key_exists( $param_index, $values ) ) {
					throw new InvalidArgumentException( 'Too few parameters supplied for SQL placeholders.' );
				}

				$value = $values[ $param_index ];
				++$param_index;

				if ( null === $value ) {
					return 'NULL';
				}

				if ( is_int( $value ) ) {
					$prepare_args[] = $value;
					return '%d';
				}

				if ( is_float( $value ) ) {
					$prepare_args[] = $value;
					return '%f';
				}

				if ( is_bool( $value ) ) {
					$prepare_args[] = $value ? 1 : 0;
					return '%d';
				}

				if ( is_string( $value ) ) {
					$prepare_args[] = $value;
					return '%s';
				}

				throw new InvalidArgumentException( 'Unsupported SQL parameter type.' );
			},
			$sql
		);

		if ( ! is_string( $converted ) || count( $values ) !== $param_index ) {
			throw new InvalidArgumentException( 'SQL placeholder count does not match supplied parameters.' );
		}

		if ( [] === $prepare_args ) {
			return $converted;
		}

		if ( ! method_exists( $this->wpdb, 'prepare' ) ) {
			throw new DatabaseQueryException( 'WordPress database connection does not support prepare().' );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $converted contains validated placeholders derived above.
		$prepared = $this->wpdb->prepare( $converted, $prepare_args );
		if ( ! is_string( $prepared ) || '' === $prepared ) {
			throw new DatabaseQueryException( 'Failed to prepare SQL statement.' );
		}

		return $prepared;
	}
}
