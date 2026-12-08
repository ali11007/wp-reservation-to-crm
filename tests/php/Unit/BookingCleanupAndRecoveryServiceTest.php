<?php
/**
 * Unit tests for bounded cleanup, commit-lease recovery, reactivation order, and TEST H4-H5, H10, F2-F5, D5, TZ-26 (IMP-025).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Booking\Availability\PublicAvailabilityService;
use MahanClinic\Booking\Booking\BookingDomainServices;
use MahanClinic\Booking\Booking\Catalog\BookedTombstoneRepository;
use MahanClinic\Booking\Booking\Catalog\DoctorRecord;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\LocalizedNameSet;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentRepository;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftRepository;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftSelection;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftService;
use MahanClinic\Booking\Booking\Scheduling\DoctorCalendarService;
use MahanClinic\Booking\Booking\Scheduling\SchedulingMaintenanceStore;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Slots\AdministrativeSlotInvalidator;
use MahanClinic\Booking\Booking\Slots\BookingCleanupAndRecoveryService;
use MahanClinic\Booking\Booking\Slots\BookingCommitException;
use MahanClinic\Booking\Booking\Slots\BookingCommitOutcome;
use MahanClinic\Booking\Booking\Slots\BookingCommitService;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRecord;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\HoldContextRepository;
use MahanClinic\Booking\Booking\Slots\InvalidationPlan;
use MahanClinic\Booking\Booking\Slots\SlotHoldException;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldService;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Booking\Slots\SlotStateException;
use MahanClinic\Booking\Didar\FieldMap\ApprovedFixedFieldRegistry;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapRepository;
use MahanClinic\Booking\Didar\FieldMap\IntegrationReadinessEvaluator;
use MahanClinic\Booking\Didar\Settings\DidarSecretCipher;
use MahanClinic\Booking\Didar\Settings\DidarSettingsRepository;
use MahanClinic\Booking\Didar\Settings\DidarSettingsService;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Http\FormContext;
use MahanClinic\Booking\Logging\DataRetentionPolicy;
use MahanClinic\Booking\Logging\IncidentEntry;
use MahanClinic\Booking\Logging\IncidentLogger;
use MahanClinic\Booking\Logging\InMemoryIncidentStore;
use MahanClinic\Booking\Plugin;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Database\DatabaseQueryException;
use MahanClinic\Booking\Support\Database\DeadlockClassifier;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\HookRegistry;
use MahanClinic\Booking\Support\Lifecycle\InstallCheckInterface;
use MahanClinic\Booking\Support\Lifecycle\InstallationException;
use MahanClinic\Booking\Support\Lifecycle\LifecycleManager;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Time\LocalDateTimeProjector;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Uuid;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Exercises bounded cleanup, commit recovery, lock order, reactivation recovery, and double-run idempotence.
 */
final class BookingCleanupAndRecoveryServiceTest extends TestCase {

	/**
	 * Deterministic cipher master secret for local readiness fixture.
	 *
	 * @var string
	 */
	private const TEST_MASTER_KEY = 'test-master-secret-for-imp-025-cleanup';

	/**
	 * Deterministic HMAC secret for context_hash derivation.
	 *
	 * @var string
	 */
	private const TEST_HMAC_SECRET = 'test-hmac-secret-for-imp-025-context';

	/**
	 * TEST H4: Expired hold at DB now vs concurrent acquire B — whichever locks first handles expiry cleanly and B succeeds once.
	 */
	public function test_h4_expired_hold_cleanup_vs_acquire_both_orders(): void {
		// Order 1: Cleanup locks S first and removes expired A hold; then B acquires S once.
		$conn = $this->create_cleanup_db_fake( '2030-01-15 06:00:00.000000' );
		$this->seed_ready_didar_config( $conn );
		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 7 );
		$doctor_id  = $this->seed_doctor( $conn, true, 7, 7 );
		$service_id = $this->seed_service( $conn, true );
		$conn->seed_assignment( $service_id, $doctor_id );

		$tehran    = new DateTimeZone( 'Asia/Tehran' );
		$slot_s    = $this->seed_slot( $conn, $doctor_id, '2030-01-16', '09:00:00', 30, $tehran, SlotState::AVAILABLE, true );
		$ctx_a     = $this->make_context( 'h4-ctx-a' );
		$ctx_b     = $this->make_context( 'h4-ctx-b' );
		$slot_uuid = Uuid::from_binary( $slot_s );
		$doc_uuid  = Uuid::from_binary( $doctor_id );
		$svc_uuid  = Uuid::from_binary( $service_id );

		$hold_svc = $this->create_hold_service( $conn, 'Asia/Tehran' );
		$hold_svc->acquire_hold( $slot_uuid, $doc_uuid, $ctx_a, null, $svc_uuid, 7 );

		// Advance DB clock to exact hold expiry boundary (expires_at == UTC now).
		$conn->utc_now  = '2030-01-15 06:10:00.000000';
		$conn->lock_log = [];

		$cleanup_svc = $this->create_cleanup_service( $conn, 'Asia/Tehran' );
		$deleted     = $cleanup_svc->cleanup_expired_holds_batch( 100 );

		$this->assertSame( 1, $deleted );
		// Expired-hold cleanup locks DoctorSlots -> SlotHolds, never HoldContexts.
		$this->assertSame( [ 'doctor_slots', 'slot_holds' ], $conn->lock_log );
		$this->assertCount( 0, $conn->holds );

		$hold_b = $hold_svc->acquire_hold( $slot_uuid, $doc_uuid, $ctx_b, null, $svc_uuid, 7 );
		$this->assertSame( $slot_uuid, $hold_b->slot_id() );
		$this->assertCount( 1, $conn->holds );
		$this->assertSame( $ctx_b->context_hash(), $conn->holds[ $slot_s ]['context_hash'] );

