<?php
/**
 * Unit tests for SchemaMigrator, SchemaPreflight, MigrationV1Baseline, SchemaInstallCheck, and WpdbDatabaseConnection queries (IMP-006).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use MahanClinic\Booking\Support\Database\DatabaseQueryException;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\Schema\ChecksumMismatchException;
use MahanClinic\Booking\Support\Database\Schema\InMemorySchemaVersionStore;
use MahanClinic\Booking\Support\Database\Schema\MigrationV1Baseline;
use MahanClinic\Booking\Support\Database\Schema\SchemaInstallCheck;
use MahanClinic\Booking\Support\Database\Schema\SchemaMigrationContext;
use MahanClinic\Booking\Support\Database\Schema\SchemaMigrationException;
use MahanClinic\Booking\Support\Database\Schema\SchemaMigrationInterface;
use MahanClinic\Booking\Support\Database\Schema\SchemaMigrator;
use MahanClinic\Booking\Support\Database\Schema\SchemaPreflight;
use MahanClinic\Booking\Support\Database\Schema\WpOptionSchemaVersionStore;
use MahanClinic\Booking\Support\Database\WpdbDatabaseConnection;
use MahanClinic\Booking\Support\Lifecycle\InstallationException;
use MahanClinic\Booking\Support\Lifecycle\VersionedInstallChecker;
use MahanClinic\Booking\Support\NonSecretConfig;
use RuntimeException;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies fresh install, baseline DDL/indexes, upgrades, failure recovery, checksum mismatch, and preflight refusals.
 */
final class SchemaMigratorTest extends TestCase {

	/**
	 * Verifies baseline DDL covers all 14 tables with exact keys, InnoDB, utf8mb4, and no foreign keys.
	 */
	public function test_baseline_ddl_matches_complete_14_table_data_dictionary(): void {
		$definitions = MigrationV1Baseline::canonical_table_definitions();
		$this->assertSame( NonSecretConfig::allowed_table_suffixes(), array_keys( $definitions ) );
		$this->assertCount( 14, $definitions );

		foreach ( $definitions as $suffix => $sql ) {
			$this->assertStringContainsString( 'ENGINE=InnoDB', $sql, "Table {$suffix} must specify ENGINE=InnoDB." );
			$this->assertStringContainsString( '{charset_collate}', $sql, "Table {$suffix} must apply utf8mb4 charset/collation." );
			$this->assertStringNotContainsString( 'FOREIGN KEY', strtoupper( $sql ), "Table {$suffix} must not declare foreign keys." );
			$this->assertStringNotContainsString( 'CHECK (', strtoupper( $sql ), "Table {$suffix} must not rely on CHECK constraints." );
		}

		// Verify key columns and constraints on critical scheduling, hold, draft, tombstone, and CRM tables.
		$this->assertStringContainsString( 'UNIQUE KEY `doctor_starts_at` (`doctor_id`, `starts_at_utc`)', $definitions['mc_doctor_slots'] );
		$this->assertStringContainsString( 'KEY `public` (`doctor_id`, `local_date`, `enabled`, `state`, `local_start_time`)', $definitions['mc_doctor_slots'] );
		$this->assertStringContainsString( 'KEY `past` (`ends_at_utc`)', $definitions['mc_doctor_slots'] );
		$this->assertStringContainsString( 'KEY `commit_expiry` (`state`, `commit_expires_at`)', $definitions['mc_doctor_slots'] );

		$this->assertStringContainsString( 'PRIMARY KEY (`slot_id`)', $definitions['mc_slot_holds'] );
		$this->assertStringContainsString( 'UNIQUE KEY `context_hash` (`context_hash`)', $definitions['mc_slot_holds'] );
		$this->assertStringContainsString( 'KEY `expiry` (`expires_at`)', $definitions['mc_slot_holds'] );

		$this->assertStringContainsString( 'UNIQUE KEY `owner_doctor_tab` (`owner_user_id`, `doctor_id`, `tab_nonce_hash`)', $definitions['mc_calendar_drafts'] );
		$this->assertStringContainsString( '`draft_revision` BIGINT UNSIGNED NOT NULL DEFAULT 1', $definitions['mc_calendar_drafts'] );
		$this->assertStringContainsString( 'KEY `expires` (`expires_at`)', $definitions['mc_calendar_drafts'] );

		$this->assertStringContainsString( 'UNIQUE KEY `slot_id` (`slot_id`)', $definitions['mc_booked_tombstones'] );
		$this->assertStringContainsString( 'KEY `cleanup` (`ends_at_utc`)', $definitions['mc_booked_tombstones'] );

		$this->assertStringContainsString( 'UNIQUE KEY `didar_key` (`didar_key`)', $definitions['mc_didar_field_map'] );
		$this->assertStringContainsString( 'PRIMARY KEY (`version`)', $definitions['mc_schema_migrations'] );
	}

