<?php
/**
 * Real two-connection InnoDB concurrency integration tests for SlotHoldService (TEST H1-H3c / IMP-022).
 *
 * @package MahanClinic\Booking\Tests\Integration
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Booking\BookingDomainServices;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\LocalizedNameSet;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentRepository;
use MahanClinic\Booking\Booking\Catalog\ServiceRepository;
use MahanClinic\Booking\Booking\Scheduling\GridConfiguration;
use MahanClinic\Booking\Booking\Scheduling\SchedulingMaintenanceStore;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\HoldContextRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldException;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldService;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Didar\FieldMap\ApprovedFixedFieldRegistry;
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
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Uuid;
use MahanClinic\Booking\Tests\Support\DatabaseTestConnectionFactory;
use mysqli;
use mysqli_sql_exception;
use RuntimeException;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Exercises TEST H1, H2, H3, H3a, H3b, and H3c against real MySQL/MariaDB InnoDB row locks and two independent connections.
 */
final class SlotHoldConcurrencyIntegrationTest extends TestCase {

	/**
	 * Isolated integration test table prefix.
	 *
	 * @var string
	 */
	private const TEST_PREFIX = 'mcholdit_';

	/**
	 * Deterministic cipher master key for test readiness.
	 *
	 * @var string
	 */
	private const TEST_MASTER_KEY = 'integration-test-master-key-for-imp-022';

	/**
	 * Deterministic HMAC secret for context hashing.
	 *
	 * @var string
	 */
	private const TEST_HMAC_SECRET = 'integration-test-hmac-for-imp-022';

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
	 * Verifies TEST H1: A and B simultaneously acquire S after barrier -> exactly one mc_slot_holds(S, winner); loser gets slot_unavailable.
	 */
	public function test_h1_two_connections_racing_same_slot_at_barrier_produce_exactly_one_hold(): void {
		$fixture = $this->seed_future_fixture( 1 );
		$slot_s  = $fixture['slots'][0];
		$ctx_a   = $this->make_context( 'h1-context-a' );
		$ctx_b   = $this->make_context( 'h1-context-b' );

		$outcomes = $this->run_two_worker_barrier(
			[
				'wp_timezone'      => 'Asia/Tehran',
				'table_prefix'     => self::TEST_PREFIX,
				'master_key'       => self::TEST_MASTER_KEY,
				'context_hash_hex' => $ctx_a->context_hash_hex(),
				'slot_uuid'        => Uuid::from_binary( $slot_s ),
				'doctor_uuid'      => Uuid::from_binary( $fixture['doctor_id'] ),
				'service_uuid'     => Uuid::from_binary( $fixture['service_id'] ),
			],
			[
				'wp_timezone'      => 'Asia/Tehran',
				'table_prefix'     => self::TEST_PREFIX,
				'master_key'       => self::TEST_MASTER_KEY,
				'context_hash_hex' => $ctx_b->context_hash_hex(),
				'slot_uuid'        => Uuid::from_binary( $slot_s ),
				'doctor_uuid'      => Uuid::from_binary( $fixture['doctor_id'] ),
				'service_uuid'     => Uuid::from_binary( $fixture['service_id'] ),
			],
			true
		);

		$ok_count  = 0;
		$err_codes = [];
		foreach ( $outcomes as $outcome ) {
			if ( 'ok' === $outcome['status'] ) {
				++$ok_count;
			} elseif ( 'hold_error' === $outcome['status'] ) {
				$err_codes[] = $outcome['code'];
			}
		}

		$this->assertSame( 1, $ok_count );
		$this->assertSame( [ SlotHoldException::CODE_SLOT_UNAVAILABLE ], $err_codes );

		$holds = $this->fetch_all_holds();
		$this->assertCount( 1, $holds );
		$this->assertSame( $slot_s, $holds[0]['slot_id'] );
	}

