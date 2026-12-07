<?php
/**
 * Unit tests for UtcSessionGuard, TransactionRunner, DeadlockClassifier, and WpdbDatabaseConnection.
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use MahanClinic\Booking\Support\Database\DatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\DatabaseQueryException;
use MahanClinic\Booking\Support\Database\DeadlockClassifier;
use MahanClinic\Booking\Support\Database\DeadlockRetryExhaustedException;
use MahanClinic\Booking\Support\Database\TransactionException;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\Database\UtcSessionException;
use MahanClinic\Booking\Support\Database\UtcSessionGuard;
use MahanClinic\Booking\Support\Database\WpdbDatabaseConnection;
use RuntimeException;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies IMP-003 UTC session enforcement (TZ-03), rollback on error, and single deadlock retry.
 */
final class TransactionAndUtcGuardTest extends TestCase {

	/**
	 * Verifies UTC session is set and verified before START TRANSACTION, callback runs, and COMMIT succeeds.
	 */
	public function test_transaction_verifies_utc_session_sets_isolation_and_commits(): void {
		$conn   = $this->create_fake_connection( '+00:00' );
		$runner = new TransactionRunner( $conn );

		$result = $runner->run(
			static function ( DatabaseConnectionInterface $tx_conn ): string {
				$tx_conn->query( 'UPDATE wp_mc_doctor_slots SET enabled = 0' );
				return 'committed_ok';
			}
		);

		$this->assertSame( 'committed_ok', $result );
		$this->assertSame(
			[
				"SET time_zone = '+00:00'",
				'SELECT @@session.time_zone',
				'SET TRANSACTION ISOLATION LEVEL READ COMMITTED',
				'START TRANSACTION',
				'UPDATE wp_mc_doctor_slots SET enabled = 0',
				'COMMIT',
			],
			$conn->executed_sql
		);
	}

	/**
	 * Verifies TZ-03: non-UTC session timezone that cannot be updated prevents START TRANSACTION and any write.
	 */
	public function test_tz03_non_utc_session_prevents_transaction_and_writes(): void {
		// Simulate server ignoring SET time_zone and staying in +03:30.
		$conn   = $this->create_fake_connection( '+03:30', false );
		$runner = new TransactionRunner( $conn );

		$callback_invoked = false;

		try {
			$runner->run(
				static function () use ( &$callback_invoked ): void {
					$callback_invoked = true;
				}
			);
			$this->fail( 'Expected UtcSessionException when @@session.time_zone is not +00:00.' );
		} catch ( UtcSessionException $exception ) {
			$this->assertStringContainsString( '+00:00', $exception->getMessage() );
		}

		$this->assertFalse( $callback_invoked );
		$this->assertSame(
			[
				"SET time_zone = '+00:00'",
				'SELECT @@session.time_zone',
			],
			$conn->executed_sql
		);
	}

	/**
	 * Verifies TZ-03: failing SET time_zone = '+00:00' prevents any transaction or write.
	 */
	public function test_tz03_failed_set_time_zone_prevents_transaction_and_writes(): void {
		$conn                    = $this->create_fake_connection( '+03:30' );
		$conn->fail_set_timezone = true;
		$runner                  = new TransactionRunner( $conn );

		$callback_invoked = false;

		try {
			$runner->run(
				static function () use ( &$callback_invoked ): void {
					$callback_invoked = true;
				}
			);
			$this->fail( 'Expected UtcSessionException when SET time_zone fails.' );
		} catch ( UtcSessionException $exception ) {
			$this->assertNotEmpty( $exception->getMessage() );
		}

		$this->assertFalse( $callback_invoked );
		$this->assertSame( [ "SET time_zone = '+00:00'" ], $conn->executed_sql );
	}

	/**
	 * Verifies forced non-deadlock error rolls back immediately and does not retry.
	 */
	public function test_forced_error_rolls_back_without_retry(): void {
		$conn     = $this->create_fake_connection( '+00:00' );
		$runner   = new TransactionRunner( $conn );
		$attempts = 0;

		try {
			$runner->run(
				static function ( DatabaseConnectionInterface $tx_conn ) use ( &$attempts ): void {
					++$attempts;
					$tx_conn->query( 'INSERT INTO wp_mc_slot_holds VALUES (1)' );
					throw new DatabaseQueryException( 'Duplicate entry', 1062, '23000' );
				}
			);
			$this->fail( 'Expected DatabaseQueryException to propagate after rollback.' );
		} catch ( DatabaseQueryException $exception ) {
			$this->assertTrue( DeadlockClassifier::is_duplicate_key( $exception ) );
			$this->assertFalse( DeadlockClassifier::is_deadlock( $exception ) );
		}

		$this->assertSame( 1, $attempts );
		$this->assertContains( 'ROLLBACK', $conn->executed_sql );
		$this->assertNotContains( 'COMMIT', $conn->executed_sql );
	}