	/**
	 * Verifies fresh install, repeat-upgrade idempotence, and non-autoloaded mc_schema_version option persistence.
	 */
	public function test_fresh_install_and_repeat_upgrade_are_idempotent(): void {
		$conn         = $this->create_fake_schema_connection();
		$config       = new NonSecretConfig( null, null, 'clinic_' );
		$options      = [];
		$autoload_map = [];
		$option_store = new WpOptionSchemaVersionStore(
			static function ( string $name, $default_value ) use ( &$options ) {
				return $options[ $name ] ?? $default_value;
			},
			static function ( string $name, int $value, bool $autoload ) use ( &$options, &$autoload_map ): bool {
				$options[ $name ]      = $value;
				$autoload_map[ $name ] = $autoload;

				return true;
			}
		);

		$migrator = new SchemaMigrator( $conn, $config, $option_store );
		$first    = $migrator->migrate();

		$this->assertSame( [ 1, 2 ], $first->applied_versions() );
		$this->assertSame( [], $first->skipped_versions() );
		$this->assertSame( 2, $first->current_version() );
		$this->assertSame( SchemaPreflight::DEFAULT_UTF8MB4_COLLATION, $first->collation() );
		$this->assertSame( 2, $options[ NonSecretConfig::OPTION_SCHEMA_VERSION ] );
		$this->assertFalse( $autoload_map[ NonSecretConfig::OPTION_SCHEMA_VERSION ] );
		$this->assertCount( 14, $conn->tables );
		$this->assertArrayHasKey( 'clinic_mc_doctor_slots', $conn->tables );
		$this->assertArrayHasKey( 'thumbnail_id', $conn->tables['clinic_mc_doctors']['columns'] );
		$this->assertArrayHasKey( 'thumbnail_id', $conn->tables['clinic_mc_services']['columns'] );
		$this->assertCount( 2, $conn->ledger );

		// Repeat run performs no DDL and no duplicate ledger insertion.
		$ddl_count_before = count( $conn->executed_ddl );
		$second           = $migrator->migrate();

		$this->assertSame( [], $second->applied_versions() );
		$this->assertSame( [ 1, 2 ], $second->skipped_versions() );
		$this->assertSame( 2, $second->current_version() );
		$this->assertSame( $ddl_count_before, count( $conn->executed_ddl ) );
		$this->assertCount( 2, $conn->ledger );
	}

