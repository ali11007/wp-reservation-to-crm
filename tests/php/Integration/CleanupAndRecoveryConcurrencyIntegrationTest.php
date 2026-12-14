<?php
/**
 * Real two-connection InnoDB integration tests for bounded cleanup, recovery, and TEST H4-H5, H10, F2-F3, F5, D5, TZ-26 (IMP-025).
 *
 * @package MahanClinic\Booking\Tests\Integration
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Booking\Catalog\BookedTombstoneRepository;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\LocalizedNameSet;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentRepository;
use MahanClinic\Booking\Booking\Catalog\ServiceRepository;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftRepository;
use MahanClinic\Booking\Booking\Scheduling\GridConfiguration;
use MahanClinic\Booking\Booking\Scheduling\SchedulingMaintenanceStore;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Slots\AdministrativeSlotInvalidator;
use MahanClinic\Booking\Booking\Slots\BookingCleanupAndRecoveryService;
use MahanClinic\Booking\Booking\Slots\BookingCommitException;
use MahanClinic\Booking\Booking\Slots\BookingCommitService;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\HoldContextRepository;
use MahanClinic\Booking\Booking\Slots\InvalidationPlan;
use MahanClinic\Booking\Booking\Slots\NeedsReviewFinalizationException;
use MahanClinic\Booking\Booking\Slots\NeedsReviewIncidentService;
use MahanClinic\Booking\Booking\Slots\SlotHoldException;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldService;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Booking\Slots\SlotStateException;
use MahanClinic\Booking\Didar\FieldMap\ApprovedFixedFieldRegistry;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapRepository;
use MahanClinic\Booking\Didar\FieldMap\IntegrationReadinessEvaluator;
use MahanClinic\Booking\Didar\Settings\DidarSecretCipher;
use MahanClinic\Booking\Didar\Settings\DidarSettingsRecord;
use MahanClinic\Booking\Didar\Settings\DidarSettingsRepository;
use MahanClinic\Booking\Didar\Settings\DidarSettingsService;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Http\FormContext;
use MahanClinic\Booking\Logging\DataRetentionPolicy;
use MahanClinic\Booking\Logging\IncidentLogger;
use MahanClinic\Booking\Logging\InMemoryIncidentStore;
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
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Exercises real MySQL/MariaDB InnoDB locks, UTC_TIMESTAMP(6), cleanup bounds, and commit recovery invariants.
 */
final class CleanupAndRecoveryConcurrencyIntegrationTest extends TestCase {

	/**
	 * Isolated integration test table prefix.
	 *
	 * @var string
	 */
	private const TEST_PREFIX = 'mccleanit_';

	/**
	 * Deterministic cipher master key.
	 *
	 * @var string
	 */
	private const TEST_MASTER_KEY = 'integration-test-master-key-for-imp-025';

