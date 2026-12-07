<?php
/**
 * Direct mysqli adapter implementing DatabaseConnectionInterface for integration tests and standalone DB paths.
 *
 * @package MahanClinic\Booking\Support\Database
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Database;

use mysqli;
use mysqli_result;
use mysqli_sql_exception;

/**
 * Wraps a mysqli connection with consistent DatabaseQueryException reporting.
 */
final class MysqliDatabaseConnection implements DatabaseConnectionInterface {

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
}
