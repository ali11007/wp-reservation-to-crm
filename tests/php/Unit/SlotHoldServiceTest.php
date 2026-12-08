<?php
/**
 * Unit tests for SlotHoldService acquire/reuse/replace branches, lock order, rollback, deadlock retry, and H1-H3c invariants (IMP-022).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\LocalizedNameSet;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentRepository;
use MahanClinic\Booking\Booking\Scheduling\SchedulingMaintenanceStore;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\HoldContextRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldAcquireResult;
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
use MahanClinic\Booking\Support\Time\TimezoneConfigurationException;
use MahanClinic\Booking\Support\Uuid;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies every normative HOLD acquisition/reuse/replacement branch, lock order, rollback, retry, and privacy invariant.
 */
final class SlotHoldServiceTest extends TestCase {

	/**
	 * Deterministic cipher master secret for local Didar readiness fixture.
	 *
	 * @var string
	 */
	private const TEST_MASTER_KEY = 'test-master-secret-for-imp-022-hold-service';

	/**
	 * Deterministic site HMAC secret for context_hash derivation.
	 *
	 * @var string
	 */
	private const TEST_HMAC_SECRET = 'test-hmac-secret-for-imp-022-context';

	/**
	 * Verifies new hold acquisition, exact 10-minute DB-clock lease, norm lock order, same-slot reuse without rotation, and token-mismatch rejection.
	 */
	public function test_acquire_reuse_no_rotation_and_hold_invalid_branches(): void {
		$conn = $this->create_hold_db_fake( '2030-01-15 06:00:00.000000' );
		$this->seed_ready_didar_config( $conn );
		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 7 );

		$doctor_id  = $this->seed_doctor( $conn, true, 7, 7 );
		$service_id = $this->seed_service( $conn, true );
		$conn->seed_assignment( $service_id, $doctor_id );

		$tehran    = new DateTimeZone( 'Asia/Tehran' );
		$slot_s    = $this->seed_slot( $conn, $doctor_id, '2030-01-16', '09:00:00', 30, $tehran, SlotState::AVAILABLE, true );
		$ctx_a     = $this->make_context( 'visitor-cookie-a' );
		$svc       = $this->create_service( $conn, 'Asia/Tehran' );
		$slot_uuid = Uuid::from_binary( $slot_s );
		$doc_uuid  = Uuid::from_binary( $doctor_id );
		$svc_uuid  = Uuid::from_binary( $service_id );

		// 1. Fresh acquisition on S: 10-minute DB-clock lease, exact hashes, normative lock order.
		$acquired = $svc->acquire_hold( $slot_uuid, $doc_uuid, $ctx_a, null, $svc_uuid, 7 );
		$this->assertSame( SlotHoldAcquireResult::OUTCOME_ACQUIRED, $acquired->outcome() );
		$this->assertFalse( $acquired->is_reused() );
		$this->assertFalse( $acquired->is_replaced() );
		$this->assertSame( $slot_uuid, $acquired->slot_id() );
		$this->assertSame( '2030-01-15T06:00:00.000000Z', $acquired->issued_at_utc() );
		$this->assertSame( '2030-01-15T06:10:00.000000Z', $acquired->expires_at_utc() );
		$this->assertSame( '2030-01-15 09:40', $acquired->display_expires_at_local() );
		$this->assertSame( 'Asia/Tehran', $acquired->site_timezone() );
		$this->assertCount( 1, $conn->holds );
		$this->assertTrue( Crypto::verify_token_hash( $acquired->hold_token(), (string) $conn->holds[ $slot_s ]['hold_token_hash'] ) );
		$this->assertSame( $slot_s, $conn->contexts[ $ctx_a->context_hash() ]['current_slot_id'] );

		// Verify normative lock order: HoldContext -> DoctorSlots -> SlotHolds.
		$this->assertSame(
			[ 'hold_context', 'doctor_slots', 'slot_holds' ],
			$conn->lock_log
		);

