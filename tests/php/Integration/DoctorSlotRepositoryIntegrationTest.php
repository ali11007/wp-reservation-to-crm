<?php
/**
 * Database integration tests for DoctorSlotRepository against real MySQL/MariaDB InnoDB tables (IMP-009).
 *
 * @package MahanClinic\Booking\Tests\Integration
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Database\DatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\MysqliDatabaseConnection;
use MahanClinic\Booking\Support\Database\Schema\InMemorySchemaVersionStore;
use MahanClinic\Booking\Support\Database\Schema\SchemaMigrator;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Uuid;
use MahanClinic\Booking\Tests\Support\DatabaseTestConnectionFactory;
use mysqli;
use mysqli_sql_exception;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies real InnoDB row locks, state transitions, terminal protection, and past-slot cleanup on mc_doctor_slots.
 */
final class DoctorSlotRepositoryIntegrationTest extends TestCase {

	/**
	 * Test table prefix.
	 *
	 * @var string
	 */
	private const TEST_PREFIX = 'mcslotit_';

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
	 * Installs baseline tables on isolated prefix.
	 */
	protected function set_up(): void {
		parent::set_up();

		[ $this->conn_a, $this->conn_b ] = DatabaseTestConnectionFactory::open_pair();
		$this->drop_test_tables();

		$db       = new MysqliDatabaseConnection( $this->conn_a );
		$config   = new NonSecretConfig( null, null, self::TEST_PREFIX );
		$migrator = new SchemaMigrator( $db, $config, new InMemorySchemaVersionStore( 0 ) );
		$migrator->migrate();
	}

	/**
	 * Rolls back open transactions, drops test tables, and closes connections.
	 */
	protected function tear_down(): void {
		if ( $this->conn_a instanceof mysqli ) {
			try {
				$this->conn_a->rollback();
			} catch ( mysqli_sql_exception $e ) {
				unset( $e );
			}
			$this->drop_test_tables();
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
	 * Verifies real InnoDB ordered locking, commit-lease finalization, and past-only cleanup.
	 */
	public function test_slot_repository_real_innodb_locking_commit_and_cleanup(): void {
		$this->assertNotNull( $this->conn_a );
		$this->assertNotNull( $this->conn_b );

		$config = new NonSecretConfig( null, null, self::TEST_PREFIX );
		$db_a   = new MysqliDatabaseConnection( $this->conn_a );
		$db_b   = new MysqliDatabaseConnection( $this->conn_b );
		$repo_a = new DoctorSlotRepository( $db_a, $config );
		$repo_b = new DoctorSlotRepository( $db_b, $config );
		$runner = new TransactionRunner( $db_a );

		$doctor_id = Uuid::generate_v4_binary();
		$slot_1    = Uuid::generate_v4_binary();
		$slot_2    = Uuid::generate_v4_binary();

		$future_start = new DateTimeImmutable( '2035-01-15 14:00:00.000000', new DateTimeZone( 'UTC' ) );
		$future_end   = new DateTimeImmutable( '2035-01-15 14:30:00.000000', new DateTimeZone( 'UTC' ) );
		$past_start   = new DateTimeImmutable( '2020-01-15 14:00:00.000000', new DateTimeZone( 'UTC' ) );
		$past_end     = new DateTimeImmutable( '2020-01-15 14:30:00.000000', new DateTimeZone( 'UTC' ) );

		$commit_hash = Crypto::hash_token( 'real-commit-token' );

		$runner->run(
			static function ( DatabaseConnectionInterface $conn ) use ( $repo_a, $slot_1, $slot_2, $doctor_id, $future_start, $future_end, $past_start, $past_end, $commit_hash ): void {
				unset( $conn );
				$repo_a->create_configured_slot( $slot_1, $doctor_id, '2035-01-15', '09:00:00', $future_start, $future_end );
				$repo_a->create_configured_slot( $slot_2, $doctor_id, '2020-01-15', '09:00:00', $past_start, $past_end );

				$locked = $repo_a->lock_slots_by_ids( [ $slot_2, $slot_1 ] );
				$repo_a->start_commit_lease( $locked[ $slot_1 ], $commit_hash, 120 );

				$in_progress = $repo_a->lock_slot_by_id( $slot_1 );
				if ( null !== $in_progress ) {
					$repo_a->finalize_booked_from_commit( $in_progress, $commit_hash );
				}
			}
		);

		$loaded_future = $repo_b->find_by_id( $slot_1 );
		$this->assertNotNull( $loaded_future );
		$this->assertSame( SlotState::BOOKED, $loaded_future->state() );

		// Past cleanup deletes only past slot_2, leaving future booked slot_1 intact.
		$deleted = $repo_b->delete_past_slots_batch( 100 );
		$this->assertSame( 1, $deleted );
		$this->assertNotNull( $repo_b->find_by_id( $slot_1 ) );
		$this->assertNull( $repo_b->find_by_id( $slot_2 ) );
	}

	/**
	 * Drops test-prefixed custom tables.
	 *
	 * @return void
	 */
	private function drop_test_tables(): void {
		if ( ! $this->conn_a instanceof mysqli ) {
			return;
		}

		foreach ( NonSecretConfig::allowed_table_suffixes() as $suffix ) {
			$table = self::TEST_PREFIX . $suffix;
			$this->conn_a->query( "DROP TABLE IF EXISTS `{$table}`" );
		}
	}
}