	/**
	 * Verifies TEST H2: Two simultaneous acquire requests from context A (S and T) serialize via HoldContext leaving one A hold and zero duplicate rows.
	 */
	public function test_h2_same_context_simultaneous_requests_serialize_with_single_context_and_single_hold(): void {
		$fixture = $this->seed_future_fixture( 2 );
		$slot_s  = $fixture['slots'][0];
		$slot_t  = $fixture['slots'][1];
		$ctx_a   = $this->make_context( 'h2-context-a' );

		$outcomes = $this->run_two_worker_barrier(
			[
				'wp_timezone'      => 'Asia/Tehran',
				'table_prefix'     => self::TEST_PREFIX,
				'master_key'       => self::TEST_MASTER_KEY,
				'context_hash_hex' => $ctx_a->context_hash_hex(),
				'slot_uuid'        => Uuid::from_binary( $slot_s ),
				'doctor_uuid'      => Uuid::from_binary( $fixture['doctor_id'] ),
				'service_uuid'     => Uuid::from_binary( $fixture['service_id'] ),
			],
			[
				'wp_timezone'      => 'Asia/Tehran',
				'table_prefix'     => self::TEST_PREFIX,
				'master_key'       => self::TEST_MASTER_KEY,
				'context_hash_hex' => $ctx_a->context_hash_hex(),
				'slot_uuid'        => Uuid::from_binary( $slot_t ),
				'doctor_uuid'      => Uuid::from_binary( $fixture['doctor_id'] ),
				'service_uuid'     => Uuid::from_binary( $fixture['service_id'] ),
			],
			false
		);

		$ok_count  = 0;
		$err_codes = [];
		foreach ( $outcomes as $outcome ) {
			if ( 'ok' === $outcome['status'] ) {
				++$ok_count;
			} elseif ( 'hold_error' === $outcome['status'] ) {
				$err_codes[] = $outcome['code'];
			}
		}

		$this->assertSame( 1, $ok_count );
		$this->assertSame( [ SlotHoldException::CODE_HOLD_INVALID ], $err_codes );

		$holds = $this->fetch_all_holds();
		$this->assertCount( 1, $holds );
		$this->assertSame( $ctx_a->context_hash(), $holds[0]['context_hash'] );
	}

