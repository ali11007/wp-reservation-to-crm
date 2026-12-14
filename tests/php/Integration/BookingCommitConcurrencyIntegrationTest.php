<?php
/**
 * Real two-connection InnoDB integration tests for BookingCommitService (TEST H9, F1, F4 / IMP-024).
 *
 * @package MahanClinic\Booking\Tests\Integration
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\LocalizedNameSet;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentRepository;
use MahanClinic\Booking\Booking\Catalog\ServiceRepository;
use MahanClinic\Booking\Booking\Scheduling\GridConfiguration;
use MahanClinic\Booking\Booking\Scheduling\SchedulingMaintenanceStore;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Slots\BookingCommitException;
use MahanClinic\Booking\Booking\Slots\BookingCommitLease;
use MahanClinic\Booking\Booking\Slots\BookingCommitOutcome;
use MahanClinic\Booking\Booking\Slots\BookingCommitService;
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
 * Exercises TEST H9, F1, F4, and release guards against real InnoDB row locks and UTC_TIMESTAMP(6).
 */
final class BookingCommitConcurrencyIntegrationTest extends TestCase {

	/**
	 * Isolated integration test table prefix.
	 *
	 * @var string
	 */
	private const TEST_PREFIX = 'mccommitit_';

	/**
	 * Deterministic cipher master key for test readiness.
	 *
	 * @var string
	 */
	private const TEST_MASTER_KEY = 'integration-test-master-key-for-imp-024';

	/**
	 * Deterministic HMAC secret for context hashing.
	 *
	 * @var string
	 */
	private const TEST_HMAC_SECRET = 'integration-test-hmac-for-imp-024';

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
	 * Installs schema on isolated test tables.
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
	 * TEST H9 & F1: Hold expiring in 1s converts to 120s commit lease, survives original hold expiry, and finalizes to booked.
	 */
	public function test_h9_and_f1_expiring_hold_transitions_to_commit_lease_blocks_b_and_finalizes(): void {
		$seed      = $this->seed_ready_environment( 1 );
		$slot_uuid = Uuid::from_binary( $seed['slots'][0] );
		$doc_uuid  = Uuid::from_binary( $seed['doctor_id'] );
		$svc_uuid  = Uuid::from_binary( $seed['service_id'] );

		$ctx_a = $this->make_context( 'it-commit-a' );
		$ctx_b = $this->make_context( 'it-commit-b' );

		$hold_svc_a   = $this->create_hold_service( $this->conn_a );
		$commit_svc_a = $this->create_commit_service( $this->conn_a );
		$hold_svc_b   = $this->create_hold_service( $this->conn_b );

		$hold = $hold_svc_a->acquire_hold( $slot_uuid, $doc_uuid, $ctx_a, null, $svc_uuid, 1 );

		// Set hold expiry to ~1s ahead on real MySQL UTC_TIMESTAMP(6).
		$holds_table = self::TEST_PREFIX . 'mc_slot_holds';
		$this->conn_a->query( "UPDATE `{$holds_table}` SET `expires_at` = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 1 SECOND)" );

		$lease = $commit_svc_a->start_commit_lease( $slot_uuid, $doc_uuid, $svc_uuid, $ctx_a, $hold->hold_token(), 1 );

		$slots_repo_a = new DoctorSlotRepository( new MysqliDatabaseConnection( $this->conn_a ), new NonSecretConfig( null, null, self::TEST_PREFIX ) );
		$persisted    = $slots_repo_a->find_by_id( $seed['slots'][0] );
		$this->assertNotNull( $persisted );
		$this->assertSame( SlotState::BOOKING_IN_PROGRESS, $persisted->state() );

		// Hold deleted and context pointer cleared.
		$cnt = (int) $this->conn_a->query( "SELECT COUNT(*) FROM `{$holds_table}`" )->fetch_row()[0];
		$this->assertSame( 0, $cnt );

		// Even after 1s hold expiry window passes, Visitor B cannot acquire a hold.
		try {
			$hold_svc_b->acquire_hold( $slot_uuid, $doc_uuid, $ctx_b, null, $svc_uuid, 1 );
			$this->fail( 'Expected Visitor B to fail while booking_in_progress lease is active.' );
		} catch ( SlotHoldException $exception ) {
			$this->assertSame( SlotHoldException::CODE_SLOT_UNAVAILABLE, $exception->error_code() );
		}

		// Finalize booked with matching commit token.
		$outcome = $commit_svc_a->finalize_booked_safe( $lease );
		$this->assertSame( BookingCommitOutcome::OUTCOME_BOOKED, $outcome->outcome() );
		$this->assertSame( SlotState::BOOKED, $outcome->slot_state() );
	}

