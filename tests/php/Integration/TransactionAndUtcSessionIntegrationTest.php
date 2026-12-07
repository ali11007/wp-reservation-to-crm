<?php
/**
 * Database integration tests for UtcSessionGuard and TransactionRunner against real InnoDB connections.
 *
 * @package MahanClinic\Booking\Tests\Integration
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Integration;

use MahanClinic\Booking\Support\Database\DatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\MysqliDatabaseConnection;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\Database\UtcSessionException;
use MahanClinic\Booking\Support\Database\UtcSessionGuard;
use MahanClinic\Booking\Tests\Support\DatabaseTestConnectionFactory;
use mysqli;
use mysqli_sql_exception;
use RuntimeException;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies TZ-03 UTC session enforcement and real InnoDB rollback on two independent connections.
 */
final class TransactionAndUtcSessionIntegrationTest extends TestCase {

	/**
	 * First independent database connection.
	 *
	 * @var mysqli|null
	 */
	private ?mysqli $conn_a = null;

	/**
	 * Second independent database connection.
	 *
	 * @var mysqli|null
	 */
	private ?mysqli $conn_b = null;

	/**
	 * Integration test table name.
	 *
	 * @var string
	 */
	private string $table_name = 'mc_tx_guard_smoke';

	/**
	 * Opens two independent connections and creates a fresh InnoDB test table.
	 */
	protected function set_up(): void {
		parent::set_up();

		[ $this->conn_a, $this->conn_b ] = DatabaseTestConnectionFactory::open_pair();

		$this->conn_a->query( "DROP TABLE IF EXISTS `{$this->table_name}`" );
		$this->conn_a->query(
			"CREATE TABLE `{$this->table_name}` (
				id INT UNSIGNED NOT NULL PRIMARY KEY,
				state_value VARCHAR(32) NOT NULL
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
		);
		$this->conn_a->query( "INSERT INTO `{$this->table_name}` (id, state_value) VALUES (1, 'initial')" );
	}

	/**
	 * Rolls back any open transactions, drops the test table, and closes connections.
	 */
	protected function tear_down(): void {
		if ( $this->conn_a instanceof mysqli ) {
			try {
				$this->conn_a->rollback();
			} catch ( mysqli_sql_exception $e ) {
				unset( $e );
			}
			$this->conn_a->query( "DROP TABLE IF EXISTS `{$this->table_name}`" );
			$this->conn_a->close();
			$this->conn_a = null;
		}

		if ( $this->conn_b instanceof mysqli ) {
			try {
				$this->conn_b->rollback();
			} catch ( mysqli_sql_exception $e ) {
				unset( $e );
			}
			$this->conn_b->close();
			$this->conn_b = null;
		}

		parent::tear_down();
	}

	/**
	 * Verifies TZ-03: non-UTC connection is reset/verified to +00:00 before write, and verify_utc_session rejects non-UTC.
	 */
	public function test_tz03_real_connection_resets_non_utc_session_and_rejects_uncorrected_session(): void {
		$this->assertNotNull( $this->conn_a );

		$this->conn_a->query( "SET time_zone = '+03:30'" );
		$adapter = new MysqliDatabaseConnection( $this->conn_a );
		$guard   = new UtcSessionGuard();

		try {
			$guard->verify_utc_session( $adapter );
			$this->fail( 'Expected UtcSessionException when connection session time_zone is +03:30.' );
		} catch ( UtcSessionException $exception ) {
			$this->assertNotEmpty( $exception->getMessage() );
		}

		$runner       = new TransactionRunner( $adapter, $guard );
		$tz_inside_tx = $runner->run(
			function ( DatabaseConnectionInterface $conn ): ?string {
				$conn->query( "UPDATE `{$this->table_name}` SET state_value = 'utc_verified' WHERE id = 1" );
				return $conn->get_var( 'SELECT @@session.time_zone' );
			}
		);

		$this->assertSame( '+00:00', $tz_inside_tx );

		$conn_b_adapter = new MysqliDatabaseConnection( $this->conn_b );
		$this->assertSame(
			'utc_verified',
			$conn_b_adapter->get_var( "SELECT state_value FROM `{$this->table_name}` WHERE id = 1" )
		);
	}

	/**
	 * Verifies forced exception inside TransactionRunner rolls back all InnoDB writes on the real database.
	 */
	public function test_real_innodb_transaction_rolls_back_on_error(): void {
		$this->assertNotNull( $this->conn_a );
		$this->assertNotNull( $this->conn_b );

		$runner = new TransactionRunner( new MysqliDatabaseConnection( $this->conn_a ) );

		try {
			$runner->run(
				function ( DatabaseConnectionInterface $conn ): void {
					$conn->query( "UPDATE `{$this->table_name}` SET state_value = 'should_rollback' WHERE id = 1" );
					throw new RuntimeException( 'Forced mid-transaction failure.' );
				}
			);
			$this->fail( 'Expected RuntimeException after rollback.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'Forced mid-transaction failure.', $exception->getMessage() );
		}

		$observer = new MysqliDatabaseConnection( $this->conn_b );
		$this->assertSame(
			'initial',
			$observer->get_var( "SELECT state_value FROM `{$this->table_name}` WHERE id = 1" )
		);
	}
}