	/**
	 * Verifies TEST H3, H3a, and H3c against real InnoDB connections.
	 */
	public function test_h3_h3a_and_h3c_replacement_rollback_and_expired_previous_hold(): void {
		$this->assertNotNull( $this->conn_a );
		$this->assertNotNull( $this->conn_b );

		$fixture = $this->seed_future_fixture( 3 );
		$slot_s  = $fixture['slots'][0];
		$slot_t  = $fixture['slots'][1];
		$slot_u  = $fixture['slots'][2];

		$svc_a = $this->create_mysqli_service( $this->conn_a );
		$svc_b = $this->create_mysqli_service( $this->conn_b );
		$ctx_a = $this->make_context( 'h3-context-a' );
		$ctx_b = $this->make_context( 'h3-context-b' );

		$hold_a1 = $svc_a->acquire_hold( Uuid::from_binary( $slot_s ), Uuid::from_binary( $fixture['doctor_id'] ), $ctx_a );
		$hold_b1 = $svc_b->acquire_hold( Uuid::from_binary( $slot_t ), Uuid::from_binary( $fixture['doctor_id'] ), $ctx_b );

		// H3a: A attempts replacement S -> T (held by B) -> fails/rolls back, A keeps S with original hash/expiry.
		$before_holds = $this->fetch_all_holds();
		try {
			$svc_a->acquire_hold( Uuid::from_binary( $slot_t ), Uuid::from_binary( $fixture['doctor_id'] ), $ctx_a, $hold_a1->hold_token() );
			$this->fail( 'Expected slot_unavailable when replacing onto B-held slot T.' );
		} catch ( SlotHoldException $exception ) {
			$this->assertSame( SlotHoldException::CODE_SLOT_UNAVAILABLE, $exception->error_code() );
		}
		$this->assertSame( $before_holds, $this->fetch_all_holds() );

		// H3: A replaces S -> U in one transaction -> single hold row for A at U, S available, U held.
		$hold_a2 = $svc_a->acquire_hold( Uuid::from_binary( $slot_u ), Uuid::from_binary( $fixture['doctor_id'] ), $ctx_a, $hold_a1->hold_token() );
		$this->assertTrue( $hold_a2->is_replaced() );
		$this->assertNotSame( $hold_a1->hold_token(), $hold_a2->hold_token() );

		$holds_after_h3 = $this->fetch_all_holds();
		$this->assertCount( 2, $holds_after_h3 );
		$by_slot = [];
		foreach ( $holds_after_h3 as $row ) {
			$by_slot[ $row['slot_id'] ] = $row;
		}
		$this->assertArrayNotHasKey( $slot_s, $by_slot );
		$this->assertArrayHasKey( $slot_u, $by_slot );
		$this->assertSame( $ctx_a->context_hash(), $by_slot[ $slot_u ]['context_hash'] );
		$this->assertSame( $ctx_b->context_hash(), $by_slot[ $slot_t ]['context_hash'] );
		$this->assertNotEmpty( $hold_b1->hold_token() );

		// H3c: Force A's hold on U to be expired in DB UTC, then A requests S -> expired U removed, A gets S.
		$holds_table = self::TEST_PREFIX . 'mc_slot_holds';
		$stmt        = $this->conn_a->prepare( "UPDATE `{$holds_table}` SET `expires_at` = '2020-01-01 00:00:00.000000' WHERE `slot_id` = ?" );
		$stmt->bind_param( 's', $slot_u );
		$stmt->execute();
		$stmt->close();

		$hold_a3 = $svc_a->acquire_hold( Uuid::from_binary( $slot_s ), Uuid::from_binary( $fixture['doctor_id'] ), $ctx_a );
		$this->assertFalse( $hold_a3->is_replaced() );
		$holds_after_h3c = $this->fetch_all_holds();
		$by_slot_h3c     = [];
		foreach ( $holds_after_h3c as $row ) {
			$by_slot_h3c[ $row['slot_id'] ] = $row;
		}
		$this->assertArrayNotHasKey( $slot_u, $by_slot_h3c );
		$this->assertArrayHasKey( $slot_s, $by_slot_h3c );
		$this->assertSame( $ctx_a->context_hash(), $by_slot_h3c[ $slot_s ]['context_hash'] );
	}