	/**
	 * Verifies upgrade V1 -> V2, injected failure not advancing version/ledger, and corrected idempotent recovery.
	 */
	public function test_upgrade_failure_does_not_advance_version_and_corrected_rerun_recovers_idempotently(): void {
		$conn         = $this->create_fake_schema_connection();
		$config       = new NonSecretConfig( null, null, 'wp_' );
		$option_store = new InMemorySchemaVersionStore( 0 );

		$v1          = new MigrationV1Baseline();
		$migrator_v1 = new SchemaMigrator( $conn, $config, $option_store, null, [ $v1 ] );
		$migrator_v1->migrate();
		$this->assertSame( 1, $option_store->get_version() );

		$should_fail = true;
		$v2_calls    = 0;

		$v2 = new class( $should_fail, $v2_calls ) implements SchemaMigrationInterface {
			/**
			 * Failure switch reference.
			 *
			 * @var bool
			 */
			private bool $should_fail;

			/**
			 * Execution counter reference.
			 *
			 * @var int
			 */
			private int $calls;

			/**
			 * Constructor.
			 *
			 * @param bool $should_fail Failure toggle reference.
			 * @param int  $calls       Call counter reference.
			 */
			public function __construct( bool &$should_fail, int &$calls ) {
				$this->should_fail = &$should_fail;
				$this->calls       = &$calls;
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
				return 'Add example idempotent index/column';
			}

			/**
			 * Deterministic checksum.
			 *
			 * @return string
			 */
			public function checksum(): string {
				return hash( 'sha256', 'migration_v2_test_definition' );
			}

			/**
			 * Runs idempotent steps, failing mid-way on first attempt.
			 *
			 * @param SchemaMigrationContext $context Migration context.
			 * @return void
			 * @throws RuntimeException When injected failure is enabled.
			 */
			public function up( SchemaMigrationContext $context ): void {
				++$this->calls;
				$table = $context->table( 'mc_doctors' );

				if ( ! $context->introspector()->has_column( $table, 'example_note' ) ) {
					$context->connection()->query( "ALTER TABLE `{$table}` ADD COLUMN `example_note` VARCHAR(64) NULL" );
				}

				if ( $this->should_fail ) {
					throw new RuntimeException( 'Injected failure after step 1.' );
				}

				if ( ! $context->introspector()->has_index( $table, 'example_note_idx' ) ) {
					$context->connection()->query( "ALTER TABLE `{$table}` ADD KEY `example_note_idx` (`example_note`)" );
				}
			}
		};

		$migrator_v2 = new SchemaMigrator( $conn, $config, $option_store, null, [ $v1, $v2 ] );

		try {
			$migrator_v2->migrate();
			$this->fail( 'Expected SchemaMigrationException from injected V2 failure.' );
		} catch ( SchemaMigrationException $exception ) {
			$this->assertStringContainsString( 'Injected failure after step 1', $exception->getMessage() );
		}

		// Version and ledger must NOT advance on failure.
		$this->assertSame( 1, $option_store->get_version() );
		$this->assertSame( [ 1 ], array_keys( $conn->ledger ) );

		// Fix the failure and rerun: step 1 is skipped via introspector, step 2 completes, ledger/version advance to 2.
		$should_fail = false;
		$recovered   = $migrator_v2->migrate();

		$this->assertSame( 2, $v2_calls );
		$this->assertSame( [ 2 ], $recovered->applied_versions() );
		$this->assertSame( [ 1 ], $recovered->skipped_versions() );
		$this->assertSame( 2, $recovered->current_version() );
		$this->assertSame( 2, $option_store->get_version() );
		$this->assertSame( [ 1, 2 ], array_keys( $conn->ledger ) );
		$this->assertTrue( ( new \MahanClinic\Booking\Support\Database\Schema\SchemaIntrospector( $conn ) )->has_column( 'wp_mc_doctors', 'example_note' ) );
		$this->assertTrue( ( new \MahanClinic\Booking\Support\Database\Schema\SchemaIntrospector( $conn ) )->has_index( 'wp_mc_doctors', 'example_note_idx' ) );
	}

	/**
	 * Verifies checksum mismatch causes safe refusal without running pending migrations or updating option.
	 */
	public function test_checksum_mismatch_refuses_upgrade_safely(): void {
		$conn         = $this->create_fake_schema_connection();
		$config       = new NonSecretConfig( null, null, 'wp_' );
		$option_store = new InMemorySchemaVersionStore( 0 );

		$migrator = new SchemaMigrator( $conn, $config, $option_store );
		$migrator->migrate();

		// Tamper with recorded ledger checksum for V1.
		$conn->ledger[1] = str_repeat( '0', 64 );

		$this->expectException( ChecksumMismatchException::class );
		$migrator->migrate();
	}

