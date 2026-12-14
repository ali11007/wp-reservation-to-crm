<?php
/**
 * Real InnoDB query-plan (EXPLAIN), index-usage, database-compatibility, and load integration tests (IMP-042).
 *
 * @package MahanClinic\Booking\Tests\Integration
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Booking\Availability\PublicAvailabilityService;
use MahanClinic\Booking\Booking\Catalog\BookedTombstoneRepository;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\LocalizedNameSet;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentRepository;
use MahanClinic\Booking\Booking\Catalog\ServiceRepository;
use MahanClinic\Booking\Booking\Scheduling\GridConfiguration;
use MahanClinic\Booking\Booking\Scheduling\SchedulingMaintenanceStore;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Scheduling\SlotGridGenerator;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\HoldContextRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldException;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldService;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Didar\FieldMap\ApprovedFixedFieldRegistry;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapRecord;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapRepository;
use MahanClinic\Booking\Didar\FieldMap\IntegrationReadinessEvaluator;
use MahanClinic\Booking\Didar\Settings\DidarSecretCipher;
use MahanClinic\Booking\Didar\Settings\DidarSettingsRecord;
use MahanClinic\Booking\Didar\Settings\DidarSettingsRepository;
use MahanClinic\Booking\Didar\Settings\DidarSettingsService;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Http\FormContext;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Database\DatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\MysqliDatabaseConnection;
use MahanClinic\Booking\Support\Database\Schema\InMemorySchemaVersionStore;
use MahanClinic\Booking\Support\Database\Schema\SchemaMigrator;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\Lifecycle\DatabaseCompatibilityProbeInterface;
use MahanClinic\Booking\Support\Lifecycle\VersionedInstallChecker;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Uuid;
use MahanClinic\Booking\Tests\Support\DatabaseTestConnectionFactory;
use mysqli;
use mysqli_sql_exception;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Proves real InnoDB index usage via EXPLAIN, bounded query performance, and database engine compatibility.
 */
final class PerformanceAndQueryPlanIntegrationTest extends TestCase {

	/**
	 * Test table prefix.
	 *
	 * @var string
	 */
	private const TEST_PREFIX = 'mcperf_';

	/**
	 * Deterministic master encryption key for test Didar settings.
	 *
	 * @var string
	 */
	private const TEST_MASTER_KEY = 'imp-042-perf-integration-master-key-01234567';

	/**
	 * Primary database connection.
	 *
	 * @var mysqli|null
	 */
	private ?mysqli $conn_a = null;

	/**
	 * Secondary independent database connection.
	 *
	 * @var mysqli|null
	 */
	private ?mysqli $conn_b = null;