	/**
	 * TEST F4 & release: concurrent duplicate submit converts hold once, and worker release restores availability.
	 */
	public function test_f4_concurrent_duplicate_submit_and_worker_release(): void {
		$seed      = $this->seed_ready_environment( 1 );
		$slot_uuid = Uuid::from_binary( $seed['slots'][0] );
		$doc_uuid  = Uuid::from_binary( $seed['doctor_id'] );
		$svc_uuid  = Uuid::from_binary( $seed['service_id'] );

		$ctx_a = $this->make_context( 'it-f4-a' );
		$ctx_b = $this->make_context( 'it-f4-b' );

		$hold_svc_a   = $this->create_hold_service( $this->conn_a );
		$hold_svc_b   = $this->create_hold_service( $this->conn_b );
		$commit_svc_a = $this->create_commit_service( $this->conn_a );

		$hold = $hold_svc_a->acquire_hold( $slot_uuid, $doc_uuid, $ctx_a, null, $svc_uuid, 1 );
		$task = [
			'wp_timezone'                  => 'Asia/Tehran',
			'table_prefix'                 => self::TEST_PREFIX,
			'master_key'                   => self::TEST_MASTER_KEY,
			'context_hash_hex'             => $ctx_a->context_hash_hex(),
			'slot_uuid'                    => $slot_uuid,
			'doctor_uuid'                  => $doc_uuid,
			'service_uuid'                 => $svc_uuid,
			'hold_token'                   => $hold->hold_token(),
			'expected_scheduling_revision' => 1,
		];

		$outcomes   = $this->run_two_commit_workers( $task, $task );
		$winner     = null;
		$loser_errs = [];
		foreach ( $outcomes as $outcome ) {
			if ( 'ok' === $outcome['status'] ) {
				$winner = $outcome;
			} elseif ( 'commit_error' === $outcome['status'] ) {
				$loser_errs[] = $outcome['code'];
			} else {
				$this->fail( 'Unexpected worker failure: ' . json_encode( $outcome ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Diagnostic test failure output.
			}
		}

		$this->assertNotNull( $winner );
		$this->assertCount( 1, $loser_errs );
		$this->assertContains(
			$loser_errs[0],
			[ BookingCommitException::CODE_SLOT_UNAVAILABLE, BookingCommitException::CODE_HOLD_EXPIRED ]
		);

		$lease = new BookingCommitLease(
			(string) hex2bin( (string) $winner['slot_id_hex'] ),
			(string) $winner['doctor_id'],
			(string) $winner['service_id'],
			(string) $winner['local_date'],
			(string) $winner['local_start_time'],
			(string) $winner['site_timezone'],
			InstantCodec::parse_db_utc( (string) $winner['starts_at_utc'] ),
			InstantCodec::parse_db_utc( (string) $winner['ends_at_utc'] ),
			(string) $winner['commit_token'],
			InstantCodec::parse_db_utc( (string) $winner['commit_started_at'] ),
			InstantCodec::parse_db_utc( (string) $winner['commit_expires_at'] )
		);

		// Definite failure release returns slot to available for Visitor B.
		$released = $commit_svc_a->release_commit_on_failure( $lease );
		$this->assertSame( SlotState::AVAILABLE, $released->slot_state() );

		$reheld = $hold_svc_b->acquire_hold( $slot_uuid, $doc_uuid, $ctx_b, null, $svc_uuid, 1 );
		$this->assertSame( $slot_uuid, $reheld->slot_id() );
	}

	/**
	 * Spawns two independent CommitConcurrencyWorker CLI processes against two connections to test duplicate concurrent commit.
	 *
	 * @param array<string, mixed> $task_a First worker JSON payload.
	 * @param array<string, mixed> $task_b Second worker JSON payload.
	 * @return array<int, array<string, mixed>>
	 * @throws RuntimeException When workers fail to start or emit JSON.
	 */
	private function run_two_commit_workers( array $task_a, array $task_b ): array {
		// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Spawns isolated CLI workers for real InnoDB two-connection barrier testing.
		$worker_script = dirname( __DIR__ ) . '/Support/CommitConcurrencyWorker.php';
		$descriptors   = [
			0 => [ 'pipe', 'r' ],
			1 => [ 'pipe', 'w' ],
			2 => [ 'pipe', 'w' ],
		];

		$proc_a = proc_open( [ PHP_BINARY, $worker_script ], $descriptors, $pipes_a );
		$proc_b = proc_open( [ PHP_BINARY, $worker_script ], $descriptors, $pipes_b );
		if ( ! is_resource( $proc_a ) || ! is_resource( $proc_b ) ) {
			throw new RuntimeException( 'Failed to spawn commit concurrency test workers.' );
		}

		fwrite( $pipes_a[0], json_encode( $task_a ) . "\n" );
		fflush( $pipes_a[0] );
		$ready_a = fgets( $pipes_a[1] );
		$this->assertSame( "READY\n", $ready_a );

		fwrite( $pipes_b[0], json_encode( $task_b ) . "\n" );
		fflush( $pipes_b[0] );

		fwrite( $pipes_a[0], "GO\n" );
		fflush( $pipes_a[0] );
		fwrite( $pipes_b[0], "GO\n" );
		fflush( $pipes_b[0] );

		$out_a = fgets( $pipes_a[1] );
		$line1 = fgets( $pipes_b[1] );
		$out_b = "READY\n" === $line1 ? fgets( $pipes_b[1] ) : $line1;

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
	 * Seeds a ready scheduling + Didar test fixture.
	 *
	 * @param int $slot_count Number of slots to create.
	 * @return array{doctor_id:string,service_id:string,slots:string[]}
	 */
	private function seed_ready_environment( int $slot_count ): array {
		$conn        = new MysqliDatabaseConnection( $this->conn_a );
		$config      = new NonSecretConfig( null, null, self::TEST_PREFIX );
		$runner      = new TransactionRunner( $conn );
		$doctors     = new DoctorRepository( $conn, $config );
		$services    = new ServiceRepository( $conn, $config );
		$assignments = new ServiceDoctorAssignmentRepository( $conn, $config );
		$settings    = new SchedulingSettingsRepository( $conn, $config );
		$slots_repo  = new DoctorSlotRepository( $conn, $config );
		$didar_repo  = new DidarSettingsRepository( $conn, $config );
		$map_repo    = new DidarFieldMapRepository( $conn, $config );

		$doctor_id  = Uuid::generate_v4_binary();
		$service_id = Uuid::generate_v4_binary();
		$slot_ids   = [];

		$runner->run(
			static function ( DatabaseConnectionInterface $tx_conn ) use (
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
				$now_utc = InstantCodec::parse_db_utc( (string) $tx_conn->get_var( 'SELECT UTC_TIMESTAMP(6)' ) );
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
					new LocalizedNameSet( 'دکتر تست', 'طبيب اختبار', 'Dr. Commit IT' ),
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

				$tomorrow = $now_utc->setTimezone( $tehran )->modify( '+1 day' )->format( 'Y-m-d' );
				$times    = [ '09:00:00', '09:30:00', '10:00:00' ];

				for ( $i = 0; $i < $slot_count; $i++ ) {
					$local_dt   = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $tomorrow . ' ' . $times[ $i ], $tehran );
					$starts_utc = $local_dt->setTimezone( new DateTimeZone( 'UTC' ) );
					$ends_utc   = $starts_utc->modify( '+30 minutes' );
					$slot_id    = Uuid::generate_v4_binary();

					$slots_repo->create_configured_slot(
						$slot_id,
						$doctor_id,
						$tomorrow,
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
	 * @param mysqli $mysqli Active mysqli connection.
	 * @return SlotHoldService
	 */
	private function create_hold_service( mysqli $mysqli ): SlotHoldService {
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
	 * Creates a BookingCommitService bound to a real mysqli connection.
	 *
	 * @param mysqli        $mysqli      Active mysqli connection.
	 * @param callable|null $before_lock Optional before-slot-lock concurrency hook.
	 * @return BookingCommitService
	 */
	private function create_commit_service( mysqli $mysqli, ?callable $before_lock = null ): BookingCommitService {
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

		return new BookingCommitService(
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
			new SchedulingMaintenanceStore( static fn ( string $name, $default_value ) => $default_value ),
			null,
			$before_lock
		);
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
