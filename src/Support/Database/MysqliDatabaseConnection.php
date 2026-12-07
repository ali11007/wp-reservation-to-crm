<?php
/**
 * Direct mysqli adapter implementing DatabaseConnectionInterface for integration tests and standalone DB paths.
 *
 * @package MahanClinic\Booking\Support\Database
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Database;

use InvalidArgumentException;
use mysqli;
use mysqli_result;
use mysqli_sql_exception;

/**
 * Wraps a mysqli connection with consistent DatabaseQueryException reporting.
 */
final class MysqliDatabaseConnection implements QueryableDatabaseConnectionInterface {

	/**
	 * Active mysqli connection.
	 *
	 * @var mysqli
	 */
	private mysqli $connection;

	/**
	 * Error suppression state.
	 *
	 * @var bool
	 */
	private bool $suppressed = false;

	/**
	 * Constructor.
	 *
	 * @param mysqli $connection Active mysqli connection.
	 */
	public function __construct( mysqli $connection ) {
		$this->connection = $connection;
	}

	/**
	 * Executes a SQL statement on the mysqli connection.
	 *
	 * @param string $sql Complete SQL statement.
	 * @return int|bool
	 * @throws DatabaseQueryException When execution fails.
	 */
	public function query( string $sql ) {
		try {
			$result = $this->connection->query( $sql );
		} catch ( mysqli_sql_exception $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal database error metadata preserved for deadlock classification.
			throw new DatabaseQueryException(
				$exception->getMessage(),
				(int) $exception->getCode(),
				$exception->getSqlState(),
				$exception
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		if ( false === $result ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal database error metadata preserved for deadlock classification.
			throw new DatabaseQueryException(
				'' !== $this->connection->error ? $this->connection->error : 'MySQL query failed.',
				(int) $this->connection->errno,
				(string) $this->connection->sqlstate
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		if ( $result instanceof mysqli_result ) {
			$result->free();
			return true;
		}

		return $this->connection->affected_rows;
	}

	/**
	 * Executes a SQL query and returns the first column of the first row as string, or null.
	 *
	 * @param string $sql Complete SQL statement.
	 * @return string|null
	 * @throws DatabaseQueryException When execution fails.
	 */
	public function get_var( string $sql ): ?string {
		try {
			$result = $this->connection->query( $sql );
		} catch ( mysqli_sql_exception $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal database error metadata preserved for deadlock classification.
			throw new DatabaseQueryException(
				$exception->getMessage(),
				(int) $exception->getCode(),
				$exception->getSqlState(),
				$exception
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		if ( false === $result ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal database error metadata preserved for deadlock classification.
			throw new DatabaseQueryException(
				'' !== $this->connection->error ? $this->connection->error : 'MySQL scalar query failed.',
				(int) $this->connection->errno,
				(string) $this->connection->sqlstate
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		if ( ! $result instanceof mysqli_result ) {
			return null;
		}

		$row = $result->fetch_row();
		$result->free();

		if ( ! is_array( $row ) || ! array_key_exists( 0, $row ) || null === $row[0] ) {
			return null;
		}

		return (string) $row[0];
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
		if ( [] === $params ) {
			try {
				$result = $this->connection->query( $sql );
			} catch ( mysqli_sql_exception $exception ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal database error metadata preserved for diagnostics.
				throw new DatabaseQueryException(
					$exception->getMessage(),
					(int) $exception->getCode(),
					$exception->getSqlState(),
					$exception
				);
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}

			if ( false === $result ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal database error metadata preserved for diagnostics.
				throw new DatabaseQueryException(
					'' !== $this->connection->error ? $this->connection->error : 'MySQL row query failed.',
					(int) $this->connection->errno,
					(string) $this->connection->sqlstate
				);
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}

			if ( ! $result instanceof mysqli_result ) {
				return [];
			}

			$rows = $result->fetch_all( MYSQLI_ASSOC );
			$result->free();

			return $rows;
		}

		$stmt = $this->prepare_and_execute( $sql, $params );
		$res  = $stmt->get_result();
		$rows = $res instanceof mysqli_result ? $res->fetch_all( MYSQLI_ASSOC ) : [];
		if ( $res instanceof mysqli_result ) {
			$res->free();
		}
		$stmt->close();

		return $rows;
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
		if ( [] === $params ) {
			$result = $this->query( $sql );

			return is_int( $result ) ? max( 0, $result ) : 0;
		}

		$stmt     = $this->prepare_and_execute( $sql, $params );
		$affected = max( 0, (int) $stmt->affected_rows );
		$stmt->close();

		return $affected;
	}

	/**
	 * Tracks error suppression state.
	 *
	 * @param bool $suppress Whether to suppress error output.
	 * @return bool Previous suppression state.
	 */
	public function suppress_errors( bool $suppress ): bool {
		$previous         = $this->suppressed;
		$this->suppressed = $suppress;

		return $previous;
	}

	/**
	 * Returns the underlying mysqli instance.
	 *
	 * @return mysqli
	 */
	public function mysqli(): mysqli {
		return $this->connection;
	}

	/**
	 * Prepares and executes a mysqli_stmt with typed positional bindings.
	 *
	 * @param string            $sql    SQL statement with '?' placeholders.
	 * @param array<int, mixed> $params Positional scalar/null parameters.
	 * @return \mysqli_stmt
	 * @throws InvalidArgumentException When parameter types are unsupported.
	 * @throws DatabaseQueryException When prepare or execute fails.
	 */
	private function prepare_and_execute( string $sql, array $params ): \mysqli_stmt {
		$types  = '';
		$values = [];

		foreach ( array_values( $params ) as $param ) {
			if ( is_int( $param ) ) {
				$types   .= 'i';
				$values[] = $param;
			} elseif ( is_float( $param ) ) {
				$types   .= 'd';
				$values[] = $param;
			} elseif ( is_bool( $param ) ) {
				$types   .= 'i';
				$values[] = $param ? 1 : 0;
			} elseif ( is_string( $param ) || null === $param ) {
				$types   .= 's';
				$values[] = $param;
			} else {
				throw new InvalidArgumentException( 'Unsupported SQL parameter type.' );
			}
		}

		try {
			$stmt = $this->connection->prepare( $sql );
			if ( false === $stmt ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal database error metadata preserved for diagnostics.
				throw new DatabaseQueryException(
					'' !== $this->connection->error ? $this->connection->error : 'Failed to prepare SQL statement.',
					(int) $this->connection->errno,
					(string) $this->connection->sqlstate
				);
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}

			if ( '' !== $types ) {
				$stmt->bind_param( $types, ...$values );
			}

			if ( ! $stmt->execute() ) {
				$message = '' !== $stmt->error ? $stmt->error : 'Failed to execute prepared SQL statement.';
				$errno   = (int) $stmt->errno;
				$state   = (string) $stmt->sqlstate;
				$stmt->close();

				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal database error metadata preserved for diagnostics.
				throw new DatabaseQueryException( $message, $errno, $state );
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}

			return $stmt;
		} catch ( mysqli_sql_exception $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal database error metadata preserved for diagnostics.
			throw new DatabaseQueryException(
				$exception->getMessage(),
				(int) $exception->getCode(),
				$exception->getSqlState(),
				$exception
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}
}