	/**
	 * Installs isolated InnoDB schema before each test.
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
	 * Cleans up open transactions, drops isolated tables, and closes connections.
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
	 * Verifies active MySQL/MariaDB server compatibility, InnoDB/utf8mb4 tables, and documented index definitions.
	 */
	public function test_real_database_compatibility_innodb_utf8mb4_and_schema_indexes(): void {
		$this->assertNotNull( $this->conn_a );

		$version_row = $this->conn_a->query( 'SELECT VERSION() AS ver' )->fetch_assoc();
		$server_ver  = is_array( $version_row ) ? (string) ( $version_row['ver'] ?? '' ) : '';
		$this->assertNotSame( '', $server_ver );

		$innodb_supported = false;
		$engines_res      = $this->conn_a->query( 'SHOW ENGINES' );
		$engine           = $engines_res->fetch_assoc();
		while ( is_array( $engine ) ) {
			if ( 'InnoDB' === ( $engine['Engine'] ?? '' ) ) {
				$support          = strtoupper( (string) ( $engine['Support'] ?? '' ) );
				$innodb_supported = in_array( $support, [ 'YES', 'DEFAULT' ], true );
			}
			$engine = $engines_res->fetch_assoc();
		}
		$this->assertTrue( $innodb_supported, "InnoDB must be available on database server {$server_ver}" );

		$probe = new class( $server_ver, $innodb_supported ) implements DatabaseCompatibilityProbeInterface {
			/**
			 * Server version string.
			 *
			 * @var string
			 */
			private string $server_ver;

			/**
			 * InnoDB flag.
			 *
			 * @var bool
			 */
			private bool $innodb_supported;

			/**
			 * Constructor.
			 *
			 * @param string $server_ver       Live DB version string.
			 * @param bool   $innodb_supported Live InnoDB flag.
			 */
			public function __construct( string $server_ver, bool $innodb_supported ) {
				$this->server_ver       = $server_ver;
				$this->innodb_supported = $innodb_supported;
			}

			/**
			 * Returns live DB version.
			 *
			 * @return string
			 */
			public function server_version(): string {
				return $this->server_ver;
			}

			/**
			 * Returns live InnoDB support.
			 *
			 * @return bool
			 */
			public function is_innodb_supported(): bool {
				return $this->innodb_supported;
			}
		};

		$checker = new VersionedInstallChecker( $probe, [], PHP_VERSION, static fn () => false );
		$checker->check();

		// Verify all custom tables use InnoDB + utf8mb4.
		foreach ( NonSecretConfig::allowed_table_suffixes() as $suffix ) {
			$table      = self::TEST_PREFIX . $suffix;
			$status_res = $this->conn_a->query( "SHOW TABLE STATUS LIKE '{$table}'" );
			$status     = $status_res ? $status_res->fetch_assoc() : null;
			$this->assertIsArray( $status, "Missing table status for {$table}" );
			$this->assertSame( 'InnoDB', $status['Engine'] ?? null, "Expected InnoDB on {$table}" );
			$this->assertSame( 0, strpos( (string) ( $status['Collation'] ?? '' ), 'utf8mb4' ), "Expected utf8mb4 collation on {$table}" );
		}

		// Verify critical performance/concurrency indexes exist.
		$slot_indexes = $this->list_index_names( self::TEST_PREFIX . 'mc_doctor_slots' );
		$this->assertContains( 'public', $slot_indexes );
		$this->assertContains( 'past', $slot_indexes );
		$this->assertContains( 'commit_expiry', $slot_indexes );

		$hold_indexes = $this->list_index_names( self::TEST_PREFIX . 'mc_slot_holds' );
		$this->assertContains( 'PRIMARY', $hold_indexes );
		$this->assertContains( 'context_hash', $hold_indexes );
		$this->assertContains( 'expiry', $hold_indexes );

		$tombstone_indexes = $this->list_index_names( self::TEST_PREFIX . 'mc_booked_tombstones' );
		$this->assertContains( 'slot_id', $tombstone_indexes );
		$this->assertContains( 'cleanup', $tombstone_indexes );
	}