	/**
	 * Deterministic HMAC secret.
	 *
	 * @var string
	 */
	private const TEST_HMAC_SECRET = 'integration-test-hmac-for-imp-025';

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
	 * TEST H4 & H5: Real InnoDB two-connection hold expiry cleanup vs acquire, and valid hold protection.
	 */
	public function test_h4_and_h5_real_innodb_hold_cleanup_and_acquire(): void {
		$seed      = $this->seed_ready_environment( 2 );
		$slot_s    = $seed['slots'][0];
		$slot_t    = $seed['slots'][1];
		$slot_s_id = Uuid::from_binary( $slot_s );
		$slot_t_id = Uuid::from_binary( $slot_t );
		$doc_uuid  = Uuid::from_binary( $seed['doctor_id'] );
		$svc_uuid  = Uuid::from_binary( $seed['service_id'] );

		$ctx_a = $this->make_context( 'it-h4-a' );
		$ctx_b = $this->make_context( 'it-h4-b' );
		$ctx_c = $this->make_context( 'it-h5-c' );

		$hold_svc_a = $this->create_hold_service( $this->conn_a );
		$hold_svc_b = $this->create_hold_service( $this->conn_b );

		// H4: A holds S, mark S hold expired, then B acquires S while cleanup runs on conn_a.
		$hold_svc_a->acquire_hold( $slot_s_id, $doc_uuid, $ctx_a, null, $svc_uuid, 1 );
		$holds_table = self::TEST_PREFIX . 'mc_slot_holds';
		$this->conn_a->query( "UPDATE `{$holds_table}` SET `expires_at` = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 5 SECOND)" );

		$b_acquired    = null;
		$cleanup_svc_a = $this->create_cleanup_service(
			$this->conn_a,
			null,
			static function ( string $op ) use ( &$b_acquired, $hold_svc_b, $slot_s_id, $doc_uuid, $ctx_b, $svc_uuid ): void {
				if ( 'cleanup_expired_holds' === $op ) {
					$b_acquired = $hold_svc_b->acquire_hold( $slot_s_id, $doc_uuid, $ctx_b, null, $svc_uuid, 1 );
				}
			}
		);

		$deleted = $cleanup_svc_a->cleanup_expired_holds_batch( 100 );
		$this->assertSame( 0, $deleted );
		$this->assertNotNull( $b_acquired );

		// H5: Valid hold on T is never deleted by cleanup, and C cannot acquire T.
		$hold_svc_a->acquire_hold( $slot_t_id, $doc_uuid, $ctx_a, null, $svc_uuid, 1 );
		$res = $this->create_cleanup_service( $this->conn_b )->run_cleanup_batch( 100 );
		$this->assertSame( 0, $res->expired_holds_deleted() );

		try {
			$hold_svc_b->acquire_hold( $slot_t_id, $doc_uuid, $ctx_c, null, $svc_uuid, 1 );
			$this->fail( 'Expected C acquire to lose with slot_unavailable while A holds valid lease.' );
		} catch ( SlotHoldException $exception ) {
			$this->assertSame( SlotHoldException::CODE_SLOT_UNAVAILABLE, $exception->error_code() );
		}
	}