	/**
	 * Verifies TEST H3b: A holds S, B holds T, U is available; synchronized A:S->U and B:T->U allow at most one replacement while loser keeps original hold.
	 */
	public function test_h3b_concurrent_replacements_to_same_target_slot_preserve_loser_hold(): void {
		$this->assertNotNull( $this->conn_a );
		$this->assertNotNull( $this->conn_b );

		$fixture = $this->seed_future_fixture( 3 );
		$slot_s  = $fixture['slots'][0];
		$slot_t  = $fixture['slots'][1];
		$slot_u  = $fixture['slots'][2];

		$svc_a = $this->create_mysqli_service( $this->conn_a );
		$svc_b = $this->create_mysqli_service( $this->conn_b );
		$ctx_a = $this->make_context( 'h3b-context-a' );
		$ctx_b = $this->make_context( 'h3b-context-b' );

		$hold_a1 = $svc_a->acquire_hold( Uuid::from_binary( $slot_s ), Uuid::from_binary( $fixture['doctor_id'] ), $ctx_a );
		$hold_b1 = $svc_b->acquire_hold( Uuid::from_binary( $slot_t ), Uuid::from_binary( $fixture['doctor_id'] ), $ctx_b );

		$outcomes = $this->run_two_worker_barrier(
			[
				'wp_timezone'        => 'Asia/Tehran',
				'table_prefix'       => self::TEST_PREFIX,
				'master_key'         => self::TEST_MASTER_KEY,
				'context_hash_hex'   => $ctx_a->context_hash_hex(),
				'slot_uuid'          => Uuid::from_binary( $slot_u ),
				'doctor_uuid'        => Uuid::from_binary( $fixture['doctor_id'] ),
				'service_uuid'       => Uuid::from_binary( $fixture['service_id'] ),
				'claimed_hold_token' => $hold_a1->hold_token(),
			],
			[
				'wp_timezone'        => 'Asia/Tehran',
				'table_prefix'       => self::TEST_PREFIX,
				'master_key'         => self::TEST_MASTER_KEY,
				'context_hash_hex'   => $ctx_b->context_hash_hex(),
				'slot_uuid'          => Uuid::from_binary( $slot_u ),
				'doctor_uuid'        => Uuid::from_binary( $fixture['doctor_id'] ),
				'service_uuid'       => Uuid::from_binary( $fixture['service_id'] ),
				'claimed_hold_token' => $hold_b1->hold_token(),
			],
			true
		);

		$ok_count  = 0;
		$err_codes = [];
		foreach ( $outcomes as $outcome ) {
			if ( 'ok' === $outcome['status'] ) {
				++$ok_count;
			} elseif ( 'hold_error' === $outcome['status'] ) {
				$err_codes[] = $outcome['code'];
			}
		}

		$this->assertSame( 1, $ok_count );
		$this->assertSame( [ SlotHoldException::CODE_SLOT_UNAVAILABLE ], $err_codes );

		$holds = $this->fetch_all_holds();
		$this->assertCount( 2, $holds );

		$by_ctx = [];
		foreach ( $holds as $row ) {
			$by_ctx[ $row['context_hash'] ] = $row;
		}
		$this->assertCount( 2, $by_ctx );

		if ( 'ok' === $outcomes[0]['status'] ) {
			$this->assertSame( $slot_u, $by_ctx[ $ctx_a->context_hash() ]['slot_id'] );
			$this->assertSame( $slot_t, $by_ctx[ $ctx_b->context_hash() ]['slot_id'] );
			$this->assertTrue( Crypto::verify_token_hash( $hold_b1->hold_token(), (string) $by_ctx[ $ctx_b->context_hash() ]['hold_token_hash'] ) );
		} else {
			$this->assertSame( $slot_s, $by_ctx[ $ctx_a->context_hash() ]['slot_id'] );
			$this->assertSame( $slot_u, $by_ctx[ $ctx_b->context_hash() ]['slot_id'] );
			$this->assertTrue( Crypto::verify_token_hash( $hold_a1->hold_token(), (string) $by_ctx[ $ctx_a->context_hash() ]['hold_token_hash'] ) );
		}
	}