	/**
	 * Populates 7,200 InnoDB slots across 12 doctors x 30 days and asserts EXPLAIN uses documented indexes without table scans.
	 */
	public function test_critical_queries_use_documented_indexes_without_full_table_scans(): void {
		$this->assertNotNull( $this->conn_a );

		$seeded       = $this->seed_multi_doctor_grid( 12 );
		$doctor_id    = $seeded['doctor_ids'][0];
		$start_date   = $seeded['start_date'];
		$end_date     = $seeded['end_date'];
		$utc_now_sql  = $seeded['utc_now_sql'];
		$slots_table  = self::TEST_PREFIX . 'mc_doctor_slots';
		$holds_table  = self::TEST_PREFIX . 'mc_slot_holds';
		$tombs_table  = self::TEST_PREFIX . 'mc_booked_tombstones';
		$ctx_table    = self::TEST_PREFIX . 'mc_hold_contexts';
		$drafts_table = self::TEST_PREFIX . 'mc_calendar_drafts';

		$this->conn_a->query( "ANALYZE TABLE `{$slots_table}`, `{$holds_table}`, `{$tombs_table}`, `{$ctx_table}`, `{$drafts_table}`" );

		// 1. Public 30-date selected-doctor availability query must use documented doctor-scoped index (`public` or `doctor_starts_at`) without ALL scan.
		$plan_public = $this->explain_prepared(
			"SELECT `slot_id`, `doctor_id`, `local_date`, `local_start_time`, `starts_at_utc`, `ends_at_utc`, `enabled`, `state`, `commit_token_hash`, `commit_started_at`, `commit_expires_at`, `created_at`, `updated_at` FROM `{$slots_table}` WHERE `doctor_id` = ? AND `local_date` BETWEEN ? AND ? AND `enabled` = 1 AND `state` = ? AND `starts_at_utc` > ? ORDER BY `local_date` ASC, `local_start_time` ASC",
			'sssss',
			[ $doctor_id, $start_date, $end_date, SlotState::AVAILABLE, $utc_now_sql ]
		);
		$this->assert_uses_index_without_full_scan( $plan_public, [ 'public', 'doctor_starts_at' ], 'public 30-date doctor slots read' );
		$this->assertStringContainsString( 'public', (string) ( $plan_public['possible_keys'] ?? '' ) );
		$this->assertLessThan( 1000, (int) $plan_public['rows'], 'Selected-doctor 30-date EXPLAIN estimate should stay bounded well below 7,200 rows.' );

		// 2. Past-slot cleanup query must use `past` index on ends_at_utc.
		$plan_past = $this->explain_prepared(
			"SELECT `slot_id` FROM `{$slots_table}` WHERE `ends_at_utc` <= ? ORDER BY `ends_at_utc` ASC, `slot_id` ASC LIMIT ?",
			'si',
			[ $utc_now_sql, 100 ]
		);
		$this->assert_uses_index_without_full_scan( $plan_past, [ 'past' ], 'past-slot cleanup batch scan' );

		// 3. Expired-commit recovery query must use `commit_expiry` index.
		$plan_commit = $this->explain_prepared(
			"SELECT `slot_id` FROM `{$slots_table}` WHERE `state` = ? AND `commit_expires_at` <= ? ORDER BY `slot_id` ASC LIMIT ?",
			'ssi',
			[ SlotState::BOOKING_IN_PROGRESS, $utc_now_sql, 100 ]
		);
		$this->assert_uses_index_without_full_scan( $plan_commit, [ 'commit_expiry' ], 'commit-lease recovery scan' );

		// 4. Hold expiry cleanup scan must use `expiry` index on mc_slot_holds.
		$plan_hold_expiry = $this->explain_prepared(
			"SELECT `slot_id` FROM `{$holds_table}` WHERE `expires_at` <= ? ORDER BY `expires_at` ASC, `slot_id` ASC LIMIT ?",
			'si',
			[ $utc_now_sql, 100 ]
		);
		$this->assert_uses_index_without_full_scan( $plan_hold_expiry, [ 'expiry' ], 'expired hold cleanup scan' );

		// 5. Booked tombstone cleanup scan must use `cleanup` index on mc_booked_tombstones.
		$plan_tombstone = $this->explain_prepared(
			"SELECT `tombstone_id` FROM `{$tombs_table}` WHERE `ends_at_utc` <= ? ORDER BY `ends_at_utc` ASC LIMIT ?",
			'si',
			[ $utc_now_sql, 100 ]
		);
		$this->assert_uses_index_without_full_scan( $plan_tombstone, [ 'cleanup' ], 'booked tombstone cleanup scan' );
	}

