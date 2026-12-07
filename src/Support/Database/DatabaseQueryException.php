<?php
/**
 * Exception representing a failed database query with MySQL/MariaDB error code and SQLSTATE metadata.
 *
 * @package MahanClinic\Booking\Support\Database
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Database;

use RuntimeException;
use Throwable;

/**
 * Captures safe database error codes (such as 1213 deadlock or 1062 duplicate key) for classification.
 */
final class DatabaseQueryException extends RuntimeException {

	/**
	 * MySQL/MariaDB numeric error code (0 when unknown).
	 *
	 * @var int
	 */
	private int $error_code;

	/**
	 * SQLSTATE code (empty string when unknown).
	 *
	 * @var string
	 */
	private string $sql_state;

	/**
	 * Constructor.
	 *
	 * @param string         $message    Safe diagnostic message.
	 * @param int            $error_code MySQL/MariaDB numeric error code.
	 * @param string         $sql_state  SQLSTATE string (e.g. '40001').
	 * @param Throwable|null $previous   Optional underlying exception.
	 */
	public function __construct(
		string $message,
		int $error_code = 0,
		string $sql_state = '',
		?Throwable $previous = null
	) {
		parent::__construct( $message, $error_code, $previous );
		$this->error_code = $error_code;
		$this->sql_state  = $sql_state;
	}

	/**
	 * Returns the MySQL/MariaDB numeric error code.
	 *
	 * @return int
	 */
	public function error_code(): int {
		return $this->error_code;
	}

	/**
	 * Returns the SQLSTATE string.
	 *
	 * @return string
	 */
	public function sql_state(): string {
		return $this->sql_state;
	}
}