	/**
	 * TEST H10, F2, F3, F5: Expired commit lease recovers idempotently to needs_review_locked and blocks reopen/delete.
	 */
	public function test_h10_f2_f3_f5_real_innodb_commit_recovery_and_double_run_idempotence(): void {
		$seed      = $this->seed_ready_environment( 1 );
		$slot_s    = $seed['slots'][0];
		$slot_uuid = Uuid::from_binary( $slot_s );
		$doc_uuid  = Uuid::from_binary( $seed['doctor_id'] );
		$svc_uuid  = Uuid::from_binary( $seed['service_id'] );

		$ctx_a        = $this->make_context( 'it-h10-a' );
		$ctx_b        = $this->make_context( 'it-h10-b' );
		$hold_svc_a   = $this->create_hold_service( $this->conn_a );
		$commit_svc_a = $this->create_commit_service( $this->conn_a );
		$hold_svc_b   = $this->create_hold_service( $this->conn_b );
		$commit_svc_b = $this->create_commit_service( $this->conn_b );

		$hold  = $hold_svc_a->acquire_hold( $slot_uuid, $doc_uuid, $ctx_a, null, $svc_uuid, 1 );
		$lease = $commit_svc_a->start_commit_lease( $slot_uuid, $doc_uuid, $svc_uuid, $ctx_a, $hold->hold_token(), 1 );

		// Expire commit lease past 120s on DB clock.
		$slots_table = self::TEST_PREFIX . 'mc_doctor_slots';
		$this->conn_a->query( "UPDATE `{$slots_table}` SET `commit_expires_at` = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 SECOND)" );

		$store     = new InMemoryIncidentStore();
		$logger    = new IncidentLogger( $store, new DataRetentionPolicy( self::TEST_MASTER_KEY ) );
		$cleanup_b = $this->create_cleanup_service( $this->conn_b, $logger );

		// Pass 1 recovers to needs_review_locked; Pass 2 (F5) is idempotent no-op.
		$rec1 = $cleanup_b->recover_expired_commit_leases( 100 );
		$rec2 = $cleanup_b->recover_expired_commit_leases( 100 );

		$this->assertSame( 1, $rec1->recovered_count() );
		$this->assertSame( [ $slot_uuid ], $rec1->recovered_slot_ids() );
		$this->assertSame( 0, $rec2->recovered_count() );
		$this->assertCount( 1, $logger->recent_incidents( 10 ) );

		$slot_repo_a = new DoctorSlotRepository( new MysqliDatabaseConnection( $this->conn_a ), new NonSecretConfig( null, null, self::TEST_PREFIX ) );
		$locked      = $slot_repo_a->find_by_id( $slot_s );
		$this->assertNotNull( $locked );
		$this->assertSame( SlotState::NEEDS_REVIEW_LOCKED, $locked->state() );

		// Late worker cannot finalize or release; public B cannot acquire; invalidator preserves lock; cleanup does not delete future lock.
		foreach ( [ 'finalize_booked', 'release_commit_on_failure' ] as $method ) {
			try {
				$commit_svc_b->$method( $lease );
				$this->fail( "Expected {$method} to fail on needs_review_locked." );
			} catch ( BookingCommitException $exception ) {
				$this->assertSame( BookingCommitException::CODE_COMMIT_MISMATCH, $exception->error_code() );
			}
		}

		try {
			$hold_svc_b->acquire_hold( $slot_uuid, $doc_uuid, $ctx_b, null, $svc_uuid, 1 );
			$this->fail( 'Expected acquire_hold to fail on needs_review_locked.' );
		} catch ( SlotHoldException $exception ) {
			$this->assertSame( SlotHoldException::CODE_SLOT_UNAVAILABLE, $exception->error_code() );
		}

		$cleanup_after = $cleanup_b->run_cleanup_batch( 100 );
		$this->assertSame( 0, $cleanup_after->past_slots_deleted() );

		$invalidator = new AdministrativeSlotInvalidator(
			$slot_repo_a,
			new SlotHoldRepository( new MysqliDatabaseConnection( $this->conn_a ), new NonSecretConfig( null, null, self::TEST_PREFIX ) ),
			new TransactionRunner( new MysqliDatabaseConnection( $this->conn_a ) )
		);
		$inv         = $invalidator->invalidate( new InvalidationPlan( [ $slot_s => InvalidationPlan::ACTION_UNCONFIGURE ] ) );
		$this->assertSame( [ $slot_s ], $inv->preserved_terminal_slot_ids() );

		try {
			$slot_repo_a->finalize_needs_review( $locked, SlotState::AVAILABLE );
			$this->fail( 'Expected finalize_needs_review to reject available.' );
		} catch ( SlotStateException $exception ) {
			$this->assertNotEmpty( $exception->getMessage() );
		}

		// Exercise NeedsReviewIncidentService (IMP-026) against real InnoDB locks: unauthorized denial, invalid state rejection, diagnostics, and booked finalization.
		$conn_a_wrapper = new MysqliDatabaseConnection( $this->conn_a );
		$config_a       = new NonSecretConfig(
			static fn ( string $name, $default_value ) => $default_value,
			static fn (): string => 'Asia/Tehran',
			self::TEST_PREFIX
		);
		$unauth_svc     = new NeedsReviewIncidentService(
			$conn_a_wrapper,
			new TransactionRunner( $conn_a_wrapper ),
			$slot_repo_a,
			new DoctorRepository( $conn_a_wrapper, $config_a ),
			new SchedulingSettingsRepository( $conn_a_wrapper, $config_a ),
			new CapabilityGuard( static fn (): bool => false, static fn (): bool => true ),
			new TimezoneAuthority( $config_a ),
			$logger
		);
		try {
			$unauth_svc->finalize_slot( $slot_uuid, SlotState::BOOKED );
			$this->fail( 'Expected unauthorized NeedsReviewIncidentService call to throw 403.' );
		} catch ( NeedsReviewFinalizationException $exception ) {
			$this->assertSame( NeedsReviewFinalizationException::CODE_FORBIDDEN, $exception->error_code() );
		}

		$admin_svc = new NeedsReviewIncidentService(
			$conn_a_wrapper,
			new TransactionRunner( $conn_a_wrapper ),
			$slot_repo_a,
			new DoctorRepository( $conn_a_wrapper, $config_a ),
			new SchedulingSettingsRepository( $conn_a_wrapper, $config_a ),
			new CapabilityGuard(
				static fn ( string $cap ): bool => CapabilityGuard::ADMIN_CAPABILITY === $cap,
				static fn (): bool => true
			),
			new TimezoneAuthority( $config_a ),
			$logger,
			static fn (): int => 99
		);

		$diag = $admin_svc->get_diagnostics( $doc_uuid );
		$this->assertSame( 1, $diag->total_locked_count() );
		$this->assertSame( 1, $diag->future_locked_count() );

		try {
			$admin_svc->finalize_slot( $slot_uuid, SlotState::AVAILABLE );
			$this->fail( 'Expected NeedsReviewIncidentService to reject available.' );
		} catch ( NeedsReviewFinalizationException $exception ) {
			$this->assertSame( NeedsReviewFinalizationException::CODE_INVALID_TARGET_STATE, $exception->error_code() );
		}

		$final_result = $admin_svc->finalize_slot( $slot_uuid, SlotState::BOOKED, $doc_uuid );
		$this->assertSame( SlotState::BOOKED, $final_result->final_state() );
		$this->assertSame( 2, $final_result->doctor_revision() );

		$finalized = $slot_repo_a->find_by_id( $slot_s );
		$this->assertNotNull( $finalized );
		$this->assertSame( SlotState::BOOKED, $finalized->state() );
	}