	/**
	 * Verifies 50 public 30-date reads execute fast against 7,200 InnoDB rows and 20 competing holds allow strictly one winner.
	 *
	 * @throws SlotHoldException When an unexpected hold failure other than slot_unavailable occurs.
	 */
	public function test_public_30_date_burst_reads_and_competing_hold_load_preserve_bounds_and_atomicity(): void {
		$this->assertNotNull( $this->conn_a );
		$this->assertNotNull( $this->conn_b );

		$seeded     = $this->seed_multi_doctor_grid( 12 );
		$service_id = Uuid::from_binary( $seeded['service_id'] );
		$doctor_ids = array_map(
			static fn ( string $bin ): string => Uuid::from_binary( $bin ),
			$seeded['doctor_ids']
		);

		$db_a         = new MysqliDatabaseConnection( $this->conn_a );
		$config       = new NonSecretConfig( null, static fn (): string => 'Asia/Tehran', self::TEST_PREFIX );
		$tx_a         = new TransactionRunner( $db_a );
		$cap_guard    = new CapabilityGuard( static fn (): bool => true, static fn (): bool => true );
		$doctors      = new DoctorRepository( $db_a, $config );
		$assignments  = new ServiceDoctorAssignmentRepository( $db_a, $config );
		$settings     = new SchedulingSettingsRepository( $db_a, $config );
		$slots        = new DoctorSlotRepository( $db_a, $config );
		$holds        = new SlotHoldRepository( $db_a, $config );
		$contexts     = new HoldContextRepository( $db_a, $config );
		$didar_repo   = new DidarSettingsRepository( $db_a, $config );
		$map_repo     = new DidarFieldMapRepository( $db_a, $config );
		$didar_svc    = new DidarSettingsService( $didar_repo, new DidarSecretCipher( self::TEST_MASTER_KEY ), $tx_a, $cap_guard );
		$readiness    = new IntegrationReadinessEvaluator( $didar_svc, $map_repo, $cap_guard, new ApprovedFixedFieldRegistry() );
		$tz_authority = new TimezoneAuthority( $config );
		$maint_store  = new SchedulingMaintenanceStore( static fn (): bool => false );

		$availability = new PublicAvailabilityService(
			$db_a,
			$doctors,
			$assignments,
			$settings,
			$slots,
			$holds,
			$readiness,
			$tz_authority,
			$maint_store
		);

		$started_at = microtime( true );
		$last_grid  = null;
		for ( $i = 0; $i < 50; $i++ ) {
			$doc_uuid  = $doctor_ids[ $i % count( $doctor_ids ) ];
			$last_grid = $availability->get_doctor_availability( $doc_uuid, $service_id );
			$this->assertCount( 30, $last_grid->horizon_dates() );
		}
		$elapsed = microtime( true ) - $started_at;

		$this->assertLessThan( 5.0, $elapsed, '50 indexed 30-date reads over 7,200 rows should complete well under 5 seconds.' );
		$this->assertNotNull( $last_grid );

		// Pick the first selectable future slot and run a 20-context hold burst against it.
		$target_slot_uuid = null;
		foreach ( $last_grid->slots() as $item ) {
			if ( $item->is_selectable() && null !== $item->slot_id() ) {
				$target_slot_uuid = $item->slot_id();
				break;
			}
		}
		$this->assertNotNull( $target_slot_uuid );
		$target_doctor_uuid = $last_grid->doctor_id();

		$db_b         = new MysqliDatabaseConnection( $this->conn_b );
		$hold_service = new SlotHoldService(
			$db_b,
			new TransactionRunner( $db_b ),
			new HoldContextRepository( $db_b, $config ),
			new DoctorSlotRepository( $db_b, $config ),
			new SlotHoldRepository( $db_b, $config ),
			new DoctorRepository( $db_b, $config ),
			new ServiceDoctorAssignmentRepository( $db_b, $config ),
			new SchedulingSettingsRepository( $db_b, $config ),
			$readiness,
			$tz_authority,
			$maint_store
		);
		unset( $contexts );

		$wins   = 0;
		$losses = 0;
		for ( $c = 0; $c < 20; $c++ ) {
			$context_hash = hash( 'sha256', 'burst-hold-ctx-' . $c, true );
			$form_ctx     = new FormContext( $context_hash, false );
			try {
				$acquired = $hold_service->acquire_hold( $target_slot_uuid, $target_doctor_uuid, $form_ctx );
				if ( $acquired->hold_token() !== '' ) {
					++$wins;
				}
			} catch ( SlotHoldException $exception ) {
				if ( SlotHoldException::CODE_SLOT_UNAVAILABLE === $exception->error_code() ) {
					++$losses;
				} else {
					throw $exception;
				}
			}
		}

		$this->assertSame( 1, $wins );
		$this->assertSame( 19, $losses );

		$holds_table    = self::TEST_PREFIX . 'mc_slot_holds';
		$target_slot_bs = Uuid::to_binary( $target_slot_uuid );
		$stmt           = $this->conn_a->prepare( "SELECT COUNT(*) AS cnt FROM `{$holds_table}` WHERE `slot_id` = ?" );
		$stmt->bind_param( 's', $target_slot_bs );
		$stmt->execute();
		$row = $stmt->get_result()->fetch_assoc();
		$stmt->close();

		$this->assertSame( 1, (int) ( $row['cnt'] ?? 0 ) );
	}