		// Order 2: Cleanup selects expired A hold, then B wins lock before cleanup locks slot S; cleanup rechecks under lock and leaves B intact.
		$conn2 = $this->create_cleanup_db_fake( '2030-01-15 06:00:00.000000' );
		$this->seed_ready_didar_config( $conn2 );
		$conn2->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 7 );
		$doctor_2  = $this->seed_doctor( $conn2, true, 7, 7 );
		$service_2 = $this->seed_service( $conn2, true );
		$conn2->seed_assignment( $service_2, $doctor_2 );

		$slot_s2    = $this->seed_slot( $conn2, $doctor_2, '2030-01-16', '09:00:00', 30, $tehran, SlotState::AVAILABLE, true );
		$slot_uuid2 = Uuid::from_binary( $slot_s2 );
		$doc_uuid2  = Uuid::from_binary( $doctor_2 );
		$svc_uuid2  = Uuid::from_binary( $service_2 );

		$hold_svc2 = $this->create_hold_service( $conn2, 'Asia/Tehran' );
		$hold_svc2->acquire_hold( $slot_uuid2, $doc_uuid2, $ctx_a, null, $svc_uuid2, 7 );
		$conn2->utc_now = '2030-01-15 06:10:00.000000';

		$hold_b2      = null;
		$cleanup_svc2 = $this->create_cleanup_service(
			$conn2,
			'Asia/Tehran',
			null,
			static function ( string $operation ) use ( &$hold_b2, $hold_svc2, $slot_uuid2, $doc_uuid2, $ctx_b, $svc_uuid2 ): void {
				if ( 'cleanup_expired_holds' === $operation ) {
					$hold_b2 = $hold_svc2->acquire_hold( $slot_uuid2, $doc_uuid2, $ctx_b, null, $svc_uuid2, 7 );
				}
			}
		);

		$deleted2 = $cleanup_svc2->cleanup_expired_holds_batch( 100 );
		$this->assertSame( 0, $deleted2 );
		$this->assertNotNull( $hold_b2 );
		$this->assertCount( 1, $conn2->holds );
		$this->assertSame( $ctx_b->context_hash(), $conn2->holds[ $slot_s2 ]['context_hash'] );
	}

	/**
	 * TEST H5: Valid unexpired hold is never deleted by cleanup, and competing visitor B loses with slot_unavailable.
	 */
	public function test_h5_valid_hold_not_deleted_by_cleanup_and_b_loses(): void {
		$conn = $this->create_cleanup_db_fake( '2030-01-15 06:00:00.000000' );
		$this->seed_ready_didar_config( $conn );
		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 7 );
		$doctor_id  = $this->seed_doctor( $conn, true, 7, 7 );
		$service_id = $this->seed_service( $conn, true );
		$conn->seed_assignment( $service_id, $doctor_id );

		$tehran    = new DateTimeZone( 'Asia/Tehran' );
		$slot_s    = $this->seed_slot( $conn, $doctor_id, '2030-01-16', '09:00:00', 30, $tehran, SlotState::AVAILABLE, true );
		$ctx_a     = $this->make_context( 'h5-ctx-a' );
		$ctx_b     = $this->make_context( 'h5-ctx-b' );
		$slot_uuid = Uuid::from_binary( $slot_s );
		$doc_uuid  = Uuid::from_binary( $doctor_id );
		$svc_uuid  = Uuid::from_binary( $service_id );

		$hold_svc    = $this->create_hold_service( $conn, 'Asia/Tehran' );
		$cleanup_svc = $this->create_cleanup_service( $conn, 'Asia/Tehran' );

		$hold_a = $hold_svc->acquire_hold( $slot_uuid, $doc_uuid, $ctx_a, null, $svc_uuid, 7 );

		// Advance 9 minutes 59 seconds (still valid by 1 second).
		$conn->utc_now = '2030-01-15 06:09:59.000000';
		$result        = $cleanup_svc->run_cleanup_batch( 100 );

		$this->assertSame( 0, $result->total_deleted() );
		$this->assertCount( 1, $conn->holds );
		$this->assertSame( Crypto::hash_token( $hold_a->hold_token() ), $conn->holds[ $slot_s ]['hold_token_hash'] );

		try {
			$hold_svc->acquire_hold( $slot_uuid, $doc_uuid, $ctx_b, null, $svc_uuid, 7 );
			$this->fail( 'Expected competing visitor B to receive slot_unavailable while A holds valid lease.' );
		} catch ( SlotHoldException $exception ) {
			$this->assertSame( SlotHoldException::CODE_SLOT_UNAVAILABLE, $exception->error_code() );
		}
	}

	/**
	 * TEST H10 & F5: Expired commit lease transitions idempotently to needs_review_locked (never available) and logs a redacted alert.
	 */
	public function test_h10_and_f5_expired_commit_lease_recovers_to_needs_review_locked_idempotently_with_redacted_alert(): void {
		$conn = $this->create_cleanup_db_fake( '2030-01-15 06:00:00.000000' );
		$this->seed_ready_didar_config( $conn );
		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 7 );
		$doctor_id  = $this->seed_doctor( $conn, true, 7, 7 );
		$service_id = $this->seed_service( $conn, true );
		$conn->seed_assignment( $service_id, $doctor_id );

		$tehran    = new DateTimeZone( 'Asia/Tehran' );
		$slot_s    = $this->seed_slot( $conn, $doctor_id, '2030-01-16', '09:00:00', 30, $tehran, SlotState::AVAILABLE, true );
		$ctx_a     = $this->make_context( 'h10-ctx-a' );
		$ctx_b     = $this->make_context( 'h10-ctx-b' );
		$slot_uuid = Uuid::from_binary( $slot_s );
		$doc_uuid  = Uuid::from_binary( $doctor_id );
		$svc_uuid  = Uuid::from_binary( $service_id );

		$hold_svc   = $this->create_hold_service( $conn, 'Asia/Tehran' );
		$commit_svc = $this->create_commit_service( $conn, 'Asia/Tehran' );
		$pub_svc    = $this->create_public_availability_service( $conn, 'Asia/Tehran' );

		$hold = $hold_svc->acquire_hold( $slot_uuid, $doc_uuid, $ctx_a, null, $svc_uuid, 7 );

		// H9/H10: Hold expires in 1s -> commit starts 120s lease.
		$conn->utc_now                        = '2030-01-15 06:09:59.000000';
		$conn->holds[ $slot_s ]['expires_at'] = '2030-01-15 06:10:00.000000';
		$lease                                = $commit_svc->start_commit_lease( $slot_uuid, $doc_uuid, $svc_uuid, $ctx_a, $hold->hold_token(), 7 );

		$store       = new InMemoryIncidentStore();
		$logger      = new IncidentLogger(
			$store,
			new DataRetentionPolicy( self::TEST_MASTER_KEY ),
			static function () use ( $conn ): DateTimeImmutable {
				return InstantCodec::parse_db_utc( $conn->utc_now );
			}
		);
		$cleanup_svc = $this->create_cleanup_service( $conn, 'Asia/Tehran', $logger );

		// Advance past 10m hold expiry, but BEFORE 120s commit lease expiry: recovery must NOT touch it yet.
		$conn->utc_now = '2030-01-15 06:11:00.000000';
		$early         = $cleanup_svc->recover_expired_commit_leases( 100 );
		$this->assertSame( 0, $early->recovered_count() );
		$this->assertSame( SlotState::BOOKING_IN_PROGRESS, $conn->slots[ $slot_s ]['state'] );

		// Advance past 120s commit lease expiry (worker died / Didar lasted >10m without worker outcome).
		$conn->utc_now = '2030-01-15 06:12:00.000000';

		// Even before recovery runs, public never acquires or sees slot selectable.
		$grid_before = $pub_svc->get_doctor_availability( $doc_uuid, $svc_uuid );
		foreach ( $grid_before->slots() as $item ) {
			if ( $item->slot_id() === $slot_uuid ) {
				$this->fail( 'In-progress slot must never appear selectable.' );
			}
		}

		// Run recovery first time (TEST F5 pass 1).
		$rec1 = $cleanup_svc->recover_expired_commit_leases( 100 );
		$this->assertSame( 1, $rec1->recovered_count() );
		$this->assertSame( [ $slot_uuid ], $rec1->recovered_slot_ids() );
		$this->assertFalse( $rec1->has_more() );
		$rec_arr = $rec1->to_array();
		$this->assertSame( 1, $rec_arr['recovered_count'] );
		$this->assertSame( '2030-01-15T06:12:00.000000Z', $rec_arr['executed_at_utc'] );
		$this->assertSame( SlotState::NEEDS_REVIEW_LOCKED, $conn->slots[ $slot_s ]['state'] );
		$this->assertNull( $conn->slots[ $slot_s ]['commit_token_hash'] );
		$this->assertNull( $conn->slots[ $slot_s ]['commit_started_at'] );
		$this->assertNull( $conn->slots[ $slot_s ]['commit_expires_at'] );

		// Redacted internal alert logged with zero customer/CRM data.
		$alerts = $logger->recent_incidents( 10 );
		$this->assertCount( 1, $alerts );
		$this->assertSame( 'commit_lease_recovery', $alerts[0]->incident_type() );
		$this->assertSame( 'commit_lease_expired_needs_review', $alerts[0]->error_code() );
		$this->assertSame( IncidentEntry::SEVERITY_CRITICAL, $alerts[0]->severity() );
		$this->assertNull( $alerts[0]->encrypted_mobile() );
		$this->assertSame( $slot_uuid, $alerts[0]->context()['slot_id'] ?? null );
		$this->assertArrayNotHasKey( 'deal_id', $alerts[0]->context() );
		$this->assertArrayNotHasKey( 'commit_token', $alerts[0]->context() );
		$this->assertArrayNotHasKey( 'mobile', $alerts[0]->context() );

		// Run recovery second time (TEST F5 double-run idempotence): strict no-op, no duplicate alert.
		$rec2 = $cleanup_svc->recover_expired_commit_leases( 100 );
		$this->assertSame( 0, $rec2->recovered_count() );
		$this->assertSame( [], $rec2->recovered_slot_ids() );
		$this->assertCount( 1, $logger->recent_incidents( 10 ) );
		$this->assertSame( SlotState::NEEDS_REVIEW_LOCKED, $conn->slots[ $slot_s ]['state'] );

		// Late worker cannot finalize or release needs_review_locked, and public B cannot acquire.
		foreach ( [ 'finalize_booked', 'release_commit_on_failure' ] as $method ) {
			try {
				$commit_svc->$method( $lease );
				$this->fail( "Expected late worker {$method}() to reject after recovery." );
			} catch ( BookingCommitException $exception ) {
				$this->assertSame( BookingCommitException::CODE_COMMIT_MISMATCH, $exception->error_code() );
			}
		}

		try {
			$hold_svc->acquire_hold( $slot_uuid, $doc_uuid, $ctx_b, null, $svc_uuid, 7 );
			$this->fail( 'Expected Visitor B acquire to fail on needs_review_locked slot.' );
		} catch ( SlotHoldException $exception ) {
			$this->assertSame( SlotHoldException::CODE_SLOT_UNAVAILABLE, $exception->error_code() );
		}
	}

	/**
	 * TEST F2: Confirmed Deal with final DB persistence outage recovers after 120s to needs_review_locked and cannot reopen.
	 */
	public function test_f2_confirmed_deal_final_db_outage_recovers_to_needs_review_locked(): void {
		$conn = $this->create_cleanup_db_fake( '2030-01-15 06:00:00.000000' );
		$this->seed_ready_didar_config( $conn );
		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 7 );
		$doctor_id  = $this->seed_doctor( $conn, true, 7, 7 );
		$service_id = $this->seed_service( $conn, true );
		$conn->seed_assignment( $service_id, $doctor_id );

		$tehran    = new DateTimeZone( 'Asia/Tehran' );
		$slot_s    = $this->seed_slot( $conn, $doctor_id, '2030-01-16', '09:00:00', 30, $tehran, SlotState::AVAILABLE, true );
		$ctx_a     = $this->make_context( 'f2-ctx-a' );
		$slot_uuid = Uuid::from_binary( $slot_s );
		$doc_uuid  = Uuid::from_binary( $doctor_id );
		$svc_uuid  = Uuid::from_binary( $service_id );

		$hold_svc   = $this->create_hold_service( $conn, 'Asia/Tehran' );
		$commit_svc = $this->create_commit_service( $conn, 'Asia/Tehran' );

		$hold  = $hold_svc->acquire_hold( $slot_uuid, $doc_uuid, $ctx_a, null, $svc_uuid, 7 );
		$lease = $commit_svc->start_commit_lease( $slot_uuid, $doc_uuid, $svc_uuid, $ctx_a, $hold->hold_token(), 7 );

		// Simulate DB outage on both finalization attempts after confirmed Deal.
		$conn->inject_finalize_failures = 2;
		$outcome                        = $commit_svc->finalize_booked_safe( $lease );
		$this->assertSame( BookingCommitOutcome::VISITOR_BOOKED, $outcome->visitor_outcome() );
		$this->assertSame( BookingCommitOutcome::OUTCOME_BOOKED_PENDING_REVIEW, $outcome->outcome() );
		$this->assertSame( SlotState::BOOKING_IN_PROGRESS, $conn->slots[ $slot_s ]['state'] );

		// Advance 120s and run recovery.
		$conn->utc_now = '2030-01-15 06:02:00.000000';
		$cleanup_svc   = $this->create_cleanup_service( $conn, 'Asia/Tehran' );
		$rec           = $cleanup_svc->recover_expired_commit_leases( 100 );

		$this->assertSame( 1, $rec->recovered_count() );
		$this->assertSame( SlotState::NEEDS_REVIEW_LOCKED, $conn->slots[ $slot_s ]['state'] );

		// Admin cannot reopen via DoctorCalendarService save or invalidation.
		$cal_svc = $this->create_doctor_calendar_service( $conn, 'Asia/Tehran' );
		$cal_svc->save_calendar(
			$doc_uuid,
			[
				[
					'local_date' => '2030-01-16',
					'local_time' => '09:00',
					'enabled'    => true,
				],
			],
			7,
			7
		);
		$this->assertSame( SlotState::NEEDS_REVIEW_LOCKED, $conn->slots[ $slot_s ]['state'] );
	}

	/**
	 * TEST F3 & F4: needs_review_locked rejects reopen/release/early-delete; only incident finalization moves to booked/unavailable.
	 */
	public function test_f3_and_f4_needs_review_locked_guards_and_active_lease_protection(): void {
		$conn = $this->create_cleanup_db_fake( '2030-01-15 06:00:00.000000' );
		$this->seed_ready_didar_config( $conn );
		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 7 );
		$doctor_id  = $this->seed_doctor( $conn, true, 7, 7 );
		$service_id = $this->seed_service( $conn, true );
		$conn->seed_assignment( $service_id, $doctor_id );

		$tehran = new DateTimeZone( 'Asia/Tehran' );
		$slot_1 = $this->seed_slot( $conn, $doctor_id, '2030-01-16', '09:00:00', 30, $tehran, SlotState::NEEDS_REVIEW_LOCKED, true );
		$slot_2 = $this->seed_slot( $conn, $doctor_id, '2030-01-16', '09:30:00', 30, $tehran, SlotState::NEEDS_REVIEW_LOCKED, true );
		$slot_3 = $this->seed_slot( $conn, $doctor_id, '2030-01-15', '09:00:00', 30, $tehran, SlotState::BOOKING_IN_PROGRESS, true, Crypto::hash_token( 'active-lease' ), '2030-01-15 05:59:00.000000', '2030-01-15 06:01:00.000000' );

		$slot_repo   = new DoctorSlotRepository( $conn );
		$hold_repo   = new SlotHoldRepository( $conn );
		$tx_runner   = new TransactionRunner( $conn );
		$invalidator = new AdministrativeSlotInvalidator( $slot_repo, $hold_repo, $tx_runner );

		$locked_1 = $slot_repo->find_by_id( $slot_1 );
		$locked_2 = $slot_repo->find_by_id( $slot_2 );
		$this->assertNotNull( $locked_1 );
		$this->assertNotNull( $locked_2 );

		// Admin enable/delete rejected on needs_review_locked.
		try {
			$slot_repo->set_admin_availability( $locked_1, SlotState::AVAILABLE );
			$this->fail( 'Expected SlotStateException reopening needs_review_locked.' );
		} catch ( SlotStateException $exception ) {
			$this->assertNotEmpty( $exception->getMessage() );
		}

		try {
			$slot_repo->delete_unconfigured_slot( $locked_1 );
			$this->fail( 'Expected SlotStateException deleting future needs_review_locked.' );
		} catch ( SlotStateException $exception ) {
			$this->assertNotEmpty( $exception->getMessage() );
		}

		// Invalidation disable/unconfigure preserves needs_review_locked.
		$inv_res = $invalidator->invalidate(
			new InvalidationPlan(
				[
					$slot_1 => InvalidationPlan::ACTION_DISABLE,
					$slot_2 => InvalidationPlan::ACTION_UNCONFIGURE,
				]
			)
		);
		$this->assertSame( 2, count( $inv_res->preserved_terminal_slot_ids() ) );
		$this->assertSame( SlotState::NEEDS_REVIEW_LOCKED, $conn->slots[ $slot_1 ]['state'] );
		$this->assertSame( SlotState::NEEDS_REVIEW_LOCKED, $conn->slots[ $slot_2 ]['state'] );

		// Future needs_review_locked and active booking_in_progress (F4) are untouched by cleanup and recovery.
		$cleanup_svc = $this->create_cleanup_service( $conn, 'Asia/Tehran' );
		$combo       = $cleanup_svc->run_recovery_and_cleanup_batch( 100 );
		$this->assertSame( 0, $combo['recovery']->recovered_count() );
		$this->assertSame( 0, $combo['cleanup']->total_deleted() );
		$this->assertArrayHasKey( $slot_1, $conn->slots );
		$this->assertArrayHasKey( $slot_2, $conn->slots );
		$this->assertArrayHasKey( $slot_3, $conn->slots );
		$this->assertSame( SlotState::BOOKING_IN_PROGRESS, $conn->slots[ $slot_3 ]['state'] );

		// Incident finalization cannot reopen to available, and can only move to booked or unavailable.
		try {
			$slot_repo->finalize_needs_review( $locked_1, SlotState::AVAILABLE );
			$this->fail( 'Expected incident finalization to reject available.' );
		} catch ( SlotStateException $exception ) {
			$this->assertNotEmpty( $exception->getMessage() );
		}

		$this->assertTrue( $slot_repo->finalize_needs_review( $locked_1, SlotState::BOOKED ) );
		$this->assertTrue( $slot_repo->finalize_needs_review( $locked_2, SlotState::UNAVAILABLE ) );
		$this->assertSame( SlotState::BOOKED, $conn->slots[ $slot_1 ]['state'] );
		$this->assertSame( SlotState::UNAVAILABLE, $conn->slots[ $slot_2 ]['state'] );
		$this->assertSame( 0, (int) $conn->slots[ $slot_2 ]['enabled'] );
	}

	/**
	 * TEST D5: Expired draft is removed idempotently without affecting slots, and resume creates a fresh draft.
	 */
	public function test_d5_expired_draft_cleanup_idempotent_and_resume_creates_fresh_draft(): void {
		$conn = $this->create_cleanup_db_fake( '2030-01-15 06:00:00.000000' );
		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 7 );
		$doctor_id = $this->seed_doctor( $conn, true, 7, 7 );
		$doc_uuid  = Uuid::from_binary( $doctor_id );
		$tehran    = new DateTimeZone( 'Asia/Tehran' );
		$slot_s    = $this->seed_slot( $conn, $doctor_id, '2030-01-16', '09:00:00', 30, $tehran, SlotState::AVAILABLE, true );

		$draft_repo = new CalendarDraftRepository( $conn );
		$draft_svc  = new CalendarDraftService(
			$conn,
			$draft_repo,
			$this->create_doctor_calendar_service( $conn, 'Asia/Tehran' ),
			new SchedulingSettingsRepository( $conn ),
			new TransactionRunner( $conn ),
			$this->create_admin_capability_guard( 42 ),
			$this->create_timezone_authority( 'Asia/Tehran' ),
			static function (): int {
				return 42;
			},
			static function () use ( $conn ): DateTimeImmutable {
				return InstantCodec::parse_db_utc( $conn->utc_now );
			}
		);

		$started = $draft_svc->start_or_resume_draft( $doc_uuid, 'tab-secret-alpha-123456' );
		$draft_2 = Uuid::generate_v4_binary();
		$draft_repo->create_draft(
			$draft_2,
			$doctor_id,
			42,
			CalendarDraftRepository::hash_valid_tab_nonce( 'tab-secret-beta-123456' ),
			7,
			7,
			CalendarDraftSelection::normalize_and_encode(
				[
					[
						'local_date' => '2030-01-16',
						'local_time' => '09:00',
						'enabled'    => true,
					],
				]
			)['json']
		);

		// Expire only the first draft; keep second draft valid.
		$draft_1_bin                                = Uuid::to_binary( $started->draft()->draft_id() );
		$conn->drafts[ $draft_1_bin ]['expires_at'] = '2030-01-15 05:59:59.000000';
		$conn->drafts[ $draft_2 ]['expires_at']     = '2030-01-20 06:00:00.000000';

		$cleanup_svc = $this->create_cleanup_service( $conn, 'Asia/Tehran' );
		$deleted_1   = $cleanup_svc->cleanup_expired_drafts_batch( 100 );
		$deleted_2   = $cleanup_svc->cleanup_expired_drafts_batch( 100 );

		$this->assertSame( 1, $deleted_1 );
		$this->assertSame( 0, $deleted_2 );
		$this->assertArrayNotHasKey( $draft_1_bin, $conn->drafts );
		$this->assertArrayHasKey( $draft_2, $conn->drafts );
		$this->assertArrayHasKey( $slot_s, $conn->slots );
		$this->assertSame( SlotState::AVAILABLE, $conn->slots[ $slot_s ]['state'] );

		// Resuming with the expired tab nonce creates a fresh draft from the saved calendar.
		$resumed = $draft_svc->start_or_resume_draft( $doc_uuid, 'tab-secret-alpha-123456' );
		$this->assertFalse( $resumed->resumed() );
		$this->assertNotSame( $started->draft()->draft_id(), $resumed->draft()->draft_id() );
		$this->assertSame( 1, $resumed->draft()->draft_revision() );
	}

	/**
	 * TEST TZ-26: Cleanup around UTC/local-date mismatch and local midnight uses ONLY UTC expiry/ends_at_utc predicates.
	 */
	public function test_tz26_cleanup_uses_only_utc_instants_across_utc_local_date_mismatch_and_midnight(): void {
		// Case A: America/New_York (-05:00) at 2030-01-16 01:00:00Z (local 2030-01-15 20:00).
		// Slot local_date='2030-01-15' (22:00-22:30 local -> 2030-01-16 03:00Z..03:30Z) is FUTURE relative to UTC now!
		$conn = $this->create_cleanup_db_fake( '2030-01-16 01:00:00.000000' );
		$conn->seed_scheduling_settings( 30, '09:00:00', '23:30:00', 'America/New_York', 7 );
		$doctor_id = $this->seed_doctor( $conn, true, 7, 7 );
		$ny        = new DateTimeZone( 'America/New_York' );

		$future_mismatch_slot = $this->seed_slot( $conn, $doctor_id, '2030-01-15', '22:00:00', 30, $ny, SlotState::BOOKED, true );
		$past_ny_slot         = $this->seed_slot( $conn, $doctor_id, '2030-01-15', '19:00:00', 30, $ny, SlotState::BOOKED, true ); // ends 2030-01-16 00:30:00Z <= 01:00Z.

		$future_tomb = Uuid::generate_v4_binary();
		$past_tomb   = Uuid::generate_v4_binary();
		$this->seed_tombstone( $conn, $future_tomb, $doctor_id, '2030-01-16 03:00:00.000000', '2030-01-16 03:30:00.000000', SlotState::BOOKED );
		$this->seed_tombstone( $conn, $past_tomb, $doctor_id, '2030-01-16 00:00:00.000000', '2030-01-16 00:30:00.000000', SlotState::NEEDS_REVIEW_LOCKED );

		$cleanup_ny = $this->create_cleanup_service( $conn, 'America/New_York' );
		$res_ny     = $cleanup_ny->run_cleanup_batch( 100 );

		$this->assertSame( 1, $res_ny->past_slots_deleted() );
		$this->assertSame( 1, $res_ny->past_tombstones_deleted() );
		$this->assertArrayHasKey( $future_mismatch_slot, $conn->slots );
		$this->assertArrayNotHasKey( $past_ny_slot, $conn->slots );
		$this->assertArrayHasKey( $future_tomb, $conn->tombstones );
		$this->assertArrayNotHasKey( $past_tomb, $conn->tombstones );

		// Case B: Asia/Tehran (+03:30) at 2030-01-15 21:30:00Z (local 2030-01-16 01:00, just past local midnight).
		// Slot local_date='2030-01-16' 00:30 local -> 2030-01-15 21:00Z..21:30Z IS past (ends_at_utc == now),
		// while 01:00 local -> 2030-01-15 21:30Z..22:00Z is FUTURE!
		$conn2 = $this->create_cleanup_db_fake( '2030-01-15 21:30:00.000000' );
		$conn2->seed_scheduling_settings( 30, '00:00:00', '23:30:00', 'Asia/Tehran', 7 );
		$doc2   = $this->seed_doctor( $conn2, true, 7, 7 );
		$tehran = new DateTimeZone( 'Asia/Tehran' );

		$past_tehran   = $this->seed_slot( $conn2, $doc2, '2030-01-16', '00:30:00', 30, $tehran, SlotState::AVAILABLE, true );
		$future_tehran = $this->seed_slot( $conn2, $doc2, '2030-01-16', '01:00:00', 30, $tehran, SlotState::NEEDS_REVIEW_LOCKED, true );

		$cleanup_th = $this->create_cleanup_service( $conn2, 'Asia/Tehran' );
		$res_th     = $cleanup_th->run_cleanup_batch( 100 );

		$this->assertSame( 1, $res_th->past_slots_deleted() );
		$this->assertArrayNotHasKey( $past_tehran, $conn2->slots );
		$this->assertArrayHasKey( $future_tehran, $conn2->slots );
	}

	/**
	 * Verifies bounded batch limits, orphan context safety (NOT EXISTS hold), terminal/revision preservation, and double-run idempotence.
	 */
	public function test_bounded_batches_orphan_contexts_preservation_and_double_run_idempotence(): void {
		$conn = $this->create_cleanup_db_fake( '2030-01-15 12:00:00.000000' );
		$conn->seed_scheduling_settings( 30, '09:00:00', '18:00:00', 'Asia/Tehran', 7 );
		$doctor_id = $this->seed_doctor( $conn, true, 7, 7 );
		$tehran    = new DateTimeZone( 'Asia/Tehran' );

		// 3 past slots (available, booked, needs_review_locked) + 3 future slots (available, booked, needs_review_locked).
		$past_slots   = [
			$this->seed_slot( $conn, $doctor_id, '2030-01-14', '09:00:00', 30, $tehran, SlotState::AVAILABLE, true ),
			$this->seed_slot( $conn, $doctor_id, '2030-01-14', '09:30:00', 30, $tehran, SlotState::BOOKED, true ),
			$this->seed_slot( $conn, $doctor_id, '2030-01-14', '10:00:00', 30, $tehran, SlotState::NEEDS_REVIEW_LOCKED, true ),
		];
		$future_slots = [
			$this->seed_slot( $conn, $doctor_id, '2030-01-16', '09:00:00', 30, $tehran, SlotState::AVAILABLE, true ),
			$this->seed_slot( $conn, $doctor_id, '2030-01-16', '09:30:00', 30, $tehran, SlotState::BOOKED, true ),
			$this->seed_slot( $conn, $doctor_id, '2030-01-16', '10:00:00', 30, $tehran, SlotState::NEEDS_REVIEW_LOCKED, true ),
		];

		// 3 expired holds on future_slots[0..2]? Wait: put 3 expired holds on 3 extra future slots and 1 active hold on future_slots[0].
		$exp_hold_slots = [
			$this->seed_slot( $conn, $doctor_id, '2030-01-16', '11:00:00', 30, $tehran, SlotState::AVAILABLE, true ),
			$this->seed_slot( $conn, $doctor_id, '2030-01-16', '11:30:00', 30, $tehran, SlotState::AVAILABLE, true ),
			$this->seed_slot( $conn, $doctor_id, '2030-01-16', '12:00:00', 30, $tehran, SlotState::AVAILABLE, true ),
		];
		foreach ( $exp_hold_slots as $idx => $s_bin ) {
			$ctx_bin                    = Crypto::hash_token( 'exp-ctx-' . $idx );
			$conn->contexts[ $ctx_bin ] = [
				'context_hash'    => $ctx_bin,
				'current_slot_id' => $s_bin,
				'created_at'      => '2030-01-15 11:00:00.000000',
				'updated_at'      => '2030-01-15 11:00:00.000000',
			];
			$conn->holds[ $s_bin ]      = [
				'slot_id'         => $s_bin,
				'context_hash'    => $ctx_bin,
				'hold_token_hash' => Crypto::hash_token( 'exp-tok-' . $idx ),
				'issued_at'       => '2030-01-15 11:00:00.000000',
				'expires_at'      => '2030-01-15 11:10:00.000000',
			];
		}

		$active_ctx                      = Crypto::hash_token( 'active-ctx' );
		$conn->contexts[ $active_ctx ]   = [
			'context_hash'    => $active_ctx,
			'current_slot_id' => $future_slots[0],
			'created_at'      => '2030-01-15 11:55:00.000000',
			'updated_at'      => '2030-01-15 11:55:00.000000',
		];
		$conn->holds[ $future_slots[0] ] = [
			'slot_id'         => $future_slots[0],
			'context_hash'    => $active_ctx,
			'hold_token_hash' => Crypto::hash_token( 'active-tok' ),
			'issued_at'       => '2030-01-15 11:55:00.000000',
			'expires_at'      => '2030-01-15 12:05:00.000000',
		];

		// 1 pre-existing orphan context (NOT EXISTS hold).
		$orphan_ctx                    = Crypto::hash_token( 'orphan-ctx' );
		$conn->contexts[ $orphan_ctx ] = [
			'context_hash'    => $orphan_ctx,
			'current_slot_id' => null,
			'created_at'      => '2030-01-15 09:00:00.000000',
			'updated_at'      => '2030-01-15 09:00:00.000000',
		];

		// 3 expired drafts + 1 unexpired draft.
		for ( $i = 0; $i < 3; $i++ ) {
			$d_id                  = Uuid::generate_v4_binary();
			$conn->drafts[ $d_id ] = [
				'draft_id'                 => $d_id,
				'doctor_id'                => $doctor_id,
				'owner_user_id'            => 1,
				'tab_nonce_hash'           => Crypto::hash_token( 'exp-tab-' . $i ),
				'base_revision'            => 7,
				'base_scheduling_revision' => 7,
				'draft_revision'           => 1,
				'selection_json'           => '[]',
				'created_at'               => '2030-01-01 00:00:00.000000',
				'updated_at'               => '2030-01-01 00:00:00.000000',
				'expires_at'               => '2030-01-08 00:00:00.000000',
			];
		}
		$valid_draft_id                  = Uuid::generate_v4_binary();
		$conn->drafts[ $valid_draft_id ] = [
			'draft_id'                 => $valid_draft_id,
			'doctor_id'                => $doctor_id,
			'owner_user_id'            => 1,
			'tab_nonce_hash'           => Crypto::hash_token( 'valid-tab' ),
			'base_revision'            => 7,
			'base_scheduling_revision' => 7,
			'draft_revision'           => 1,
			'selection_json'           => '[]',
			'created_at'               => '2030-01-15 11:00:00.000000',
			'updated_at'               => '2030-01-15 11:00:00.000000',
			'expires_at'               => '2030-01-22 11:00:00.000000',
		];

		// 3 past tombstones + 1 future tombstone.
		for ( $i = 0; $i < 3; $i++ ) {
			$t_id = Uuid::generate_v4_binary();
			$this->seed_tombstone( $conn, $t_id, $doctor_id, '2030-01-14 08:00:00.000000', '2030-01-14 08:30:00.000000', SlotState::BOOKED );
		}
		$future_tomb = Uuid::generate_v4_binary();
		$this->seed_tombstone( $conn, $future_tomb, $doctor_id, '2030-01-16 14:00:00.000000', '2030-01-16 14:30:00.000000', SlotState::NEEDS_REVIEW_LOCKED );

		$cleanup_svc = $this->create_cleanup_service( $conn, 'Asia/Tehran' );

		// Pass 1 with batch_limit = 2: bounded!
		$pass1 = $cleanup_svc->run_cleanup_batch( 2 );
		$this->assertSame( 2, $pass1->expired_holds_deleted() );
		$this->assertSame( 2, $pass1->orphan_contexts_deleted() ); // 1 pre-existing + 2 from newly deleted holds, bounded to 2.
		$this->assertSame( 2, $pass1->expired_drafts_deleted() );
		$this->assertSame( 2, $pass1->past_slots_deleted() );
		$this->assertSame( 2, $pass1->past_tombstones_deleted() );
		$this->assertTrue( $pass1->has_more() );

		// Pass 2 drains remaining backlog.
		$pass2 = $cleanup_svc->run_cleanup_batch( 2 );
		$this->assertSame( 1, $pass2->expired_holds_deleted() );
		$this->assertSame( 2, $pass2->orphan_contexts_deleted() ); // remaining 1 from pass1's deleted hold + 1 from pass2's deleted hold.
		$this->assertSame( 1, $pass2->expired_drafts_deleted() );
		$this->assertSame( 1, $pass2->past_slots_deleted() );
		$this->assertSame( 1, $pass2->past_tombstones_deleted() );
		$this->assertSame( 2, $pass2->batch_limit() );

		// Pass 3 (double-run idempotence): zero mutations.
		$pass3 = $cleanup_svc->run_cleanup_batch( 2 );
		$this->assertSame( 0, $pass3->total_deleted() );
		$this->assertFalse( $pass3->has_more() );
		$pass3_arr = $pass3->to_array();
		$this->assertSame( '2030-01-15T12:00:00.000000Z', $pass3_arr['executed_at_utc'] );
		$this->assertTrue( $pass3_arr['timezone_gate_healthy'] );
		$this->assertSame( 'ok', $pass3_arr['timezone_gate_code'] );

		// Timezone mismatch emits redacted diagnostic without blocking UTC cleanup/recovery (TZ-20 / TZ-26).
		$mismatch_store   = new InMemoryIncidentStore();
		$mismatch_logger  = new IncidentLogger(
			$mismatch_store,
			new DataRetentionPolicy( self::TEST_MASTER_KEY ),
			static function () use ( $conn ): DateTimeImmutable {
				return InstantCodec::parse_db_utc( $conn->utc_now );
			}
		);
		$mismatch_cleanup = $this->create_cleanup_service( $conn, 'Europe/Berlin', $mismatch_logger );
		$mismatch_res     = $mismatch_cleanup->run_cleanup_batch( 100 );
		$this->assertFalse( $mismatch_res->timezone_gate_healthy() );
		$this->assertSame( 'timezone_configuration_required', $mismatch_res->timezone_gate_code() );
		$diag_logs = $mismatch_logger->recent_incidents( 10 );
		$this->assertCount( 1, $diag_logs );
		$this->assertSame( 'timezone_gate_diagnostic', $diag_logs[0]->incident_type() );
		$this->assertNull( $diag_logs[0]->encrypted_mobile() );

		// Verify all unexpired/future rows and calendar revisions remain intact.
		foreach ( $past_slots as $ps ) {
			$this->assertArrayNotHasKey( $ps, $conn->slots );
		}
		foreach ( $future_slots as $fs ) {
			$this->assertArrayHasKey( $fs, $conn->slots );
		}
		$this->assertCount( 1, $conn->holds );
		$this->assertArrayHasKey( $future_slots[0], $conn->holds );
		$this->assertCount( 1, $conn->contexts );
		$this->assertArrayHasKey( $active_ctx, $conn->contexts );
		$this->assertCount( 1, $conn->drafts );
		$this->assertArrayHasKey( $valid_draft_id, $conn->drafts );
		$this->assertCount( 1, $conn->tombstones );
		$this->assertArrayHasKey( $future_tomb, $conn->tombstones );
		$this->assertArrayHasKey( $doctor_id, $conn->revisions );
	}

	/**
	 * Verifies reactivation invokes recovery and cleanup strictly BEFORE availability/hooks become active, and blocks on failure.
	 */
	public function test_reactivation_invokes_recovery_before_availability_publication(): void {
		$conn = $this->create_cleanup_db_fake( '2030-01-15 06:05:00.000000' );
		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 7 );
		$doctor_id = $this->seed_doctor( $conn, true, 7, 7 );
		$tehran    = new DateTimeZone( 'Asia/Tehran' );

		$expired_commit_slot = $this->seed_slot(
			$conn,
			$doctor_id,
			'2030-01-16',
			'09:00:00',
			30,
			$tehran,
			SlotState::BOOKING_IN_PROGRESS,
			true,
			Crypto::hash_token( 'died-worker' ),
			'2030-01-15 06:00:00.000000',
			'2030-01-15 06:02:00.000000'
		);

		$cleanup_svc = $this->create_cleanup_service( $conn, 'Asia/Tehran' );

		$noop_check = new class() implements InstallCheckInterface {
			/**
			 * Name.
			 *
			 * @return string
			 */
			public function name(): string {
				return 'noop';
			}

			/**
			 * Check.
			 *
			 * @return void
			 */
			public function check(): void {
			}
		};

		$hooks = new HookRegistry();
		$hooks->add_action( 'init', static function (): void {} );
		$observed_active_state = null;
		$observed_hooks_state  = null;
		$lifecycle             = null;

		$lifecycle = new LifecycleManager(
			$noop_check,
			$hooks,
			static function () use ( &$lifecycle, &$hooks, &$observed_active_state, &$observed_hooks_state, $cleanup_svc ): void {
				$observed_active_state = $lifecycle->is_active();
				$observed_hooks_state  = $hooks->is_registered();
				$cleanup_svc->run_reactivation_recovery( 100 );
			}
		);

		$lifecycle->deactivate();
		$this->assertFalse( $lifecycle->is_active() );
		$this->assertFalse( $hooks->is_registered() );

		$lifecycle->activate();

		// Recovery ran strictly BEFORE is_active became true and BEFORE hooks registered.
		$this->assertFalse( $observed_active_state );
		$this->assertFalse( $observed_hooks_state );
		$this->assertTrue( $lifecycle->is_active() );
		$this->assertTrue( $hooks->is_registered() );
		$this->assertSame( SlotState::NEEDS_REVIEW_LOCKED, $conn->slots[ $expired_commit_slot ]['state'] );

		// If reactivation recovery fails, plugin remains inactive and hooks stay unregistered.
		$failing_plugin = new Plugin(
			dirname( __DIR__, 3 ) . '/mahan-clinic-booking.php',
			'https://example.test/wp-content/plugins/mahan-clinic-booking',
			$noop_check,
			static function (): void {
				throw new InstallationException( 'Simulated reactivation recovery outage.' );
			}
		);
		$failing_plugin->handle_deactivation();

		try {
			$failing_plugin->handle_activation();
			$this->fail( 'Expected InstallationException when reactivation recovery fails.' );
		} catch ( InstallationException $exception ) {
			$this->assertFalse( $failing_plugin->lifecycle()->is_active() );
			$this->assertFalse( $failing_plugin->hooks()->is_registered() );
		}

		// BookingDomainServices exposes cleanup_and_recovery().
		$services = new BookingDomainServices(
			$conn,
			$this->create_admin_capability_guard( 1 )
		);
		$this->assertInstanceOf( BookingCleanupAndRecoveryService::class, $services->cleanup_and_recovery() );
	}

	/**
	 * Verifies invalid batch_limit / max_passes throw SlotStateException.
	 */
	public function test_invalid_batch_bounds_are_rejected(): void {
		$conn        = $this->create_cleanup_db_fake( '2030-01-15 06:00:00.000000' );
		$cleanup_svc = $this->create_cleanup_service( $conn, 'Asia/Tehran' );

		$this->expectException( SlotStateException::class );
		$cleanup_svc->recover_expired_commit_leases( 0 );
	}

	/**
	 * Builds a BookingCleanupAndRecoveryService against the fake DB connection.
	 *
	 * @param object              $conn                  Fake DB connection.
	 * @param string              $wp_tz                 WordPress timezone string.
	 * @param IncidentLogger|null $logger                Optional incident logger.
	 * @param callable|null       $before_slot_lock_hook Optional concurrency barrier hook.
	 * @return BookingCleanupAndRecoveryService
	 */
	private function create_cleanup_service(
		object $conn,
		string $wp_tz,
		?IncidentLogger $logger = null,
		?callable $before_slot_lock_hook = null
	): BookingCleanupAndRecoveryService {
		return new BookingCleanupAndRecoveryService(
			$conn,
			new TransactionRunner( $conn ),
			new DoctorSlotRepository( $conn ),
			new SlotHoldRepository( $conn ),
			new HoldContextRepository( $conn ),
			new CalendarDraftRepository( $conn ),
			new BookedTombstoneRepository( $conn ),
			new SchedulingSettingsRepository( $conn ),
			$this->create_timezone_authority( $wp_tz ),
			$logger,
			null,
			null,
			$before_slot_lock_hook
		);
	}

	/**
	 * Builds SlotHoldService against the fake DB connection.
	 *
	 * @param object $conn  Fake DB connection.
	 * @param string $wp_tz WordPress timezone string.
	 * @return SlotHoldService
	 */
	private function create_hold_service( object $conn, string $wp_tz ): SlotHoldService {
		return new SlotHoldService(
			$conn,
			new TransactionRunner( $conn ),
			new HoldContextRepository( $conn ),
			new DoctorSlotRepository( $conn ),
			new SlotHoldRepository( $conn ),
			new DoctorRepository( $conn ),
			new ServiceDoctorAssignmentRepository( $conn ),
			new SchedulingSettingsRepository( $conn ),
			$this->create_readiness_evaluator( $conn ),
			$this->create_timezone_authority( $wp_tz ),
			new SchedulingMaintenanceStore(
				static function (): bool {
					return false;
				},
				static function (): void {}
			)
		);
	}

	/**
	 * Builds BookingCommitService against the fake DB connection.
	 *
	 * @param object $conn  Fake DB connection.
	 * @param string $wp_tz WordPress timezone string.
	 * @return BookingCommitService
	 */
	private function create_commit_service( object $conn, string $wp_tz ): BookingCommitService {
		return new BookingCommitService(
			$conn,
			new TransactionRunner( $conn ),
			new HoldContextRepository( $conn ),
			new DoctorSlotRepository( $conn ),
			new SlotHoldRepository( $conn ),
			new DoctorRepository( $conn ),
			new ServiceDoctorAssignmentRepository( $conn ),
			new SchedulingSettingsRepository( $conn ),
			$this->create_readiness_evaluator( $conn ),
			$this->create_timezone_authority( $wp_tz ),
			new SchedulingMaintenanceStore(
				static function (): bool {
					return false;
				},
				static function (): void {}
			)
		);
	}

	/**
	 * Builds PublicAvailabilityService against the fake DB connection.
	 *
	 * @param object $conn  Fake DB connection.
	 * @param string $wp_tz WordPress timezone string.
	 * @return PublicAvailabilityService
	 */
	private function create_public_availability_service( object $conn, string $wp_tz ): PublicAvailabilityService {
		return new PublicAvailabilityService(
			$conn,
			new DoctorRepository( $conn ),
			new ServiceDoctorAssignmentRepository( $conn ),
			new SchedulingSettingsRepository( $conn ),
			new DoctorSlotRepository( $conn ),
			new SlotHoldRepository( $conn ),
			$this->create_readiness_evaluator( $conn ),
			$this->create_timezone_authority( $wp_tz ),
			new SchedulingMaintenanceStore(
				static function (): bool {
					return false;
				},
				static function (): void {}
			)
		);
	}

	/**
	 * Builds DoctorCalendarService against the fake DB connection.
	 *
	 * @param object $conn  Fake DB connection.
	 * @param string $wp_tz WordPress timezone string.
	 * @return DoctorCalendarService
	 */
	private function create_doctor_calendar_service( object $conn, string $wp_tz ): DoctorCalendarService {
		$slot_repo = new DoctorSlotRepository( $conn );
		$hold_repo = new SlotHoldRepository( $conn );
		$tx_runner = new TransactionRunner( $conn );

		return new DoctorCalendarService(
			$conn,
			new DoctorRepository( $conn ),
			new SchedulingSettingsRepository( $conn ),
			$slot_repo,
			$hold_repo,
			new AdministrativeSlotInvalidator( $slot_repo, $hold_repo, $tx_runner ),
			$tx_runner,
			$this->create_admin_capability_guard( 42 ),
			$this->create_timezone_authority( $wp_tz ),
			static function (): int {
				return 42;
			},
			static function () use ( $conn ): DateTimeImmutable {
				return InstantCodec::parse_db_utc( $conn->utc_now );
			},
			new CalendarDraftRepository( $conn )
		);
	}

	/**
	 * Creates IntegrationReadinessEvaluator wired to fake Didar settings & field map.
	 *
	 * @param object $conn Fake DB connection.
	 * @return IntegrationReadinessEvaluator
	 */
	private function create_readiness_evaluator( object $conn ): IntegrationReadinessEvaluator {
		$guard = $this->create_admin_capability_guard( 1 );

		return new IntegrationReadinessEvaluator(
			new DidarSettingsService(
				new DidarSettingsRepository( $conn ),
				new DidarSecretCipher( self::TEST_MASTER_KEY ),
				new TransactionRunner( $conn ),
				$guard
			),
			new DidarFieldMapRepository( $conn ),
			$guard
		);
	}

	/**
	 * Creates TimezoneAuthority returning configured WordPress timezone.
	 *
	 * @param string $wp_tz WordPress timezone string.
	 * @return TimezoneAuthority
	 */
	private function create_timezone_authority( string $wp_tz ): TimezoneAuthority {
		return new TimezoneAuthority(
			new NonSecretConfig(
				static function ( string $option, $default_val = null ) {
					unset( $option );

					return $default_val;
				},
				static function () use ( $wp_tz ): string {
					return $wp_tz;
				}
			)
		);
	}

	/**
	 * Creates an authorized admin CapabilityGuard.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return CapabilityGuard
	 */
	private function create_admin_capability_guard( int $user_id ): CapabilityGuard {
		unset( $user_id );

		return new CapabilityGuard(
			static function ( string $cap ): bool {
				return CapabilityGuard::ADMIN_CAPABILITY === $cap;
			},
			static function (): bool {
				return true;
			}
		);
	}

	/**
	 * Creates deterministic FormContext from a cookie identifier.
	 *
	 * @param string $cookie_id Cookie identifier.
	 * @return FormContext
	 */
	private function make_context( string $cookie_id ): FormContext {
		return new FormContext( Crypto::derive_context_hash( $cookie_id, self::TEST_HMAC_SECRET ), false );
	}

	/**
	 * Seeds enabled Didar config & required fixed field mappings.
	 *
	 * @param object $conn Fake DB connection.
	 * @return void
	 */
	private function seed_ready_didar_config( object $conn ): void {
		$cipher               = new DidarSecretCipher( self::TEST_MASTER_KEY );
		$conn->didar_settings = [
			'settings_id'        => 1,
			'is_enabled'         => 1,
			'base_url'           => 'https://app.didar.me',
			'api_key_ciphertext' => $cipher->encrypt( 'didar-test-key', DidarSecretCipher::CURRENT_KEY_VERSION ),
			'key_version'        => DidarSecretCipher::CURRENT_KEY_VERSION,
			'owner_id'           => 'owner-1',
			'pipeline_id'        => 'pipe-1',
			'stage_id'           => 'stage-1',
			'created_at'         => '2030-01-01 00:00:00.000000',
			'updated_at'         => '2030-01-01 00:00:00.000000',
		];
		$registry             = new ApprovedFixedFieldRegistry();
		foreach ( $registry->fixed_definitions() as $def ) {
			$conn->didar_field_map[ $def->local_key() ] = [
				'local_key'     => $def->local_key(),
				'didar_key'     => $def->didar_key(),
				'expected_type' => $def->expected_type(),
				'is_required'   => 1,
				'verified_at'   => '2030-01-01 00:00:00.000000',
				'created_at'    => '2030-01-01 00:00:00.000000',
				'updated_at'    => '2030-01-01 00:00:00.000000',
			];
		}
	}

	/**
	 * Seeds a doctor and its calendar revision row.
	 *
	 * @param object $conn      Fake DB connection.
	 * @param bool   $is_active Active flag.
	 * @param int    $rev       Calendar revision.
	 * @param int    $sched_rev Scheduling revision.
	 * @return string 16-byte binary doctor UUID.
	 */
	private function seed_doctor( object $conn, bool $is_active, int $rev, int $sched_rev ): string {
		$doctor_id                     = Uuid::generate_v4_binary();
		$conn->doctors[ $doctor_id ]   = [
			'doctor_id'  => $doctor_id,
			'name_fa'    => 'دکتر تست',
			'name_ar'    => 'طبيب اختبار',
			'name_en'    => 'Dr. Cleanup',
			'is_active'  => $is_active ? 1 : 0,
			'created_at' => '2030-01-01 00:00:00.000000',
			'updated_at' => '2030-01-01 00:00:00.000000',
		];
		$conn->revisions[ $doctor_id ] = [
			'doctor_id'           => $doctor_id,
			'revision'            => $rev,
			'scheduling_revision' => $sched_rev,
			'updated_by_user_id'  => 1,
			'updated_at'          => '2030-01-01 00:00:00.000000',
		];

		return $doctor_id;
	}

	/**
	 * Seeds an active service.
	 *
	 * @param object $conn      Fake DB connection.
	 * @param bool   $is_active Active flag.
	 * @return string 16-byte binary service UUID.
	 */
	private function seed_service( object $conn, bool $is_active ): string {
		$service_id                    = Uuid::generate_v4_binary();
		$conn->services[ $service_id ] = [
			'service_id'  => $service_id,
			'name_fa'     => 'ویزیت',
			'name_ar'     => 'استشارة',
			'name_en'     => 'Visit',
			'is_active'   => $is_active ? 1 : 0,
			'gender_rule' => 'any',
			'min_age'     => null,
			'max_age'     => null,
			'fields_json' => '[]',
			'created_at'  => '2030-01-01 00:00:00.000000',
			'updated_at'  => '2030-01-01 00:00:00.000000',
		];

		return $service_id;
	}

	/**
	 * Seeds a slot projected from site-local date and time.
	 *
	 * @param object       $conn          Fake DB connection.
	 * @param string       $doctor_id     16-byte binary doctor UUID.
	 * @param string       $local_date    YYYY-MM-DD local date.
	 * @param string       $local_time    HH:mm:ss local start time.
	 * @param int          $duration_min  Duration in minutes.
	 * @param DateTimeZone $tz            Clinic timezone.
	 * @param string       $state         Slot state.
	 * @param bool         $enabled       Enabled flag.
	 * @param string|null  $commit_hash   Optional commit token hash.
	 * @param string|null  $commit_start  Optional commit start UTC string.
	 * @param string|null  $commit_expiry Optional commit expiry UTC string.
	 * @return string 16-byte binary slot UUID.
	 */
	private function seed_slot(
		object $conn,
		string $doctor_id,
		string $local_date,
		string $local_time,
		int $duration_min,
		DateTimeZone $tz,
		string $state,
		bool $enabled,
		?string $commit_hash = null,
		?string $commit_start = null,
		?string $commit_expiry = null
	): string {
		$slot_id   = Uuid::generate_v4_binary();
		$start_utc = LocalDateTimeProjector::resolve_local_to_utc( $local_date, $local_time, $tz )->utc_instant();
		$end_utc   = $start_utc->modify( '+' . $duration_min . ' minutes' );

		$conn->slots[ $slot_id ] = [
			'slot_id'           => $slot_id,
			'doctor_id'         => $doctor_id,
			'local_date'        => $local_date,
			'local_start_time'  => $local_time,
			'starts_at_utc'     => InstantCodec::format_db_utc( $start_utc ),
			'ends_at_utc'       => InstantCodec::format_db_utc( $end_utc ),
			'state'             => $state,
			'enabled'           => $enabled ? 1 : 0,
			'commit_token_hash' => $commit_hash,
			'commit_started_at' => $commit_start,
			'commit_expires_at' => $commit_expiry,
			'created_at'        => '2030-01-01 00:00:00.000000',
			'updated_at'        => '2030-01-01 00:00:00.000000',
		];

		return $slot_id;
	}

	/**
	 * Seeds a booked/needs_review_locked tombstone.
	 *
	 * @param object $conn           Fake DB connection.
	 * @param string $tombstone_id   16-byte binary tombstone UUID.
	 * @param string $doctor_id      16-byte binary doctor UUID.
	 * @param string $starts_at_utc  UTC start string.
	 * @param string $ends_at_utc    UTC end string.
	 * @param string $terminal_state Terminal state.
	 * @return void
	 */
	private function seed_tombstone(
		object $conn,
		string $tombstone_id,
		string $doctor_id,
		string $starts_at_utc,
		string $ends_at_utc,
		string $terminal_state
	): void {
		$conn->tombstones[ $tombstone_id ] = [
			'tombstone_id'    => $tombstone_id,
			'slot_id'         => Uuid::generate_v4_binary(),
			'doctor_id'       => $doctor_id,
			'service_id'      => null,
			'doctor_name_fa'  => 'دکتر',
			'doctor_name_ar'  => 'طبيب',
			'doctor_name_en'  => 'Dr',
			'service_name_fa' => null,
			'service_name_ar' => null,
			'service_name_en' => null,
			'starts_at_utc'   => $starts_at_utc,
			'ends_at_utc'     => $ends_at_utc,
			'terminal_state'  => $terminal_state,
			'created_at'      => '2030-01-01 00:00:00.000000',
		];
	}

	/**
	 * Creates an in-memory queryable DB fake supporting transactions, locks, holds, contexts, drafts, slots, and tombstones.
	 *
	 * @param string $initial_utc_now Initial simulated DB UTC_TIMESTAMP(6).
	 * @return QueryableDatabaseConnectionInterface
	 */
	private function create_cleanup_db_fake( string $initial_utc_now ): QueryableDatabaseConnectionInterface {
		return new class( $initial_utc_now ) implements QueryableDatabaseConnectionInterface {
			/**
			 * Simulated DB UTC clock.
			 *
			 * @var string
			 */
			public string $utc_now;

			/**
			 * Session timezone.
			 *
			 * @var string
			 */
			public string $session_tz = '+00:00';

			/**
			 * Didar settings.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $didar_settings = null;

			/**
			 * Didar field map.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $didar_field_map = [];

			/**
			 * Scheduling settings.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $scheduling_settings = null;

			/**
			 * Doctors.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $doctors = [];

			/**
			 * Calendar revisions.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $revisions = [];

			/**
			 * Services.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $services = [];

			/**
			 * Service-doctor assignments.
			 *
			 * @var array<int, array<string, string>>
			 */
			public array $assignments = [];

			/**
			 * Doctor slots keyed by binary slot_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $slots = [];

			/**
			 * Hold contexts keyed by binary context_hash.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $contexts = [];

			/**
			 * Slot holds keyed by binary slot_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $holds = [];

			/**
			 * Calendar drafts keyed by binary draft_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $drafts = [];

			/**
			 * Booked tombstones keyed by binary tombstone_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $tombstones = [];

			/**
			 * Ordered lock acquisitions.
			 *
			 * @var array<int, string>
			 */
			public array $lock_log = [];

			/**
			 * Remaining simulated finalization DB outages.
			 *
			 * @var int
			 */
			public int $inject_finalize_failures = 0;

			/**
			 * Transaction rollback snapshot stack.
			 *
			 * @var array<int, array<string, array<string, array<string, mixed>>>>
			 */
			private array $snapshot_stack = [];

			/**
			 * Constructor.
			 *
			 * @param string $utc_now Simulated DB UTC clock.
			 */
			public function __construct( string $utc_now ) {
				$this->utc_now = $utc_now;
			}

			/**
			 * Seeds scheduling settings.
			 *
			 * @param int    $duration_minutes Slot length.
			 * @param string $day_start        Start time.
			 * @param string $day_end          End time.
			 * @param string $site_timezone    IANA timezone.
			 * @param int    $revision         Scheduling revision.
			 * @return void
			 */
			public function seed_scheduling_settings(
				int $duration_minutes,
				string $day_start,
				string $day_end,
				string $site_timezone,
				int $revision
			): void {
				$this->scheduling_settings = [
					'settings_id'      => 1,
					'duration_minutes' => $duration_minutes,
					'day_start'        => $day_start,
					'day_end'          => $day_end,
					'site_timezone'    => $site_timezone,
					'revision'         => $revision,
					'created_at'       => '2030-01-01 00:00:00.000000',
					'updated_at'       => '2030-01-01 00:00:00.000000',
				];
			}

			/**
			 * Seeds assignment.
			 *
			 * @param string $service_id 16-byte binary service UUID.
			 * @param string $doctor_id  16-byte binary doctor UUID.
			 * @return void
			 */
			public function seed_assignment( string $service_id, string $doctor_id ): void {
				$this->assignments[] = [
					'service_id' => $service_id,
					'doctor_id'  => $doctor_id,
				];
			}

			/**
			 * Executes raw TX control queries.
			 *
			 * @param string $sql SQL query.
			 * @return int|bool
			 */
			public function query( string $sql ) {
				if ( false !== strpos( $sql, 'SET time_zone =' ) ) {
					$this->session_tz = '+00:00';

					return 0;
				}

				if ( 'START TRANSACTION' === $sql ) {
					$this->snapshot_stack[] = [
						'contexts'   => $this->contexts,
						'holds'      => $this->holds,
						'slots'      => $this->slots,
						'drafts'     => $this->drafts,
						'tombstones' => $this->tombstones,
						'revisions'  => $this->revisions,
					];

					return true;
				}

				if ( 'COMMIT' === $sql ) {
					array_pop( $this->snapshot_stack );
					if ( ! empty( $this->snapshot_stack ) ) {
						$this->snapshot_stack[0] = [
							'contexts'   => $this->contexts,
							'holds'      => $this->holds,
							'slots'      => $this->slots,
							'drafts'     => $this->drafts,
							'tombstones' => $this->tombstones,
							'revisions'  => $this->revisions,
						];
					}

					return true;
				}

				if ( 'ROLLBACK' === $sql ) {
					$snap = array_pop( $this->snapshot_stack );
					if ( null !== $snap ) {
						$this->contexts   = $snap['contexts'];
						$this->holds      = $snap['holds'];
						$this->slots      = $snap['slots'];
						$this->drafts     = $snap['drafts'];
						$this->tombstones = $snap['tombstones'];
						$this->revisions  = $snap['revisions'];
					}

					return true;
				}

				return true;
			}

			/**
			 * Suppresses errors.
			 *
			 * @param bool $suppress Flag.
			 * @return bool
			 */
			public function suppress_errors( bool $suppress ): bool {
				unset( $suppress );

				return false;
			}

			/**
			 * Returns scalar database variables.
			 *
			 * @param string $sql SQL query.
			 * @return string|null
			 */
			public function get_var( string $sql ): ?string {
				if ( 'SELECT @@session.time_zone' === $sql ) {
					return $this->session_tz;
				}

				if ( 'SELECT UTC_TIMESTAMP(6)' === $sql ) {
					return $this->utc_now;
				}

				return null;
			}

			/**
			 * Executes parameterized DML statements.
			 *
			 * @param string       $sql    SQL query.
			 * @param array<mixed> $params Bound params.
			 * @return int
			 * @throws DatabaseQueryException When simulated outage or duplicate key occurs.
			 */
			public function execute( string $sql, array $params = [] ): int {
				if ( false !== strpos( $sql, 'SET time_zone =' ) ) {
					$this->session_tz = '+00:00';

					return 0;
				}

				// HoldContext upsert.
				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_hold_contexts`' ) ) {
					$ctx_hash = (string) $params[0];
					if ( ! isset( $this->contexts[ $ctx_hash ] ) ) {
						$this->contexts[ $ctx_hash ] = [
							'context_hash'    => $ctx_hash,
							'current_slot_id' => null,
							'created_at'      => $this->utc_now,
							'updated_at'      => $this->utc_now,
						];

						return 1;
					}

					return 0;
				}

				// HoldContext pointer update.
				if ( false !== strpos( $sql, 'UPDATE `wp_mc_hold_contexts` SET `current_slot_id` = ?' ) ) {
					$new_slot_id = $params[0];
					$updated_at  = (string) $params[1];
					$ctx_hash    = (string) $params[2];

					if ( ! isset( $this->contexts[ $ctx_hash ] ) ) {
						return 0;
					}

					$this->contexts[ $ctx_hash ]['current_slot_id'] = $new_slot_id;
					$this->contexts[ $ctx_hash ]['updated_at']      = $updated_at;

					return 1;
				}

				// Delete orphan contexts with NOT EXISTS guard.
				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_hold_contexts` WHERE `context_hash` IN' ) ) {
					$held = [];
					foreach ( $this->holds as $hold ) {
						$held[ $hold['context_hash'] ] = true;
					}

					$deleted = 0;
					foreach ( $params as $ctx_hash ) {
						$key = (string) $ctx_hash;
						if ( isset( $this->contexts[ $key ] ) && ! isset( $held[ $key ] ) ) {
							unset( $this->contexts[ $key ] );
							++$deleted;
						}
					}

					return $deleted;
				}

				// SlotHold insert.
				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_slot_holds`' ) ) {
					$slot_id   = (string) $params[0];
					$ctx_hash  = (string) $params[1];
					$tok_hash  = (string) $params[2];
					$issued    = (string) $params[3];
					$base_time = (string) $params[4];
					$minutes   = (int) $params[5];

					if ( isset( $this->holds[ $slot_id ] ) ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fake DB duplicate key.
						throw new DatabaseQueryException( 'Duplicate entry', DeadlockClassifier::MYSQL_ERR_DUP_ENTRY, '23000' );
					}

					$expires_dt              = InstantCodec::parse_db_utc( $base_time )->modify( '+' . $minutes . ' minutes' );
					$this->holds[ $slot_id ] = [
						'slot_id'         => $slot_id,
						'context_hash'    => $ctx_hash,
						'hold_token_hash' => $tok_hash,
						'issued_at'       => $issued,
						'expires_at'      => InstantCodec::format_db_utc( $expires_dt ),
					];

					return 1;
				}

				// Delete expired hold under slot lock.
				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_slot_holds` WHERE `slot_id` = ? AND `context_hash` = ? AND `expires_at` <= ?' ) ) {
					$slot_id  = (string) $params[0];
					$ctx_hash = (string) $params[1];
					$now_str  = (string) $params[2];

					if (
						isset( $this->holds[ $slot_id ] )
						&& $this->holds[ $slot_id ]['context_hash'] === $ctx_hash
						&& $this->holds[ $slot_id ]['expires_at'] <= $now_str
					) {
						unset( $this->holds[ $slot_id ] );

						return 1;
					}

					return 0;
				}

				// Exact hold delete (start_commit_lease / release).
				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_slot_holds`' ) && false !== strpos( $sql, 'AND `hold_token_hash` = ?' ) ) {
					$slot_id  = (string) $params[0];
					$ctx_hash = (string) $params[1];
					$tok_hash = (string) $params[2];

					if (
						isset( $this->holds[ $slot_id ] )
						&& $this->holds[ $slot_id ]['context_hash'] === $ctx_hash
						&& $this->holds[ $slot_id ]['hold_token_hash'] === $tok_hash
					) {
						unset( $this->holds[ $slot_id ] );

						return 1;
					}

					return 0;
				}

				// Start 120s commit lease.
				if ( false !== strpos( $sql, 'UPDATE `wp_mc_doctor_slots` SET `state` = ?, `commit_token_hash` = ?' ) ) {
					$new_state     = (string) $params[0];
					$token_hash    = (string) $params[1];
					$lease_seconds = (int) $params[2];
					$slot_id       = (string) $params[3];
					$required      = (string) $params[4];

					if (
						! isset( $this->slots[ $slot_id ] )
						|| $this->slots[ $slot_id ]['state'] !== $required
						|| 1 !== (int) $this->slots[ $slot_id ]['enabled']
					) {
						return 0;
					}

					$expires_dt                                   = InstantCodec::parse_db_utc( $this->utc_now )->modify( '+' . $lease_seconds . ' seconds' );
					$this->slots[ $slot_id ]['state']             = $new_state;
					$this->slots[ $slot_id ]['commit_token_hash'] = $token_hash;
					$this->slots[ $slot_id ]['commit_started_at'] = $this->utc_now;
					$this->slots[ $slot_id ]['commit_expires_at'] = InstantCodec::format_db_utc( $expires_dt );
					$this->slots[ $slot_id ]['updated_at']        = $this->utc_now;

					return 1;
				}

				// Recover expired commit lease -> needs_review_locked.
				if ( false !== strpos( $sql, 'AND `commit_expires_at` <= UTC_TIMESTAMP(6)' ) ) {
					$new_state = (string) $params[0];
					$slot_id   = (string) $params[1];
					$req_state = (string) $params[2];

					if (
						! isset( $this->slots[ $slot_id ] )
						|| $this->slots[ $slot_id ]['state'] !== $req_state
						|| null === $this->slots[ $slot_id ]['commit_expires_at']
						|| $this->slots[ $slot_id ]['commit_expires_at'] > $this->utc_now
					) {
						return 0;
					}

					$this->slots[ $slot_id ]['state']             = $new_state;
					$this->slots[ $slot_id ]['commit_token_hash'] = null;
					$this->slots[ $slot_id ]['commit_started_at'] = null;
					$this->slots[ $slot_id ]['commit_expires_at'] = null;
					$this->slots[ $slot_id ]['updated_at']        = $this->utc_now;

					return 1;
				}

				// Finalize commit -> booked.
				if (
					false !== strpos( $sql, 'UPDATE `wp_mc_doctor_slots` SET `state` = ?, `commit_token_hash` = NULL' )
					&& false === strpos( $sql, '`enabled` = 1' )
				) {
					if ( $this->inject_finalize_failures > 0 ) {
						--$this->inject_finalize_failures;
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test DB outage simulation.
						throw new DatabaseQueryException( 'Simulated DB outage', 2006, 'HY000' );
					}

					$new_state  = (string) $params[0];
					$slot_id    = (string) $params[1];
					$req_state  = (string) $params[2];
					$token_hash = (string) $params[3];

					if (
						! isset( $this->slots[ $slot_id ] )
						|| $this->slots[ $slot_id ]['state'] !== $req_state
						|| $this->slots[ $slot_id ]['commit_token_hash'] !== $token_hash
					) {
						return 0;
					}

					$this->slots[ $slot_id ]['state']             = $new_state;
					$this->slots[ $slot_id ]['commit_token_hash'] = null;
					$this->slots[ $slot_id ]['commit_started_at'] = null;
					$this->slots[ $slot_id ]['commit_expires_at'] = null;
					$this->slots[ $slot_id ]['updated_at']        = $this->utc_now;

					return 1;
				}

				// Release commit -> available.
				if ( false !== strpos( $sql, 'UPDATE `wp_mc_doctor_slots` SET `state` = ?, `enabled` = 1, `commit_token_hash` = NULL' ) ) {
					$new_state  = (string) $params[0];
					$slot_id    = (string) $params[1];
					$req_state  = (string) $params[2];
					$token_hash = (string) $params[3];

					if (
						! isset( $this->slots[ $slot_id ] )
						|| $this->slots[ $slot_id ]['state'] !== $req_state
						|| $this->slots[ $slot_id ]['commit_token_hash'] !== $token_hash
					) {
						return 0;
					}

					$this->slots[ $slot_id ]['state']             = $new_state;
					$this->slots[ $slot_id ]['enabled']           = 1;
					$this->slots[ $slot_id ]['commit_token_hash'] = null;
					$this->slots[ $slot_id ]['commit_started_at'] = null;
					$this->slots[ $slot_id ]['commit_expires_at'] = null;
					$this->slots[ $slot_id ]['updated_at']        = $this->utc_now;

					return 1;
				}

				// Incident finalization (`finalize_needs_review`).
				if ( false !== strpos( $sql, 'UPDATE `wp_mc_doctor_slots` SET `state` = ?, `enabled` = ?, `updated_at` = UTC_TIMESTAMP(6) WHERE `slot_id` = ? AND `state` = ?' ) ) {
					$new_state = (string) $params[0];
					$enabled   = (int) $params[1];
					$slot_id   = (string) $params[2];
					$req_state = (string) $params[3];

					if ( ! isset( $this->slots[ $slot_id ] ) || $this->slots[ $slot_id ]['state'] !== $req_state ) {
						return 0;
					}

					$this->slots[ $slot_id ]['state']      = $new_state;
					$this->slots[ $slot_id ]['enabled']    = $enabled;
					$this->slots[ $slot_id ]['updated_at'] = $this->utc_now;

					return 1;
				}

				// Delete past slot under lock.
				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_doctor_slots` WHERE `slot_id` = ? AND `ends_at_utc` <= UTC_TIMESTAMP(6) AND `state` <> ?' ) ) {
					$slot_id        = (string) $params[0];
					$excluded_state = (string) $params[1];

					if (
						isset( $this->slots[ $slot_id ] )
						&& $this->slots[ $slot_id ]['ends_at_utc'] <= $this->utc_now
						&& $this->slots[ $slot_id ]['state'] !== $excluded_state
					) {
						unset( $this->slots[ $slot_id ] );

						return 1;
					}

					return 0;
				}

				// Draft insert.
				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_calendar_drafts`' ) ) {
					$draft_id  = (string) $params[0];
					$doc_id    = (string) $params[1];
					$owner_id  = (int) $params[2];
					$tab_hash  = (string) $params[3];
					$base_rev  = (int) $params[4];
					$base_srev = (int) $params[5];
					$sel_json  = (string) $params[6];
					$days      = (int) $params[7];

					$exp                       = InstantCodec::parse_db_utc( $this->utc_now )->modify( '+' . $days . ' days' );
					$this->drafts[ $draft_id ] = [
						'draft_id'                 => $draft_id,
						'doctor_id'                => $doc_id,
						'owner_user_id'            => $owner_id,
						'tab_nonce_hash'           => $tab_hash,
						'base_revision'            => $base_rev,
						'base_scheduling_revision' => $base_srev,
						'draft_revision'           => 1,
						'selection_json'           => $sel_json,
						'created_at'               => $this->utc_now,
						'updated_at'               => $this->utc_now,
						'expires_at'               => InstantCodec::format_db_utc( $exp ),
					];

					return 1;
				}

				// Bounded expired draft delete.
				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_calendar_drafts` WHERE `expires_at` <= UTC_TIMESTAMP(6)' ) ) {
					$limit   = (int) $params[0];
					$matches = [];
					foreach ( $this->drafts as $id => $row ) {
						if ( $row['expires_at'] <= $this->utc_now ) {
							$matches[ $id ] = $row['expires_at'];
						}
					}
					asort( $matches, SORT_STRING );
					$deleted = 0;
					foreach ( array_keys( $matches ) as $id ) {
						if ( $deleted >= $limit ) {
							break;
						}
						unset( $this->drafts[ $id ] );
						++$deleted;
					}

					return $deleted;
				}

				// Bounded past tombstone delete.
				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_booked_tombstones` WHERE `ends_at_utc` <= UTC_TIMESTAMP(6)' ) ) {
					$limit   = (int) $params[0];
					$matches = [];
					foreach ( $this->tombstones as $id => $row ) {
						if ( $row['ends_at_utc'] <= $this->utc_now ) {
							$matches[ $id ] = $row['ends_at_utc'];
						}
					}
					asort( $matches, SORT_STRING );
					$deleted = 0;
					foreach ( array_keys( $matches ) as $id ) {
						if ( $deleted >= $limit ) {
							break;
						}
						unset( $this->tombstones[ $id ] );
						++$deleted;
					}

					return $deleted;
				}

				// Calendar revision increment.
				if ( false !== strpos( $sql, 'UPDATE `wp_mc_calendar_revisions` SET `revision` = `revision` + 1' ) ) {
					$doc_id = (string) $params[2];
					if ( isset( $this->revisions[ $doc_id ] ) ) {
						$this->revisions[ $doc_id ]['revision'] = (int) $this->revisions[ $doc_id ]['revision'] + 1;

						return 1;
					}

					return 0;
				}

				return 0;
			}

			/**
			 * Executes SELECT and FOR UPDATE queries.
			 *
			 * @param string       $sql    SQL query.
			 * @param array<mixed> $params Bound params.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_rows( string $sql, array $params = [] ): array {
				if ( false !== strpos( $sql, 'FROM `wp_mc_didar_settings`' ) ) {
					return null !== $this->didar_settings ? [ $this->didar_settings ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_didar_field_map`' ) ) {
					return array_values( $this->didar_field_map );
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_scheduling_settings`' ) ) {
					return null !== $this->scheduling_settings ? [ $this->scheduling_settings ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_hold_contexts` WHERE `context_hash` = ? FOR UPDATE' ) ) {
					$this->lock_log[] = 'hold_context';
					$ctx_hash         = (string) $params[0];

					return isset( $this->contexts[ $ctx_hash ] ) ? [ $this->contexts[ $ctx_hash ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_hold_contexts` c WHERE NOT EXISTS' ) ) {
					$limit = (int) $params[0];
					$held  = [];
					foreach ( $this->holds as $hold ) {
						$held[ $hold['context_hash'] ] = true;
					}
					$rows = [];
					foreach ( $this->contexts as $ctx ) {
						if ( ! isset( $held[ $ctx['context_hash'] ] ) ) {
							$rows[] = [
								'context_hash' => $ctx['context_hash'],
								'updated_at'   => $ctx['updated_at'],
							];
						}
					}
					usort(
						$rows,
						static function ( array $a, array $b ): int {
							$cmp = strcmp( $a['updated_at'], $b['updated_at'] );

							return 0 !== $cmp ? $cmp : strcmp( $a['context_hash'], $b['context_hash'] );
						}
					);

					return array_slice( $rows, 0, $limit );
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_hold_contexts` WHERE `context_hash` IN' ) && false !== strpos( $sql, 'FOR UPDATE' ) ) {
					$this->lock_log[] = 'hold_contexts';
					$rows             = [];
					foreach ( $params as $ctx_hash ) {
						if ( isset( $this->contexts[ (string) $ctx_hash ] ) ) {
							$rows[] = $this->contexts[ (string) $ctx_hash ];
						}
					}

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `slot_id` IN' ) && false !== strpos( $sql, 'FOR UPDATE' ) ) {
					$this->lock_log[] = 'doctor_slots';
					$rows             = [];
					foreach ( $params as $slot_id ) {
						if ( isset( $this->slots[ (string) $slot_id ] ) ) {
							$rows[] = $this->slots[ (string) $slot_id ];
						}
					}

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `state` = ? AND `commit_expires_at` <= UTC_TIMESTAMP(6)' ) ) {
					$this->lock_log[] = 'doctor_slots';
					$state            = (string) $params[0];
					$limit            = (int) $params[1];
					$rows             = [];
					foreach ( $this->slots as $slot ) {
						if (
							$slot['state'] === $state
							&& null !== $slot['commit_expires_at']
							&& $slot['commit_expires_at'] <= $this->utc_now
						) {
							$rows[] = $slot;
						}
					}
					usort(
						$rows,
						static function ( array $a, array $b ): int {
							return strcmp( $a['slot_id'], $b['slot_id'] );
						}
					);

					return array_slice( $rows, 0, $limit );
				}

				if ( false !== strpos( $sql, 'SELECT `slot_id` FROM `wp_mc_doctor_slots` WHERE `ends_at_utc` <= UTC_TIMESTAMP(6)' ) ) {
					$limit = (int) $params[0];
					$rows  = [];
					foreach ( $this->slots as $slot ) {
						if ( $slot['ends_at_utc'] <= $this->utc_now ) {
							$rows[] = $slot;
						}
					}
					usort(
						$rows,
						static function ( array $a, array $b ): int {
							$cmp = strcmp( $a['ends_at_utc'], $b['ends_at_utc'] );

							return 0 !== $cmp ? $cmp : strcmp( $a['slot_id'], $b['slot_id'] );
						}
					);

					return array_slice(
						array_map(
							static function ( array $s ): array {
								return [ 'slot_id' => $s['slot_id'] ];
							},
							$rows
						),
						0,
						$limit
					);
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `doctor_id` = ? AND `local_date` BETWEEN ? AND ?' ) ) {
					$doc_id = (string) $params[0];
					$start  = (string) $params[1];
					$end    = (string) $params[2];
					$rows   = [];
					foreach ( $this->slots as $slot ) {
						if ( $slot['doctor_id'] !== $doc_id ) {
							continue;
						}
						if ( $slot['local_date'] < $start || $slot['local_date'] > $end ) {
							continue;
						}
						if ( false !== strpos( $sql, 'AND `enabled` = 1' ) ) {
							if ( 1 !== (int) $slot['enabled'] || $slot['state'] !== (string) $params[3] || $slot['starts_at_utc'] <= (string) $params[4] ) {
								continue;
							}
						}
						$rows[] = $slot;
					}

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `slot_id` = ?' ) ) {
					$slot_id = (string) $params[0];

					return isset( $this->slots[ $slot_id ] ) ? [ $this->slots[ $slot_id ] ] : [];
				}

				if ( false !== strpos( $sql, 'SELECT `slot_id` FROM `wp_mc_slot_holds` WHERE `expires_at` <= UTC_TIMESTAMP(6)' ) ) {
					$limit = (int) $params[0];
					$rows  = [];
					foreach ( $this->holds as $hold ) {
						if ( $hold['expires_at'] <= $this->utc_now ) {
							$rows[] = $hold;
						}
					}
					usort(
						$rows,
						static function ( array $a, array $b ): int {
							$cmp = strcmp( $a['expires_at'], $b['expires_at'] );

							return 0 !== $cmp ? $cmp : strcmp( $a['slot_id'], $b['slot_id'] );
						}
					);

					return array_slice(
						array_map(
							static function ( array $h ): array {
								return [ 'slot_id' => $h['slot_id'] ];
							},
							$rows
						),
						0,
						$limit
					);
				}

				if ( false !== strpos( $sql, 'SELECT `context_hash` FROM `wp_mc_slot_holds` WHERE `context_hash` IN' ) ) {
					$this->lock_log[] = 'slot_holds';
					$wanted           = array_flip( array_map( 'strval', $params ) );
					$rows             = [];
					foreach ( $this->holds as $hold ) {
						if ( isset( $wanted[ $hold['context_hash'] ] ) ) {
							$rows[] = [ 'context_hash' => $hold['context_hash'] ];
						}
					}

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_slot_holds` WHERE `slot_id` IN' ) && false !== strpos( $sql, 'FOR UPDATE' ) ) {
					$this->lock_log[] = 'slot_holds';
					$rows             = [];
					foreach ( $params as $slot_id ) {
						if ( isset( $this->holds[ (string) $slot_id ] ) ) {
							$rows[] = $this->holds[ (string) $slot_id ];
						}
					}

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_slot_holds` WHERE `slot_id` IN' ) && false !== strpos( $sql, 'AND `expires_at` > ?' ) ) {
					$utc_now = (string) end( $params );
					$ids     = array_slice( $params, 0, count( $params ) - 1 );
					$rows    = [];
					foreach ( $ids as $slot_id ) {
						if ( isset( $this->holds[ (string) $slot_id ] ) && $this->holds[ (string) $slot_id ]['expires_at'] > $utc_now ) {
							$rows[] = [ 'slot_id' => $slot_id ];
						}
					}

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_slot_holds` WHERE `slot_id` = ?' ) ) {
					$slot_id = (string) $params[0];

					return isset( $this->holds[ $slot_id ] ) ? [ $this->holds[ $slot_id ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_calendar_drafts` WHERE `owner_user_id` = ? AND `doctor_id` = ? AND `tab_nonce_hash` = ?' ) ) {
					$owner_id = (int) $params[0];
					$doc_id   = (string) $params[1];
					$tab_hash = (string) $params[2];
					foreach ( $this->drafts as $draft ) {
						if ( $draft['owner_user_id'] === $owner_id && $draft['doctor_id'] === $doc_id && $draft['tab_nonce_hash'] === $tab_hash ) {
							return [ $draft ];
						}
					}

					return [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_calendar_drafts` WHERE `draft_id` = ?' ) ) {
					$draft_id = (string) $params[0];
					if ( isset( $this->drafts[ $draft_id ] ) && $this->drafts[ $draft_id ]['expires_at'] > $this->utc_now ) {
						return [ $this->drafts[ $draft_id ] ];
					}

					return [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctors` WHERE `doctor_id` = ?' ) ) {
					$doc_id = (string) $params[0];

					return isset( $this->doctors[ $doc_id ] ) ? [ $this->doctors[ $doc_id ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_calendar_revisions` WHERE `doctor_id` = ?' ) ) {
					$doc_id = (string) $params[0];

					return isset( $this->revisions[ $doc_id ] ) ? [ $this->revisions[ $doc_id ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_service_doctors` sd' ) ) {
					$svc_id = (string) $params[0];
					$doc_id = (string) $params[1];
					foreach ( $this->assignments as $pair ) {
						if ( $pair['service_id'] === $svc_id && $pair['doctor_id'] === $doc_id ) {
							return [ [ 'doctor_id' => $doc_id ] ];
						}
					}

					return [];
				}

				return [];
			}
		};
	}
}