	/**
	 * Verifies preflight refuses unsupported server versions, missing InnoDB, non-utf8mb4, and existing MyISAM tables.
	 */
	public function test_preflight_refuses_unsupported_server_non_innodb_and_non_utf8mb4(): void {
		$config       = new NonSecretConfig( null, null, 'wp_' );
		$option_store = new InMemorySchemaVersionStore( 0 );

		// 1. Old MySQL 5.6.
		$old_mysql = $this->create_fake_schema_connection( '5.6.51-log' );
		try {
			( new SchemaMigrator( $old_mysql, $config, $option_store ) )->migrate();
			$this->fail( 'Expected refusal for MySQL 5.6.' );
		} catch ( SchemaMigrationException $exception ) {
			$this->assertStringContainsString( '5.7.0', $exception->getMessage() );
			$this->assertSame( [], $old_mysql->tables );
		}

		// 2. Old MariaDB 10.2.
		$old_maria = $this->create_fake_schema_connection( '10.2.44-MariaDB' );
		try {
			( new SchemaMigrator( $old_maria, $config, $option_store ) )->migrate();
			$this->fail( 'Expected refusal for MariaDB 10.2.' );
		} catch ( SchemaMigrationException $exception ) {
			$this->assertStringContainsString( '10.3.0', $exception->getMessage() );
		}

		// 3. InnoDB disabled.
		$no_innodb                 = $this->create_fake_schema_connection( '5.7.44-log' );
		$no_innodb->innodb_support = 'NO';
		try {
			( new SchemaMigrator( $no_innodb, $config, $option_store ) )->migrate();
			$this->fail( 'Expected refusal when InnoDB is disabled.' );
		} catch ( SchemaMigrationException $exception ) {
			$this->assertStringContainsString( 'InnoDB', $exception->getMessage() );
		}

		// 4. Non-utf8mb4 preferred collation.
		$valid_conn = $this->create_fake_schema_connection( '10.3.39-MariaDB' );
		try {
			( new SchemaMigrator( $valid_conn, $config, $option_store, null, null, 'latin1_swedish_ci' ) )->migrate();
			$this->fail( 'Expected refusal for non-utf8mb4 collation.' );
		} catch ( SchemaMigrationException $exception ) {
			$this->assertStringContainsString( 'utf8mb4', $exception->getMessage() );
		}

		// 5. Existing plugin table with MyISAM engine.
		$myisam_conn                               = $this->create_fake_schema_connection( '8.0.36' );
		$myisam_conn->tables['wp_mc_doctor_slots'] = [
			'engine'    => 'MyISAM',
			'collation' => 'utf8mb4_unicode_ci',
			'columns'   => [],
			'indexes'   => [],
		];
		try {
			( new SchemaMigrator( $myisam_conn, $config, $option_store ) )->migrate();
			$this->fail( 'Expected refusal when existing plugin table is MyISAM.' );
		} catch ( SchemaMigrationException $exception ) {
			$this->assertStringContainsString( 'InnoDB', $exception->getMessage() );
		}
	}

	/**
	 * Verifies SchemaInstallCheck integrates with VersionedInstallChecker and translates failures to InstallationException.
	 */
	public function test_schema_install_check_integrates_with_versioned_install_checker(): void {
		$conn         = $this->create_fake_schema_connection( '5.7.44' );
		$config       = new NonSecretConfig( null, null, 'wp_' );
		$option_store = new InMemorySchemaVersionStore( 0 );
		$migrator     = new SchemaMigrator( $conn, $config, $option_store );
		$install      = new SchemaInstallCheck( $migrator );

		$checker = new VersionedInstallChecker(
			null,
			[ $install ],
			PHP_VERSION,
			static function () use ( $option_store ): int {
				return $option_store->get_version();
			},
			1
		);

		$checker->check();
		$this->assertSame( 2, $option_store->get_version() );
		$this->assertCount( 14, $conn->tables );

		// Failure surfaces as InstallationException.
		$bad_conn = $this->create_fake_schema_connection( '5.6.0' );
		$bad_chk  = new SchemaInstallCheck( new SchemaMigrator( $bad_conn, $config, new InMemorySchemaVersionStore( 0 ) ) );

		try {
			$bad_chk->check();
			$this->fail( 'Expected InstallationException for unsupported MySQL version.' );
		} catch ( InstallationException $exception ) {
			$this->assertStringContainsString( '5.7.0', $exception->getMessage() );
		}

		// Unexpected DatabaseQueryException during ledger DDL also wraps safely into InstallationException.
		$ddl_fail_conn = new class() implements QueryableDatabaseConnectionInterface {
			/**
			 * Fails on CREATE TABLE.
			 *
			 * @param string $sql SQL statement.
			 * @return bool
			 * @throws DatabaseQueryException Always when creating ledger table.
			 */
			public function query( string $sql ) {
				if ( false !== stripos( $sql, 'CREATE TABLE' ) ) {
					throw new DatabaseQueryException( 'CREATE command denied', 1142, '42000' );
				}

				return true;
			}

			/**
			 * Scalar preflight responses.
			 *
			 * @param string $sql SQL statement.
			 * @return string|null
			 */
			public function get_var( string $sql ): ?string {
				if ( false !== stripos( $sql, '@@session.time_zone' ) ) {
					return '+00:00';
				}
				if ( false !== stripos( $sql, 'SELECT VERSION()' ) ) {
					return '8.0.36';
				}
				if ( false !== stripos( $sql, 'information_schema.ENGINES' ) ) {
					return 'YES';
				}
				if ( false !== stripos( $sql, 'information_schema.CHARACTER_SETS' ) ) {
					return 'utf8mb4';
				}

				return null;
			}

			/**
			 * Row queries.
			 *
			 * @param string            $sql    SQL query.
			 * @param array<int, mixed> $params Params.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_rows( string $sql, array $params = [] ): array {
				unset( $params );
				if ( false !== stripos( $sql, 'information_schema.COLLATIONS' ) ) {
					return [ [ 'COLLATION_NAME' => 'utf8mb4_unicode_ci' ] ];
				}

				return [];
			}

			/**
			 * DML execution.
			 *
			 * @param string            $sql    SQL query.
			 * @param array<int, mixed> $params Params.
			 * @return int
			 */
			public function execute( string $sql, array $params = [] ): int {
				unset( $sql, $params );

				return 0;
			}

			/**
			 * Suppression toggle.
			 *
			 * @param bool $suppress Flag.
			 * @return bool
			 */
			public function suppress_errors( bool $suppress ): bool {
				unset( $suppress );

				return false;
			}
		};

		$ddl_fail_chk = new SchemaInstallCheck( new SchemaMigrator( $ddl_fail_conn, $config, new InMemorySchemaVersionStore( 0 ) ) );

		$this->expectException( InstallationException::class );
		$ddl_fail_chk->check();
	}