	/**
	 * Seeds 1 active service, N assigned active doctors, 30-day grid slots (N x 30 x 20), holds, and tombstones.
	 *
	 * @param int $doctor_count Number of doctors to populate.
	 * @return array{service_id:string,doctor_ids:string[],start_date:string,end_date:string,utc_now_sql:string}
	 */
	private function seed_multi_doctor_grid( int $doctor_count ): array {
		$this->assertNotNull( $this->conn_a );

		$db       = new MysqliDatabaseConnection( $this->conn_a );
		$config   = new NonSecretConfig( null, null, self::TEST_PREFIX );
		$runner   = new TransactionRunner( $db );
		$now_raw  = (string) $db->get_var( 'SELECT UTC_TIMESTAMP(6)' );
		$now_utc  = InstantCodec::parse_db_utc( $now_raw );
		$tehran   = new DateTimeZone( 'Asia/Tehran' );
		$grid_cfg = new GridConfiguration( 30, '09:00', '19:00' ); // 20 slots/day x 30 days = 600 slots/doctor.
		$grid     = SlotGridGenerator::generate_horizon_grid( $grid_cfg, $now_utc, $tehran );

		$service_id = Uuid::generate_v4_binary();
		$doctor_ids = [];
		for ( $d = 0; $d < $doctor_count; $d++ ) {
			$doctor_ids[] = Uuid::generate_v4_binary();
		}

		$runner->run(
			static function ( DatabaseConnectionInterface $conn ) use (
				$config,
				$now_utc,
				$now_raw,
				$grid_cfg,
				$grid,
				$service_id,
				$doctor_ids
			): void {
				$doctors     = new DoctorRepository( $conn, $config );
				$services    = new ServiceRepository( $conn, $config );
				$assignments = new ServiceDoctorAssignmentRepository( $conn, $config );
				$settings    = new SchedulingSettingsRepository( $conn, $config );
				$didar_repo  = new DidarSettingsRepository( $conn, $config );
				$map_repo    = new DidarFieldMapRepository( $conn, $config );

				$settings->insert_initial( $grid_cfg, 'Asia/Tehran' );

				$cipher = new DidarSecretCipher( self::TEST_MASTER_KEY );
				$didar_repo->save(
					new DidarSettingsRecord(
						true,
						DidarSettingsRecord::DEFAULT_BASE_URL,
						$cipher->encrypt( 'perf-test-api-key', DidarSecretCipher::CURRENT_KEY_VERSION ),
						DidarSecretCipher::CURRENT_KEY_VERSION,
						'owner-1',
						'pipe-1',
						'stage-1',
						$now_utc,
						$now_utc
					)
				);

				$registry = new ApprovedFixedFieldRegistry();
				foreach ( $registry->fixed_definitions() as $definition ) {
					$map_repo->upsert_map(
						$definition->local_key(),
						$definition->didar_key(),
						$definition->expected_type(),
						true,
						$now_utc
					);
				}

				$services->insert(
					$service_id,
					new LocalizedNameSet( 'مشاوره', 'استشارة', 'Consultation' ),
					true,
					'any',
					null,
					null,
					[]
				);

				$slots_table = $config->table_name( 'mc_doctor_slots' );
				$holds_table = $config->table_name( 'mc_slot_holds' );
				$tombs_table = $config->table_name( 'mc_booked_tombstones' );
				$ctx_table   = $config->table_name( 'mc_hold_contexts' );

				$future_exp_sql = InstantCodec::format_db_utc( $now_utc->modify( '+10 minutes' ) );
				$past_sql       = InstantCodec::format_db_utc( $now_utc->modify( '-2 days' ) );
				$commit_token   = Crypto::hash_token( 'perf-commit' );

				$slot_batch_sql    = [];
				$slot_batch_params = [];
				$row_placeholder   = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';

				foreach ( $doctor_ids as $doc_index => $doc_bin ) {
					$doctors->insert_with_calendar_revision(
						$doc_bin,
						new LocalizedNameSet( 'پزشک ' . $doc_index, 'طبيب ' . $doc_index, 'Dr ' . $doc_index ),
						true
					);
					$assignments->insert_assignment( $service_id, $doc_bin );

					foreach ( $grid->candidates() as $slot_index => $candidate ) {
						$slot_bin = Uuid::generate_v4_binary();
						$state    = SlotState::AVAILABLE;
						$enabled  = 1;
						$starts   = $candidate->db_starts_at_utc();
						$ends     = $candidate->db_ends_at_utc();
						$c_hash   = null;
						$c_start  = null;
						$c_exp    = null;

						// Seed representative past, booking_in_progress, expired holds, and expired tombstones for EXPLAIN selectivity.
						if ( $slot_index < 5 ) {
							$slot_past_sql = InstantCodec::format_db_utc( $now_utc->modify( '-' . ( 48 + $slot_index ) . ' hours' ) );
							$starts        = $slot_past_sql;
							$ends          = $slot_past_sql;
						} elseif ( $slot_index < 10 ) {
							$state   = SlotState::BOOKING_IN_PROGRESS;
							$c_hash  = $commit_token;
							$c_start = $past_sql;
							$c_exp   = $past_sql;
						}

						$slot_batch_sql[] = $row_placeholder;
						array_push(
							$slot_batch_params,
							$slot_bin,
							$doc_bin,
							$candidate->local_date(),
							$candidate->local_start_time(),
							$starts,
							$ends,
							$enabled,
							$state,
							$c_hash,
							$c_start,
							$c_exp,
							$now_raw,
							$now_raw
						);

						if ( 100 === count( $slot_batch_sql ) ) {
							$conn->execute(
								"INSERT INTO `{$slots_table}` (`slot_id`, `doctor_id`, `local_date`, `local_start_time`, `starts_at_utc`, `ends_at_utc`, `enabled`, `state`, `commit_token_hash`, `commit_started_at`, `commit_expires_at`, `created_at`, `updated_at`) VALUES " . implode( ', ', $slot_batch_sql ),
								$slot_batch_params
							);
							$slot_batch_sql    = [];
							$slot_batch_params = [];
						}

						if ( $slot_index >= 10 && $slot_index < 40 ) {
							$ctx_hash = hash( 'sha256', "seed-ctx-{$doc_index}-{$slot_index}", true );
							$hold_tok = Crypto::hash_token( "hold-tok-{$doc_index}-{$slot_index}" );
							$exp_col  = $slot_index < 25 ? $past_sql : $future_exp_sql;

							$conn->execute(
								"INSERT INTO `{$ctx_table}` (`context_hash`, `current_slot_id`, `created_at`, `updated_at`) VALUES (?, ?, ?, ?)",
								[ $ctx_hash, $slot_bin, $now_raw, $now_raw ]
							);
							$conn->execute(
								"INSERT INTO `{$holds_table}` (`slot_id`, `context_hash`, `hold_token_hash`, `issued_at`, `expires_at`) VALUES (?, ?, ?, ?, ?)",
								[ $slot_bin, $ctx_hash, $hold_tok, $now_raw, $exp_col ]
							);
						}

						if ( $slot_index >= 40 && $slot_index < 70 ) {
							$tomb_id = Uuid::generate_v4_binary();
							$t_ends  = $slot_index < 55 ? $past_sql : InstantCodec::format_db_utc( $now_utc->modify( '+3 days' ) );
							$conn->execute(
								"INSERT INTO `{$tombs_table}` (`tombstone_id`, `slot_id`, `doctor_id`, `service_id`, `doctor_name_fa`, `doctor_name_ar`, `doctor_name_en`, `service_name_fa`, `service_name_ar`, `service_name_en`, `starts_at_utc`, `ends_at_utc`, `terminal_state`, `created_at`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
								[
									$tomb_id,
									$slot_bin,
									$doc_bin,
									$service_id,
									'پزشک ' . $doc_index,
									'طبيب ' . $doc_index,
									'Dr ' . $doc_index,
									'مشاوره',
									'استشارة',
									'Consultation',
									$starts,
									$t_ends,
									SlotState::BOOKED,
									$now_raw,
								]
							);
						}
					}
				}

				if ( [] !== $slot_batch_sql ) {
					$conn->execute(
						"INSERT INTO `{$slots_table}` (`slot_id`, `doctor_id`, `local_date`, `local_start_time`, `starts_at_utc`, `ends_at_utc`, `enabled`, `state`, `commit_token_hash`, `commit_started_at`, `commit_expires_at`, `created_at`, `updated_at`) VALUES " . implode( ', ', $slot_batch_sql ),
						$slot_batch_params
					);
				}
			}
		);

		return [
			'service_id'  => $service_id,
			'doctor_ids'  => $doctor_ids,
			'start_date'  => $grid->horizon()->start_date(),
			'end_date'    => $grid->horizon()->end_date(),
			'utc_now_sql' => $now_raw,
		];
	}

