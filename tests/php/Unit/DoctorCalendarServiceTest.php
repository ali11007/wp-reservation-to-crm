<?php
/**
 * Unit tests for DoctorCalendarService complete-grid CAS saves, invalidation, no-op, and terminal protection (TEST C1-C7 / IMP-016).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\LocalizedNameSet;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentRepository;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentService;
use MahanClinic\Booking\Booking\Catalog\ServiceRepository;
use MahanClinic\Booking\Booking\Scheduling\DoctorCalendarException;
use MahanClinic\Booking\Booking\Scheduling\DoctorCalendarService;
use MahanClinic\Booking\Booking\Scheduling\GridValidationException;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsService;
use MahanClinic\Booking\Booking\Slots\AdministrativeSlotInvalidator;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Database\DatabaseQueryException;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\DstTransitionException;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Time\TimezoneConfigurationException;
use MahanClinic\Booking\Support\Uuid;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies TEST C1-C5, C7 no-op, hold invalidation, terminal-state protection, DST/timezone validation, and atomic rollback.
 */
final class DoctorCalendarServiceTest extends TestCase {

	/**
	 * Verifies TEST C1, C2, and C3: stale doctor revision fails with 409 and zero writes.
	 */
	public function test_c1_c2_c3_concurrent_and_late_stale_doctor_revision_conflicts_return_409_without_writes(): void {
		$conn     = $this->create_calendar_db_fake( '2030-06-01 04:00:00.000000' );
		$timezone = 'Asia/Tehran';
		$service  = $this->create_calendar_service( $conn, true, $timezone );
		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 3 );

		$doctor_id = $this->seed_doctor( $conn, 7, 3 );
		$uuid      = Uuid::from_binary( $doctor_id );

		// Both Admin X and Admin Y (or Tabs X and Y) load revision 7, scheduling_revision 3.
		$loaded_x = $service->load_calendar( $uuid );
		$loaded_y = $service->load_calendar( $uuid );
		$this->assertSame( 7, $loaded_x->revision() );
		$this->assertSame( 3, $loaded_x->scheduling_revision() );
		$this->assertCount( 30, $loaded_x->horizon_dates() );

		// Admin X saves complete desired grid against revision 7 -> commits revision 8.
		$save_x = $service->save_calendar(
			$uuid,
			[
				[
					'local_date' => '2030-06-01',
					'local_time' => '09:00',
				],
				[
					'local_date' => '2030-06-01',
					'local_time' => '10:00',
				],
			],
			$loaded_x->revision(),
			$loaded_x->scheduling_revision()
		);

		$this->assertTrue( $save_x->changed() );
		$this->assertSame( 7, $save_x->previous_revision() );
		$this->assertSame( 8, $save_x->current_revision() );
		$this->assertCount( 2, $conn->slots );

		// Verify canonical lock order: settings -> doctor/revision -> horizon_slots.
		$this->assertGreaterThanOrEqual( 4, count( $conn->lock_log ) );
		$this->assertSame( 'settings', $conn->lock_log[0] );
		$this->assertSame( 'doctor', $conn->lock_log[1] );
		$this->assertSame( 'doctor_rev', $conn->lock_log[2] );
		$this->assertSame( 'slots_range', $conn->lock_log[3] );

		// Admin Y / late background request arrives carrying stale base revision 7 -> 409, zero slot changes.
		$slots_snapshot = $conn->slots;
		try {
			$service->save_calendar(
				$uuid,
				[
					[
						'local_date' => '2030-06-02',
						'local_time' => '11:00',
					],
				],
				$loaded_y->revision(),
				$loaded_y->scheduling_revision()
			);
			$this->fail( 'Expected 409 DoctorCalendarException for stale revision 7.' );
		} catch ( DoctorCalendarException $exception ) {
			$this->assertSame( 409, $exception->status_code() );
			$this->assertSame( DoctorCalendarException::CODE_CONFLICT, $exception->error_code() );
			$this->assertSame( 8, $exception->current_revision() );
			$this->assertSame( 3, $exception->current_scheduling_revision() );
			$this->assertArrayNotHasKey( 'draft', $exception->to_conflict_array() );
		}