	/**
	 * Verifies WpdbDatabaseConnection::get_rows() and execute() translate positional '?' placeholders cleanly.
	 */
	public function test_wpdb_connection_parameterized_get_rows_and_execute(): void {
		$wpdb = new class() {
			/**
			 * Last error message.
			 *
			 * @var string
			 */
			public string $last_error = '';

			/**
			 * Recorded prepared queries.
			 *
			 * @var string[]
			 */
			public array $queries = [];

			/**
			 * Prepares SQL with args.
			 *
			 * @param string       $query Query template.
			 * @param array<mixed> $args  Arguments.
			 * @return string
			 */
			public function prepare( string $query, array $args ): string {
				$idx = 0;

				$prepared = (string) preg_replace_callback(
					'/%(d|f|s)/',
					static function ( array $matches ) use ( $args, &$idx ): string {
						$val = $args[ $idx ];
						++$idx;
						if ( 'd' === $matches[1] ) {
							return (string) (int) $val;
						}
						if ( 'f' === $matches[1] ) {
							return (string) (float) $val;
						}

						return "'" . addslashes( (string) $val ) . "'";
					},
					$query
				);

				return str_replace( '%%', '%', $prepared );
			}

			/**
			 * Executes query.
			 *
			 * @param string $sql SQL.
			 * @return int
			 */
			public function query( string $sql ): int {
				$this->queries[] = $sql;

				return 1;
			}

			/**
			 * Gets scalar.
			 *
			 * @param string $sql SQL.
			 * @return string|null
			 */
			public function get_var( string $sql ): ?string {
				$this->queries[] = $sql;

				return '+00:00';
			}

			/**
			 * Gets rows.
			 *
			 * @param string $sql    SQL.
			 * @param string $output Output mode.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_results( string $sql, string $output ): array {
				unset( $output );
				$this->queries[] = $sql;

				return [ [ 'version' => '1' ] ];
			}
		};

		$conn = new WpdbDatabaseConnection( $wpdb );
		$rows = $conn->get_rows(
			"SELECT version FROM wp_mc_schema_migrations WHERE version = ? AND checksum = ? AND note = '100%'",
			[ 1, 'abc' ]
		);
		$this->assertSame( [ [ 'version' => '1' ] ], $rows );
		$this->assertStringContainsString( "WHERE version = 1 AND checksum = 'abc' AND note = '100%'", $wpdb->queries[0] );

		$affected = $conn->execute(
			'INSERT INTO wp_mc_schema_migrations (version, checksum, nullable_col) VALUES (?, ?, ?)',
			[ 2, 'def', null ]
		);
		$this->assertSame( 1, $affected );
		$this->assertStringContainsString( "VALUES (2, 'def', NULL)", $wpdb->queries[1] );
	}

	/**
	 * Builds a stateful fake QueryableDatabaseConnectionInterface modeling MySQL/MariaDB DDL, information_schema, and ledger behavior.
	 *
	 * @param string $server_version Server version returned by SELECT VERSION().
	 * @return object
	 */
	private function create_fake_schema_connection( string $server_version = '5.7.44-log' ): object {
		return new class( $server_version ) implements QueryableDatabaseConnectionInterface {

			/**
			 * Server version string.
			 *
			 * @var string
			 */
			public string $server_version;

			/**
			 * InnoDB engine support status.
			 *
			 * @var string
			 */
			public string $innodb_support = 'YES';

			/**
			 * Utf8mb4 charset presence.
			 *
			 * @var bool
			 */
			public bool $utf8mb4_supported = true;

			/**
			 * Supported utf8mb4 collations.
			 *
			 * @var string[]
			 */
			public array $supported_collations = [ 'utf8mb4_unicode_ci', 'utf8mb4_general_ci' ];

			/**
			 * Session timezone.
			 *
			 * @var string
			 */
			public string $session_tz = '+00:00';

			/**
			 * Created tables metadata keyed by prefixed table name.
			 *
			 * @var array<string, array{engine:string,collation:string,columns:array<string,bool>,indexes:array<string,bool>}>
			 */
			public array $tables = [];

			/**
			 * Migration ledger rows keyed by version.
			 *
			 * @var array<int, string>
			 */
			public array $ledger = [];

			/**
			 * Executed DDL statements log.
			 *
			 * @var string[]
			 */
			public array $executed_ddl = [];

			/**
			 * Constructor.
			 *
			 * @param string $server_version Server version string.
			 */
			public function __construct( string $server_version ) {
				$this->server_version = $server_version;
			}

			/**
			 * Executes DDL or session commands.
			 *
			 * @param string $sql SQL statement.
			 * @return bool
			 */
			public function query( string $sql ) {
				$trimmed = trim( $sql );

				if ( false !== stripos( $trimmed, "SET time_zone = '+00:00'" ) ) {
					$this->session_tz = '+00:00';

					return true;
				}

				if ( preg_match( '/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([a-zA-Z0-9_]+)`?/i', $trimmed, $m ) ) {
					$this->executed_ddl[] = $trimmed;
					$table                = $m[1];
					if ( ! isset( $this->tables[ $table ] ) ) {
						$engine    = preg_match( '/ENGINE=([A-Za-z0-9_]+)/i', $trimmed, $em ) ? $em[1] : 'InnoDB';
						$collation = preg_match( '/COLLATE\s+([A-Za-z0-9_]+)/i', $trimmed, $cm ) ? $cm[1] : 'utf8mb4_unicode_ci';

						$this->tables[ $table ] = [
							'engine'    => $engine,
							'collation' => $collation,
							'columns'   => [],
							'indexes'   => [],
						];
					}

					return true;
				}

				if ( preg_match( '/^ALTER\s+TABLE\s+`?([a-zA-Z0-9_]+)`?\s+ADD\s+COLUMN\s+`?([a-zA-Z0-9_]+)`?/i', $trimmed, $m ) ) {
					$this->executed_ddl[]                      = $trimmed;
					$this->tables[ $m[1] ]['columns'][ $m[2] ] = true;

					return true;
				}

				if ( preg_match( '/^ALTER\s+TABLE\s+`?([a-zA-Z0-9_]+)`?\s+ADD\s+(?:UNIQUE\s+)?KEY\s+`?([a-zA-Z0-9_]+)`?/i', $trimmed, $m ) ) {
					$this->executed_ddl[]                      = $trimmed;
					$this->tables[ $m[1] ]['indexes'][ $m[2] ] = true;

					return true;
				}

				return true;
			}

			/**
			 * Executes scalar metadata queries.
			 *
			 * @param string $sql SQL statement.
			 * @return string|null
			 */
			public function get_var( string $sql ): ?string {
				if ( false !== stripos( $sql, '@@session.time_zone' ) ) {
					return $this->session_tz;
				}

				if ( false !== stripos( $sql, 'SELECT VERSION()' ) ) {
					return $this->server_version;
				}

				if ( false !== stripos( $sql, 'information_schema.ENGINES' ) ) {
					return $this->innodb_support;
				}

				if ( false !== stripos( $sql, 'information_schema.CHARACTER_SETS' ) ) {
					return $this->utf8mb4_supported ? 'utf8mb4' : null;
				}

				return null;
			}

			/**
			 * Executes parameterized row queries against fake information_schema and ledger.
			 *
			 * @param string            $sql    SQL query.
			 * @param array<int, mixed> $params Positional params.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_rows( string $sql, array $params = [] ): array {
				if ( false !== stripos( $sql, 'information_schema.COLLATIONS' ) ) {
					$target = (string) ( $params[0] ?? '' );

					return in_array( $target, $this->supported_collations, true )
						? [ [ 'COLLATION_NAME' => $target ] ]
						: [];
				}

				if ( false !== stripos( $sql, 'information_schema.TABLES' ) ) {
					$rows = [];
					foreach ( $params as $table_name ) {
						$name = (string) $table_name;
						if ( isset( $this->tables[ $name ] ) ) {
							$rows[] = [
								'TABLE_NAME'      => $name,
								'ENGINE'          => $this->tables[ $name ]['engine'],
								'TABLE_COLLATION' => $this->tables[ $name ]['collation'],
							];
						}
					}

					return $rows;
				}

				if ( false !== stripos( $sql, 'information_schema.COLUMNS' ) ) {
					$table = (string) ( $params[0] ?? '' );
					$rows  = [];
					if ( isset( $this->tables[ $table ] ) ) {
						foreach ( array_keys( $this->tables[ $table ]['columns'] ) as $col ) {
							$rows[] = [
								'COLUMN_NAME'    => $col,
								'COLUMN_TYPE'    => 'varchar(64)',
								'IS_NULLABLE'    => 'YES',
								'COLUMN_DEFAULT' => null,
								'COLUMN_KEY'     => '',
							];
						}
					}

					return $rows;
				}

				if ( false !== stripos( $sql, 'information_schema.STATISTICS' ) ) {
					$table = (string) ( $params[0] ?? '' );
					$rows  = [];
					if ( isset( $this->tables[ $table ] ) ) {
						foreach ( array_keys( $this->tables[ $table ]['indexes'] ) as $idx ) {
							$rows[] = [
								'INDEX_NAME'   => $idx,
								'NON_UNIQUE'   => 1,
								'SEQ_IN_INDEX' => 1,
								'COLUMN_NAME'  => $idx,
							];
						}
					}

					return $rows;
				}

				if ( false !== stripos( $sql, 'mc_schema_migrations' ) ) {
					$rows = [];
					foreach ( $this->ledger as $version => $checksum ) {
						$rows[] = [
							'version'  => $version,
							'checksum' => $checksum,
						];
					}

					return $rows;
				}

				return [];
			}

			/**
			 * Executes parameterized DML statements against the fake ledger.
			 *
			 * @param string            $sql    SQL statement.
			 * @param array<int, mixed> $params Positional params.
			 * @return int
			 * @throws DatabaseQueryException On duplicate primary key insert.
			 */
			public function execute( string $sql, array $params = [] ): int {
				if ( false !== stripos( $sql, 'INSERT INTO' ) && false !== stripos( $sql, 'mc_schema_migrations' ) ) {
					$version  = (int) ( $params[0] ?? 0 );
					$checksum = (string) ( $params[1] ?? '' );

					if ( isset( $this->ledger[ $version ] ) ) {
						throw new DatabaseQueryException( 'Duplicate entry', 1062, '23000' );
					}

					$this->ledger[ $version ] = $checksum;

					return 1;
				}

				return 0;
			}

			/**
			 * Toggles suppression.
			 *
			 * @param bool $suppress Suppression state.
			 * @return bool
			 */
			public function suppress_errors( bool $suppress ): bool {
				unset( $suppress );

				return false;
			}
		};
	}
}