	/**
	 * TEST D5, TZ-26, orphan contexts, and past slots/tombstones on real MySQL/MariaDB.
	 */
	public function test_d5_tz26_orphan_contexts_and_past_cleanup_real_innodb(): void {
		$seed      = $this->seed_ready_environment( 1 );
		$doctor_id = $seed['doctor_id'];
		$future_s  = $seed['slots'][0];

		$db_a       = new MysqliDatabaseConnection( $this->conn_a );
		$config     = new NonSecretConfig( null, null, self::TEST_PREFIX );
		$draft_repo = new CalendarDraftRepository( $db_a, $config );
		$slot_repo  = new DoctorSlotRepository( $db_a, $config );
		$tomb_repo  = new BookedTombstoneRepository( $db_a, $config );
		$ctx_repo   = new HoldContextRepository( $db_a, $config );

		// Seed expired draft + valid draft (D5).
		$exp_draft   = Uuid::generate_v4_binary();
		$valid_draft = Uuid::generate_v4_binary();
		$draft_repo->create_draft( $exp_draft, $doctor_id, 1, Crypto::hash_token( 'tab-exp-1234567890' ), 1, 1, '[]' );
		$draft_repo->create_draft( $valid_draft, $doctor_id, 1, Crypto::hash_token( 'tab-val-1234567890' ), 1, 1, '[]' );

		$drafts_table = self::TEST_PREFIX . 'mc_calendar_drafts';
		$exp_hex      = bin2hex( $exp_draft );
		$this->conn_a->query( "UPDATE `{$drafts_table}` SET `expires_at` = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 MINUTE) WHERE `draft_id` = UNHEX('{$exp_hex}')" );

		// Seed TZ-26 past slot (local_date in future calendar day 2099-01-01, yet ends_at_utc in past)
		// and future slot (local_date in past calendar day 2000-01-01, yet ends_at_utc in future!).
		$past_utc_future_local = Uuid::generate_v4_binary();
		$future_utc_past_local = Uuid::generate_v4_binary();
		$past_start            = new DateTimeImmutable( '2020-01-01 00:00:00.000000', new DateTimeZone( 'UTC' ) );
		$past_end              = new DateTimeImmutable( '2020-01-01 00:30:00.000000', new DateTimeZone( 'UTC' ) );
		$fut_start             = new DateTimeImmutable( '2035-01-01 00:00:00.000000', new DateTimeZone( 'UTC' ) );
		$fut_end               = new DateTimeImmutable( '2035-01-01 00:30:00.000000', new DateTimeZone( 'UTC' ) );

		$slot_repo->create_configured_slot( $past_utc_future_local, $doctor_id, '2099-01-01', '09:00:00', $past_start, $past_end, SlotState::AVAILABLE, true );
		$slot_repo->create_configured_slot( $future_utc_past_local, $doctor_id, '2000-01-01', '09:00:00', $fut_start, $fut_end, SlotState::AVAILABLE, true );

		// Transition past & future slots to booked so tombstones satisfy terminal-state invariant on real DB.
		$slots_table = self::TEST_PREFIX . 'mc_doctor_slots';
		$past_hex    = bin2hex( $past_utc_future_local );
		$fut_hex     = bin2hex( $future_utc_past_local );
		$this->conn_a->query( "UPDATE `{$slots_table}` SET `state` = 'booked', `enabled` = 0 WHERE `slot_id` IN (UNHEX('{$past_hex}'), UNHEX('{$fut_hex}'))" );

		// Seed orphan context.
		$orphan_hash = Crypto::hash_token( 'it-orphan-ctx' );
		$ctx_repo->ensure_and_lock_context( $orphan_hash );

		// Seed past and future tombstones.
		$past_slot_rec   = $slot_repo->find_by_id( $past_utc_future_local );
		$future_slot_rec = $slot_repo->find_by_id( $future_utc_past_local );
		$this->assertNotNull( $past_slot_rec );
		$this->assertNotNull( $future_slot_rec );

		$tx_a = new TransactionRunner( $db_a );
		$tx_a->run(
			static function () use ( $db_a, $config, $tomb_repo, $doctor_id, $past_slot_rec, $future_slot_rec ): void {
				$doc_repo = new DoctorRepository( $db_a, $config );
				$doc      = $doc_repo->find_by_id( $doctor_id );
				if ( null !== $doc ) {
					$tomb_repo->insert_immutable_for_doctor_deletion( $doc, $past_slot_rec );
					$tomb_repo->insert_immutable_for_doctor_deletion( $doc, $future_slot_rec );
				}
			}
		);

		$cleanup_b = $this->create_cleanup_service( $this->conn_b );
		$run1      = $cleanup_b->run_cleanup_batch( 100 );
		$run2      = $cleanup_b->run_cleanup_batch( 100 );

		$this->assertSame( 1, $run1->expired_drafts_deleted() );
		$this->assertSame( 1, $run1->orphan_contexts_deleted() );
		$this->assertSame( 1, $run1->past_slots_deleted() );
		$this->assertSame( 1, $run1->past_tombstones_deleted() );
		$this->assertSame( 0, $run2->total_deleted() );

		// Future slot (despite past local_date='2000-01-01') and valid draft/tombstone remain intact!
		$this->assertNotNull( $slot_repo->find_by_id( $future_utc_past_local ) );
		$this->assertNotNull( $slot_repo->find_by_id( $future_s ) );
		$this->assertNull( $slot_repo->find_by_id( $past_utc_future_local ) );
		$this->assertNotNull( $tomb_repo->find_by_slot_id( $future_utc_past_local ) );
		$this->assertNull( $tomb_repo->find_by_slot_id( $past_utc_future_local ) );
	}

