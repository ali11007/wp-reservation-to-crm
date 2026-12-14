<?php
/**
 * Real two-connection InnoDB concurrency integration tests for calendar CAS and private drafts (TEST C1-C7, D1-D4 / IMP-040).
 *
 * @package MahanClinic\Booking\Tests\Integration
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Integration;

use DateTimeZone;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\LocalizedNameSet;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentRepository;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentService;
use MahanClinic\Booking\Booking\Catalog\ServiceRepository;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftException;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftRepository;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftService;
use MahanClinic\Booking\Booking\Scheduling\DoctorCalendarException;
use MahanClinic\Booking\Booking\Scheduling\DoctorCalendarService;
use MahanClinic\Booking\Booking\Scheduling\GridConfiguration;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsService;
use MahanClinic\Booking\Booking\Slots\AdministrativeSlotInvalidator;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Http\CapabilityGuard;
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
 * Exercises TEST C1-C7 and D1-D4 against real InnoDB locks, two independent connections, and pre-lock barrier workers.
 */
final class CalendarAndDraftConcurrencyIntegrationTest extends TestCase {

	/**
	 * Isolated integration test table prefix.
	 *
	 * @var string
	 */
	private const TEST_PREFIX = 'mccalit_';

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
	 * Cleans up open transactions, drops isolated test tables, and closes connections.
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
	 * Verifies TEST C1, C2, and C3 against real two-connection pre-lock barrier races on InnoDB.
	 */
	public function test_c1_c2_c3_two_connection_barrier_calendar_save_cas_conflicts_and_no_partial_grid(): void {
		$seed     = $this->seed_calendar_fixture( 7, 3 );
		$doc_id   = $seed['doctor_id'];
		$doc_uuid = Uuid::from_binary( $doc_id );
		$day_1    = $seed['tomorrow_local'];
		$day_2    = $seed['day_after_local'];

		$cal_a = $this->create_calendar_service( $this->conn_a, 11 );
		$cal_b = $this->create_calendar_service( $this->conn_b, 22 );

		// Both connections load revision 7 / global revision 3.
		$loaded_a = $cal_a->load_calendar( $doc_uuid );
		$loaded_b = $cal_b->load_calendar( $doc_uuid );
		$this->assertSame( 7, $loaded_a->revision() );
		$this->assertSame( 3, $loaded_b->scheduling_revision() );

		// C1 / C2: Two independent processes race to save complete desired grids at base revision 7 across a pre-lock barrier.
		$sel_x = [
			[
				'local_date' => $day_1,
				'local_time' => '09:00',
			],
			[
				'local_date' => $day_1,
				'local_time' => '10:00',
			],
		];
		$sel_y = [
			[
				'local_date' => $day_2,
				'local_time' => '11:00',
			],
		];

		$outcomes = $this->run_two_calendar_workers(
			[
				'operation'                => 'save_calendar',
				'wp_timezone'              => 'Asia/Tehran',
				'table_prefix'             => self::TEST_PREFIX,
				'actor_id'                 => 11,
				'doctor_uuid'              => $doc_uuid,
				'selections'               => $sel_x,
				'base_revision'            => 7,
				'base_scheduling_revision' => 3,
			],
			[
				'operation'                => 'save_calendar',
				'wp_timezone'              => 'Asia/Tehran',
				'table_prefix'             => self::TEST_PREFIX,
				'actor_id'                 => 22,
				'doctor_uuid'              => $doc_uuid,
				'selections'               => $sel_y,
				'base_revision'            => 7,
				'base_scheduling_revision' => 3,
			]
		);

		$winner    = null;
		$conflicts = [];
		foreach ( $outcomes as $idx => $outcome ) {
			if ( 'ok' === $outcome['status'] ) {
				$winner = [
					'idx'    => $idx,
					'result' => $outcome,
				];
			} elseif ( 'calendar_error' === $outcome['status'] ) {
				$conflicts[] = $outcome;
			} else {
				$this->fail( 'Unexpected worker error: ' . json_encode( $outcome ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Diagnostic test failure.
			}
		}

		$this->assertNotNull( $winner );
		$this->assertSame( 8, $winner['result']['current_revision'] );
		$this->assertCount( 1, $conflicts );
		$this->assertSame( 409, $conflicts[0]['http'] );
		$this->assertSame( DoctorCalendarException::CODE_CONFLICT, $conflicts[0]['code'] );
		$this->assertSame( 8, $conflicts[0]['current_revision'] );

		// Verify committed InnoDB rows match winner completely with zero partial writes from loser.
		$slots_after_winner = $this->fetch_all_slots_coords();
		$expected_coords    = 0 === $winner['idx']
			? [ $day_1 . '|09:00:00', $day_1 . '|10:00:00' ]
			: [ $day_2 . '|11:00:00' ];
		sort( $expected_coords );
		$this->assertSame( $expected_coords, $slots_after_winner );

		// C3: Late background save carrying stale base revision 7 after revision 8 committed returns 409 and leaves revision-8 slots untouched.
		try {
			$cal_b->save_calendar(
				$doc_uuid,
				[
					[
						'local_date' => $day_2,
						'local_time' => '11:30',
					],
				],
				$loaded_b->revision(),
				$loaded_b->scheduling_revision()
			);
			$this->fail( 'Expected late save with base 7 to fail with 409 conflict (C3).' );
		} catch ( DoctorCalendarException $exception ) {
			$this->assertSame( 409, $exception->status_code() );
			$this->assertSame( 8, $exception->current_revision() );
		}

		$this->assertSame( $expected_coords, $this->fetch_all_slots_coords() );
	}

	/**
	 * Verifies TEST C4, C5, and C7 on real InnoDB connections.
	 */
	public function test_c4_c5_c7_global_and_assignment_revisions_and_noop_preservation_real_innodb(): void {
		$seed     = $this->seed_calendar_fixture( 7, 3 );
		$doc_id   = $seed['doctor_id'];
		$doc_uuid = Uuid::from_binary( $doc_id );
		$svc_uuid = Uuid::from_binary( $seed['service_id'] );
		$day_1    = $seed['tomorrow_local'];

		$cal_a    = $this->create_calendar_service( $this->conn_a, 10 );
		$sched_a  = $this->create_scheduling_service( $this->conn_a, 10 );
		$assign_a = $this->create_assignment_service( $this->conn_a );
		$cal_b    = $this->create_calendar_service( $this->conn_b, 20 );

		// C7: Save exact desired slots first -> rev 8, add active hold on S, then re-save identical set -> 200 no-op rev stays 8 & hold intact.
		$desired = [
			[
				'local_date' => $day_1,
				'local_time' => '09:00',
			],
		];
		$first   = $cal_a->save_calendar( $doc_uuid, $desired, 7, 3 );
		$this->assertTrue( $first->changed() );
		$this->assertSame( 8, $first->current_revision() );

		$db_b      = new MysqliDatabaseConnection( $this->conn_b );
		$config_b  = new NonSecretConfig( null, null, self::TEST_PREFIX );
		$slot_repo = new DoctorSlotRepository( $db_b, $config_b );
		$slots     = $slot_repo->find_doctor_slots_in_horizon( $doc_id, $day_1, $day_1 );
		$this->assertCount( 1, $slots );
		$slot_id = $slots[0]->slot_id_binary();

		$slots_table = self::TEST_PREFIX . 'mc_doctor_slots';
		$slot_hex    = bin2hex( $slot_id );
		$this->conn_a->query( "UPDATE `{$slots_table}` SET `updated_at` = '2026-01-01 00:00:00.000000' WHERE `slot_id` = UNHEX('{$slot_hex}')" );

		// Seed active hold in mc_slot_holds via real FK.
		$ctx_hash = Crypto::hash_token( 'c7-active-context' );
		$tx_b     = new TransactionRunner( $db_b );
		$tx_b->run(
			static function ( DatabaseConnectionInterface $conn ) use ( $ctx_hash, $slot_id, $config_b ): void {
				$contexts_tbl = $config_b->table_name( 'mc_hold_contexts' );
				$holds_tbl    = $config_b->table_name( 'mc_slot_holds' );
				$conn->execute(
					"INSERT INTO `{$contexts_tbl}` (`context_hash`, `current_slot_id`, `created_at`, `updated_at`) VALUES (?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))",
					[ $ctx_hash, $slot_id ]
				);
				$conn->execute(
					"INSERT INTO `{$holds_tbl}` (`slot_id`, `context_hash`, `hold_token_hash`, `issued_at`, `expires_at`) VALUES (?, ?, ?, UTC_TIMESTAMP(6), DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 10 MINUTE))",
					[ $slot_id, $ctx_hash, Crypto::hash_token( 'c7-hold-token' ) ]
				);
			}
		);

		$noop = $cal_b->save_calendar( $doc_uuid, $desired, 8, 3 );
		$this->assertFalse( $noop->changed() );
		$this->assertSame( 8, $noop->current_revision() );
		$row_after_noop = $this->conn_a->query( "SELECT `updated_at` FROM `{$slots_table}` WHERE `slot_id` = UNHEX('{$slot_hex}')" )->fetch_assoc();
		$this->assertSame( '2026-01-01 00:00:00.000000', $row_after_noop['updated_at'] );
		$this->assertSame( 1, (int) $this->conn_a->query( 'SELECT COUNT(*) AS c FROM `' . self::TEST_PREFIX . 'mc_slot_holds`' )->fetch_assoc()['c'] );

		// C5: Editor on conn_b holds base rev 8 / global 3; conn_a unassigns service -> rev becomes 9; conn_b save gets 409.
		$assign_a->unassign( $svc_uuid, $doc_uuid );
		try {
			$cal_b->save_calendar(
				$doc_uuid,
				[
					[
						'local_date' => $day_1,
						'local_time' => '10:00',
					],
				],
				8,
				3
			);
			$this->fail( 'Expected 409 conflict after assignment removal revision bump (C5).' );
		} catch ( DoctorCalendarException $exception ) {
			$this->assertSame( 409, $exception->status_code() );
			$this->assertSame( 9, $exception->current_revision() );
		}

		// C4: Global grid change bumps global scheduling revision 3 -> 4 and doctor rev -> 10, invalidating stale base_sched=3.
		$sched_a->save_global_grid( 60, '08:00', '12:00', true, 3 );
		try {
			$cal_b->save_calendar(
				$doc_uuid,
				[
					[
						'local_date' => $day_1,
						'local_time' => '08:00',
					],
				],
				10,
				3
			);
			$this->fail( 'Expected 409 conflict for stale global scheduling revision 3 (C4).' );
		} catch ( DoctorCalendarException $exception ) {
			$this->assertSame( 409, $exception->status_code() );
			$this->assertSame( 4, $exception->current_scheduling_revision() );
		}
		// Global grid reset also invalidated existing active hold.
		$this->assertSame( 0, (int) $this->conn_a->query( 'SELECT COUNT(*) AS c FROM `' . self::TEST_PREFIX . 'mc_slot_holds`' )->fetch_assoc()['c'] );
	}

	/**
	 * Verifies TEST C6, D1, D2, D3, and D4 on real InnoDB connections including concurrent same-tab draft CAS races.
	 */
	public function test_c6_and_d1_to_d4_real_innodb_draft_isolation_cas_and_barrier_race(): void {
		$seed     = $this->seed_calendar_fixture( 7, 3 );
		$doc_id   = $seed['doctor_id'];
		$doc_uuid = Uuid::from_binary( $doc_id );
		$day_1    = $seed['tomorrow_local'];

		$drafts_x_a = $this->create_draft_service( $this->conn_a, 42, true );
		$drafts_x_b = $this->create_draft_service( $this->conn_b, 42, true );
		$drafts_y   = $this->create_draft_service( $this->conn_b, 99, true );
		$cal_y      = $this->create_calendar_service( $this->conn_b, 99 );

		// D1: Owner X starts draft on conn_a, updates it, then refreshes on conn_b -> same draft resumed, zero slot mutations.
		$start_tab1 = $drafts_x_a->start_or_resume_draft( $doc_uuid );
		$nonce_1    = (string) $start_tab1->minted_tab_nonce();
		$draft_1_id = $start_tab1->draft()->draft_id();

		$sel_1 = [
			[
				'local_date' => $day_1,
				'local_time' => '09:00',
				'enabled'    => true,
			],
		];
		$upd_1 = $drafts_x_a->update_draft( $draft_1_id, $nonce_1, $sel_1, 1 );
		$this->assertSame( 2, $upd_1->draft_revision() );
		$this->assertSame( [], $this->fetch_all_slots_coords() );

		$resumed_b = $drafts_x_b->start_or_resume_draft( $doc_uuid, $nonce_1 );
		$this->assertTrue( $resumed_b->resumed() );
		$this->assertSame( $draft_1_id, $resumed_b->draft()->draft_id() );
		$this->assertSame( 2, $resumed_b->draft()->draft_revision() );
		$this->assertSame( $sel_1, $resumed_b->draft()->selection() );

		// D3 (part 1): Same user starts Tab 2 -> distinct row, no cross-tab overwrite.
		$start_tab2 = $drafts_x_a->start_or_resume_draft( $doc_uuid );
		$nonce_2    = (string) $start_tab2->minted_tab_nonce();
		$draft_2_id = $start_tab2->draft()->draft_id();
		$this->assertNotSame( $draft_1_id, $draft_2_id );

		// D3 (part 2): Two independent worker processes race to update Tab 1 carrying the same If-Match = 2.
		$race_sel_a    = [
			[
				'local_date' => $day_1,
				'local_time' => '09:30',
				'enabled'    => true,
			],
		];
		$race_sel_b    = [
			[
				'local_date' => $day_1,
				'local_time' => '10:00',
				'enabled'    => true,
			],
		];
		$race_outcomes = $this->run_two_calendar_workers(
			[
				'operation'    => 'update_draft',
				'wp_timezone'  => 'Asia/Tehran',
				'table_prefix' => self::TEST_PREFIX,
				'actor_id'     => 42,
				'draft_uuid'   => $draft_1_id,
				'tab_nonce'    => $nonce_1,
				'selection'    => $race_sel_a,
				'if_match'     => 2,
			],
			[
				'operation'    => 'update_draft',
				'wp_timezone'  => 'Asia/Tehran',
				'table_prefix' => self::TEST_PREFIX,
				'actor_id'     => 42,
				'draft_uuid'   => $draft_1_id,
				'tab_nonce'    => $nonce_1,
				'selection'    => $race_sel_b,
				'if_match'     => 2,
			]
		);

		$draft_ok       = 0;
		$draft_conflict = 0;
		foreach ( $race_outcomes as $out ) {
			if ( 'ok' === $out['status'] ) {
				++$draft_ok;
				$this->assertSame( 3, $out['draft_revision'] );
			} elseif ( 'draft_error' === $out['status'] ) {
				++$draft_conflict;
				$this->assertSame( 409, $out['http'] );
				$this->assertSame( CalendarDraftException::CODE_DRAFT_CONFLICT, $out['code'] );
				$this->assertSame( 3, $out['current_draft_revision'] );
			} else {
				$this->fail( 'Unexpected draft worker error: ' . json_encode( $out ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Diagnostic test output.
			}
		}
		$this->assertSame( 1, $draft_ok );
		$this->assertSame( 1, $draft_conflict );

		// D4: Admin Y (99) cannot load/update/discard/save Owner X's draft even with draft_id + raw tab_nonce, nor view it in calendar load.
		foreach ( [
			static fn () => $drafts_y->load_draft( $draft_1_id, $nonce_1 ),
			static fn () => $drafts_y->update_draft( $draft_1_id, $nonce_1, [], 3 ),
			static fn () => $drafts_y->discard_draft( $draft_1_id, $nonce_1 ),
			static fn () => $drafts_y->save_draft( $draft_1_id, $nonce_1 ),
		] as $cross_admin ) {
			try {
				$cross_admin();
				$this->fail( 'Expected 404 CalendarDraftException for cross-admin access.' );
			} catch ( CalendarDraftException $exception ) {
				$this->assertSame( 404, $exception->status_code() );
			}
		}

		// C6: Admin Y saves calendar -> D8; Owner X's stale draft save gets 409 while preserving Draft 1; rebase + save -> D9 deletes ONLY Draft 1.
		$cal_y->save_calendar(
			$doc_uuid,
			[
				[
					'local_date' => $day_1,
					'local_time' => '11:00',
				],
			],
			7,
			3
		);
		try {
			$drafts_x_a->save_draft( $draft_1_id, $nonce_1 );
			$this->fail( 'Expected 409 conflict when saving draft based on D7 against D8.' );
		} catch ( DoctorCalendarException $exception ) {
			$this->assertSame( 409, $exception->status_code() );
			$this->assertSame( 8, $exception->current_revision() );
		}

		$rebased = $drafts_x_a->rebase_draft( $draft_1_id, $nonce_1, $sel_1, 3, 8, 3 );
		$this->assertSame( 4, $rebased->draft_revision() );

		$saved_draft = $drafts_x_a->save_draft( $draft_1_id, $nonce_1 );
		$this->assertSame( 9, $saved_draft->current_revision() );
		$this->assertTrue( $saved_draft->draft_deleted() );

		// D2: Tab 2 remains intact after Tab 1 save; explicit discard removes only Tab 2 without affecting saved slots.
		$this->assertSame( $draft_2_id, $drafts_x_b->load_draft( $draft_2_id, $nonce_2 )->draft_id() );
		$drafts_x_a->discard_draft( $draft_2_id, $nonce_2 );
		$this->assertSame( [ $day_1 . '|09:00:00' ], $this->fetch_all_slots_coords() );
		$this->assertSame( 0, (int) $this->conn_a->query( 'SELECT COUNT(*) AS c FROM `' . self::TEST_PREFIX . 'mc_calendar_drafts`' )->fetch_assoc()['c'] );
	}

	/**
	 * Spawns two independent CalendarConcurrencyWorker processes synchronized via READY/GO barrier.
	 *
	 * @param array<string, mixed> $task_a First worker task.
	 * @param array<string, mixed> $task_b Second worker task.
	 * @return array<int, array<string, mixed>>
	 * @throws RuntimeException When processes fail to start or complete.
	 */
	private function run_two_calendar_workers( array $task_a, array $task_b ): array {
		// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Spawns isolated CLI workers for real two-connection InnoDB barrier testing.
		$worker_script = dirname( __DIR__ ) . '/Support/CalendarConcurrencyWorker.php';
		$descriptors   = [
			0 => [ 'pipe', 'r' ],
			1 => [ 'pipe', 'w' ],
			2 => [ 'pipe', 'w' ],
		];

		$proc_a = proc_open( [ PHP_BINARY, $worker_script ], $descriptors, $pipes_a );
		$proc_b = proc_open( [ PHP_BINARY, $worker_script ], $descriptors, $pipes_b );
		if ( ! is_resource( $proc_a ) || ! is_resource( $proc_b ) ) {
			throw new RuntimeException( 'Failed to spawn calendar concurrency test workers.' );
		}

		fwrite( $pipes_a[0], json_encode( $task_a ) . "\n" );
		fflush( $pipes_a[0] );
		$ready_a = fgets( $pipes_a[1] );
		$this->assertSame( "READY\n", $ready_a );

		fwrite( $pipes_b[0], json_encode( $task_b ) . "\n" );
		fflush( $pipes_b[0] );
		$ready_b = fgets( $pipes_b[1] );
		$this->assertSame( "READY\n", $ready_b );

		fwrite( $pipes_a[0], "GO\n" );
		fflush( $pipes_a[0] );
		fwrite( $pipes_b[0], "GO\n" );
		fflush( $pipes_b[0] );

		$out_a = fgets( $pipes_a[1] );
		$out_b = fgets( $pipes_b[1] );

		fclose( $pipes_a[0] );
		fclose( $pipes_a[1] );
		fclose( $pipes_a[2] );
		fclose( $pipes_b[0] );
		fclose( $pipes_b[1] );
		fclose( $pipes_b[2] );
		proc_close( $proc_a );
		proc_close( $proc_b );
		// phpcs:enable WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.json_encode_json_encode

		$decoded_a = json_decode( trim( (string) $out_a ), true );
		$decoded_b = json_decode( trim( (string) $out_b ), true );
		$this->assertIsArray( $decoded_a );
		$this->assertIsArray( $decoded_b );

		return [ $decoded_a, $decoded_b ];
	}

	/**
	 * Seeds scheduling settings, one active doctor with specific revision counters, one active service, and assignment.
	 *
	 * @param int $doctor_revision     Initial doctor calendar revision.
	 * @param int $scheduling_revision Initial global scheduling revision.
	 * @return array{doctor_id:string,service_id:string,tomorrow_local:string,day_after_local:string}
	 */
	private function seed_calendar_fixture( int $doctor_revision, int $scheduling_revision ): array {
		$conn        = new MysqliDatabaseConnection( $this->conn_a );
		$config      = new NonSecretConfig( null, null, self::TEST_PREFIX );
		$runner      = new TransactionRunner( $conn );
		$doctors     = new DoctorRepository( $conn, $config );
		$services    = new ServiceRepository( $conn, $config );
		$assignments = new ServiceDoctorAssignmentRepository( $conn, $config );
		$settings    = new SchedulingSettingsRepository( $conn, $config );

		$doctor_id       = Uuid::generate_v4_binary();
		$service_id      = Uuid::generate_v4_binary();
		$tomorrow_local  = '';
		$day_after_local = '';

		$runner->run(
			static function ( DatabaseConnectionInterface $tx_conn ) use (
				$doctors,
				$services,
				$assignments,
				$settings,
				$config,
				$doctor_id,
				$service_id,
				$doctor_revision,
				$scheduling_revision,
				&$tomorrow_local,
				&$day_after_local
			): void {
				$now_utc = InstantCodec::parse_db_utc( (string) $tx_conn->get_var( 'SELECT UTC_TIMESTAMP(6)' ) );
				$tehran  = new DateTimeZone( 'Asia/Tehran' );

				$settings->insert_initial( new GridConfiguration( 30, '09:00', '12:00' ), 'Asia/Tehran' );
				$settings_tbl = $config->table_name( 'mc_scheduling_settings' );
				$tx_conn->execute(
					"UPDATE `{$settings_tbl}` SET `revision` = ? WHERE `settings_id` = 1",
					[ $scheduling_revision ]
				);

				$doctors->insert_with_calendar_revision(
					$doctor_id,
					new LocalizedNameSet( 'دکتر تست', 'طبيب اختبار', 'Dr. Calendar IT' ),
					true
				);
				$rev_tbl = $config->table_name( 'mc_calendar_revisions' );
				$tx_conn->execute(
					"UPDATE `{$rev_tbl}` SET `revision` = ? WHERE `doctor_id` = ?",
					[ $doctor_revision, $doctor_id ]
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

				$tomorrow_local  = $now_utc->setTimezone( $tehran )->modify( '+1 day' )->format( 'Y-m-d' );
				$day_after_local = $now_utc->setTimezone( $tehran )->modify( '+2 days' )->format( 'Y-m-d' );
			}
		);

		return [
			'doctor_id'       => $doctor_id,
			'service_id'      => $service_id,
			'tomorrow_local'  => $tomorrow_local,
			'day_after_local' => $day_after_local,
		];
	}

	/**
	 * Fetches sorted local_date|local_start_time strings from mc_doctor_slots.
	 *
	 * @return string[]
	 */
	private function fetch_all_slots_coords(): array {
		$table = self::TEST_PREFIX . 'mc_doctor_slots';
		$res   = $this->conn_a->query( "SELECT `local_date`, `local_start_time` FROM `{$table}` WHERE `enabled` = 1" );
		$rows  = $res->fetch_all( MYSQLI_ASSOC );
		$out   = [];
		foreach ( $rows as $row ) {
			$out[] = $row['local_date'] . '|' . $row['local_start_time'];
		}
		sort( $out );

		return $out;
	}

	/**
	 * Builds DoctorCalendarService on one mysqli connection.
	 *
	 * @param mysqli $mysqli   Connection handle.
	 * @param int    $actor_id Acting admin user ID.
	 * @return DoctorCalendarService
	 */
	private function create_calendar_service( mysqli $mysqli, int $actor_id ): DoctorCalendarService {
		$conn   = new MysqliDatabaseConnection( $mysqli );
		$config = new NonSecretConfig(
			static fn ( string $name, $default_value ) => $default_value,
			static fn (): string => 'Asia/Tehran',
			self::TEST_PREFIX
		);
		$tx     = new TransactionRunner( $conn );
		$slots  = new DoctorSlotRepository( $conn, $config );
		$holds  = new SlotHoldRepository( $conn, $config );
		$docs   = new DoctorRepository( $conn, $config );

		return new DoctorCalendarService(
			$conn,
			$docs,
			new SchedulingSettingsRepository( $conn, $config ),
			$slots,
			$holds,
			new AdministrativeSlotInvalidator( $slots, $holds, $tx, $docs ),
			$tx,
			new CapabilityGuard(
				static fn ( string $cap ): bool => CapabilityGuard::ADMIN_CAPABILITY === $cap,
				static fn (): bool => true
			),
			new TimezoneAuthority( $config ),
			static fn (): int => $actor_id,
			null,
			new CalendarDraftRepository( $conn, $config )
		);
	}

	/**
	 * Builds CalendarDraftService on one mysqli connection.
	 *
	 * @param mysqli $mysqli   Connection handle.
	 * @param int    $actor_id Acting admin user ID.
	 * @param bool   $is_admin Whether actor has manage_options capability.
	 * @return CalendarDraftService
	 */
	private function create_draft_service( mysqli $mysqli, int $actor_id, bool $is_admin ): CalendarDraftService {
		$conn   = new MysqliDatabaseConnection( $mysqli );
		$config = new NonSecretConfig(
			static fn ( string $name, $default_value ) => $default_value,
			static fn (): string => 'Asia/Tehran',
			self::TEST_PREFIX
		);
		$tx     = new TransactionRunner( $conn );
		$slots  = new DoctorSlotRepository( $conn, $config );
		$holds  = new SlotHoldRepository( $conn, $config );
		$docs   = new DoctorRepository( $conn, $config );
		$drafts = new CalendarDraftRepository( $conn, $config );
		$guard  = new CapabilityGuard(
			static fn ( string $cap ): bool => $is_admin && CapabilityGuard::ADMIN_CAPABILITY === $cap,
			static fn (): bool => true
		);
		$tz     = new TimezoneAuthority( $config );

		$calendar_svc = new DoctorCalendarService(
			$conn,
			$docs,
			new SchedulingSettingsRepository( $conn, $config ),
			$slots,
			$holds,
			new AdministrativeSlotInvalidator( $slots, $holds, $tx, $docs ),
			$tx,
			$guard,
			$tz,
			static fn (): int => $actor_id,
			null,
			$drafts
		);

		return new CalendarDraftService(
			$conn,
			$drafts,
			$calendar_svc,
			new SchedulingSettingsRepository( $conn, $config ),
			$tx,
			$guard,
			$tz,
			static fn (): int => $actor_id
		);
	}

	/**
	 * Builds SchedulingSettingsService on one mysqli connection.
	 *
	 * @param mysqli $mysqli   Connection handle.
	 * @param int    $actor_id Acting admin user ID.
	 * @return SchedulingSettingsService
	 */
	private function create_scheduling_service( mysqli $mysqli, int $actor_id ): SchedulingSettingsService {
		$conn   = new MysqliDatabaseConnection( $mysqli );
		$config = new NonSecretConfig(
			static fn ( string $name, $default_value ) => $default_value,
			static fn (): string => 'Asia/Tehran',
			self::TEST_PREFIX
		);
		$tx     = new TransactionRunner( $conn );
		$slots  = new DoctorSlotRepository( $conn, $config );
		$holds  = new SlotHoldRepository( $conn, $config );
		$docs   = new DoctorRepository( $conn, $config );

		return new SchedulingSettingsService(
			new SchedulingSettingsRepository( $conn, $config ),
			$slots,
			$holds,
			new AdministrativeSlotInvalidator( $slots, $holds, $tx, $docs ),
			$tx,
			new CapabilityGuard(
				static fn ( string $cap ): bool => CapabilityGuard::ADMIN_CAPABILITY === $cap,
				static fn (): bool => true
			),
			new TimezoneAuthority( $config ),
			static fn (): int => $actor_id
		);
	}

	/**
	 * Builds ServiceDoctorAssignmentService on one mysqli connection.
	 *
	 * @param mysqli $mysqli Connection handle.
	 * @return ServiceDoctorAssignmentService
	 */
	private function create_assignment_service( mysqli $mysqli ): ServiceDoctorAssignmentService {
		$conn   = new MysqliDatabaseConnection( $mysqli );
		$config = new NonSecretConfig( null, null, self::TEST_PREFIX );

		return new ServiceDoctorAssignmentService(
			new ServiceDoctorAssignmentRepository( $conn, $config ),
			new ServiceRepository( $conn, $config ),
			new DoctorRepository( $conn, $config ),
			new TransactionRunner( $conn ),
			new CapabilityGuard(
				static fn ( string $cap ): bool => CapabilityGuard::ADMIN_CAPABILITY === $cap,
				static fn (): bool => true
			)
		);
	}

	/**
	 * Drops isolated test tables cleanly.
	 */
	private function drop_test_tables(): void {
		if ( ! $this->conn_a instanceof mysqli ) {
			return;
		}

		$this->conn_a->query( 'SET FOREIGN_KEY_CHECKS = 0' );
		foreach ( NonSecretConfig::allowed_table_suffixes() as $suffix ) {
			$table = self::TEST_PREFIX . $suffix;
			$this->conn_a->query( "DROP TABLE IF EXISTS `{$table}`" );
		}
		$this->conn_a->query( 'SET FOREIGN_KEY_CHECKS = 1' );
	}
}