		// Verify privacy of serialized payload (TZ-25 explicit Z; zero context_hash or token hash).
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure-PHP fallback when wp_json_encode is absent.
		$rest_json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $acquired->to_rest_array() ) : json_encode( $acquired->to_rest_array() );
		$this->assertIsString( $rest_json );
		$this->assertStringNotContainsString( 'context_hash', $rest_json );
		$this->assertStringNotContainsString( $ctx_a->context_hash_hex(), $rest_json );
		$this->assertStringNotContainsString( Crypto::hash_token_hex( $acquired->hold_token() ), $rest_json );

		// 2. Advance DB clock by 4 minutes and re-acquire same slot S with valid token -> REUSE without rotating or extending!
		$conn->utc_now  = '2030-01-15 06:04:00.000000';
		$conn->lock_log = [];
		$reused         = $svc->acquire_hold( $slot_uuid, $doc_uuid, $ctx_a, $acquired->hold_token(), $svc_uuid, 7 );
		$this->assertSame( SlotHoldAcquireResult::OUTCOME_REUSED, $reused->outcome() );
		$this->assertTrue( $reused->is_reused() );
		$this->assertFalse( $reused->is_replaced() );
		$this->assertSame( $acquired->hold_token(), $reused->hold_token() );
		$this->assertSame( '2030-01-15T06:00:00.000000Z', $reused->issued_at_utc() );
		$this->assertSame( '2030-01-15T06:10:00.000000Z', $reused->expires_at_utc() );
		$this->assertSame( [ 'hold_context', 'doctor_slots', 'slot_holds' ], $conn->lock_log );

		// 3. Same context with missing or mismatched token while S is unexpired -> hold_invalid, S unchanged.
		foreach ( [ null, '', 'wrong-hold-token' ] as $bad_token ) {
			try {
				$svc->acquire_hold( $slot_uuid, $doc_uuid, $ctx_a, $bad_token, $svc_uuid );
				$this->fail( 'Expected hold_invalid when unexpired hold has missing/mismatched token.' );
			} catch ( SlotHoldException $exception ) {
				$this->assertSame( SlotHoldException::CODE_HOLD_INVALID, $exception->error_code() );
				$this->assertSame( 409, $exception->status_code() );
			}
		}

		// Original hold remains intact.
		$this->assertTrue( Crypto::verify_token_hash( $acquired->hold_token(), (string) $conn->holds[ $slot_s ]['hold_token_hash'] ) );
	}

	/**
	 * Verifies H1 (other context blocked), H3 (atomic cross-slot replacement), and H3a (failed replacement leaves prior hold intact).
	 */
	public function test_h1_h3_and_h3a_cross_slot_replacement_sorted_locks_and_failed_replacement_rollback(): void {
		$conn = $this->create_hold_db_fake( '2030-01-15 06:00:00.000000' );
		$this->seed_ready_didar_config( $conn );
		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 7 );

		$doctor_id = $this->seed_doctor( $conn, true, 7, 7 );
		$tehran    = new DateTimeZone( 'Asia/Tehran' );

		// Ensure we test both ascending/descending binary slot_id pairs.
		$raw_s   = $this->seed_slot( $conn, $doctor_id, '2030-01-16', '09:00:00', 30, $tehran, SlotState::AVAILABLE, true );
		$raw_t   = $this->seed_slot( $conn, $doctor_id, '2030-01-16', '09:30:00', 30, $tehran, SlotState::AVAILABLE, true );
		$raw_u   = $this->seed_slot( $conn, $doctor_id, '2030-01-16', '10:00:00', 30, $tehran, SlotState::UNAVAILABLE, false );
		$ordered = Uuid::sort_binary( [ $raw_s, $raw_t ] );
		$slot_s  = $ordered[1]; // Intentionally start on higher binary UUID and replace to lower binary UUID.
		$slot_t  = $ordered[0];

		$ctx_a = $this->make_context( 'visitor-cookie-a' );
		$ctx_b = $this->make_context( 'visitor-cookie-b' );
		$svc   = $this->create_service( $conn, 'Asia/Tehran' );

		$hold_a1 = $svc->acquire_hold( Uuid::from_binary( $slot_s ), Uuid::from_binary( $doctor_id ), $ctx_a );

		// H1: Context B attempts to acquire S while A holds S -> slot_unavailable, A's hold intact.
		try {
			$svc->acquire_hold( Uuid::from_binary( $slot_s ), Uuid::from_binary( $doctor_id ), $ctx_b );
			$this->fail( 'Expected slot_unavailable when slot S is validly held by context A.' );
		} catch ( SlotHoldException $exception ) {
			$this->assertSame( SlotHoldException::CODE_SLOT_UNAVAILABLE, $exception->error_code() );
		}
		$this->assertSame( $ctx_a->context_hash(), $conn->holds[ $slot_s ]['context_hash'] );
		$this->assertArrayNotHasKey( $ctx_b->context_hash(), $conn->contexts );

		// H3a: A attempts replacement S -> unavailable U -> rollback, A retains original S hold/token/expiry unchanged.
		$holds_snapshot    = $conn->holds;
		$contexts_snapshot = $conn->contexts;
		try {
			$svc->acquire_hold( Uuid::from_binary( $raw_u ), Uuid::from_binary( $doctor_id ), $ctx_a, $hold_a1->hold_token() );
			$this->fail( 'Expected slot_unavailable when target replacement slot U is unavailable.' );
		} catch ( SlotHoldException $exception ) {
			$this->assertSame( SlotHoldException::CODE_SLOT_UNAVAILABLE, $exception->error_code() );
		}
		$this->assertSame( $holds_snapshot, $conn->holds );
		$this->assertSame( $contexts_snapshot, $conn->contexts );

		// H3a: B acquires T, then A attempts replacement S -> T -> rollback, both A(S) and B(T) remain untouched.
		$hold_b1           = $svc->acquire_hold( Uuid::from_binary( $slot_t ), Uuid::from_binary( $doctor_id ), $ctx_b );
		$holds_snapshot    = $conn->holds;
		$contexts_snapshot = $conn->contexts;
		try {
			$svc->acquire_hold( Uuid::from_binary( $slot_t ), Uuid::from_binary( $doctor_id ), $ctx_a, $hold_a1->hold_token() );
			$this->fail( 'Expected slot_unavailable when target replacement slot T is held by B.' );
		} catch ( SlotHoldException $exception ) {
			$this->assertSame( SlotHoldException::CODE_SLOT_UNAVAILABLE, $exception->error_code() );
		}
		$this->assertSame( $holds_snapshot, $conn->holds );
		$this->assertSame( $contexts_snapshot, $conn->contexts );

		// Release T manually in fixture, advance clock by 2 minutes, then test H3: A replaces S -> T atomically in one UPDATE.
		unset( $conn->holds[ $slot_t ] );
		$conn->contexts[ $ctx_b->context_hash() ]['current_slot_id'] = null;
		$conn->utc_now       = '2030-01-15 06:02:00.000000';
		$conn->lock_log      = [];
		$conn->locked_ids    = [];
		$conn->dml_statement = [];

		$replaced = $svc->acquire_hold( Uuid::from_binary( $slot_t ), Uuid::from_binary( $doctor_id ), $ctx_a, $hold_a1->hold_token() );
		$this->assertSame( SlotHoldAcquireResult::OUTCOME_REPLACED, $replaced->outcome() );
		$this->assertTrue( $replaced->is_replaced() );
		$this->assertFalse( $replaced->is_reused() );
		$this->assertSame( Uuid::from_binary( $slot_t ), $replaced->slot_id() );
		$this->assertNotSame( $hold_a1->hold_token(), $replaced->hold_token() );
		$this->assertSame( '2030-01-15T06:02:00.000000Z', $replaced->issued_at_utc() );
		$this->assertSame( '2030-01-15T06:12:00.000000Z', $replaced->expires_at_utc() );

		// Verify ascending binary slot_id lock order even when replacing from higher slot_id to lower slot_id.
		$this->assertSame( [ 'hold_context', 'doctor_slots', 'slot_holds' ], $conn->lock_log );
		$this->assertSame( [ $slot_t, $slot_s ], $conn->locked_ids['doctor_slots'] );
		$this->assertSame( [ $slot_t, $slot_s ], $conn->locked_ids['slot_holds'] );

		// Verify single-row UPDATE replacement (zero DELETE/INSERT on mc_slot_holds).
		$this->assertSame( [ 'UPDATE_HOLD', 'UPDATE_CONTEXT' ], $conn->dml_statement );
		$this->assertArrayNotHasKey( $slot_s, $conn->holds );
		$this->assertArrayHasKey( $slot_t, $conn->holds );
		$this->assertSame( $slot_t, $conn->contexts[ $ctx_a->context_hash() ]['current_slot_id'] );
		$this->assertNotSame( $hold_b1->hold_token(), $replaced->hold_token() );
	}

	/**
	 * Verifies H3c (expired previous context hold & expired other-context hold cleanup) and stale pointer recovery.
	 */
	public function test_h3c_expired_previous_hold_and_stale_pointer_are_cleared_without_blocking(): void {
		$conn = $this->create_hold_db_fake( '2030-01-15 06:00:00.000000' );
		$this->seed_ready_didar_config( $conn );
		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 7 );

		$doctor_id = $this->seed_doctor( $conn, true, 7, 7 );
		$tehran    = new DateTimeZone( 'Asia/Tehran' );
		$slot_s    = $this->seed_slot( $conn, $doctor_id, '2030-01-16', '09:00:00', 30, $tehran, SlotState::AVAILABLE, true );
		$slot_t    = $this->seed_slot( $conn, $doctor_id, '2030-01-16', '09:30:00', 30, $tehran, SlotState::AVAILABLE, true );

		$ctx_a = $this->make_context( 'visitor-cookie-a' );
		$ctx_b = $this->make_context( 'visitor-cookie-b' );
		$svc   = $this->create_service( $conn, 'Asia/Tehran' );

		// A acquires S at 06:00 -> expires at 06:10.
		$hold_a1 = $svc->acquire_hold( Uuid::from_binary( $slot_s ), Uuid::from_binary( $doctor_id ), $ctx_a );
		$this->assertSame( '2030-01-15T06:10:00.000000Z', $hold_a1->expires_at_utc() );

		// Advance clock exactly to 06:10:00.000000 (expired because expires_at <= now).
		$conn->utc_now = '2030-01-15 06:10:00.000000';

		// H3c: A requests T without needing old token -> expired S hold deleted, A receives new T hold, pointer moves to T.
		$hold_a2 = $svc->acquire_hold( Uuid::from_binary( $slot_t ), Uuid::from_binary( $doctor_id ), $ctx_a );
		$this->assertSame( SlotHoldAcquireResult::OUTCOME_ACQUIRED, $hold_a2->outcome() );
		$this->assertSame( Uuid::from_binary( $slot_t ), $hold_a2->slot_id() );
		$this->assertArrayNotHasKey( $slot_s, $conn->holds );
		$this->assertSame( $slot_t, $conn->contexts[ $ctx_a->context_hash() ]['current_slot_id'] );

		// Now advance to 06:20:00.000000 so A's hold on T is also expired, and B requests T -> B deletes A's expired T row without touching A's context pointer.
		$conn->utc_now = '2030-01-15 06:20:00.000000';
		$hold_b        = $svc->acquire_hold( Uuid::from_binary( $slot_t ), Uuid::from_binary( $doctor_id ), $ctx_b );
		$this->assertSame( SlotHoldAcquireResult::OUTCOME_ACQUIRED, $hold_b->outcome() );
		$this->assertSame( $ctx_b->context_hash(), $conn->holds[ $slot_t ]['context_hash'] );
		// A's stale pointer on T remains harmless until A's next action.
		$this->assertSame( $slot_t, $conn->contexts[ $ctx_a->context_hash() ]['current_slot_id'] );

		// Next action by A for S clears A's stale pointer on T and acquires S cleanly without touching B's hold on T.
		$hold_a3 = $svc->acquire_hold( Uuid::from_binary( $slot_s ), Uuid::from_binary( $doctor_id ), $ctx_a );
		$this->assertSame( SlotHoldAcquireResult::OUTCOME_ACQUIRED, $hold_a3->outcome() );
		$this->assertSame( $ctx_a->context_hash(), $conn->holds[ $slot_s ]['context_hash'] );
		$this->assertSame( $ctx_b->context_hash(), $conn->holds[ $slot_t ]['context_hash'] );
		$this->assertSame( $slot_s, $conn->contexts[ $ctx_a->context_hash() ]['current_slot_id'] );
	}

	/**
	 * Verifies single deadlock retry succeeds from step 1, exhausted retry maps to 'retry', and duplicate key (1062) rolls back to 'slot_unavailable'.
	 */
	public function test_bounded_deadlock_retry_and_duplicate_key_rollback_semantics(): void {
		$conn = $this->create_hold_db_fake( '2030-01-15 06:00:00.000000' );
		$this->seed_ready_didar_config( $conn );
		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 7 );

		$doctor_id = $this->seed_doctor( $conn, true, 7, 7 );
		$tehran    = new DateTimeZone( 'Asia/Tehran' );
		$slot_s    = $this->seed_slot( $conn, $doctor_id, '2030-01-16', '09:00:00', 30, $tehran, SlotState::AVAILABLE, true );
		$ctx_a     = $this->make_context( 'visitor-cookie-a' );
		$svc       = $this->create_service( $conn, 'Asia/Tehran' );

		// 1. Single deadlock (1213) on first attempt rolls back and succeeds cleanly on single retry.
		$conn->inject_deadlocks_on_insert = 1;
		$result                           = $svc->acquire_hold( Uuid::from_binary( $slot_s ), Uuid::from_binary( $doctor_id ), $ctx_a );
		$this->assertSame( SlotHoldAcquireResult::OUTCOME_ACQUIRED, $result->outcome() );
		$this->assertSame( 1, $conn->rollback_count );
		$this->assertSame( 1, $conn->commit_count );

		// 2. Persistent deadlock (2 consecutive 1213 errors) exhausts retry budget -> safe 'retry', clean rollback.
		$ctx_b                            = $this->make_context( 'visitor-cookie-b' );
		$slot_t                           = $this->seed_slot( $conn, $doctor_id, '2030-01-16', '09:30:00', 30, $tehran, SlotState::AVAILABLE, true );
		$conn->inject_deadlocks_on_insert = 2;
		try {
			$svc->acquire_hold( Uuid::from_binary( $slot_t ), Uuid::from_binary( $doctor_id ), $ctx_b );
			$this->fail( 'Expected retry SlotHoldException after exhausting single deadlock retry.' );
		} catch ( SlotHoldException $exception ) {
			$this->assertSame( SlotHoldException::CODE_RETRY, $exception->error_code() );
			$this->assertSame( 503, $exception->status_code() );
		}
		$this->assertArrayNotHasKey( $slot_t, $conn->holds );

		// 3. Duplicate key (1062) on insert rolls back to safe 'slot_unavailable' without leaking SQL.
		$conn->inject_dup_key_on_insert = true;
		try {
			$svc->acquire_hold( Uuid::from_binary( $slot_t ), Uuid::from_binary( $doctor_id ), $ctx_b );
			$this->fail( 'Expected slot_unavailable on duplicate-key conflict (1062).' );
		} catch ( SlotHoldException $exception ) {
			$this->assertSame( SlotHoldException::CODE_SLOT_UNAVAILABLE, $exception->error_code() );
			$this->assertSame( 409, $exception->status_code() );
		}
		$this->assertArrayNotHasKey( $slot_t, $conn->holds );
	}

	/**
	 * Verifies configuration gates, eligibility/revision checks, past/off-grid/horizon/DST validation, and UUID validation.
	 */
	public function test_prerequisite_gates_eligibility_and_slot_validation_rejections(): void {
		$conn = $this->create_hold_db_fake( '2030-01-15 06:00:00.000000' );
		$this->seed_ready_didar_config( $conn );
		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 7 );

		$active_doc   = $this->seed_doctor( $conn, true, 7, 7 );
		$inactive_doc = $this->seed_doctor( $conn, false, 7, 7 );
		$active_svc   = $this->seed_service( $conn, true );
		$inactive_svc = $this->seed_service( $conn, false );
		$conn->seed_assignment( $active_svc, $active_doc );

		$tehran      = new DateTimeZone( 'Asia/Tehran' );
		$past_slot   = $this->seed_slot( $conn, $active_doc, '2030-01-15', '09:00:00', 30, $tehran, SlotState::AVAILABLE, true ); // 05:30Z <= 06:00Z.
		$day31_slot  = $this->seed_slot( $conn, $active_doc, '2030-02-14', '09:00:00', 30, $tehran, SlotState::AVAILABLE, true ); // Beyond 30-day horizon.
		$offgrid     = $this->seed_slot( $conn, $active_doc, '2030-01-16', '08:00:00', 30, $tehran, SlotState::AVAILABLE, true ); // Off grid.
		$booked_slot = $this->seed_slot( $conn, $active_doc, '2030-01-16', '10:00:00', 30, $tehran, SlotState::BOOKED, true );
		$valid_slot  = $this->seed_slot( $conn, $active_doc, '2030-01-16', '09:00:00', 30, $tehran, SlotState::AVAILABLE, true );

		$ctx = $this->make_context( 'visitor-cookie-gate' );
		$svc = $this->create_service( $conn, 'Asia/Tehran' );

		// Malformed UUIDs.
		try {
			$svc->acquire_hold( 'bad-slot', Uuid::from_binary( $active_doc ), $ctx );
			$this->fail( 'Expected invalid_slot_id.' );
		} catch ( SlotHoldException $e ) {
			$this->assertSame( SlotHoldException::CODE_INVALID_SLOT_ID, $e->error_code() );
		}

		// Inactive doctor / inactive service / unassigned pair / wrong doctor / stale scheduling revision / past / beyond-horizon / off-grid / booked.
		$unavailable_cases = [
			'inactive_doctor'  => [ Uuid::from_binary( $valid_slot ), Uuid::from_binary( $inactive_doc ), null, null ],
			'inactive_service' => [ Uuid::from_binary( $valid_slot ), Uuid::from_binary( $active_doc ), Uuid::from_binary( $inactive_svc ), null ],
			'unassigned_pair'  => [ Uuid::from_binary( $valid_slot ), Uuid::from_binary( $active_doc ), Uuid::generate_v4(), null ],
			'stale_sched_rev'  => [ Uuid::from_binary( $valid_slot ), Uuid::from_binary( $active_doc ), Uuid::from_binary( $active_svc ), 6 ],
			'past_slot'        => [ Uuid::from_binary( $past_slot ), Uuid::from_binary( $active_doc ), Uuid::from_binary( $active_svc ), null ],
			'day31_slot'       => [ Uuid::from_binary( $day31_slot ), Uuid::from_binary( $active_doc ), Uuid::from_binary( $active_svc ), null ],
			'off_grid'         => [ Uuid::from_binary( $offgrid ), Uuid::from_binary( $active_doc ), Uuid::from_binary( $active_svc ), null ],
			'booked_slot'      => [ Uuid::from_binary( $booked_slot ), Uuid::from_binary( $active_doc ), Uuid::from_binary( $active_svc ), null ],
			'missing_slot'     => [ Uuid::generate_v4(), Uuid::from_binary( $active_doc ), Uuid::from_binary( $active_svc ), null ],
		];

		foreach ( $unavailable_cases as $label => $args ) {
			try {
				$svc->acquire_hold( $args[0], $args[1], $ctx, null, $args[2], $args[3] );
				$this->fail( "Expected slot_unavailable for case: {$label}" );
			} catch ( SlotHoldException $e ) {
				$this->assertSame( SlotHoldException::CODE_SLOT_UNAVAILABLE, $e->error_code(), "Failed case: {$label}" );
			}
		}

		// Integration disabled -> 503 booking_unavailable.
		$conn->didar_settings['is_enabled'] = 0;
		try {
			$svc->acquire_hold( Uuid::from_binary( $valid_slot ), Uuid::from_binary( $active_doc ), $ctx );
			$this->fail( 'Expected booking_unavailable when integration is disabled.' );
		} catch ( SlotHoldException $e ) {
			$this->assertSame( SlotHoldException::CODE_BOOKING_UNAVAILABLE, $e->error_code() );
		}
		$conn->didar_settings['is_enabled'] = 1;

		// Maintenance mode -> 503 scheduling_maintenance_mode.
		$maint_svc = $this->create_service( $conn, 'Asia/Tehran', true );
		try {
			$maint_svc->acquire_hold( Uuid::from_binary( $valid_slot ), Uuid::from_binary( $active_doc ), $ctx );
			$this->fail( 'Expected scheduling_maintenance_mode.' );
		} catch ( SlotHoldException $e ) {
			$this->assertSame( SlotHoldException::CODE_MAINTENANCE, $e->error_code() );
		}

		// Mirror mismatch / fixed offset -> TimezoneConfigurationException.
		$bad_tz_svc = $this->create_service( $conn, '+03:30' );
		$this->expectException( TimezoneConfigurationException::class );
		$bad_tz_svc->acquire_hold( Uuid::from_binary( $valid_slot ), Uuid::from_binary( $active_doc ), $ctx );
	}

	/**
	 * Builds a FormContext with HMAC-SHA256 derived BINARY(32) context_hash.
	 *
	 * @param string $raw_cookie Raw opaque cookie string.
	 * @return FormContext
	 */
	private function make_context( string $raw_cookie ): FormContext {
		return new FormContext( Crypto::derive_context_hash( $raw_cookie, self::TEST_HMAC_SECRET ), false );
	}

	/**
	 * Constructs a SlotHoldService backed by the in-memory transactional fake connection.
	 *
	 * @param QueryableDatabaseConnectionInterface $conn             Fake DB connection.
	 * @param string                               $wp_timezone      WordPress wp_timezone_string() value.
	 * @param bool                                 $maintenance_mode Whether maintenance mode option is enabled.
	 * @return SlotHoldService
	 */
	private function create_service(
		QueryableDatabaseConnectionInterface $conn,
		string $wp_timezone,
		bool $maintenance_mode = false
	): SlotHoldService {
		$config = new NonSecretConfig(
			static fn ( string $name, $default_value ) => NonSecretConfig::OPTION_MAINTENANCE_MODE === $name ? $maintenance_mode : $default_value,
			static fn (): string => $wp_timezone,
			'wp_'
		);

		$tx                = new TransactionRunner( $conn );
		$tz_authority      = new TimezoneAuthority( $config );
		$maintenance_store = new SchedulingMaintenanceStore(
			static fn ( string $name, $default_value ) => NonSecretConfig::OPTION_MAINTENANCE_MODE === $name ? $maintenance_mode : $default_value
		);
		$admin_guard       = new CapabilityGuard( static fn (): bool => false );

		$didar_settings = new DidarSettingsService(
			new DidarSettingsRepository( $conn, $config ),
			new DidarSecretCipher( self::TEST_MASTER_KEY ),
			$tx,
			$admin_guard
		);
		$readiness      = new IntegrationReadinessEvaluator(
			$didar_settings,
			new DidarFieldMapRepository( $conn, $config ),
			$admin_guard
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
			$tz_authority,
			$maintenance_store
		);
	}

	/**
	 * Seeds enabled Didar settings and all 11 required fixed field mappings.
	 *
	 * @param object $conn Fake DB connection.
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
	 * Seeds a doctor row and paired calendar revision row.
	 *
	 * @param object $conn      Fake DB connection.
	 * @param bool   $is_active Active flag.
	 * @param int    $revision  Doctor calendar revision.
	 * @param int    $sched_rev Global scheduling revision.
	 * @return string 16-byte binary doctor UUID.
	 */
	private function seed_doctor( object $conn, bool $is_active, int $revision, int $sched_rev ): string {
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
			'scheduling_revision' => $sched_rev,
			'updated_by_user_id'  => null,
			'updated_at'          => '2030-01-01 00:00:00.000000',
		];

		return $doctor_id;
	}

	/**
	 * Seeds a service row.
	 *
	 * @param object $conn      Fake DB connection.
	 * @param bool   $is_active Active flag.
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
	 * Seeds a mc_doctor_slots row derived from site-local date/time and IANA timezone.
	 *
	 * @param object       $conn          Fake DB connection.
	 * @param string       $doctor_id     16-byte binary doctor UUID.
	 * @param string       $local_date    Gregorian YYYY-MM-DD local date.
	 * @param string       $local_hms     24-hour HH:mm:ss local start time.
	 * @param int          $duration_mins Slot duration in minutes.
	 * @param DateTimeZone $site_tz       Site IANA timezone.
	 * @param string       $state         Persisted slot state.
	 * @param bool         $enabled       Enabled flag.
	 * @return string 16-byte binary slot UUID.
	 */
	private function seed_slot(
		object $conn,
		string $doctor_id,
		string $local_date,
		string $local_hms,
		int $duration_mins,
		DateTimeZone $site_tz,
		string $state,
		bool $enabled
	): string {
		$slot_id    = Uuid::generate_v4_binary();
		$local_dt   = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $local_date . ' ' . $local_hms, $site_tz );
		$starts_utc = $local_dt->setTimezone( new DateTimeZone( 'UTC' ) );
		$ends_utc   = $starts_utc->modify( '+' . $duration_mins . ' minutes' );

		$conn->slots[ $slot_id ] = [
			'slot_id'           => $slot_id,
			'doctor_id'         => $doctor_id,
			'local_date'        => $local_date,
			'local_start_time'  => $local_hms,
			'starts_at_utc'     => InstantCodec::format_db_utc( $starts_utc ),
			'ends_at_utc'       => InstantCodec::format_db_utc( $ends_utc ),
			'state'             => $state,
			'enabled'           => $enabled ? 1 : 0,
			'commit_token_hash' => null,
			'commit_started_at' => null,
			'commit_expires_at' => null,
			'created_at'        => '2030-01-01 00:00:00.000000',
			'updated_at'        => '2030-01-01 00:00:00.000000',
		];

		return $slot_id;
	}

	/**
	 * Creates a transactional in-memory DB fake supporting rollback snapshots, lock-order logging, and fault injection.
	 *
	 * @param string $utc_now Simulated DB UTC_TIMESTAMP(6) instant.
	 * @return QueryableDatabaseConnectionInterface
	 */
	private function create_hold_db_fake( string $utc_now ): QueryableDatabaseConnectionInterface {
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
			private string $session_tz = '+00:00';

			/**
			 * Global scheduling settings row.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $scheduling_settings = null;

			/**
			 * Doctors keyed by binary doctor_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $doctors = [];

			/**
			 * Services keyed by binary service_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $services = [];

			/**
			 * Assignments list.
			 *
			 * @var array<int, array{service_id:string,doctor_id:string}>
			 */
			public array $assignments = [];

			/**
			 * Calendar revisions keyed by binary doctor_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $revisions = [];

			/**
			 * Slots keyed by binary slot_id.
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
			 * Didar settings row.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $didar_settings = null;

			/**
			 * Didar field maps keyed by local_key.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $didar_field_map = [];

			/**
			 * Ordered lock log within active/last transaction.
			 *
			 * @var string[]
			 */
			public array $lock_log = [];

			/**
			 * Captured binary IDs passed to FOR UPDATE queries.
			 *
			 * @var array<string, string[]>
			 */
			public array $locked_ids = [];

			/**
			 * Recorded DML operations on holds/contexts.
			 *
			 * @var string[]
			 */
			public array $dml_statement = [];

			/**
			 * Number of remaining deadlocks to inject on mc_slot_holds INSERT.
			 *
			 * @var int
			 */
			public int $inject_deadlocks_on_insert = 0;

			/**
			 * Whether to inject a 1062 duplicate key error on mc_slot_holds INSERT.
			 *
			 * @var bool
			 */
			public bool $inject_dup_key_on_insert = false;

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
			 * Transaction snapshot for rollback.
			 *
			 * @var array<string, mixed>|null
			 */
			private ?array $snapshot = null;

			/**
			 * Constructor.
			 *
			 * @param string $utc_now Simulated DB UTC clock.
			 */
			public function __construct( string $utc_now ) {
				$this->utc_now = $utc_now;
			}

			/**
			 * Seeds global scheduling settings row.
			 *
			 * @param int    $duration_minutes Slot length.
			 * @param string $day_start        HH:mm:ss day start.
			 * @param string $day_end          HH:mm:ss day end.
			 * @param string $site_timezone    IANA timezone identifier.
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
			 * Executes raw transaction control and session statements.
			 *
			 * @param string $sql SQL statement.
			 * @return int|bool
			 */
			public function query( string $sql ) {
				if ( false !== strpos( $sql, 'SET time_zone =' ) ) {
					$this->session_tz = '+00:00';

					return 0;
				}

				if ( 'START TRANSACTION' === $sql ) {
					$this->snapshot = [
						'contexts' => $this->contexts,
						'holds'    => $this->holds,
						'slots'    => $this->slots,
					];

					return true;
				}

				if ( 'COMMIT' === $sql ) {
					$this->snapshot = null;
					++$this->commit_count;

					return true;
				}

				if ( 'ROLLBACK' === $sql ) {
					if ( null !== $this->snapshot ) {
						$this->contexts = $this->snapshot['contexts'];
						$this->holds    = $this->snapshot['holds'];
						$this->slots    = $this->snapshot['slots'];
						$this->snapshot = null;
					}
					++$this->rollback_count;

					return true;
				}

				return true;
			}

			/**
			 * Toggles error suppression state.
			 *
			 * @param bool $suppress Whether to suppress errors.
			 * @return bool
			 */
			public function suppress_errors( bool $suppress ): bool {
				unset( $suppress );

				return false;
			}

			/**
			 * Returns scalar database values.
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
			 * Executes parameterized DML statements with uniqueness and deadlock simulation.
			 *
			 * @param string       $sql    SQL statement.
			 * @param array<mixed> $params Parameters.
			 * @return int
			 * @throws DatabaseQueryException When simulated deadlock or duplicate key occurs.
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
					$this->dml_statement[]                          = 'UPDATE_CONTEXT';

					return 1;
				}

				// SlotHold insert.
				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_slot_holds`' ) ) {
					// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test fault-injection error codes from DeadlockClassifier constants.
					if ( $this->inject_deadlocks_on_insert > 0 ) {
						--$this->inject_deadlocks_on_insert;
						throw new DatabaseQueryException(
							'Deadlock found when trying to get lock; try restarting transaction',
							DeadlockClassifier::MYSQL_ERR_DEADLOCK,
							DeadlockClassifier::SQLSTATE_DEADLOCK
						);
					}

					if ( $this->inject_dup_key_on_insert ) {
						$this->inject_dup_key_on_insert = false;
						throw new DatabaseQueryException(
							'Duplicate entry for key PRIMARY',
							DeadlockClassifier::MYSQL_ERR_DUP_ENTRY,
							'23000'
						);
					}

					$slot_id   = (string) $params[0];
					$ctx_hash  = (string) $params[1];
					$tok_hash  = (string) $params[2];
					$issued    = (string) $params[3];
					$base_time = (string) $params[4];
					$minutes   = (int) $params[5];

					if ( isset( $this->holds[ $slot_id ] ) ) {
						throw new DatabaseQueryException( 'Duplicate entry for PRIMARY', DeadlockClassifier::MYSQL_ERR_DUP_ENTRY, '23000' );
					}
					foreach ( $this->holds as $existing ) {
						if ( $existing['context_hash'] === $ctx_hash ) {
							throw new DatabaseQueryException( 'Duplicate entry for context_hash', DeadlockClassifier::MYSQL_ERR_DUP_ENTRY, '23000' );
						}
					}
					// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

					$expires_dt              = InstantCodec::parse_db_utc( $base_time )->modify( '+' . $minutes . ' minutes' );
					$this->holds[ $slot_id ] = [
						'slot_id'         => $slot_id,
						'context_hash'    => $ctx_hash,
						'hold_token_hash' => $tok_hash,
						'issued_at'       => $issued,
						'expires_at'      => InstantCodec::format_db_utc( $expires_dt ),
					];
					$this->dml_statement[]   = 'INSERT_HOLD';

					return 1;
				}

				// SlotHold atomic single-row replacement UPDATE.
				if ( false !== strpos( $sql, 'UPDATE `wp_mc_slot_holds` SET `slot_id` = ?' ) ) {
					$new_slot_id   = (string) $params[0];
					$new_tok_hash  = (string) $params[1];
					$issued        = (string) $params[2];
					$base_time     = (string) $params[3];
					$minutes       = (int) $params[4];
					$old_slot_id   = (string) $params[5];
					$ctx_hash      = (string) $params[6];
					$old_tok_hash  = (string) $params[7];
					$expiry_cutoff = (string) $params[8];

					if ( ! isset( $this->holds[ $old_slot_id ] ) ) {
						return 0;
					}

					$row = $this->holds[ $old_slot_id ];
					if (
						$row['context_hash'] !== $ctx_hash
						|| $row['hold_token_hash'] !== $old_tok_hash
						|| $row['expires_at'] <= $expiry_cutoff
					) {
						return 0;
					}

					if ( isset( $this->holds[ $new_slot_id ] ) ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test fault-injection error code.
						throw new DatabaseQueryException( 'Duplicate entry for PRIMARY', DeadlockClassifier::MYSQL_ERR_DUP_ENTRY, '23000' );
					}

					$expires_dt = InstantCodec::parse_db_utc( $base_time )->modify( '+' . $minutes . ' minutes' );
					unset( $this->holds[ $old_slot_id ] );
					$this->holds[ $new_slot_id ] = [
						'slot_id'         => $new_slot_id,
						'context_hash'    => $ctx_hash,
						'hold_token_hash' => $new_tok_hash,
						'issued_at'       => $issued,
						'expires_at'      => InstantCodec::format_db_utc( $expires_dt ),
					];
					$this->dml_statement[]       = 'UPDATE_HOLD';

					return 1;
				}

				// SlotHold expired deletion.
				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_slot_holds`' ) && false !== strpos( $sql, 'AND `expires_at` <= ?' ) ) {
					$slot_id  = (string) $params[0];
					$ctx_hash = (string) $params[1];
					$cutoff   = (string) $params[2];

					if ( isset( $this->holds[ $slot_id ] ) && $this->holds[ $slot_id ]['context_hash'] === $ctx_hash && $this->holds[ $slot_id ]['expires_at'] <= $cutoff ) {
						unset( $this->holds[ $slot_id ] );
						$this->dml_statement[] = 'DELETE_EXPIRED_HOLD';

						return 1;
					}

					return 0;
				}

				return 0;
			}

			/**
			 * Executes read and FOR UPDATE locking queries.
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
					$this->lock_log[]                 = 'doctor_slots';
					$this->locked_ids['doctor_slots'] = $params;
					$rows                             = [];
					foreach ( $params as $slot_id ) {
						if ( isset( $this->slots[ (string) $slot_id ] ) ) {
							$rows[] = $this->slots[ (string) $slot_id ];
						}
					}

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_slot_holds` WHERE `slot_id` IN' ) && false !== strpos( $sql, 'FOR UPDATE' ) ) {
					$this->lock_log[]               = 'slot_holds';
					$this->locked_ids['slot_holds'] = $params;
					$rows                           = [];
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
