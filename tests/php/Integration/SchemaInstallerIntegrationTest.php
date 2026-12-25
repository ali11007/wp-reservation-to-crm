<?php
/**
 * Database integration tests for SchemaMigrator, baseline schema introspection, upgrades, and recovery on MySQL/MariaDB.
 *
 * @package MahanClinic\Booking\Tests\Integration
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Integration;

use MahanClinic\Booking\Support\Database\MysqliDatabaseConnection;
use MahanClinic\Booking\Support\Database\Schema\ChecksumMismatchException;
use MahanClinic\Booking\Support\Database\Schema\InMemorySchemaVersionStore;
use MahanClinic\Booking\Support\Database\Schema\MigrationV1Baseline;
use MahanClinic\Booking\Support\Database\Schema\SchemaIntrospector;
use MahanClinic\Booking\Support\Database\Schema\SchemaMigrationContext;
use MahanClinic\Booking\Support\Database\Schema\SchemaMigrationException;
use MahanClinic\Booking\Support\Database\Schema\SchemaMigrationInterface;
use MahanClinic\Booking\Support\Database\Schema\SchemaMigrator;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Tests\Support\DatabaseTestConnectionFactory;
use mysqli;
use RuntimeException;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies IMP-006 against real MySQL 5.7+ / MariaDB 10.3+ InnoDB schema introspection.
 */
final class SchemaInstallerIntegrationTest extends TestCase {

	/**
	 * Test-only table prefix isolating schema tests from other suites.
	 *
	 * @var string
	 */
	private const TEST_PREFIX = 'mcit_';

	/**
	 * Active mysqli connection.
	 *
	 * @var mysqli|null
	 */
	private ?mysqli $conn = null;

	/**
	 * Opens a fresh UTC connection and drops any leftover test-prefixed tables.
	 */
	protected function set_up(): void {
		parent::set_up();

		$this->conn = DatabaseTestConnectionFactory::open_connection();
		$this->drop_test_tables();
	}

	/**
	 * Drops all test-prefixed tables and closes the connection.
	 */
	protected function tear_down(): void {
		if ( $this->conn instanceof mysqli ) {
			$this->drop_test_tables();
			$this->conn->close();
			$this->conn = null;
		}

		parent::tear_down();
	}

	/**
	 * Verifies fresh install creates all 14 InnoDB utf8mb4 tables with exact columns/indexes and idempotent repeat run.
	 */
	public function test_fresh_install_introspection_and_repeat_upgrade_on_real_engine(): void {
		$this->assertNotNull( $this->conn );

		$db           = new MysqliDatabaseConnection( $this->conn );
		$config       = new NonSecretConfig( null, null, self::TEST_PREFIX );
		$option_store = new InMemorySchemaVersionStore( 0 );
		$migrator     = new SchemaMigrator( $db, $config, $option_store );

		$report = $migrator->migrate();
		$this->assertSame( [ 1, 2 ], $report->applied_versions() );
		$this->assertSame( 2, $option_store->get_version() );

		$introspector = new SchemaIntrospector( $db );
		$tables_meta  = $introspector->list_plugin_tables_metadata( $config );

		$this->assertCount( 14, $tables_meta );
		foreach ( NonSecretConfig::allowed_table_suffixes() as $suffix ) {
			$this->assertArrayHasKey( $suffix, $tables_meta );
			$this->assertSame( 'InnoDB', $tables_meta[ $suffix ]['engine'] );
			$this->assertStringStartsWith( 'utf8mb4_', $tables_meta[ $suffix ]['collation'] );
		}

		// Introspect key columns and indexes on mc_doctor_slots, mc_slot_holds, mc_calendar_drafts, mc_booked_tombstones.
		$slot_indexes = $introspector->index_definitions( self::TEST_PREFIX . 'mc_doctor_slots' );
		$this->assertSame(
			[
				'unique'  => true,
				'columns' => [ 'slot_id' ],
			],
			$slot_indexes['PRIMARY']
		);
		$this->assertSame(
			[
				'unique'  => true,
				'columns' => [ 'doctor_id', 'starts_at_utc' ],
			],
			$slot_indexes['doctor_starts_at']
		);
		$this->assertSame(
			[
				'unique'  => false,
				'columns' => [ 'doctor_id', 'local_date', 'enabled', 'state', 'local_start_time' ],
			],
			$slot_indexes['public']
		);
		$this->assertSame(
			[
				'unique'  => false,
				'columns' => [ 'ends_at_utc' ],
			],
			$slot_indexes['past']
		);
		$this->assertSame(
			[
				'unique'  => false,
				'columns' => [ 'state', 'commit_expires_at' ],
			],
			$slot_indexes['commit_expiry']
		);

		$hold_indexes = $introspector->index_definitions( self::TEST_PREFIX . 'mc_slot_holds' );
		$this->assertTrue( $hold_indexes['PRIMARY']['unique'] );
		$this->assertSame( [ 'slot_id' ], $hold_indexes['PRIMARY']['columns'] );
		$this->assertTrue( $hold_indexes['context_hash']['unique'] );
		$this->assertSame( [ 'context_hash' ], $hold_indexes['context_hash']['columns'] );
		$this->assertFalse( $hold_indexes['expiry']['unique'] );
		$this->assertSame( [ 'expires_at' ], $hold_indexes['expiry']['columns'] );

		$draft_columns = $introspector->column_definitions( self::TEST_PREFIX . 'mc_calendar_drafts' );
		$this->assertArrayHasKey( 'draft_revision', $draft_columns );
		$this->assertSame( 'binary(16)', $draft_columns['draft_id']['type'] );
		$this->assertSame( 'binary(32)', $draft_columns['tab_nonce_hash']['type'] );

		$draft_indexes = $introspector->index_definitions( self::TEST_PREFIX . 'mc_calendar_drafts' );
		$this->assertTrue( $draft_indexes['owner_doctor_tab']['unique'] );
		$this->assertSame( [ 'owner_user_id', 'doctor_id', 'tab_nonce_hash' ], $draft_indexes['owner_doctor_tab']['columns'] );

		$doctor_columns = $introspector->column_definitions( self::TEST_PREFIX . 'mc_doctors' );
		$this->assertArrayHasKey( 'thumbnail_id', $doctor_columns );
		$this->assertTrue( $doctor_columns['thumbnail_id']['nullable'] );

		$service_columns = $introspector->column_definitions( self::TEST_PREFIX . 'mc_services' );
		$this->assertArrayHasKey( 'thumbnail_id', $service_columns );
		$this->assertTrue( $service_columns['thumbnail_id']['nullable'] );

		// Repeat run is idempotent.
		$repeat = $migrator->migrate();
		$this->assertSame( [], $repeat->applied_versions() );
		$this->assertSame( [ 1, 2 ], $repeat->skipped_versions() );
	}

