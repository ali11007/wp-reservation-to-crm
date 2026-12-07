<?php
/**
 * Explicit database transaction and single-deadlock-retry wrapper (HOLD / TZ §1).
 *
 * @package MahanClinic\Booking\Support\Database
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Database;

use Throwable;

/**
 * Runs callbacks inside START TRANSACTION / COMMIT with verified UTC session, rollback on error, and one deadlock retry.
 */
final class TransactionRunner {

	/**
	 * Maximum number of deadlock retries allowed per transaction invocation (HOLD / IMP-003).
	 *
	 * @var int
	 */
	public const MAX_DEADLOCK_RETRIES = 1;

	/**
	 * Database connection used for all statements in the transaction.
	 *
	 * @var DatabaseConnectionInterface
	 */
	private DatabaseConnectionInterface $connection;

	/**
	 * UTC session guard executed before every transaction attempt.
	 *
	 * @var UtcSessionGuard
	 */
	private UtcSessionGuard $utc_guard;

	/**
	 * Whether to attempt per-transaction READ COMMITTED isolation before START TRANSACTION.
	 *
	 * @var bool
	 */
	private bool $prefer_read_committed;

	/**
	 * Tracks whether a transaction is currently active on this runner to prevent accidental nesting.
	 *
	 * @var bool
	 */
	private bool $in_transaction = false;

	/**
	 * Constructor.
	 *
	 * @param DatabaseConnectionInterface $connection            Active database connection.
	 * @param UtcSessionGuard|null        $utc_guard             Optional UTC session guard override.
	 * @param bool                        $prefer_read_committed Attempt READ COMMITTED when permitted by host.
	 */
	public function __construct(
		DatabaseConnectionInterface $connection,
		?UtcSessionGuard $utc_guard = null,
		bool $prefer_read_committed = true
	) {
		$this->connection            = $connection;
		$this->utc_guard             = $utc_guard ?? new UtcSessionGuard();
		$this->prefer_read_committed = $prefer_read_committed;
	}

	/**
	 * Convenience factory wrapping WordPress $wpdb.
	 *
	 * @param object|null $wpdb                  Optional $wpdb override.
	 * @param bool        $prefer_read_committed Attempt READ COMMITTED when permitted by host.
	 * @return self
	 */
	public static function from_wpdb( ?object $wpdb = null, bool $prefer_read_committed = true ): self {
		return new self( new WpdbDatabaseConnection( $wpdb ), new UtcSessionGuard(), $prefer_read_committed );
	}

	/**
	 * Executes a callable inside an explicit UTC-verified database transaction.
	 *
	 * Verifies @@session.time_zone='+00:00' before starting any transaction, rolls back on every error,
	 * and retries a database deadlock at most once from step 1.
	 *
	 * @template T
	 * @param callable(DatabaseConnectionInterface): T $callback Transactional unit of work.
	 * @return mixed Callback return value.
	 * @throws TransactionException            When starting, nesting, or completing a transaction fails (including exhausted deadlock retry).
	 * @throws DeadlockRetryExhaustedException When a deadlock occurs again on the single retry.
	 * @throws Throwable                       Any non-deadlock error thrown by the callback or UTC guard after rollback.
	 */
	public function run( callable $callback ) {
		if ( $this->in_transaction ) {
			throw new TransactionException( 'Nested scheduling transactions are not supported.' );
		}

		for ( $attempt = 0; $attempt <= self::MAX_DEADLOCK_RETRIES; $attempt++ ) {
			// Verify UTC session on every attempt before any transaction or write starts.
			$this->utc_guard->ensure_utc_session( $this->connection );

			if ( $this->prefer_read_committed ) {
				$this->try_set_read_committed();
			}

			try {
				$this->connection->query( 'START TRANSACTION' );
			} catch ( Throwable $exception ) {
				throw new TransactionException(
					'Failed to start database transaction.',
					0,
					$exception // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous exception chaining for internal handling.
				);
			}

			$this->in_transaction = true;

			try {
				$result = $callback( $this->connection );
				$this->connection->query( 'COMMIT' );
				$this->in_transaction = false;

				return $result;
			} catch ( Throwable $exception ) {
				$this->safe_rollback();
				$this->in_transaction = false;

				if ( DeadlockClassifier::is_deadlock( $exception ) ) {
					if ( $attempt < self::MAX_DEADLOCK_RETRIES ) {
						continue;
					}

					throw new DeadlockRetryExhaustedException(
						'Database transaction deadlocked after maximum single retry.',
						0,
						$exception // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous exception chaining for internal handling.
					);
				}

				throw $exception;
			}
		}

		throw new TransactionException( 'Transaction execution terminated unexpectedly.' );
	}

	/**
	 * Best-effort per-transaction READ COMMITTED isolation level; falls back to InnoDB default if restricted.
	 *
	 * @return void
	 */
	private function try_set_read_committed(): void {
		$previous = $this->connection->suppress_errors( true );

		try {
			$this->connection->query( 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED' );
		} catch ( Throwable $exception ) {
			unset( $exception );
		} finally {
			$this->connection->suppress_errors( $previous );
		}
	}

	/**
	 * Rolls back the current transaction while suppressing secondary rollback errors that would mask the cause.
	 *
	 * @return void
	 */
	private function safe_rollback(): void {
		try {
			$this->connection->query( 'ROLLBACK' );
		} catch ( Throwable $rollback_exception ) {
			unset( $rollback_exception );
		}
	}
}
