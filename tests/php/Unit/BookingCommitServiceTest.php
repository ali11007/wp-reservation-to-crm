<?php
/**
 * Unit tests for BookingCommitService commit leases, local outcomes, failure release, TEST H9, F1, and F4 (IMP-024).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Booking\BookingDomainServices;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\LocalizedNameSet;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentRepository;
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
use MahanClinic\Booking\Didar\Settings\DidarSettingsRepository;
use MahanClinic\Booking\Didar\Settings\DidarSettingsService;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Http\FormContext;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Database\DatabaseQueryException;
use MahanClinic\Booking\Support\Database\DeadlockClassifier;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Uuid;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Exercises atomic hold -> 120s commit lease conversion, finalization, safe DB outage handling, and release guards.
 */
final class BookingCommitServiceTest extends TestCase {

	/**
	 * Deterministic cipher master secret for local readiness fixture.
	 *
	 * @var string
	 */
	private const TEST_MASTER_KEY = 'test-master-secret-for-imp-024-commit';

	/**
	 * Deterministic HMAC secret for context_hash derivation.
	 *
	 * @var string
	 */
	private const TEST_HMAC_SECRET = 'test-hmac-secret-for-imp-024-context';

	/**
	 * TEST H9: Hold expiring in 1s transitions atomically into 120s `booking_in_progress`, deletes hold, and blocks visitor B.
	 */
	public function test_h9_expiring_hold_converts_to_120s_commit_lease_deletes_hold_and_blocks_visitor_b(): void {
		$conn = $this->create_commit_db_fake( '2030-01-15 06:00:00.000000' );
		$this->seed_ready_didar_config( $conn );
		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 7 );

		$doctor_id  = $this->seed_doctor( $conn, true, 7, 7 );
		$service_id = $this->seed_service( $conn, true );
		$conn->seed_assignment( $service_id, $doctor_id );

		$tehran    = new DateTimeZone( 'Asia/Tehran' );
		$slot_s    = $this->seed_slot( $conn, $doctor_id, '2030-01-16', '09:00:00', 30, $tehran, SlotState::AVAILABLE, true );
		$ctx_a     = $this->make_context( 'visitor-cookie-a' );
		$ctx_b     = $this->make_context( 'visitor-cookie-b' );
		$hold_svc  = $this->create_hold_service( $conn, 'Asia/Tehran' );
		$slot_uuid = Uuid::from_binary( $slot_s );
		$doc_uuid  = Uuid::from_binary( $doctor_id );
		$svc_uuid  = Uuid::from_binary( $service_id );

		$hold = $hold_svc->acquire_hold( $slot_uuid, $doc_uuid, $ctx_a, null, $svc_uuid, 7 );

		// Simulate hold having only 1 second remaining before start_commit_lease runs.
		$conn->utc_now                        = '2030-01-15 06:09:59.000000';
		$conn->holds[ $slot_s ]['expires_at'] = '2030-01-15 06:10:00.000000';
		$conn->lock_log                       = [];

		$commit_svc = $this->create_commit_service( $conn, 'Asia/Tehran' );
		$lease      = $commit_svc->start_commit_lease( $slot_uuid, $doc_uuid, $svc_uuid, $ctx_a, $hold->hold_token(), 7 );

		// Normative lock order: HoldContext -> DoctorSlots -> SlotHolds.
		$this->assertSame( [ 'hold_context', 'doctor_slots', 'slot_holds' ], $conn->lock_log );

		// Hold deleted and HoldContext.current_slot_id cleared atomically.
		$this->assertCount( 0, $conn->holds );
		$this->assertNull( $conn->contexts[ $ctx_a->context_hash() ]['current_slot_id'] );

		// Slot is `booking_in_progress` with hashed 120s lease.
		$row = $conn->slots[ $slot_s ];
		$this->assertSame( SlotState::BOOKING_IN_PROGRESS, $row['state'] );
		$this->assertSame( '2030-01-15 06:09:59.000000', $row['commit_started_at'] );
		$this->assertSame( '2030-01-15 06:11:59.000000', $row['commit_expires_at'] );
		$this->assertNotSame( $lease->commit_token(), (string) $row['commit_token_hash'] );
		$this->assertTrue( Crypto::verify_token_hash( $lease->commit_token(), (string) $row['commit_token_hash'] ) );

		// Privacy checks: summary/outcome arrays never expose secrets or customer PII.
		$summary = $lease->to_safe_summary_array();
		$this->assertSame( $slot_uuid, $summary['slot_id'] );
		$this->assertSame( '2030-01-15T06:09:59.000000Z', $summary['commit_started_at'] );
		$this->assertSame( '2030-01-15T06:11:59.000000Z', $summary['commit_expires_at'] );
		$this->assertArrayNotHasKey( 'commit_token', $summary );
		$this->assertArrayNotHasKey( 'hold_token', $summary );
		$this->assertArrayNotHasKey( 'context_hash', $summary );
		$this->assertArrayNotHasKey( 'deal_id', $summary );

		// Advance clock past the original 06:10:00 hold expiry: Visitor B is still blocked!
		$conn->utc_now = '2030-01-15 06:10:05.000000';

		try {
			$hold_svc->acquire_hold( $slot_uuid, $doc_uuid, $ctx_b, null, $svc_uuid, 7 );
			$this->fail( 'Expected Visitor B hold attempt to fail while commit lease is active.' );
		} catch ( SlotHoldException $exception ) {
			$this->assertSame( SlotHoldException::CODE_SLOT_UNAVAILABLE, $exception->error_code() );
		}