	/**
	 * Verifies a single deadlock (1213 / SQLSTATE 40001) rolls back and retries exactly once to success.
	 */
	public function test_deadlock_rolls_back_and_retries_once_to_commit(): void {
		$conn     = $this->create_fake_connection( '+00:00' );
		$runner   = new TransactionRunner( $conn );
		$attempts = 0;

		$result = $runner->run(
			static function ( DatabaseConnectionInterface $tx_conn ) use ( &$attempts ): string {
				++$attempts;
				$tx_conn->query( 'SELECT * FROM wp_mc_doctor_slots FOR UPDATE' );

				if ( 1 === $attempts ) {
					throw new DatabaseQueryException(
						'Deadlock found when trying to get lock; try restarting transaction',
						1213,
						'40001'
					);
				}

				$tx_conn->query( 'UPDATE wp_mc_doctor_slots SET state = "booked"' );
				return 'retried_ok';
			}
		);

		$this->assertSame( 'retried_ok', $result );
		$this->assertSame( 2, $attempts );

		$counts = array_count_values( $conn->executed_sql );
		$this->assertSame( 2, $counts["SET time_zone = '+00:00'"] );
		$this->assertSame( 2, $counts['SELECT @@session.time_zone'] );
		$this->assertSame( 2, $counts['START TRANSACTION'] );
		$this->assertSame( 1, $counts['ROLLBACK'] );
		$this->assertSame( 1, $counts['COMMIT'] );
	}

	/**
	 * Verifies a second consecutive deadlock fails with DeadlockRetryExhaustedException after only one retry.
	 */
	public function test_second_deadlock_exhausts_single_retry_and_rolls_back(): void {
		$conn     = $this->create_fake_connection( '+00:00' );
		$runner   = new TransactionRunner( $conn );
		$attempts = 0;

		try {
			$runner->run(
				static function () use ( &$attempts ): void {
					++$attempts;
					throw new DatabaseQueryException( 'Deadlock found', 1213, '40001' );
				}
			);
			$this->fail( 'Expected DeadlockRetryExhaustedException after second deadlock.' );
		} catch ( DeadlockRetryExhaustedException $exception ) {
			$this->assertTrue( DeadlockClassifier::is_deadlock( $exception ) );
		}

		$this->assertSame( 2, $attempts );
		$counts = array_count_values( $conn->executed_sql );
		$this->assertSame( 2, $counts['START TRANSACTION'] );
		$this->assertSame( 2, $counts['ROLLBACK'] );
		$this->assertArrayNotHasKey( 'COMMIT', $counts );
	}

	/**
	 * Verifies lock-wait timeout (1205) is not treated as a deadlock retry and rolls back once.
	 */
	public function test_lock_wait_timeout_is_not_retried(): void {
		$conn     = $this->create_fake_connection( '+00:00' );
		$runner   = new TransactionRunner( $conn );
		$attempts = 0;

		try {
			$runner->run(
				static function () use ( &$attempts ): void {
					++$attempts;
					throw new DatabaseQueryException( 'Lock wait timeout exceeded', 1205, 'HY000' );
				}
			);
			$this->fail( 'Expected DatabaseQueryException on 1205.' );
		} catch ( DatabaseQueryException $exception ) {
			$this->assertTrue( DeadlockClassifier::is_lock_wait_timeout( $exception ) );
			$this->assertFalse( DeadlockClassifier::is_deadlock( $exception ) );
		}

		$this->assertSame( 1, $attempts );
	}

	/**
	 * Verifies nested TransactionRunner::run() calls are rejected to avoid implicit MySQL commits.
	 */
	public function test_nested_transactions_are_rejected(): void {
		$conn   = $this->create_fake_connection( '+00:00' );
		$runner = new TransactionRunner( $conn );

		try {
			$runner->run(
				static function () use ( $runner ): void {
					$runner->run(
						static function (): void {
						}
					);
				}
			);
			$this->fail( 'Expected TransactionException for nested transaction.' );
		} catch ( TransactionException $exception ) {
			$this->assertStringContainsString( 'Nested', $exception->getMessage() );
		}

		$counts = array_count_values( $conn->executed_sql );
		$this->assertSame( 1, $counts['START TRANSACTION'] );
		$this->assertSame( 1, $counts['ROLLBACK'] );
	}

	/**
	 * Verifies fallback to default isolation level when host restricts SET TRANSACTION ISOLATION LEVEL.
	 */
	public function test_restricted_isolation_level_falls_back_safely(): void {
		$conn                         = $this->create_fake_connection( '+00:00' );
		$conn->fail_isolation_setting = true;
		$runner                       = new TransactionRunner( $conn );

		$result = $runner->run(
			static function (): int {
				return 42;
			}
		);

		$this->assertSame( 42, $result );
		$this->assertContains( 'COMMIT', $conn->executed_sql );
	}