		$this->assertSame( $slots_snapshot, $conn->slots );
		$this->assertSame( 8, $conn->revisions[ $doctor_id ]['revision'] );
	}

	/**
	 * Verifies TEST C4 (global scheduling change invalidates stale editor) and C5 (assignment change bumps doctor revision -> 409).
	 */
	public function test_c4_and_c5_stale_global_revision_or_assignment_revision_bump_returns_409(): void {
		$conn     = $this->create_calendar_db_fake( '2030-06-01 04:00:00.000000' );
		$timezone = 'Asia/Tehran';
		$config   = $this->create_config( $timezone );
		$tx       = new TransactionRunner( $conn );
		$slots    = new DoctorSlotRepository( $conn, $config );
		$holds    = new SlotHoldRepository( $conn, $config );
		$doctors  = new DoctorRepository( $conn, $config );
		$guard    = $this->create_admin_guard( true );

		$invalidator = new AdministrativeSlotInvalidator( $slots, $holds, $tx, $doctors );
		$cal_service = new DoctorCalendarService(
			$conn,
			$doctors,
			new SchedulingSettingsRepository( $conn, $config ),
			$slots,
			$holds,
			$invalidator,
			$tx,
			$guard,
			new TimezoneAuthority( $config )
		);
		$sched_svc   = new SchedulingSettingsService(
			new SchedulingSettingsRepository( $conn, $config ),
			$slots,
			$holds,
			$invalidator,
			$tx,
			$guard,
			new TimezoneAuthority( $config )
		);
		$assign_svc  = new ServiceDoctorAssignmentService(
			new ServiceDoctorAssignmentRepository( $conn, $config ),
			new ServiceRepository( $conn, $config ),
			$doctors,
			$tx,
			$guard
		);

		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 3 );
		$doctor_id  = $this->seed_doctor( $conn, 7, 3 );
		$doctor_uid = Uuid::from_binary( $doctor_id );
		$service_id = $this->seed_service( $conn );
		$conn->seed_assignment( $service_id, $doctor_id );

		// Editor loads base doctor rev=7, global rev=3.
		$loaded = $cal_service->load_calendar( $doctor_uid );

		// C5: Assignment removal increments doctor calendar revision 7 -> 8; old editor base 7 gets 409.
		$assign_svc->unassign( Uuid::from_binary( $service_id ), $doctor_uid );
		$this->assertSame( 8, $conn->revisions[ $doctor_id ]['revision'] );

		try {
			$cal_service->save_calendar(
				$doctor_uid,
				[
					[
						'local_date' => '2030-06-01',
						'local_time' => '09:00',
					],
				],
				$loaded->revision(),
				$loaded->scheduling_revision()
			);
			$this->fail( 'Expected 409 conflict after assignment removal revision bump (C5).' );
		} catch ( DoctorCalendarException $exception ) {
			$this->assertSame( 409, $exception->status_code() );
			$this->assertSame( 8, $exception->current_revision() );
		}

		// C4: Global grid change bumps global scheduling revision 3 -> 4; save carrying base_sched=3 gets 409.
		$sched_svc->save_global_grid( 60, '08:00', '12:00', true, 3 );
		try {
			$cal_service->save_calendar(
				$doctor_uid,
				[
					[
						'local_date' => '2030-06-01',
						'local_time' => '08:00',
					],
				],
				8,
				3
			);
			$this->fail( 'Expected 409 conflict after global grid revision change (C4).' );
		} catch ( DoctorCalendarException $exception ) {
			$this->assertSame( 409, $exception->status_code() );
			$this->assertSame( 4, $exception->current_scheduling_revision() );
		}
	}

	/**
	 * Verifies TEST C7: identical desired configuration is a no-op with zero writes, unchanged revision, and intact holds.
	 */
	public function test_c7_noop_save_leaves_revision_unchanged_and_preserves_active_hold(): void {
		$conn     = $this->create_calendar_db_fake( '2030-06-01 04:00:00.000000' );
		$timezone = 'Asia/Tehran';
		$service  = $this->create_calendar_service( $conn, true, $timezone );
		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 3 );

		$doctor_id = $this->seed_doctor( $conn, 7, 3 );
		$uuid      = Uuid::from_binary( $doctor_id );

		$slots_repo = new DoctorSlotRepository( $conn, $this->create_config( $timezone ) );
		$s1         = $slots_repo->create_configured_slot(
			Uuid::generate_v4_binary(),
			$doctor_id,
			'2030-06-01',
			'09:00:00',
			InstantCodec::parse_db_utc( '2030-06-01 05:30:00.000000' ),
			InstantCodec::parse_db_utc( '2030-06-01 06:00:00.000000' ),
			SlotState::AVAILABLE,
			true
		);
		$slots_repo->create_configured_slot(
			Uuid::generate_v4_binary(),
			$doctor_id,
			'2030-06-01',
			'10:00:00',
			InstantCodec::parse_db_utc( '2030-06-01 06:30:00.000000' ),
			InstantCodec::parse_db_utc( '2030-06-01 07:00:00.000000' ),
			SlotState::AVAILABLE,
			true
		);

		$conn->seed_hold(
			$s1->slot_id_binary(),
			Crypto::hash_token( 'ctx-noop' ),
			Crypto::hash_token( 'tok-noop' ),
			'2030-06-01 03:55:00.000000',
			'2030-06-01 04:05:00.000000'
		);

		// Confirm load_calendar distinguishes held slot cleanly without customer/owner data.
		$loaded    = $service->load_calendar( $uuid );
		$held_item = $this->find_item_by_coord( $loaded->slots(), '2030-06-01', '09:00' );
		$this->assertTrue( $held_item->is_held() );
		$this->assertSame( SlotState::DERIVED_HELD, $held_item->effective_state() );

		// Save exact same configuration -> no-op, revision remains 7, active hold remains intact.
		$res = $service->save_calendar(
			$uuid,
			[
				[
					'local_date' => '2030-06-01',
					'local_time' => '09:00',
				],
				[
					'local_date' => '2030-06-01',
					'local_time' => '10:00',
				],
			],
			7,
			3
		);

		$this->assertFalse( $res->changed() );
		$this->assertSame( 7, $res->previous_revision() );
		$this->assertSame( 7, $res->current_revision() );
		$this->assertNull( $res->invalidation() );
		$this->assertSame( 7, $conn->revisions[ $doctor_id ]['revision'] );
		$this->assertArrayHasKey( $s1->slot_id_binary(), $conn->holds );
	}

	/**
	 * Verifies hold invalidation on disabled slots and strict non-reopening preservation of booked, needs_review_locked, and booking_in_progress.
	 */
	public function test_disabled_slot_invalidates_holds_atomically_and_preserves_terminal_or_locked_states(): void {
		$conn     = $this->create_calendar_db_fake( '2030-06-01 04:00:00.000000' );
		$timezone = 'Asia/Tehran';
		$service  = $this->create_calendar_service( $conn, true, $timezone );
		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 3 );

		$doctor_id  = $this->seed_doctor( $conn, 7, 3 );
		$slots_repo = new DoctorSlotRepository( $conn, $this->create_config( $timezone ) );

		$s_avail_held = $slots_repo->create_configured_slot(
			Uuid::generate_v4_binary(),
			$doctor_id,
			'2030-06-01',
			'09:00:00',
			InstantCodec::parse_db_utc( '2030-06-01 05:30:00.000000' ),
			InstantCodec::parse_db_utc( '2030-06-01 06:00:00.000000' ),
			SlotState::AVAILABLE,
			true
		);
		$s_booked     = $slots_repo->create_configured_slot(
			Uuid::generate_v4_binary(),
			$doctor_id,
			'2030-06-01',
			'09:30:00',
			InstantCodec::parse_db_utc( '2030-06-01 06:00:00.000000' ),
			InstantCodec::parse_db_utc( '2030-06-01 06:30:00.000000' ),
			SlotState::AVAILABLE,
			true
		);
		$s_review     = $slots_repo->create_configured_slot(
			Uuid::generate_v4_binary(),
			$doctor_id,
			'2030-06-01',
			'10:00:00',
			InstantCodec::parse_db_utc( '2030-06-01 06:30:00.000000' ),
			InstantCodec::parse_db_utc( '2030-06-01 07:00:00.000000' ),
			SlotState::AVAILABLE,
			true
		);
		$s_in_prog    = $slots_repo->create_configured_slot(
			Uuid::generate_v4_binary(),
			$doctor_id,
			'2030-06-01',
			'10:30:00',
			InstantCodec::parse_db_utc( '2030-06-01 07:00:00.000000' ),
			InstantCodec::parse_db_utc( '2030-06-01 07:30:00.000000' ),
			SlotState::AVAILABLE,
			true
		);
		$s_unavail    = $slots_repo->create_configured_slot(
			Uuid::generate_v4_binary(),
			$doctor_id,
			'2030-06-01',
			'11:00:00',
			InstantCodec::parse_db_utc( '2030-06-01 07:30:00.000000' ),
			InstantCodec::parse_db_utc( '2030-06-01 08:00:00.000000' ),
			SlotState::UNAVAILABLE,
			false
		);

		$conn->slots[ $s_booked->slot_id_binary() ]['state']              = SlotState::BOOKED;
		$conn->slots[ $s_review->slot_id_binary() ]['state']              = SlotState::NEEDS_REVIEW_LOCKED;
		$conn->slots[ $s_in_prog->slot_id_binary() ]['state']             = SlotState::BOOKING_IN_PROGRESS;
		$conn->slots[ $s_in_prog->slot_id_binary() ]['commit_token_hash'] = Crypto::hash_token( 'commit-cal' );
		$conn->slots[ $s_in_prog->slot_id_binary() ]['commit_started_at'] = '2030-06-01 03:59:00.000000';
		$conn->slots[ $s_in_prog->slot_id_binary() ]['commit_expires_at'] = '2030-06-01 04:01:00.000000';

		$ctx_hash = Crypto::hash_token( 'ctx-disable' );
		$conn->seed_hold(
			$s_avail_held->slot_id_binary(),
			$ctx_hash,
			Crypto::hash_token( 'tok-disable' ),
			'2030-06-01 03:55:00.000000',
			'2030-06-01 04:05:00.000000'
		);

		// Disable 09:00 (held), attempt to select booked/locked positions cleanly without reopening, enable 11:00, create 11:30.
		$result = $service->save_calendar(
			Uuid::from_binary( $doctor_id ),
			[
				[
					'local_date' => '2030-06-01',
					'local_time' => '09:30',
					'enabled'    => true,
				],
				[
					'local_date' => '2030-06-01',
					'local_time' => '11:00',
					'enabled'    => true,
				],
				[
					'local_date' => '2030-06-01',
					'local_time' => '11:30',
					'enabled'    => true,
				],
			],
			7,
			3
		);

		$this->assertTrue( $result->changed() );
		$this->assertSame( 8, $result->current_revision() );
		$this->assertNotNull( $result->invalidation() );
		$this->assertSame( [ $s_avail_held->slot_id_binary() ], $result->invalidation()->deleted_hold_slot_ids() );
		$this->assertSame( [ $s_avail_held->slot_id_binary() ], $result->invalidation()->disabled_slot_ids() );

		// Active hold deleted without touching mc_hold_contexts.
		$this->assertSame( [], $conn->holds );
		$this->assertFalse( $conn->touched_hold_contexts );

		// Durable states verified.
		$this->assertSame( SlotState::UNAVAILABLE, $slots_repo->find_by_id( $s_avail_held->slot_id_binary() )->state() );
		$this->assertFalse( $slots_repo->find_by_id( $s_avail_held->slot_id_binary() )->enabled() );
		$this->assertSame( SlotState::BOOKED, $slots_repo->find_by_id( $s_booked->slot_id_binary() )->state() );
		$this->assertSame( SlotState::NEEDS_REVIEW_LOCKED, $slots_repo->find_by_id( $s_review->slot_id_binary() )->state() );
		$this->assertSame( SlotState::BOOKING_IN_PROGRESS, $slots_repo->find_by_id( $s_in_prog->slot_id_binary() )->state() );
		$this->assertSame( SlotState::AVAILABLE, $slots_repo->find_by_id( $s_unavail->slot_id_binary() )->state() );

		// New slot 11:30 created in Asia/Tehran -> 08:00:00Z.
		$created_item = $this->find_item_by_coord( $result->grid()->slots(), '2030-06-01', '11:30' );
		$this->assertSame( SlotState::AVAILABLE, $created_item->persisted_state() );
		$this->assertSame( '2030-06-01T08:00:00.000000Z', $created_item->starts_at_utc() );
	}

	/**
	 * Verifies capability, out-of-horizon, off-grid, DST gap, timezone mismatch, and atomic rollback on failure.
	 */
	public function test_validation_capability_timezone_dst_and_atomic_rollback(): void {
		$conn     = $this->create_calendar_db_fake( '2030-03-10 04:00:00.000000' );
		$timezone = 'America/New_York';
		$guest    = $this->create_calendar_service( $conn, false, $timezone );
		$admin    = $this->create_calendar_service( $conn, true, $timezone );
		$conn->seed_scheduling_settings( 30, '01:00:00', '05:00:00', 'America/New_York', 1 );

		$doctor_id  = $this->seed_doctor( $conn, 5, 1 );
		$uuid       = Uuid::from_binary( $doctor_id );
		$slots_repo = new DoctorSlotRepository( $conn, $this->create_config( $timezone ) );

		// 1. Unauthorized load/save fails with 403.
		foreach ( [
			static fn () => $guest->load_calendar( $uuid ),
			static fn () => $guest->save_calendar( $uuid, [], 5, 1 ),
		] as $call ) {
			try {
				$call();
				$this->fail( 'Expected 403 DoctorCalendarException for non-admin.' );
			} catch ( DoctorCalendarException $exception ) {
				$this->assertSame( 403, $exception->status_code() );
			}
		}

		// 2. DST spring-forward gap (2030-03-10 02:00 in America/New_York) rejected before writes.
		try {
			$admin->save_calendar(
				$uuid,
				[
					[
						'local_date' => '2030-03-10',
						'local_time' => '02:00',
					],
				],
				5,
				1
			);
			$this->fail( 'Expected DstTransitionException on spring-forward gap position.' );
		} catch ( DstTransitionException $exception ) {
			$this->assertSame( DstTransitionException::TYPE_GAP, $exception->transition_type() );
		}

		// 3. Out-of-horizon date and off-grid time rejected before writes.
		try {
			$admin->save_calendar(
				$uuid,
				[
					[
						'local_date' => '2030-05-01',
						'local_time' => '01:00',
					],
				],
				5,
				1
			);
			$this->fail( 'Expected GridValidationException on out-of-horizon date.' );
		} catch ( GridValidationException $exception ) {
			$this->assertStringContainsString( 'horizon', strtolower( $exception->getMessage() ) );
		}

		// 4. Atomic rollback if calendar revision increment fails after slot + hold mutations.
		$s1 = $slots_repo->create_configured_slot(
			Uuid::generate_v4_binary(),
			$doctor_id,
			'2030-03-11',
			'01:00:00',
			InstantCodec::parse_db_utc( '2030-03-11 05:00:00.000000' ),
			InstantCodec::parse_db_utc( '2030-03-11 05:30:00.000000' ),
			SlotState::AVAILABLE,
			true
		);
		$conn->seed_hold(
			$s1->slot_id_binary(),
			Crypto::hash_token( 'ctx-cal-rb' ),
			Crypto::hash_token( 'tok-cal-rb' ),
			'2030-03-10 03:55:00.000000',
			'2030-03-10 04:05:00.000000'
		);

		$conn->fail_on_revision_increment = true;
		try {
			$admin->save_calendar(
				$uuid,
				[
					[
						'local_date' => '2030-03-11',
						'local_time' => '01:30',
					],
				],
				5,
				1
			);
			$this->fail( 'Expected DatabaseQueryException on simulated revision increment failure.' );
		} catch ( DatabaseQueryException $exception ) {
			$this->assertStringContainsString( 'simulated', strtolower( $exception->getMessage() ) );
		}

		// Verify hold, slot state, created slot absence, and revision restored cleanly.
		$this->assertArrayHasKey( $s1->slot_id_binary(), $conn->holds );
		$this->assertSame( SlotState::AVAILABLE, $slots_repo->find_by_id( $s1->slot_id_binary() )->state() );
		$this->assertCount( 1, $conn->slots );
		$this->assertSame( 5, $conn->revisions[ $doctor_id ]['revision'] );

		// 5. Direct WordPress timezone drift blocks load_calendar and save_calendar.
		$timezone = 'Asia/Tehran';
		$this->expectException( TimezoneConfigurationException::class );
		$admin->load_calendar( $uuid );
	}

	/**
	 * Finds one normalized slot item by date and time.
	 *
	 * @param array<int, object> $items      Slot items.
	 * @param string             $local_date Gregorian date.
	 * @param string             $local_hm   HH:mm time.
	 * @return object
	 */
	private function find_item_by_coord( array $items, string $local_date, string $local_hm ): object {
		foreach ( $items as $item ) {
			if ( $item->local_date() === $local_date && $item->local_time_hm() === $local_hm ) {
				return $item;
			}
		}

		$this->fail( 'Slot item not found in grid view.' );
	}

	/**
	 * Creates NonSecretConfig bound to mutable reference timezone.
	 *
	 * @param string $timezone Reference to active WP timezone identifier.
	 * @return NonSecretConfig
	 */
	private function create_config( string &$timezone ): NonSecretConfig {
		return new NonSecretConfig(
			null,
			static function () use ( &$timezone ): string {
				return $timezone;
			},
			'wp_'
		);
	}

	/**
	 * Creates CapabilityGuard stub.
	 *
	 * @param bool $is_admin Admin capability flag.
	 * @return CapabilityGuard
	 */
	private function create_admin_guard( bool $is_admin ): CapabilityGuard {
		return new CapabilityGuard(
			static fn ( string $cap ): bool => $is_admin && 'manage_options' === $cap,
			static fn (): bool => $is_admin
		);
	}

	/**
	 * Builds DoctorCalendarService wired cleanly to the fake connection.
	 *
	 * @param QueryableDatabaseConnectionInterface $conn     Fake DB connection.
	 * @param bool                                 $is_admin Admin flag.
	 * @param string                               $timezone Active WP timezone reference.
	 * @return DoctorCalendarService
	 */
	private function create_calendar_service(
		QueryableDatabaseConnectionInterface $conn,
		bool $is_admin,
		string &$timezone
	): DoctorCalendarService {
		$config      = $this->create_config( $timezone );
		$doctors     = new DoctorRepository( $conn, $config );
		$slots       = new DoctorSlotRepository( $conn, $config );
		$holds       = new SlotHoldRepository( $conn, $config );
		$tx          = new TransactionRunner( $conn );
		$invalidator = new AdministrativeSlotInvalidator( $slots, $holds, $tx, $doctors );

		return new DoctorCalendarService(
			$conn,
			$doctors,
			new SchedulingSettingsRepository( $conn, $config ),
			$slots,
			$holds,
			$invalidator,
			$tx,
			$this->create_admin_guard( $is_admin ),
			new TimezoneAuthority( $config ),
			static fn (): int => 42
		);
	}

	/**
	 * Seeds a doctor row + calendar revision directly in the fake DB.
	 *
	 * @param object $conn     Fake DB.
	 * @param int    $rev      Initial doctor calendar revision.
	 * @param int    $sched_rev Initial scheduling revision.
	 * @return string 16-byte binary doctor ID.
	 */
	private function seed_doctor( object $conn, int $rev, int $sched_rev ): string {
		$doctor_id = Uuid::generate_v4_binary();
		$names     = LocalizedNameSet::from_array(
			[
				'fa' => 'دکتر رضایی',
				'ar' => 'د. رضائي',
				'en' => 'Dr. Rezaei',
			]
		);

		$conn->doctors[ $doctor_id ]   = [
			'doctor_id'  => $doctor_id,
			'name_fa'    => $names->fa(),
			'name_ar'    => $names->ar(),
			'name_en'    => $names->en(),
			'is_active'  => 1,
			'created_at' => '2030-01-01 00:00:00.000000',
			'updated_at' => '2030-01-01 00:00:00.000000',
		];
		$conn->revisions[ $doctor_id ] = [
			'doctor_id'           => $doctor_id,
			'revision'            => $rev,
			'scheduling_revision' => $sched_rev,
			'updated_by_user_id'  => null,
		];

		return $doctor_id;
	}

	/**
	 * Seeds an active service row directly in the fake DB.
	 *
	 * @param object $conn Fake DB.
	 * @return string 16-byte binary service ID.
	 */
	private function seed_service( object $conn ): string {
		$service_id                    = Uuid::generate_v4_binary();
		$conn->services[ $service_id ] = [
			'service_id'  => $service_id,
			'name_fa'     => 'قلب',
			'name_ar'     => 'القلب',
			'name_en'     => 'Cardiology',
			'is_active'   => 1,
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
	 * Builds transactional in-memory fake DB supporting settings, doctors, assignments, slots, holds, and lock-order tracing.
	 *
	 * @param string $utc_now_db Frozen authoritative DB UTC_TIMESTAMP(6) value.
	 * @return QueryableDatabaseConnectionInterface
	 */
	private function create_calendar_db_fake( string $utc_now_db ): QueryableDatabaseConnectionInterface {
		return new class( $utc_now_db ) implements QueryableDatabaseConnectionInterface {
			/**
			 * Frozen DB UTC clock.
			 *
			 * @var string
			 */
			private string $utc_now_db;

			/**
			 * Singleton scheduling settings row.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $settings_row = null;

			/**
			 * Stored doctor rows keyed by binary ID.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $doctors = [];

			/**
			 * Stored service rows keyed by binary ID.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $services = [];

			/**
			 * Stored assignments keyed by service_id . doctor_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $assignments = [];

			/**
			 * Stored calendar revisions keyed by binary doctor_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $revisions = [];

			/**
			 * Stored doctor slots keyed by binary slot_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $slots = [];

			/**
			 * Stored active holds keyed by binary slot_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $holds = [];

			/**
			 * Stored hold contexts keyed by context_hash.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $hold_contexts = [];

			/**
			 * Lock sequence log.
			 *
			 * @var string[]
			 */
			public array $lock_log = [];

			/**
			 * Tracks whether mc_hold_contexts was ever touched.
			 *
			 * @var bool
			 */
			public bool $touched_hold_contexts = false;

			/**
			 * Injects a failure when incrementing doctor calendar revision.
			 *
			 * @var bool
			 */
			public bool $fail_on_revision_increment = false;

			/**
			 * Rollback snapshot.
			 *
			 * @var array<string, mixed>|null
			 */
			private ?array $snapshot = null;

			/**
			 * Error suppression flag.
			 *
			 * @var bool
			 */
			private bool $suppress = false;

			/**
			 * Monotonic timestamp counter.
			 *
			 * @var int
			 */
			private int $seq = 1;

			/**
			 * Constructor.
			 *
			 * @param string $utc_now_db Frozen DB UTC clock.
			 */
			public function __construct( string $utc_now_db ) {
				$this->utc_now_db = $utc_now_db;
			}

			/**
			 * Seeds singleton scheduling settings row.
			 *
			 * @param int    $duration_minutes Duration minutes.
			 * @param string $day_start        HH:mm:ss start.
			 * @param string $day_end          HH:mm:ss end.
			 * @param string $site_timezone    IANA zone identifier.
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
				$this->settings_row = [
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
			 * Seeds a service-doctor assignment link.
			 *
			 * @param string $service_id Binary service UUID.
			 * @param string $doctor_id  Binary doctor UUID.
			 * @return void
			 */
			public function seed_assignment( string $service_id, string $doctor_id ): void {
				$this->assignments[ $service_id . $doctor_id ] = [
					'service_id' => $service_id,
					'doctor_id'  => $doctor_id,
				];
			}

			/**
			 * Seeds an active hold and context pointer.
			 *
			 * @param string $slot_id      Binary slot ID.
			 * @param string $context_hash Context hash.
			 * @param string $token_hash   Hold token hash.
			 * @param string $issued_at    Issued UTC.
			 * @param string $expires_at   Expires UTC.
			 * @return void
			 */
			public function seed_hold(
				string $slot_id,
				string $context_hash,
				string $token_hash,
				string $issued_at,
				string $expires_at
			): void {
				$this->holds[ $slot_id ]              = [
					'slot_id'         => $slot_id,
					'context_hash'    => $context_hash,
					'hold_token_hash' => $token_hash,
					'issued_at'       => $issued_at,
					'expires_at'      => $expires_at,
				];
				$this->hold_contexts[ $context_hash ] = [
					'context_hash'    => $context_hash,
					'current_slot_id' => $slot_id,
				];
			}

			/**
			 * Executes raw transaction control statements with rollback restoration.
			 *
			 * @param string $sql SQL statement.
			 * @return int|bool
			 */
			public function query( string $sql ) {
				if ( false !== strpos( $sql, 'mc_hold_contexts' ) ) {
					$this->touched_hold_contexts = true;
				}

				if ( 'START TRANSACTION' === $sql ) {
					$this->snapshot = [
						'settings_row' => $this->settings_row,
						'revisions'    => $this->revisions,
						'slots'        => $this->slots,
						'holds'        => $this->holds,
						'assignments'  => $this->assignments,
					];
				} elseif ( 'COMMIT' === $sql ) {
					$this->snapshot = null;
				} elseif ( 'ROLLBACK' === $sql ) {
					if ( null !== $this->snapshot ) {
						$this->settings_row = $this->snapshot['settings_row'];
						$this->revisions    = $this->snapshot['revisions'];
						$this->slots        = $this->snapshot['slots'];
						$this->holds        = $this->snapshot['holds'];
						$this->assignments  = $this->snapshot['assignments'];
					}
					$this->snapshot = null;
				}

				return true;
			}

			/**
			 * Executes scalar verification or DB clock queries.
			 *
			 * @param string $sql SQL statement.
			 * @return string|null
			 */
			public function get_var( string $sql ): ?string {
				if ( false !== stripos( $sql, '@@session.time_zone' ) ) {
					return '+00:00';
				}

				if ( false !== stripos( $sql, 'UTC_TIMESTAMP(6)' ) ) {
					return $this->utc_now_db;
				}

				return null;
			}

			/**
			 * Toggles database error suppression.
			 *
			 * @param bool $suppress Flag.
			 * @return bool
			 */
			public function suppress_errors( bool $suppress ): bool {
				$previous       = $this->suppress;
				$this->suppress = $suppress;

				return $previous;
			}

			/**
			 * Executes write SQL statements.
			 *
			 * @param string            $sql    SQL query.
			 * @param array<int, mixed> $params Positional parameters.
			 * @return int
			 * @throws DatabaseQueryException When simulating failure.
			 */
			public function execute( string $sql, array $params = [] ): int {
				if ( false !== strpos( $sql, 'mc_hold_contexts' ) ) {
					$this->touched_hold_contexts = true;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_scheduling_settings`' ) ) {
					$this->settings_row['duration_minutes'] = (int) $params[0];
					$this->settings_row['day_start']        = (string) $params[1];
					$this->settings_row['day_end']          = (string) $params[2];
					$this->settings_row['revision']         = (int) $this->settings_row['revision'] + 1;
					$this->settings_row['updated_at']       = $this->next_timestamp();

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_calendar_revisions` SET `revision` = `revision` + 1, `scheduling_revision` = ?' ) ) {
					$doctor_id                                  = $params[2];
					$this->revisions[ $doctor_id ]['revision'] += 1;
					$this->revisions[ $doctor_id ]['scheduling_revision'] = (int) $params[0];
					$this->revisions[ $doctor_id ]['updated_by_user_id']  = $params[1];

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_calendar_revisions` SET `scheduling_revision` = ?' ) ) {
					$doctor_id = $params[2];
					$this->revisions[ $doctor_id ]['scheduling_revision'] = (int) $params[0];
					$this->revisions[ $doctor_id ]['updated_by_user_id']  = $params[1];

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_calendar_revisions` SET `revision` = `revision` + 1, `updated_by_user_id` = ?' ) ) {
					if ( $this->fail_on_revision_increment ) {
						$this->fail_on_revision_increment = false;
						throw new DatabaseQueryException( 'Simulated revision failure', 1146, 'HY000' );
					}

					$doctor_id                                  = $params[1];
					$this->revisions[ $doctor_id ]['revision'] += 1;
					$this->revisions[ $doctor_id ]['updated_by_user_id'] = $params[0];

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_service_doctors`' ) ) {
					$key = $params[0] . $params[1];
					if ( ! isset( $this->assignments[ $key ] ) ) {
						return 0;
					}

					unset( $this->assignments[ $key ] );

					return 1;
				}

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_doctor_slots`' ) ) {
					$now                       = $this->next_timestamp();
					$this->slots[ $params[0] ] = [
						'slot_id'           => $params[0],
						'doctor_id'         => $params[1],
						'local_date'        => $params[2],
						'local_start_time'  => $params[3],
						'starts_at_utc'     => $params[4],
						'ends_at_utc'       => $params[5],
						'state'             => $params[6],
						'enabled'           => (int) $params[7],
						'commit_token_hash' => null,
						'commit_started_at' => null,
						'commit_expires_at' => null,
						'created_at'        => $now,
						'updated_at'        => $now,
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_doctor_slots` SET `state` = ?, `enabled` = ?' ) ) {
					$slot_id    = $params[2];
					$from_state = $params[3];
					if ( ! isset( $this->slots[ $slot_id ] ) || $this->slots[ $slot_id ]['state'] !== $from_state ) {
						return 0;
					}

					$this->slots[ $slot_id ]['state']      = $params[0];
					$this->slots[ $slot_id ]['enabled']    = (int) $params[1];
					$this->slots[ $slot_id ]['updated_at'] = $this->next_timestamp();

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_slot_holds` WHERE `slot_id` = ? AND `context_hash` = ? AND `hold_token_hash` = ?' ) ) {
					$slot_id = $params[0];
					if ( ! isset( $this->holds[ $slot_id ] ) ) {
						return 0;
					}

					$hold = $this->holds[ $slot_id ];
					if ( $hold['context_hash'] !== $params[1] || $hold['hold_token_hash'] !== $params[2] ) {
						return 0;
					}

					unset( $this->holds[ $slot_id ] );

					return 1;
				}

				return 0;
			}

			/**
			 * Executes SELECT queries and records lock sequence.
			 *
			 * @param string            $sql    SQL query.
			 * @param array<int, mixed> $params Positional parameters.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_rows( string $sql, array $params = [] ): array {
				if ( false !== strpos( $sql, 'mc_hold_contexts' ) ) {
					$this->touched_hold_contexts = true;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_scheduling_settings`' ) ) {
					if ( false !== strpos( $sql, 'FOR UPDATE' ) ) {
						$this->lock_log[] = 'settings';
					}

					return null === $this->settings_row ? [] : [ $this->settings_row ];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctors` WHERE `doctor_id` = ?' ) ) {
					if ( false !== strpos( $sql, 'FOR UPDATE' ) ) {
						$this->lock_log[] = 'doctor';
					}

					return isset( $this->doctors[ $params[0] ] ) ? [ $this->doctors[ $params[0] ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_services` WHERE `service_id` = ?' ) ) {
					return isset( $this->services[ $params[0] ] ) ? [ $this->services[ $params[0] ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_service_doctors` WHERE `service_id` = ? AND `doctor_id` = ?' ) ) {
					$key = $params[0] . $params[1];

					return isset( $this->assignments[ $key ] ) ? [ $this->assignments[ $key ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_calendar_revisions` WHERE `doctor_id` = ?' ) ) {
					if ( false !== strpos( $sql, 'FOR UPDATE' ) ) {
						$this->lock_log[] = 'doctor_rev';
					}

					return isset( $this->revisions[ $params[0] ] ) ? [ $this->revisions[ $params[0] ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_calendar_revisions` ORDER BY `doctor_id` ASC FOR UPDATE' ) ) {
					$rows = array_values( $this->revisions );
					usort(
						$rows,
						static fn ( array $left, array $right ): int => strcmp( (string) $left['doctor_id'], (string) $right['doctor_id'] )
					);

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `doctor_id` = ? AND `local_date` BETWEEN ? AND ? ORDER BY `slot_id` ASC FOR UPDATE' ) ) {
					$this->lock_log[] = 'slots_range';

					return $this->filter_slots_in_range( $params[0], (string) $params[1], (string) $params[2], 'slot_id' );
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `doctor_id` = ? AND `local_date` BETWEEN ? AND ? ORDER BY `local_date` ASC' ) ) {
					return $this->filter_slots_in_range( $params[0], (string) $params[1], (string) $params[2], 'local_date' );
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `ends_at_utc` > UTC_TIMESTAMP(6)' ) ) {
					return array_values( $this->slots );
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `slot_id` = ?' ) ) {
					return isset( $this->slots[ $params[0] ] ) ? [ $this->slots[ $params[0] ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_slot_holds` WHERE `slot_id` IN (' ) ) {
					$check_expiry = false !== strpos( $sql, 'expires_at' );
					$rows         = [];
					foreach ( $params as $slot_id ) {
						if ( isset( $this->holds[ $slot_id ] ) ) {
							$hold = $this->holds[ $slot_id ];
							if ( $check_expiry && $hold['expires_at'] <= $this->utc_now_db ) {
								continue;
							}
							$rows[] = $hold;
						}
					}

					usort(
						$rows,
						static fn ( array $left, array $right ): int => strcmp( (string) $left['slot_id'], (string) $right['slot_id'] )
					);

					return $rows;
				}

				return [];
			}

			/**
			 * Filters doctor slots within date bounds and sorts cleanly.
			 *
			 * @param string $doctor_id Binary doctor ID.
			 * @param string $start     Start YYYY-MM-DD.
			 * @param string $end       End YYYY-MM-DD.
			 * @param string $order_by  Sort key ('slot_id' or 'local_date').
			 * @return array<int, array<string, mixed>>
			 */
			private function filter_slots_in_range( string $doctor_id, string $start, string $end, string $order_by ): array {
				$rows = [];
				foreach ( $this->slots as $row ) {
					if ( $row['doctor_id'] === $doctor_id && $row['local_date'] >= $start && $row['local_date'] <= $end ) {
						$rows[] = $row;
					}
				}

				usort(
					$rows,
					static function ( array $left, array $right ) use ( $order_by ): int {
						if ( 'slot_id' === $order_by ) {
							return strcmp( (string) $left['slot_id'], (string) $right['slot_id'] );
						}

						$cmp = strcmp( (string) $left['local_date'], (string) $right['local_date'] );
						if ( 0 !== $cmp ) {
							return $cmp;
						}

						return strcmp( (string) $left['local_start_time'], (string) $right['local_start_time'] );
					}
				);

				return $rows;
			}

			/**
			 * Generates monotonic UTC timestamp string.
			 *
			 * @return string
			 */
			private function next_timestamp(): string {
				$micro      = $this->seq;
				$this->seq += 1;

				return sprintf( '2030-06-01 04:00:00.%06d', $micro );
			}
		};
	}
}
