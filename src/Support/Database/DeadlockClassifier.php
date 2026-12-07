<?php
/**
 * Classifies MySQL/MariaDB database exceptions into deadlock, lock-wait timeout, and duplicate-key categories.
 *
 * @package MahanClinic\Booking\Support\Database
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Database;

use mysqli_sql_exception;
use PDOException;
use Throwable;

/**
 * Inspects exception chains for MySQL/MariaDB concurrency and uniqueness error codes.
 */
final class DeadlockClassifier {

	/**
	 * MySQL/MariaDB ER_LOCK_DEADLOCK error number.
	 *
	 * @var int
	 */
	public const MYSQL_ERR_DEADLOCK = 1213;

	/**
	 * MySQL/MariaDB ER_LOCK_WAIT_TIMEOUT error number.
	 *
	 * @var int
	 */
	public const MYSQL_ERR_LOCK_WAIT_TIMEOUT = 1205;

	/**
	 * MySQL/MariaDB ER_DUP_ENTRY error number.
	 *
	 * @var int
	 */
	public const MYSQL_ERR_DUP_ENTRY = 1062;

	/**
	 * ANSI SQLSTATE serialization/deadlock code.
	 *
	 * @var string
	 */
	public const SQLSTATE_DEADLOCK = '40001';

	/**
	 * Determines whether the throwable or any wrapped cause represents a database deadlock (1213 / SQLSTATE 40001).
	 *
	 * @param Throwable $throwable Exception raised during transaction execution or commit.
	 * @return bool
	 */
	public static function is_deadlock( Throwable $throwable ): bool {
		$current = $throwable;

		while ( null !== $current ) {
			if ( $current instanceof DatabaseQueryException ) {
				if ( self::MYSQL_ERR_DEADLOCK === $current->error_code() || self::SQLSTATE_DEADLOCK === $current->sql_state() ) {
					return true;
				}
			}

			if ( $current instanceof mysqli_sql_exception ) {
				if ( self::MYSQL_ERR_DEADLOCK === (int) $current->getCode() || self::SQLSTATE_DEADLOCK === $current->getSqlState() ) {
					return true;
				}
			}

			if ( $current instanceof PDOException ) {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Standard PHP PDOException::$errorInfo property.
				$error_info  = $current->errorInfo;
				$driver_code = is_array( $error_info ) && isset( $error_info[1] ) ? (int) $error_info[1] : 0;
				if ( self::SQLSTATE_DEADLOCK === (string) $current->getCode() || self::MYSQL_ERR_DEADLOCK === $driver_code ) {
					return true;
				}
			}

			if ( self::MYSQL_ERR_DEADLOCK === (int) $current->getCode() ) {
				return true;
			}

			if ( false !== stripos( $current->getMessage(), 'Deadlock found when trying to get lock' ) ) {
				return true;
			}

			$current = $current->getPrevious();
		}

		return false;
	}

	/**
	 * Determines whether the throwable or any wrapped cause represents a duplicate-key error (1062).
	 *
	 * @param Throwable $throwable Exception raised during write execution.
	 * @return bool
	 */
	public static function is_duplicate_key( Throwable $throwable ): bool {
		$current = $throwable;

		while ( null !== $current ) {
			if ( $current instanceof DatabaseQueryException && self::MYSQL_ERR_DUP_ENTRY === $current->error_code() ) {
				return true;
			}

			if ( $current instanceof mysqli_sql_exception && self::MYSQL_ERR_DUP_ENTRY === (int) $current->getCode() ) {
				return true;
			}

			if ( $current instanceof PDOException ) {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Standard PHP PDOException::$errorInfo property.
				$error_info  = $current->errorInfo;
				$driver_code = is_array( $error_info ) && isset( $error_info[1] ) ? (int) $error_info[1] : 0;
				if ( self::MYSQL_ERR_DUP_ENTRY === $driver_code ) {
					return true;
				}
			}

			if ( self::MYSQL_ERR_DUP_ENTRY === (int) $current->getCode() ) {
				return true;
			}

			if ( false !== stripos( $current->getMessage(), 'Duplicate entry' ) ) {
				return true;
			}

			$current = $current->getPrevious();
		}

		return false;
	}

	/**
	 * Determines whether the throwable or any wrapped cause represents a lock-wait timeout (1205).
	 *
	 * @param Throwable $throwable Exception raised during lock acquisition.
	 * @return bool
	 */
	public static function is_lock_wait_timeout( Throwable $throwable ): bool {
		$current = $throwable;

		while ( null !== $current ) {
			if ( $current instanceof DatabaseQueryException && self::MYSQL_ERR_LOCK_WAIT_TIMEOUT === $current->error_code() ) {
				return true;
			}

			if ( $current instanceof mysqli_sql_exception && self::MYSQL_ERR_LOCK_WAIT_TIMEOUT === (int) $current->getCode() ) {
				return true;
			}

			if ( self::MYSQL_ERR_LOCK_WAIT_TIMEOUT === (int) $current->getCode() ) {
				return true;
			}

			$current = $current->getPrevious();
		}

		return false;
	}
}
