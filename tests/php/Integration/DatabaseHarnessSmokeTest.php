<?php
/**
 * Two-connection database integration smoke test.
 *
 * @package MahanClinic\Booking\Tests\Integration
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Integration;

use MahanClinic\Booking\Tests\Support\DatabaseTestConnectionFactory;
use mysqli;
use mysqli_sql_exception;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies two independent DB connections, UTC session enforcement, InnoDB engine, and row locks.
 */
final class DatabaseHarnessSmokeTest extends TestCase {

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
	 * Smoke table name.
	 *
	 * @var string
	 */
	private string $table_name = 'mc_harness_smoke';

	/**
	 * Opens two independent connections and creates a fresh InnoDB smoke table.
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
	 * Cleans up open transactions, drops the smoke table, and closes connections.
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
	 * Verifies server version baseline, UTC session timezone, and InnoDB/utf8mb4 table metadata.
	 */
	public function test_engine_is_innodb_utf8mb4_and_utc_session_is_active(): void {
		$this->assertNotNull( $this->conn_a );
		$this->assertNotNull( $this->conn_b );

		$this->assertNotSame(
			DatabaseTestConnectionFactory::connection_id( $this->conn_a ),
			DatabaseTestConnectionFactory::connection_id( $this->conn_b )
		);

		$version_res = $this->conn_a->query( 'SELECT VERSION() AS ver' );
		$version_row = $version_res ? $version_res->fetch_assoc() : null;
		$this->assertIsArray( $version_row );
		$this->assertTrue(
			DatabaseTestConnectionFactory::is_supported_server_version( (string) $version_row['ver'] ),
			sprintf( 'Unsupported database server version: %s', (string) $version_row['ver'] )
		);

		foreach ( [ $this->conn_a, $this->conn_b ] as $conn ) {
			$tz_res = $conn->query( 'SELECT @@session.time_zone AS tz' );
			$tz_row = $tz_res ? $tz_res->fetch_assoc() : null;
			$this->assertIsArray( $tz_row );
			$this->assertSame( '+00:00', $tz_row['tz'] );
		}

		$stmt = $this->conn_a->prepare(
			'SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
		);
		$stmt->bind_param( 's', $this->table_name );
		$stmt->execute();
		$meta_res = $stmt->get_result();
		$meta_row = $meta_res ? $meta_res->fetch_assoc() : null;
		$stmt->close();

		$this->assertIsArray( $meta_row );
		$this->assertSame( 'InnoDB', $meta_row['ENGINE'] );
		$this->assertStringStartsWith( 'utf8mb4_', (string) $meta_row['TABLE_COLLATION'] );
	}

	/**
	 * Verifies two independent connections enforce InnoDB row-level FOR UPDATE locking.
	 */
	public function test_two_independent_connections_enforce_innodb_row_lock(): void {
		$this->assertNotNull( $this->conn_a );
		$this->assertNotNull( $this->conn_b );

		$this->conn_b->query( 'SET SESSION innodb_lock_wait_timeout = 1' );

		$this->conn_a->begin_transaction();
		$lock_a = $this->conn_a->query( "SELECT state_value FROM `{$this->table_name}` WHERE id = 1 FOR UPDATE" );
		$row_a  = $lock_a ? $lock_a->fetch_assoc() : null;
		$this->assertSame( 'initial', $row_a['state_value'] ?? null );

		$this->conn_a->query( "UPDATE `{$this->table_name}` SET state_value = 'locked_by_a' WHERE id = 1" );

		$this->conn_b->begin_transaction();
		$lock_timed_out = false;

		try {
			$this->conn_b->query( "SELECT state_value FROM `{$this->table_name}` WHERE id = 1 FOR UPDATE" );
		} catch ( mysqli_sql_exception $e ) {
			// MySQL/MariaDB ER_LOCK_WAIT_TIMEOUT (1205).
			$lock_timed_out = ( 1205 === $e->getCode() );
		} finally {
			$this->conn_b->rollback();
		}

		$this->assertTrue( $lock_timed_out, 'Expected second independent connection to block and hit lock wait timeout (1205).' );

		$this->conn_a->commit();

		$this->conn_b->begin_transaction();
		$after_commit = $this->conn_b->query( "SELECT state_value FROM `{$this->table_name}` WHERE id = 1 FOR UPDATE" );
		$after_row    = $after_commit ? $after_commit->fetch_assoc() : null;
		$this->conn_b->commit();

		$this->assertSame( 'locked_by_a', $after_row['state_value'] ?? null );
	}
}