		try {
			$commit_svc->start_commit_lease( $slot_uuid, $doc_uuid, $svc_uuid, $ctx_b, $hold->hold_token(), 7 );
			$this->fail( 'Expected Visitor B commit lease attempt to fail while slot is booking_in_progress.' );
		} catch ( BookingCommitException $exception ) {
			$this->assertSame( BookingCommitException::CODE_SLOT_UNAVAILABLE, $exception->error_code() );
		}
	}

	/**
	 * TEST F1 & state guard: matching token finalizes to `booked`; mismatched token or `needs_review_locked` is rejected.
	 */
	public function test_f1_matching_token_finalizes_to_booked_and_rejects_mismatch_or_needs_review_locked(): void {
		$conn = $this->create_commit_db_fake( '2030-01-15 06:00:00.000000' );
		$this->seed_ready_didar_config( $conn );
		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 7 );

		$doctor_id  = $this->seed_doctor( $conn, true, 7, 7 );
		$service_id = $this->seed_service( $conn, true );
		$conn->seed_assignment( $service_id, $doctor_id );

		$tehran     = new DateTimeZone( 'Asia/Tehran' );
		$slot_1     = $this->seed_slot( $conn, $doctor_id, '2030-01-16', '09:00:00', 30, $tehran, SlotState::AVAILABLE, true );
		$slot_2     = $this->seed_slot( $conn, $doctor_id, '2030-01-16', '09:30:00', 30, $tehran, SlotState::AVAILABLE, true );
		$ctx        = $this->make_context( 'visitor-f1' );
		$hold_svc   = $this->create_hold_service( $conn, 'Asia/Tehran' );
		$commit_svc = $this->create_commit_service( $conn, 'Asia/Tehran' );
		$doc_uuid   = Uuid::from_binary( $doctor_id );
		$svc_uuid   = Uuid::from_binary( $service_id );

		// Acquire commit lease on slot 1, test mismatched token first.
		$hold_1  = $hold_svc->acquire_hold( Uuid::from_binary( $slot_1 ), $doc_uuid, $ctx, null, $svc_uuid, 7 );
		$lease_1 = $commit_svc->start_commit_lease( Uuid::from_binary( $slot_1 ), $doc_uuid, $svc_uuid, $ctx, $hold_1->hold_token(), 7 );

		$wrong_lease = new BookingCommitLease(
			$lease_1->slot_id_binary(),
			$lease_1->doctor_id(),
			$lease_1->service_id(),
			$lease_1->local_date(),
			$lease_1->local_start_time(),
			$lease_1->site_timezone(),
			$lease_1->starts_at_utc(),
			$lease_1->ends_at_utc(),
			'wrong-commit-token',
			$lease_1->commit_started_at(),
			$lease_1->commit_expires_at()
		);

		try {
			$commit_svc->finalize_booked( $wrong_lease );
			$this->fail( 'Expected mismatched commit token to fail finalization.' );
		} catch ( BookingCommitException $exception ) {
			$this->assertSame( BookingCommitException::CODE_COMMIT_MISMATCH, $exception->error_code() );
			$this->assertSame( SlotState::BOOKING_IN_PROGRESS, $conn->slots[ $slot_1 ]['state'] );
		}

		// Valid matching token finalizes to `booked` and clears lease columns.
		$outcome = $commit_svc->finalize_booked( $lease_1 );
		$this->assertSame( BookingCommitOutcome::OUTCOME_BOOKED, $outcome->visitor_outcome() );
		$this->assertSame( SlotState::BOOKED, $outcome->slot_state() );
		$this->assertTrue( $outcome->is_local_persisted() );
		$this->assertFalse( $outcome->requires_recovery() );
		$this->assertSame( SlotState::BOOKED, $conn->slots[ $slot_1 ]['state'] );
		$this->assertNull( $conn->slots[ $slot_1 ]['commit_token_hash'] );
		$this->assertNull( $conn->slots[ $slot_1 ]['commit_started_at'] );
		$this->assertNull( $conn->slots[ $slot_1 ]['commit_expires_at'] );

		$outcome_arr = $outcome->to_array();
		$this->assertSame(
			[
				'slot_id'           => Uuid::from_binary( $slot_1 ),
				'outcome'           => 'booked',
				'slot_state'        => 'booked',
				'visitor_outcome'   => 'booked',
				'local_persisted'   => true,
				'requires_recovery' => false,
			],
			$outcome_arr
		);

		// Simulate late worker arriving after slot 2 was already moved to `needs_review_locked`.
		$hold_2  = $hold_svc->acquire_hold( Uuid::from_binary( $slot_2 ), $doc_uuid, $ctx, null, $svc_uuid, 7 );
		$lease_2 = $commit_svc->start_commit_lease( Uuid::from_binary( $slot_2 ), $doc_uuid, $svc_uuid, $ctx, $hold_2->hold_token(), 7 );

		$conn->slots[ $slot_2 ]['state']             = SlotState::NEEDS_REVIEW_LOCKED;
		$conn->slots[ $slot_2 ]['commit_token_hash'] = null;
		$conn->slots[ $slot_2 ]['commit_started_at'] = null;
		$conn->slots[ $slot_2 ]['commit_expires_at'] = null;

		foreach ( [ 'finalize_booked', 'release_commit_on_failure' ] as $method ) {
			try {
				$commit_svc->$method( $lease_2 );
				$this->fail( "Expected late worker calling {$method} to never unlock needs_review_locked." );
			} catch ( BookingCommitException $exception ) {
				$this->assertSame( BookingCommitException::CODE_COMMIT_MISMATCH, $exception->error_code() );
				$this->assertSame( SlotState::NEEDS_REVIEW_LOCKED, $conn->slots[ $slot_2 ]['state'] );
			}
		}
	}

	/**
	 * Controlled final-update DB failure keeps slot in `booking_in_progress` and `finalize_booked_safe` preserves `booked` outcome.
	 */
	public function test_controlled_final_db_failure_keeps_booking_in_progress_and_safe_finalization_keeps_booked(): void {
		$conn = $this->create_commit_db_fake( '2030-01-15 06:00:00.000000' );
		$this->seed_ready_didar_config( $conn );
		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 7 );

		$doctor_id  = $this->seed_doctor( $conn, true, 7, 7 );
		$service_id = $this->seed_service( $conn, true );
		$conn->seed_assignment( $service_id, $doctor_id );

		$tehran     = new DateTimeZone( 'Asia/Tehran' );
		$slot_s     = $this->seed_slot( $conn, $doctor_id, '2030-01-16', '09:00:00', 30, $tehran, SlotState::AVAILABLE, true );
		$ctx        = $this->make_context( 'visitor-db-outage' );
		$hold_svc   = $this->create_hold_service( $conn, 'Asia/Tehran' );
		$commit_svc = $this->create_commit_service( $conn, 'Asia/Tehran' );
		$slot_uuid  = Uuid::from_binary( $slot_s );
		$doc_uuid   = Uuid::from_binary( $doctor_id );
		$svc_uuid   = Uuid::from_binary( $service_id );

		$hold  = $hold_svc->acquire_hold( $slot_uuid, $doc_uuid, $ctx, null, $svc_uuid, 7 );
		$lease = $commit_svc->start_commit_lease( $slot_uuid, $doc_uuid, $svc_uuid, $ctx, $hold->hold_token(), 7 );

		// 1. Direct finalize_booked() throws CODE_FINAL_PERSISTENCE_FAILED while slot remains `booking_in_progress`.
		$conn->inject_finalize_failures = 1;
		try {
			$commit_svc->finalize_booked( $lease );
			$this->fail( 'Expected finalization DB failure exception.' );
		} catch ( BookingCommitException $exception ) {
			$this->assertSame( BookingCommitException::CODE_FINAL_PERSISTENCE_FAILED, $exception->error_code() );
			$this->assertSame( 1, $conn->rollback_count );
			$this->assertSame( SlotState::BOOKING_IN_PROGRESS, $conn->slots[ $slot_s ]['state'] );
			$this->assertNotNull( $conn->slots[ $slot_s ]['commit_token_hash'] );
		}

		// 2. finalize_booked_safe() retries once while owning token -> succeeds on transient single failure.
		$conn->inject_finalize_failures = 1;
		$recovered                      = $commit_svc->finalize_booked_safe( $lease );
		$this->assertSame( BookingCommitOutcome::OUTCOME_BOOKED, $recovered->visitor_outcome() );
		$this->assertSame( SlotState::BOOKED, $recovered->slot_state() );
		$this->assertTrue( $recovered->is_local_persisted() );
		$this->assertFalse( $recovered->requires_recovery() );
		$this->assertSame( SlotState::BOOKED, $conn->slots[ $slot_s ]['state'] );

		// 3. Persistent final DB outage across both attempts -> visitor outcome stays `booked`, slot remains `booking_in_progress`.
		$slot_2                         = $this->seed_slot( $conn, $doctor_id, '2030-01-16', '09:30:00', 30, $tehran, SlotState::AVAILABLE, true );
		$hold_2                         = $hold_svc->acquire_hold( Uuid::from_binary( $slot_2 ), $doc_uuid, $ctx, null, $svc_uuid, 7 );
		$lease_2                        = $commit_svc->start_commit_lease( Uuid::from_binary( $slot_2 ), $doc_uuid, $svc_uuid, $ctx, $hold_2->hold_token(), 7 );
		$conn->inject_finalize_failures = 2;

		$safe_outcome = $commit_svc->finalize_booked_safe( $lease_2 );
		$this->assertSame( BookingCommitOutcome::OUTCOME_BOOKED, $safe_outcome->visitor_outcome() );
		$this->assertSame( SlotState::BOOKING_IN_PROGRESS, $safe_outcome->slot_state() );
		$this->assertFalse( $safe_outcome->is_local_persisted() );
		$this->assertTrue( $safe_outcome->requires_recovery() );
		$this->assertSame( SlotState::BOOKING_IN_PROGRESS, $conn->slots[ $slot_2 ]['state'] );
		$this->assertTrue( Crypto::verify_token_hash( $lease_2->commit_token(), (string) $conn->slots[ $slot_2 ]['commit_token_hash'] ) );
	}

	/**
	 * Release on definite Didar failure transitions unexpired lease to `available` and rejects expired or wrong token.
	 */
	public function test_release_commit_on_failure_requires_matching_unexpired_token_and_makes_slot_rebookable(): void {
		$conn = $this->create_commit_db_fake( '2030-01-15 06:00:00.000000' );
		$this->seed_ready_didar_config( $conn );
		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 7 );

		$doctor_id  = $this->seed_doctor( $conn, true, 7, 7 );
		$service_id = $this->seed_service( $conn, true );
		$conn->seed_assignment( $service_id, $doctor_id );

		$tehran     = new DateTimeZone( 'Asia/Tehran' );
		$slot_s     = $this->seed_slot( $conn, $doctor_id, '2030-01-16', '09:00:00', 30, $tehran, SlotState::AVAILABLE, true );
		$ctx_a      = $this->make_context( 'visitor-release-a' );
		$ctx_b      = $this->make_context( 'visitor-release-b' );
		$hold_svc   = $this->create_hold_service( $conn, 'Asia/Tehran' );
		$commit_svc = $this->create_commit_service( $conn, 'Asia/Tehran' );
		$slot_uuid  = Uuid::from_binary( $slot_s );
		$doc_uuid   = Uuid::from_binary( $doctor_id );
		$svc_uuid   = Uuid::from_binary( $service_id );

		$hold  = $hold_svc->acquire_hold( $slot_uuid, $doc_uuid, $ctx_a, null, $svc_uuid, 7 );
		$lease = $commit_svc->start_commit_lease( $slot_uuid, $doc_uuid, $svc_uuid, $ctx_a, $hold->hold_token(), 7 );

		// Expired lease at exact boundary 06:02:00 cannot be released back to available by late worker.
		$conn->utc_now = '2030-01-15 06:02:00.000000';
		try {
			$commit_svc->release_commit_on_failure( $lease );
			$this->fail( 'Expected expired commit lease release to be rejected.' );
		} catch ( BookingCommitException $exception ) {
			$this->assertSame( BookingCommitException::CODE_COMMIT_MISMATCH, $exception->error_code() );
			$this->assertSame( SlotState::BOOKING_IN_PROGRESS, $conn->slots[ $slot_s ]['state'] );
		}

		// Unexpired lease with matching token releases back to `available` and Visitor B can hold it again.
		$conn->utc_now = '2030-01-15 06:01:30.000000';
		$released      = $commit_svc->release_commit_on_failure( $lease );
		$this->assertSame( BookingCommitOutcome::VISITOR_DIDAR_UNAVAILABLE, $released->visitor_outcome() );
		$this->assertSame( SlotState::AVAILABLE, $released->slot_state() );
		$this->assertTrue( $released->is_local_persisted() );
		$this->assertFalse( $released->requires_recovery() );
		$this->assertSame( SlotState::AVAILABLE, $conn->slots[ $slot_s ]['state'] );
		$this->assertNull( $conn->slots[ $slot_s ]['commit_token_hash'] );
		$this->assertNull( $conn->slots[ $slot_s ]['commit_started_at'] );
		$this->assertNull( $conn->slots[ $slot_s ]['commit_expires_at'] );

		$reheld = $hold_svc->acquire_hold( $slot_uuid, $doc_uuid, $ctx_b, null, $svc_uuid, 7 );
		$this->assertSame( $slot_uuid, $reheld->slot_id() );
	}

	/**
	 * TEST F4: Concurrent duplicate submit on the same hold converts once; second request fails safely before any Didar call.
	 */
	public function test_f4_concurrent_duplicate_submit_on_same_hold_allows_one_and_rejects_second(): void {
		$conn = $this->create_commit_db_fake( '2030-01-15 06:00:00.000000' );
		$this->seed_ready_didar_config( $conn );
		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 7 );

		$doctor_id  = $this->seed_doctor( $conn, true, 7, 7 );
		$service_id = $this->seed_service( $conn, true );
		$conn->seed_assignment( $service_id, $doctor_id );

		$tehran    = new DateTimeZone( 'Asia/Tehran' );
		$slot_s    = $this->seed_slot( $conn, $doctor_id, '2030-01-16', '09:00:00', 30, $tehran, SlotState::AVAILABLE, true );
		$ctx       = $this->make_context( 'visitor-f4' );
		$hold_svc  = $this->create_hold_service( $conn, 'Asia/Tehran' );
		$slot_uuid = Uuid::from_binary( $slot_s );
		$doc_uuid  = Uuid::from_binary( $doctor_id );
		$svc_uuid  = Uuid::from_binary( $service_id );

		$hold = $hold_svc->acquire_hold( $slot_uuid, $doc_uuid, $ctx, null, $svc_uuid, 7 );

		$worker_a     = $this->create_commit_service( $conn, 'Asia/Tehran' );
		$lease_from_a = null;
		$didar_calls  = 0;

		$worker_b = $this->create_commit_service(
			$conn,
			'Asia/Tehran',
			static function () use ( &$lease_from_a, $worker_a, $slot_uuid, $doc_uuid, $svc_uuid, $ctx, $hold ): void {
				// Simulate Worker A completing its commit-lease transaction right before Worker B acquires slot locks.
				$lease_from_a = $worker_a->start_commit_lease( $slot_uuid, $doc_uuid, $svc_uuid, $ctx, $hold->hold_token(), 7 );
			}
		);

		try {
			$worker_b->start_commit_lease( $slot_uuid, $doc_uuid, $svc_uuid, $ctx, $hold->hold_token(), 7 );
			++$didar_calls;
			$this->fail( 'Expected duplicate concurrent submit B to fail without acquiring a second commit lease.' );
		} catch ( BookingCommitException $exception ) {
			$this->assertContains(
				$exception->error_code(),
				[ BookingCommitException::CODE_SLOT_UNAVAILABLE, BookingCommitException::CODE_HOLD_EXPIRED ]
			);
		}

		$this->assertSame( 0, $didar_calls );
		$this->assertNotNull( $lease_from_a );
		$this->assertSame( SlotState::BOOKING_IN_PROGRESS, $conn->slots[ $slot_s ]['state'] );
		$this->assertTrue( Crypto::verify_token_hash( $lease_from_a->commit_token(), (string) $conn->slots[ $slot_s ]['commit_token_hash'] ) );
	}

	/**
	 * Verifies validation, readiness, maintenance mode, expired hold, wrong token, and revision mismatch guards.
	 */
	public function test_start_commit_lease_validation_gates_and_hold_mismatch_guards(): void {
		$conn = $this->create_commit_db_fake( '2030-01-15 06:00:00.000000' );
		$this->seed_ready_didar_config( $conn );
		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 7 );

		$doctor_id  = $this->seed_doctor( $conn, true, 7, 7 );
		$service_id = $this->seed_service( $conn, true );
		$conn->seed_assignment( $service_id, $doctor_id );

		$tehran     = new DateTimeZone( 'Asia/Tehran' );
		$slot_s     = $this->seed_slot( $conn, $doctor_id, '2030-01-16', '09:00:00', 30, $tehran, SlotState::AVAILABLE, true );
		$ctx        = $this->make_context( 'visitor-gates' );
		$hold_svc   = $this->create_hold_service( $conn, 'Asia/Tehran' );
		$commit_svc = $this->create_commit_service( $conn, 'Asia/Tehran' );
		$slot_uuid  = Uuid::from_binary( $slot_s );
		$doc_uuid   = Uuid::from_binary( $doctor_id );
		$svc_uuid   = Uuid::from_binary( $service_id );

		$hold = $hold_svc->acquire_hold( $slot_uuid, $doc_uuid, $ctx, null, $svc_uuid, 7 );

		// Invalid UUID -> 400 validation_error.
		try {
			$commit_svc->start_commit_lease( 'not-a-uuid', $doc_uuid, $svc_uuid, $ctx, $hold->hold_token(), 7 );
			$this->fail( 'Expected invalid UUID rejection.' );
		} catch ( BookingCommitException $exception ) {
			$this->assertSame( BookingCommitException::CODE_VALIDATION_ERROR, $exception->error_code() );
			$this->assertSame( 400, $exception->status_code() );
		}

		// Wrong hold token -> hold_expired, zero hold row mutation.
		try {
			$commit_svc->start_commit_lease( $slot_uuid, $doc_uuid, $svc_uuid, $ctx, 'wrong-hold-token', 7 );
			$this->fail( 'Expected wrong hold token rejection.' );
		} catch ( BookingCommitException $exception ) {
			$this->assertSame( BookingCommitException::CODE_HOLD_EXPIRED, $exception->error_code() );
			$this->assertArrayHasKey( $slot_s, $conn->holds );
			$this->assertSame( SlotState::AVAILABLE, $conn->slots[ $slot_s ]['state'] );
		}

		// Stale scheduling revision -> slot_unavailable.
		try {
			$commit_svc->start_commit_lease( $slot_uuid, $doc_uuid, $svc_uuid, $ctx, $hold->hold_token(), 99 );
			$this->fail( 'Expected stale scheduling revision rejection.' );
		} catch ( BookingCommitException $exception ) {
			$this->assertSame( BookingCommitException::CODE_SLOT_UNAVAILABLE, $exception->error_code() );
		}

		// Maintenance mode -> 503 scheduling_maintenance_mode.
		$maint_svc = $this->create_commit_service( $conn, 'Asia/Tehran', null, true );
		try {
			$maint_svc->start_commit_lease( $slot_uuid, $doc_uuid, $svc_uuid, $ctx, $hold->hold_token(), 7 );
			$this->fail( 'Expected maintenance mode block.' );
		} catch ( BookingCommitException $exception ) {
			$this->assertSame( BookingCommitException::CODE_MAINTENANCE, $exception->error_code() );
			$this->assertSame( 503, $exception->status_code() );
		}
	}

	/**
	 * Verifies BookingDomainServices composition exposes booking_commits() wired to shared dependencies.
	 */
	public function test_domain_services_exposes_booking_commits(): void {
		$conn     = $this->create_commit_db_fake( '2030-01-15 06:00:00.000000' );
		$services = new BookingDomainServices(
			$conn,
			new CapabilityGuard( static fn (): bool => false ),
			$this->create_config( 'Asia/Tehran', false ),
			new DidarSecretCipher( self::TEST_MASTER_KEY ),
			new SchedulingMaintenanceStore( null ),
			static function (): int {
				return 1;
			},
			static function () use ( $conn ): DateTimeImmutable {
				return InstantCodec::parse_db_utc( $conn->utc_now );
			}
		);

		$this->assertInstanceOf( BookingCommitService::class, $services->booking_commits() );
	}

	/**
	 * Creates a NonSecretConfig instance for tests.
	 *
	 * @param string $site_timezone Site IANA timezone.
	 * @param bool   $maintenance   Whether maintenance mode option is enabled.
	 * @return NonSecretConfig
	 */
	private function create_config( string $site_timezone, bool $maintenance ): NonSecretConfig {
		return new NonSecretConfig(
			static fn ( string $name, $default_value ) => NonSecretConfig::OPTION_MAINTENANCE_MODE === $name ? $maintenance : $default_value,
			static fn (): string => $site_timezone,
			'wp_'
		);
	}

	/**
	 * Creates a FormContext bound to the test HMAC secret.
	 *
	 * @param string $raw_cookie Cookie secret value.
	 * @return FormContext
	 */
	private function make_context( string $raw_cookie ): FormContext {
		return new FormContext( Crypto::derive_context_hash( $raw_cookie, self::TEST_HMAC_SECRET ), false );
	}

	/**
	 * Instantiates SlotHoldService backed by the fake database connection.
	 *
	 * @param QueryableDatabaseConnectionInterface $conn          Fake DB connection.
	 * @param string                               $site_timezone Site IANA timezone.
	 * @return SlotHoldService
	 */
	private function create_hold_service( QueryableDatabaseConnectionInterface $conn, string $site_timezone ): SlotHoldService {
		$config = $this->create_config( $site_timezone, false );
		$tx     = new TransactionRunner( $conn );

		return new SlotHoldService(
			$conn,
			$tx,
			new HoldContextRepository( $conn, $config ),
			new DoctorSlotRepository( $conn, $config ),
			new SlotHoldRepository( $conn, $config ),
			new DoctorRepository( $conn, $config ),
			new ServiceDoctorAssignmentRepository( $conn, $config ),
			new SchedulingSettingsRepository( $conn, $config ),
			$this->create_readiness_evaluator( $conn, $config, $tx ),
			new TimezoneAuthority( $config ),
			new SchedulingMaintenanceStore( null )
		);
	}

	/**
	 * Instantiates BookingCommitService backed by the fake database connection.
	 *
	 * @param QueryableDatabaseConnectionInterface $conn          Fake DB connection.
	 * @param string                               $site_timezone Site IANA timezone.
	 * @param callable|null                        $before_lock   Optional before-slot-lock concurrency hook.
	 * @param bool                                 $maintenance   Whether scheduling maintenance mode is enabled.
	 * @return BookingCommitService
	 */
	private function create_commit_service(
		QueryableDatabaseConnectionInterface $conn,
		string $site_timezone,
		?callable $before_lock = null,
		bool $maintenance = false
	): BookingCommitService {
		$config            = $this->create_config( $site_timezone, $maintenance );
		$tx                = new TransactionRunner( $conn );
		$maintenance_store = new SchedulingMaintenanceStore(
			static fn ( string $name, $default_value ) => NonSecretConfig::OPTION_MAINTENANCE_MODE === $name ? $maintenance : $default_value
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
			$this->create_readiness_evaluator( $conn, $config, $tx ),
			new TimezoneAuthority( $config ),
			$maintenance_store,
			null,
			$before_lock
		);
	}

	/**
	 * Builds a local IntegrationReadinessEvaluator using fake Didar settings and field map tables.
	 *
	 * @param QueryableDatabaseConnectionInterface $conn   Fake DB connection.
	 * @param NonSecretConfig                      $config Plugin non-secret config.
	 * @param TransactionRunner                    $tx     Transaction runner.
	 * @return IntegrationReadinessEvaluator
	 */
	private function create_readiness_evaluator(
		QueryableDatabaseConnectionInterface $conn,
		NonSecretConfig $config,
		TransactionRunner $tx
	): IntegrationReadinessEvaluator {
		$cipher           = new DidarSecretCipher( self::TEST_MASTER_KEY );
		$settings_repo    = new DidarSettingsRepository( $conn, $config );
		$field_map_repo   = new DidarFieldMapRepository( $conn, $config );
		$capability_guard = new CapabilityGuard( static fn (): bool => false );
		$didar_settings   = new DidarSettingsService( $settings_repo, $cipher, $tx, $capability_guard );

		return new IntegrationReadinessEvaluator( $didar_settings, $field_map_repo, $capability_guard );
	}

	/**
	 * Seeds a ready Didar settings row and complete required fixed field mappings.
	 *
	 * @param object $conn Fake DB connection object.
	 * @return void
	 */
	private function seed_ready_didar_config( object $conn ): void {
		$cipher     = new DidarSecretCipher( self::TEST_MASTER_KEY );
		$ciphertext = $cipher->encrypt( 'secret-api-key', DidarSecretCipher::CURRENT_KEY_VERSION );

		$conn->didar_settings = [
			'settings_id'        => 1,
			'is_enabled'         => 1,
			'base_url'           => 'https://app.didar.me',
			'api_key_ciphertext' => $ciphertext,
			'key_version'        => DidarSecretCipher::CURRENT_KEY_VERSION,
			'owner_id'           => 'owner-01',
			'pipeline_id'        => 'pipe-01',
			'stage_id'           => 'stage-01',
			'created_at'         => '2030-01-01 00:00:00.000000',
			'updated_at'         => '2030-01-01 00:00:00.000000',
		];

		$registry              = new ApprovedFixedFieldRegistry();
		$conn->didar_field_map = [];
		foreach ( $registry->fixed_definitions() as $definition ) {
			$conn->didar_field_map[ $definition->local_key() ] = [
				'local_key'     => $definition->local_key(),
				'didar_key'     => $definition->didar_key(),
				'expected_type' => $definition->expected_type(),
				'is_required'   => 1,
				'verified_at'   => '2030-01-01 00:00:00.000000',
				'created_at'    => '2030-01-01 00:00:00.000000',
				'updated_at'    => '2030-01-01 00:00:00.000000',
			];
		}
	}

	/**
	 * Seeds a doctor row and paired calendar revision.
	 *
	 * @param object $conn               Fake DB connection.
	 * @param bool   $is_active          Whether doctor is active.
	 * @param int    $revision           Doctor calendar revision.
	 * @param int    $scheduling_version Calendar published scheduling revision.
	 * @return string 16-byte binary doctor UUID.
	 */
	private function seed_doctor( object $conn, bool $is_active, int $revision, int $scheduling_version ): string {
		$doctor_id = Uuid::generate_v4_binary();
		$names     = new LocalizedNameSet( 'دکتر تست', 'طبيب اختبار', 'Dr. Test' );

		$conn->doctors[ $doctor_id ] = [
			'doctor_id'  => $doctor_id,
			'name_fa'    => $names->fa(),
			'name_ar'    => $names->ar(),
			'name_en'    => $names->en(),
			'is_active'  => $is_active ? 1 : 0,
			'created_at' => '2030-01-01 00:00:00.000000',
			'updated_at' => '2030-01-01 00:00:00.000000',
		];

		$conn->revisions[ $doctor_id ] = [
			'doctor_id'           => $doctor_id,
			'revision'            => $revision,
			'scheduling_revision' => $scheduling_version,
			'updated_by_user_id'  => null,
			'updated_at'          => '2030-01-01 00:00:00.000000',
		];

		return $doctor_id;
	}

	/**
	 * Seeds a service row.
	 *
	 * @param object $conn      Fake DB connection.
	 * @param bool   $is_active Whether service is active.
	 * @return string 16-byte binary service UUID.
	 */
	private function seed_service( object $conn, bool $is_active ): string {
		$service_id = Uuid::generate_v4_binary();

		$conn->services[ $service_id ] = [
			'service_id'  => $service_id,
			'name_fa'     => 'مشاوره',
			'name_ar'     => 'استشارة',
			'name_en'     => 'Consultation',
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
	 * Seeds a doctor slot row with exact local-timezone-derived UTC boundaries.
	 *
	 * @param object       $conn             Fake DB connection.
	 * @param string       $doctor_id        16-byte binary doctor UUID.
	 * @param string       $local_date       YYYY-MM-DD local date.
	 * @param string       $local_start_time HH:mm:ss local start time.
	 * @param int          $duration_minutes Slot length.
	 * @param DateTimeZone $site_tz          Site timezone.
	 * @param string       $state            Slot state.
	 * @param bool         $enabled          Whether enabled = 1.
	 * @return string 16-byte binary slot UUID.
	 */
	private function seed_slot(
		object $conn,
		string $doctor_id,
		string $local_date,
		string $local_start_time,
		int $duration_minutes,
		DateTimeZone $site_tz,
		string $state,
		bool $enabled
	): string {
		$slot_id  = Uuid::generate_v4_binary();
		$start_lt = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $local_date . ' ' . $local_start_time, $site_tz );
		$end_lt   = $start_lt->modify( '+' . $duration_minutes . ' minutes' );
		$now      = '2030-01-01 00:00:00.000000';

		$conn->slots[ $slot_id ] = [
			'slot_id'           => $slot_id,
			'doctor_id'         => $doctor_id,
			'local_date'        => $local_date,
			'local_start_time'  => $local_start_time,
			'starts_at_utc'     => InstantCodec::format_db_utc( $start_lt->setTimezone( new DateTimeZone( 'UTC' ) ) ),
			'ends_at_utc'       => InstantCodec::format_db_utc( $end_lt->setTimezone( new DateTimeZone( 'UTC' ) ) ),
			'state'             => $state,
			'enabled'           => $enabled ? 1 : 0,
			'commit_token_hash' => null,
			'commit_started_at' => null,
			'commit_expires_at' => null,
			'created_at'        => $now,
			'updated_at'        => $now,
		];

		return $slot_id;
	}

	/**
	 * Creates an in-memory queryable DB fake simulating TX snapshots, holds, commit leases, and fault injection.
	 *
	 * @param string $utc_now Initial simulated UTC clock.
	 * @return object
	 */
	private function create_commit_db_fake( string $utc_now ): object {
		return new class( $utc_now ) implements QueryableDatabaseConnectionInterface {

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
			 * Didar settings row.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $didar_settings = null;

			/**
			 * Didar field map rows.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $didar_field_map = [];

			/**
			 * Scheduling settings row.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $scheduling_settings = null;

			/**
			 * Seeded doctors.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $doctors = [];

			/**
			 * Seeded calendar revisions.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $revisions = [];

			/**
			 * Seeded services.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $services = [];

			/**
			 * Seeded service-doctor pairs.
			 *
			 * @var array<int, array<string, string>>
			 */
			public array $assignments = [];

			/**
			 * Seeded doctor slot rows keyed by binary slot_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $slots = [];

			/**
			 * Active hold context rows keyed by binary context_hash.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $contexts = [];

			/**
			 * Active slot hold rows keyed by binary slot_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $holds = [];

			/**
			 * Ordered lock acquisitions observed inside transactions.
			 *
			 * @var array<int, string>
			 */
			public array $lock_log = [];

			/**
			 * Rollback counter.
			 *
			 * @var int
			 */
			public int $rollback_count = 0;

			/**
			 * Commit counter.
			 *
			 * @var int
			 */
			public int $commit_count = 0;

			/**
			 * Remaining simulated DB failures to throw on finalize_booked_from_commit UPDATE.
			 *
			 * @var int
			 */
			public int $inject_finalize_failures = 0;

			/**
			 * Transaction rollback snapshot stack (supports nested simulated worker closure).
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
			 * Seeds global scheduling settings.
			 *
			 * @param int    $duration_minutes Slot length.
			 * @param string $day_start        HH:mm:ss start.
			 * @param string $day_end          HH:mm:ss end.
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
			 * Seeds a service-doctor assignment.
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
			 * Executes raw TX control statements.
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
						'contexts' => $this->contexts,
						'holds'    => $this->holds,
						'slots'    => $this->slots,
					];

					return true;
				}

				if ( 'COMMIT' === $sql ) {
					array_pop( $this->snapshot_stack );
					++$this->commit_count;

					// When simulating concurrent workers via nested call before outer lock acquisition, refresh outer clean snapshot with committed rows.
					if ( ! empty( $this->snapshot_stack ) ) {
						$this->snapshot_stack[0] = [
							'contexts' => $this->contexts,
							'holds'    => $this->holds,
							'slots'    => $this->slots,
						];
					}

					return true;
				}

				if ( 'ROLLBACK' === $sql ) {
					$snap = array_pop( $this->snapshot_stack );
					if ( null !== $snap ) {
						$this->contexts = $snap['contexts'];
						$this->holds    = $snap['holds'];
						$this->slots    = $snap['slots'];
					}
					++$this->rollback_count;

					return true;
				}

				return true;
			}

			/**
			 * Suppresses errors flag.
			 *
			 * @param bool $suppress Suppress flag.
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
			 * Executes parameterized DML statements for contexts, holds, and commit lease lifecycle.
			 *
			 * @param string       $sql    SQL query.
			 * @param array<mixed> $params Parameters.
			 * @return int
			 * @throws DatabaseQueryException When injected DB outage occurs.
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

					if ( false !== strpos( $sql, 'AND `current_slot_id` IS NULL' ) && null !== $this->contexts[ $ctx_hash ]['current_slot_id'] ) {
						return 0;
					}

					if ( false !== strpos( $sql, 'AND `current_slot_id` = ?' ) ) {
						$expected = (string) $params[3];
						if ( $this->contexts[ $ctx_hash ]['current_slot_id'] !== $expected ) {
							return 0;
						}
					}

					$this->contexts[ $ctx_hash ]['current_slot_id'] = $new_slot_id;
					$this->contexts[ $ctx_hash ]['updated_at']      = $updated_at;

					return 1;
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
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standard DB error simulation.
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

				// Exact hold delete (`delete_by_slot_context_and_token_hash`).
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

				// Start 120s commit lease on DoctorSlot (`start_commit_lease`).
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

				// Finalize commit -> booked (`finalize_booked_from_commit`).
				if (
					false !== strpos( $sql, 'UPDATE `wp_mc_doctor_slots` SET `state` = ?, `commit_token_hash` = NULL' )
					&& false === strpos( $sql, '`enabled` = 1' )
				) {
					if ( $this->inject_finalize_failures > 0 ) {
						--$this->inject_finalize_failures;
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test DB failure injection.
						throw new DatabaseQueryException( 'Simulated lost connection during finalization', 2006, 'HY000' );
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

				// Release commit -> available (`release_commit_to_available`).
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

				return 0;
			}

			/**
			 * Executes SELECT and FOR UPDATE queries.
			 *
			 * @param string       $sql    SQL query.
			 * @param array<mixed> $params Parameters.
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

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `slot_id` = ?' ) ) {
					$slot_id = (string) $params[0];

					return isset( $this->slots[ $slot_id ] ) ? [ $this->slots[ $slot_id ] ] : [];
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

				if ( false !== strpos( $sql, 'FROM `wp_mc_slot_holds` WHERE `slot_id` = ?' ) ) {
					$slot_id = (string) $params[0];

					return isset( $this->holds[ $slot_id ] ) ? [ $this->holds[ $slot_id ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctors` WHERE `doctor_id` = ?' ) ) {
					$doctor_id = (string) $params[0];

					return isset( $this->doctors[ $doctor_id ] ) ? [ $this->doctors[ $doctor_id ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_calendar_revisions` WHERE `doctor_id` = ?' ) ) {
					$doctor_id = (string) $params[0];

					return isset( $this->revisions[ $doctor_id ] ) ? [ $this->revisions[ $doctor_id ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_service_doctors` sd' ) ) {
					$service_id = (string) $params[0];
					$doctor_id  = (string) $params[1];
					if ( ! isset( $this->services[ $service_id ] ) || 1 !== (int) $this->services[ $service_id ]['is_active'] ) {
						return [];
					}
					if ( ! isset( $this->doctors[ $doctor_id ] ) || 1 !== (int) $this->doctors[ $doctor_id ]['is_active'] ) {
						return [];
					}
					foreach ( $this->assignments as $pair ) {
						if ( $pair['service_id'] === $service_id && $pair['doctor_id'] === $doctor_id ) {
							return [ [ 'doctor_id' => $doctor_id ] ];
						}
					}

					return [];
				}

				return [];
			}
		};
	}
}