	/**
	 * Seeds a ready scheduling + Didar test fixture.
	 *
	 * @param int $slot_count Number of future slots to create.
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
					new LocalizedNameSet( 'دکتر تست', 'طبيب اختبار', 'Dr. Cleanup IT' ),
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
	 * Creates a BookingCleanupAndRecoveryService bound to a real mysqli connection.
	 *
	 * @param mysqli              $mysqli      Active mysqli connection.
	 * @param IncidentLogger|null $logger      Optional incident logger.
	 * @param callable|null       $before_lock Optional before-slot-lock concurrency hook.
	 * @return BookingCleanupAndRecoveryService
	 */
	private function create_cleanup_service(
		mysqli $mysqli,
		?IncidentLogger $logger = null,
		?callable $before_lock = null
	): BookingCleanupAndRecoveryService {
		$conn   = new MysqliDatabaseConnection( $mysqli );
		$config = new NonSecretConfig(
			static fn ( string $name, $default_value ) => $default_value,
			static fn (): string => 'Asia/Tehran',
			self::TEST_PREFIX
		);

		return new BookingCleanupAndRecoveryService(
			$conn,
			new TransactionRunner( $conn ),
			new DoctorSlotRepository( $conn, $config ),
			new SlotHoldRepository( $conn, $config ),
			new HoldContextRepository( $conn, $config ),
			new CalendarDraftRepository( $conn, $config ),
			new BookedTombstoneRepository( $conn, $config ),
			new SchedulingSettingsRepository( $conn, $config ),
			new TimezoneAuthority( $config ),
			$logger,
			null,
			null,
			$before_lock
		);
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
	 * @param mysqli $mysqli Active mysqli connection.
	 * @return BookingCommitService
	 */
	private function create_commit_service( mysqli $mysqli ): BookingCommitService {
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
			new SchedulingMaintenanceStore( static fn ( string $name, $default_value ) => $default_value )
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