	/**
	 * Verifies TEST H6, H7, and H8 against real InnoDB connections and wired BookingDomainServices.
	 */
	public function test_h6_h7_and_h8_real_innodb_stale_release_and_domain_invalidation(): void {
		$this->assertNotNull( $this->conn_a );
		$this->assertNotNull( $this->conn_b );

		$fixture = $this->seed_future_fixture( 2 );
		$slot_s  = $fixture['slots'][0];
		$slot_t  = $fixture['slots'][1];
		$doc_id  = Uuid::from_binary( $fixture['doctor_id'] );
		$svc_id  = Uuid::from_binary( $fixture['service_id'] );

		$config = new NonSecretConfig(
			static fn ( string $name, $default_value ) => $default_value,
			static fn (): string => 'Asia/Tehran',
			self::TEST_PREFIX
		);

		$admin_domain = new BookingDomainServices(
			new MysqliDatabaseConnection( $this->conn_a ),
			new CapabilityGuard(
				static fn (): bool => true,
				static fn (): bool => true
			),
			$config,
			new DidarSecretCipher( self::TEST_MASTER_KEY )
		);
		$public_holds = $this->create_mysqli_service( $this->conn_b );
		$ctx_a        = $this->make_context( 'h6-h8-context-a' );

		// H6: Acquire S (a1), replace S -> T (a2), then stale release (S, a1) -> 0 rows deleted, T(a2) remains.
		$hold_a1 = $public_holds->acquire_hold( Uuid::from_binary( $slot_s ), $doc_id, $ctx_a, null, $svc_id );
		$hold_a2 = $public_holds->acquire_hold( Uuid::from_binary( $slot_t ), $doc_id, $ctx_a, $hold_a1->hold_token(), $svc_id );
		$stale   = $public_holds->release_for_cancel( Uuid::from_binary( $slot_s ), $ctx_a, $hold_a1->hold_token() );
		$this->assertFalse( $stale->is_released() );
		$holds_h6 = $this->fetch_all_holds();
		$this->assertCount( 1, $holds_h6 );
		$this->assertSame( $slot_t, $holds_h6[0]['slot_id'] );
		$this->assertTrue( Crypto::verify_token_hash( $hold_a2->hold_token(), (string) $holds_h6[0]['hold_token_hash'] ) );

		// H7: Admin disables T via DoctorCalendarService::save_calendar while keeping S enabled -> T hold deleted and S remains available.
		$slot_repo_a = new DoctorSlotRepository( new MysqliDatabaseConnection( $this->conn_a ), $config );
		$slot_s_row  = $slot_repo_a->find_by_id( $slot_s );
		$this->assertNotNull( $slot_s_row );

		$cal = $admin_domain->doctor_calendar()->load_calendar( $doc_id );
		$admin_domain->doctor_calendar()->save_calendar(
			$doc_id,
			[
				[
					'local_date' => $slot_s_row->local_date(),
					'local_time' => '09:00',
					'enabled'    => true,
				],
			],
			$cal->revision(),
			$cal->scheduling_revision()
		);
		$this->assertCount( 0, $this->fetch_all_holds() );

		// H8: Acquire S, then global grid change removes S hold and updates revisions.
		$public_holds->acquire_hold( Uuid::from_binary( $slot_s ), $doc_id, $ctx_a, null, $svc_id );
		$this->assertCount( 1, $this->fetch_all_holds() );
		$admin_domain->scheduling_settings()->save_global_grid( 60, '09:00', '12:00', true );
		$this->assertCount( 0, $this->fetch_all_holds() );
	}