	/**
	 * Executes EXPLAIN on a parameterized query and returns the primary EXPLAIN row.
	 *
	 * @param string            $sql    SELECT statement to explain.
	 * @param string            $types  mysqli bind_param type string.
	 * @param array<int, mixed> $params Positional bound values.
	 * @return array<string, mixed>
	 */
	private function explain_prepared( string $sql, string $types, array $params ): array {
		$this->assertNotNull( $this->conn_a );

		$stmt = $this->conn_a->prepare( 'EXPLAIN ' . $sql );
		$stmt->bind_param( $types, ...$params );
		$stmt->execute();
		$row = $stmt->get_result()->fetch_assoc();
		$stmt->close();

		$this->assertIsArray( $row );

		return $row;
	}

	/**
	 * Asserts EXPLAIN selected an expected documented index and avoided a full table scan.
	 *
	 * @param array<string, mixed> $plan             EXPLAIN row.
	 * @param string[]             $expected_indexes Allowed documented index names.
	 * @param string               $label            Diagnostic query description.
	 * @return void
	 */
	private function assert_uses_index_without_full_scan( array $plan, array $expected_indexes, string $label ): void {
		$actual_type = strtoupper( (string) ( $plan['type'] ?? '' ) );
		$actual_key  = (string) ( $plan['key'] ?? '' );

		$this->assertNotSame( 'ALL', $actual_type, "Full table scan detected for {$label}" );
		$this->assertContains(
			$actual_key,
			$expected_indexes,
			'Expected index in [' . implode( ', ', $expected_indexes ) . "] for {$label}; got '{$actual_key}' (possible: " . (string) ( $plan['possible_keys'] ?? '' ) . ')'
		);
	}

	/**
	 * Lists all defined index names for an InnoDB table.
	 *
	 * @param string $table Fully prefixed table name.
	 * @return string[]
	 */
	private function list_index_names( string $table ): array {
		$this->assertNotNull( $this->conn_a );

		$res   = $this->conn_a->query( "SHOW INDEX FROM `{$table}`" );
		$names = [];
		$row   = $res->fetch_assoc();
		while ( is_array( $row ) ) {
			if ( isset( $row['Key_name'] ) ) {
				$names[] = (string) $row['Key_name'];
			}
			$row = $res->fetch_assoc();
		}

		return array_values( array_unique( $names ) );
	}

	/**
	 * Drops isolated test tables cleanly.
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