	/**
	 * Verifies real DDL failure recovery, checksum mismatch refusal, and non-InnoDB table refusal.
	 */
	public function test_upgrade_recovery_checksum_mismatch_and_non_innodb_refusal_on_real_engine(): void {
		$this->assertNotNull( $this->conn );

		$db           = new MysqliDatabaseConnection( $this->conn );
		$config       = new NonSecretConfig( null, null, self::TEST_PREFIX );
		$option_store = new InMemorySchemaVersionStore( 0 );
		$v1           = new MigrationV1Baseline();

		( new SchemaMigrator( $db, $config, $option_store, null, [ $v1 ] ) )->migrate();

		$should_fail = true;
		$v2          = new class( $should_fail ) implements SchemaMigrationInterface {
			/**
			 * Failure switch.
			 *
			 * @var bool
			 */
			private bool $should_fail;

			/**
			 * Constructor.
			 *
			 * @param bool $should_fail Failure switch reference.
			 */
			public function __construct( bool &$should_fail ) {
				$this->should_fail = &$should_fail;
			}

			/**
			 * Version 2.
			 *
			 * @return int
			 */
			public function version(): int {
				return 2;
			}

			/**
			 * Description.
			 *
			 * @return string
			 */
			public function description(): string {
				return 'Idempotent real DDL upgrade';
			}

			/**
			 * Checksum.
			 *
			 * @return string
			 */
			public function checksum(): string {
				return hash( 'sha256', 'integration_v2_ddl' );
			}

			/**
			 * Executes idempotent ALTER TABLE with optional injected failure.
			 *
			 * @param SchemaMigrationContext $context Migration context.
			 * @return void
			 * @throws RuntimeException When injected failure is active.
			 */
			public function up( SchemaMigrationContext $context ): void {
				$table = $context->table( 'mc_doctors' );
				if ( ! $context->introspector()->has_column( $table, 'it_extra_col' ) ) {
					$context->connection()->query( "ALTER TABLE `{$table}` ADD COLUMN `it_extra_col` VARCHAR(32) NULL" );
				}

				if ( $this->should_fail ) {
					throw new RuntimeException( 'Injected mid-upgrade failure.' );
				}
			}
		};

		$migrator_v2 = new SchemaMigrator( $db, $config, $option_store, null, [ $v1, $v2 ] );

		try {
			$migrator_v2->migrate();
			$this->fail( 'Expected SchemaMigrationException on injected failure.' );
		} catch ( SchemaMigrationException $exception ) {
			$this->assertNotEmpty( $exception->getMessage() );
		}

		$this->assertSame( 1, $option_store->get_version() );

		$should_fail = false;
		$recovered   = $migrator_v2->migrate();
		$this->assertSame( [ 2 ], $recovered->applied_versions() );
		$this->assertSame( 2, $option_store->get_version() );

		// Checksum mismatch detection against real ledger table.
		$ledger_table = self::TEST_PREFIX . 'mc_schema_migrations';
		$this->conn->query( "UPDATE `{$ledger_table}` SET checksum = '" . str_repeat( 'f', 64 ) . "' WHERE version = 1" );

		try {
			$migrator_v2->migrate();
			$this->fail( 'Expected ChecksumMismatchException.' );
		} catch ( ChecksumMismatchException $exception ) {
			$this->assertNotEmpty( $exception->getMessage() );
		}

		// Non-InnoDB existing plugin table triggers safe refusal.
		$this->drop_test_tables();
		$bad_table = self::TEST_PREFIX . 'mc_doctors';
		$this->conn->query( "CREATE TABLE `{$bad_table}` (id INT PRIMARY KEY) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4" );

		$this->expectException( SchemaMigrationException::class );
		( new SchemaMigrator( $db, $config, new InMemorySchemaVersionStore( 0 ) ) )->migrate();
	}

	/**
	 * Drops all test-prefixed custom tables.
	 *
	 * @return void
	 */
	private function drop_test_tables(): void {
		if ( ! $this->conn instanceof mysqli ) {
			return;
		}

		foreach ( NonSecretConfig::allowed_table_suffixes() as $suffix ) {
			$table = self::TEST_PREFIX . $suffix;
			$this->conn->query( "DROP TABLE IF EXISTS `{$table}`" );
		}
	}
}