	/**
	 * Launches two independent PHP worker processes, waits for barrier readiness, releases concurrently, and returns outcomes.
	 *
	 * @param array<string, mixed> $task_a               First worker JSON payload.
	 * @param array<string, mixed> $task_b               Second worker JSON payload.
	 * @param bool                 $require_both_barriers Whether both workers must hit READY before releasing barrier.
	 * @return array<int, array<string, mixed>>
	 * @throws RuntimeException When worker processes fail to spawn or complete.
	 */
	private function run_two_worker_barrier( array $task_a, array $task_b, bool $require_both_barriers ): array {
		// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Spawns isolated CLI PHP workers for real two-connection InnoDB barrier testing.
		$worker_script = dirname( __DIR__ ) . '/Support/HoldConcurrencyWorker.php';
		$descriptors   = [
			0 => [ 'pipe', 'r' ],
			1 => [ 'pipe', 'w' ],
			2 => [ 'pipe', 'w' ],
		];

		$proc_a = proc_open( [ PHP_BINARY, $worker_script ], $descriptors, $pipes_a );
		$proc_b = proc_open( [ PHP_BINARY, $worker_script ], $descriptors, $pipes_b );

		if ( ! is_resource( $proc_a ) || ! is_resource( $proc_b ) ) {
			throw new RuntimeException( 'Failed to spawn concurrency test workers.' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Integration worker IPC outside WP core.
		fwrite( $pipes_a[0], json_encode( $task_a ) . "\n" );
		fflush( $pipes_a[0] );

		// Wait for worker A to reach the pre-slot-lock barrier.
		$ready_a = fgets( $pipes_a[1] );
		$this->assertSame( "READY\n", $ready_a );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Integration worker IPC outside WP core.
		fwrite( $pipes_b[0], json_encode( $task_b ) . "\n" );
		fflush( $pipes_b[0] );

		if ( $require_both_barriers ) {
			$ready_b = fgets( $pipes_b[1] );
			$this->assertSame( "READY\n", $ready_b );
		}

		// Release barrier simultaneously.
		fwrite( $pipes_a[0], "GO\n" );
		fflush( $pipes_a[0] );
		fwrite( $pipes_b[0], "GO\n" );
		fflush( $pipes_b[0] );

		$out_a = fgets( $pipes_a[1] );
		$out_b = $require_both_barriers ? fgets( $pipes_b[1] ) : null;
		if ( ! $require_both_barriers ) {
			$line1 = fgets( $pipes_b[1] );
			if ( "READY\n" === $line1 ) {
				$out_b = fgets( $pipes_b[1] );
			} else {
				$out_b = $line1;
			}
		}

		fclose( $pipes_a[0] );
		fclose( $pipes_a[1] );
		fclose( $pipes_a[2] );
		fclose( $pipes_b[0] );
		fclose( $pipes_b[1] );
		fclose( $pipes_b[2] );
		proc_close( $proc_a );
		proc_close( $proc_b );
		// phpcs:enable WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		$decoded_a = json_decode( trim( (string) $out_a ), true );
		$decoded_b = json_decode( trim( (string) $out_b ), true );
		$this->assertIsArray( $decoded_a );
		$this->assertIsArray( $decoded_b );

		return [ $decoded_a, $decoded_b ];
	}

	/**
	 * Seeds a complete future scheduling, catalog, readiness, and N-slot fixture in the real test database.
	 *
	 * @param int $slot_count Number of consecutive future available slots to create.
	 * @return array{doctor_id:string,service_id:string,slots:string[]}
	 */
	private function seed_future_fixture( int $slot_count ): array {
		$this->assertNotNull( $this->conn_a );

		$db     = new MysqliDatabaseConnection( $this->conn_a );
		$config = new NonSecretConfig( null, null, self::TEST_PREFIX );
		$runner = new TransactionRunner( $db );

		$doctors     = new DoctorRepository( $db, $config );
		$services    = new ServiceRepository( $db, $config );
		$assignments = new ServiceDoctorAssignmentRepository( $db, $config );
		$settings    = new SchedulingSettingsRepository( $db, $config );
		$slots_repo  = new DoctorSlotRepository( $db, $config );
		$didar_repo  = new DidarSettingsRepository( $db, $config );
		$map_repo    = new DidarFieldMapRepository( $db, $config );

		$doctor_id  = Uuid::generate_v4_binary();
		$service_id = Uuid::generate_v4_binary();
		$slot_ids   = [];

		$runner->run(
			static function ( DatabaseConnectionInterface $conn ) use (
				$doctors,
				$services,
				$assignments,
				$settings,
				$slots_repo,
				$didar_repo,
				$map_repo,
				$doctor_id,
				$service_id,
				$slot_count,
				&$slot_ids
			): void {
				$now_raw = (string) $conn->get_var( 'SELECT UTC_TIMESTAMP(6)' );
				$now_utc = InstantCodec::parse_db_utc( $now_raw );
				$tehran  = new DateTimeZone( 'Asia/Tehran' );

				$settings->insert_initial( new GridConfiguration( 30, '09:00', '12:00' ), 'Asia/Tehran' );

				$cipher = new DidarSecretCipher( self::TEST_MASTER_KEY );
				$didar_repo->save(
					new DidarSettingsRecord(
						true,
						'https://app.didar.me',
						$cipher->encrypt( 'test-api-key', DidarSecretCipher::CURRENT_KEY_VERSION ),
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

				$doctors->insert_with_calendar_revision(
					$doctor_id,
					new LocalizedNameSet( 'دکتر تست', 'طبيب اختبار', 'Dr. Integration' ),
					true
				);
				$services->insert(
					$service_id,
					new LocalizedNameSet( 'مشاوره', 'استشارة', 'Consultation' ),
					true,
					'any',
					null,
					null,
					[]
				);
				$assignments->insert_assignment( $service_id, $doctor_id );

				$tomorrow_local = $now_utc->setTimezone( $tehran )->modify( '+1 day' )->format( 'Y-m-d' );
				$times          = [ '09:00:00', '09:30:00', '10:00:00', '10:30:00' ];

				for ( $i = 0; $i < $slot_count; $i++ ) {
					$local_dt   = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $tomorrow_local . ' ' . $times[ $i ], $tehran );
					$starts_utc = $local_dt->setTimezone( new DateTimeZone( 'UTC' ) );
					$ends_utc   = $starts_utc->modify( '+30 minutes' );
					$slot_id    = Uuid::generate_v4_binary();

					$slots_repo->create_configured_slot(
						$slot_id,
						$doctor_id,
						$tomorrow_local,
						$times[ $i ],
						$starts_utc,
						$ends_utc,
						SlotState::AVAILABLE,
						true
					);
					$slot_ids[] = $slot_id;
				}
			}
		);

		return [
			'doctor_id'  => $doctor_id,
			'service_id' => $service_id,
			'slots'      => $slot_ids,
		];
	}

	/**
	 * Creates a SlotHoldService bound to a real mysqli connection.
	 *
	 * @param mysqli $mysqli Active independent mysqli connection.
	 * @return SlotHoldService
	 */
	private function create_mysqli_service( mysqli $mysqli ): SlotHoldService {
		$conn   = new MysqliDatabaseConnection( $mysqli );
		$config = new NonSecretConfig(
			static fn ( string $name, $default_value ) => $default_value,
			static fn (): string => 'Asia/Tehran',
			self::TEST_PREFIX
		);
		$tx     = new TransactionRunner( $conn );
		$guard  = new CapabilityGuard( static fn (): bool => false );

		$didar_settings = new DidarSettingsService(
			new DidarSettingsRepository( $conn, $config ),
			new DidarSecretCipher( self::TEST_MASTER_KEY ),
			$tx,
			$guard
		);
		$readiness      = new IntegrationReadinessEvaluator(
			$didar_settings,
			new DidarFieldMapRepository( $conn, $config ),
			$guard
		);

		return new SlotHoldService(
			$conn,
			$tx,
			new HoldContextRepository( $conn, $config ),
			new DoctorSlotRepository( $conn, $config ),
			new SlotHoldRepository( $conn, $config ),
			new DoctorRepository( $conn, $config ),
			new ServiceDoctorAssignmentRepository( $conn, $config ),
			new SchedulingSettingsRepository( $conn, $config ),
			$readiness,
			new TimezoneAuthority( $config ),
			new SchedulingMaintenanceStore( static fn ( string $name, $default_value ) => $default_value )
		);
	}

	/**
	 * Fetches all committed mc_slot_holds rows ordered by slot_id.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function fetch_all_holds(): array {
		$this->assertNotNull( $this->conn_a );

		$table = self::TEST_PREFIX . 'mc_slot_holds';
		$res   = $this->conn_a->query( "SELECT `slot_id`, `context_hash`, `hold_token_hash`, `issued_at`, `expires_at` FROM `{$table}` ORDER BY `slot_id` ASC" );

		return $res ? $res->fetch_all( MYSQLI_ASSOC ) : [];
	}

	/**
	 * Builds a FormContext with HMAC-SHA256 derived BINARY(32) context_hash.
	 *
	 * @param string $raw_cookie Raw opaque context secret.
	 * @return FormContext
	 */
	private function make_context( string $raw_cookie ): FormContext {
		return new FormContext( Crypto::derive_context_hash( $raw_cookie, self::TEST_HMAC_SECRET ), false );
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