	/**
	 * Verifies WpdbDatabaseConnection adapter integrates with TransactionRunner and detects $wpdb errors.
	 */
	public function test_wpdb_adapter_executes_utc_guarded_transaction_and_detects_deadlock_message(): void {
		$wpdb_stub = new class() {
			/**
			 * Recorded queries.
			 *
			 * @var string[]
			 */
			public array $queries = [];

			/**
			 * Last error string.
			 *
			 * @var string
			 */
			public string $last_error = '';

			/**
			 * Session timezone value.
			 *
			 * @var string
			 */
			private string $tz = '+03:30';

			/**
			 * Fails the first write once to simulate deadlock.
			 *
			 * @var bool
			 */
			private bool $fail_once = true;

			/**
			 * Simulates $wpdb->query().
			 *
			 * @param string $sql SQL string.
			 * @return int|bool
			 */
			public function query( string $sql ) {
				$this->queries[] = $sql;
				if ( "SET time_zone = '+00:00'" === $sql ) {
					$this->tz = '+00:00';
					return true;
				}
				if ( 'UPDATE wp_mc_doctor_slots SET enabled = 1' === $sql && $this->fail_once ) {
					$this->fail_once  = false;
					$this->last_error = 'Deadlock found when trying to get lock; try restarting transaction';
					return false;
				}
				return 1;
			}

			/**
			 * Simulates $wpdb->get_var().
			 *
			 * @param string $sql SQL string.
			 * @return string|null
			 */
			public function get_var( string $sql ): ?string {
				$this->queries[] = $sql;
				if ( 'SELECT @@session.time_zone' === $sql ) {
					return $this->tz;
				}
				return null;
			}
		};

		$runner = TransactionRunner::from_wpdb( $wpdb_stub );
		$out    = $runner->run(
			static function ( DatabaseConnectionInterface $conn ): string {
				$conn->query( 'UPDATE wp_mc_doctor_slots SET enabled = 1' );
				return 'wpdb_ok';
			}
		);

		$this->assertSame( 'wpdb_ok', $out );
		$this->assertContains( 'ROLLBACK', $wpdb_stub->queries );
		$this->assertContains( 'COMMIT', $wpdb_stub->queries );
	}

	/**
	 * Verifies UtcSessionGuard::verify_utc_session() rejects null or non-UTC session timezones.
	 */
	public function test_utc_guard_verify_rejects_non_utc(): void {
		$conn  = $this->create_fake_connection( 'SYSTEM', false );
		$guard = new UtcSessionGuard();

		$this->expectException( UtcSessionException::class );
		$guard->verify_utc_session( $conn );
	}

	/**
	 * Builds a deterministic fake DatabaseConnectionInterface for unit tests.
	 *
	 * @param string $initial_tz          Initial session timezone.
	 * @param bool   $allow_tz_update     Whether SET time_zone = '+00:00' changes session timezone.
	 * @return object
	 */
	private function create_fake_connection( string $initial_tz, bool $allow_tz_update = true ): object {
		return new class( $initial_tz, $allow_tz_update ) implements DatabaseConnectionInterface {
			/**
			 * Executed SQL log.
			 *
			 * @var string[]
			 */
			public array $executed_sql = [];

			/**
			 * Flag to fail SET time_zone.
			 *
			 * @var bool
			 */
			public bool $fail_set_timezone = false;

			/**
			 * Flag to fail SET TRANSACTION ISOLATION LEVEL.
			 *
			 * @var bool
			 */
			public bool $fail_isolation_setting = false;

			/**
			 * Current session timezone.
			 *
			 * @var string
			 */
			private string $tz;

			/**
			 * Whether SET time_zone mutates $this->tz.
			 *
			 * @var bool
			 */
			private bool $allow_tz_update;

			/**
			 * Suppression state.
			 *
			 * @var bool
			 */
			private bool $suppressed = false;

			/**
			 * Constructor.
			 *
			 * @param string $initial_tz      Initial timezone.
			 * @param bool   $allow_tz_update Whether SET time_zone updates timezone.
			 */
			public function __construct( string $initial_tz, bool $allow_tz_update ) {
				$this->tz              = $initial_tz;
				$this->allow_tz_update = $allow_tz_update;
			}

			/**
			 * Records query execution.
			 *
			 * @param string $sql SQL statement.
			 * @return int|bool
			 * @throws DatabaseQueryException On configured simulated failures.
			 */
			public function query( string $sql ) {
				$this->executed_sql[] = $sql;

				if ( "SET time_zone = '+00:00'" === $sql ) {
					if ( $this->fail_set_timezone ) {
						throw new DatabaseQueryException( 'Permission denied for time_zone.', 1227, '42000' );
					}
					if ( $this->allow_tz_update ) {
						$this->tz = '+00:00';
					}
					return true;
				}

				if ( 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED' === $sql && $this->fail_isolation_setting ) {
					throw new DatabaseQueryException( 'Access denied.', 1227, '42000' );
				}

				return true;
			}

			/**
			 * Records scalar query execution.
			 *
			 * @param string $sql SQL statement.
			 * @return string|null
			 */
			public function get_var( string $sql ): ?string {
				$this->executed_sql[] = $sql;

				if ( 'SELECT @@session.time_zone' === $sql ) {
					return $this->tz;
				}

				return null;
			}

			/**
			 * Toggles suppression.
			 *
			 * @param bool $suppress Suppress flag.
			 * @return bool
			 */
			public function suppress_errors( bool $suppress ): bool {
				$prev             = $this->suppressed;
				$this->suppressed = $suppress;
				return $prev;
			}
		};
	}
}
