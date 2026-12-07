<?php
/**
 * Unit tests for private calendar drafts, If-Match CAS, save/delete integration, and 7-day expiry (TEST C6-D5 / IMP-017).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\LocalizedNameSet;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftException;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftRecord;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftRepository;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftSelection;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftService;
use MahanClinic\Booking\Booking\Scheduling\DoctorCalendarException;
use MahanClinic\Booking\Booking\Scheduling\DoctorCalendarService;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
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
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Time\TimezoneConfigurationException;
use MahanClinic\Booking\Support\Uuid;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies TEST C6, D1, D2, D3, D4, D5, canonical selection validation, and atomic save/rollback behavior.
 */
final class CalendarDraftServiceTest extends TestCase {

	/**
	 * Verifies TEST C6: stale draft base gets 409 on save, draft remains private for rebase/discard, and rebase + save deletes only that draft.
	 */
	public function test_c6_stale_draft_save_returns_409_preserves_draft_and_rebase_save_deletes_only_matching_draft(): void {
		$conn     = $this->create_draft_db_fake( '2030-06-01 04:00:00.000000' );
		$timezone = 'Asia/Tehran';
		$conn->seed_scheduling_settings( 30, '09:00:00', '11:00:00', 'Asia/Tehran', 3 );

		$doctor_id   = $this->seed_doctor( $conn, 7, 3 );
		$doctor_uuid = Uuid::from_binary( $doctor_id );

		$user_x    = 42;
		$user_y    = 99;
		$is_admin  = true;
		$service_x = $this->create_draft_service( $conn, $user_x, $is_admin, $timezone );
		$cal_y     = $this->create_calendar_service( $conn, $user_y, $is_admin, $timezone );

		// Owner X starts a draft in Tab 1 (base D7 / sched 3) and a second draft in Tab 2.
		$start_1 = $service_x->start_or_resume_draft( $doctor_uuid );
		$nonce_1 = $start_1->minted_tab_nonce();
		$this->assertNotNull( $nonce_1 );
		$this->assertFalse( $start_1->resumed() );
		$this->assertFalse( $start_1->is_stale() );
		$draft_1 = $start_1->draft();
		$this->assertSame( 7, $draft_1->base_revision() );
		$this->assertSame( 3, $draft_1->base_scheduling_revision() );
		$this->assertSame( 1, $draft_1->draft_revision() );

		$start_2 = $service_x->start_or_resume_draft( $doctor_uuid );
		$nonce_2 = $start_2->minted_tab_nonce();
		$this->assertNotNull( $nonce_2 );
		$draft_2 = $start_2->draft();
		$this->assertNotSame( $draft_1->draft_id(), $draft_2->draft_id() );

		// Owner X edits Draft 1 with If-Match=1 -> draft_revision=2.
		$edited_selection = [
			[
				'local_date' => '2030-06-01',
				'local_time' => '09:00',
				'enabled'    => true,
			],
			[
				'local_date' => '2030-06-01',
				'local_time' => '10:00',
				'enabled'    => true,
			],
		];
		$updated_1        = $service_x->update_draft( $draft_1->draft_id(), $nonce_1, $edited_selection, 1 );
		$this->assertSame( 2, $updated_1->draft_revision() );

		// Admin Y saves D8 concurrently.
		$save_y = $cal_y->save_calendar(
			$doctor_uuid,
			[
				[
					'local_date' => '2030-06-01',
					'local_time' => '09:30',
				],
			],
			7,
			3
		);
		$this->assertSame( 8, $save_y->current_revision() );

		// Owner X attempts to save Draft 1 (base D7) -> 409 calendar_conflict, zero slot writes, Draft 1 preserved.
		$slots_snapshot = $conn->slots;
		try {
			$service_x->save_draft( $draft_1->draft_id(), $nonce_1 );
			$this->fail( 'Expected 409 DoctorCalendarException for stale draft base D7.' );
		} catch ( DoctorCalendarException $exception ) {
			$this->assertSame( 409, $exception->status_code() );
			$this->assertSame( DoctorCalendarException::CODE_CONFLICT, $exception->error_code() );
			$this->assertSame( 8, $exception->current_revision() );
			$this->assertSame( 3, $exception->current_scheduling_revision() );
		}

		$this->assertSame( $slots_snapshot, $conn->slots );
		$this->assertArrayHasKey( $draft_1->draft_id_binary(), $conn->drafts );
		$this->assertArrayHasKey( $draft_2->draft_id_binary(), $conn->drafts );

		// Owner X refreshes/resumes Draft 1 -> marked stale and still private with its selection intact.
		$resumed_stale = $service_x->start_or_resume_draft( $doctor_uuid, $nonce_1 );
		$this->assertTrue( $resumed_stale->resumed() );
		$this->assertTrue( $resumed_stale->is_stale() );
		$this->assertSame( $edited_selection, $resumed_stale->draft()->selection() );

		// Owner X rebases Draft 1 to D8 / sched 3 with If-Match=2 -> draft_revision=3, then saves -> commits D9 and deletes ONLY Draft 1.
		$rebased = $service_x->rebase_draft( $draft_1->draft_id(), $nonce_1, $edited_selection, '"2"', 8, 3 );
		$this->assertSame( 3, $rebased->draft_revision() );
		$this->assertSame( 8, $rebased->base_revision() );

		$save_1 = $service_x->save_draft( $draft_1->draft_id(), $nonce_1 );
		$this->assertTrue( $save_1->changed() );
		$this->assertSame( 9, $save_1->current_revision() );
		$this->assertTrue( $save_1->draft_deleted() );

		$this->assertArrayNotHasKey( $draft_1->draft_id_binary(), $conn->drafts );
		$this->assertArrayHasKey( $draft_2->draft_id_binary(), $conn->drafts );
	}

	/**
	 * Verifies TEST D1: owner+tab creates/edits draft and refreshes before 7 days -> same draft resumed, saved slots untouched.
	 */
	public function test_d1_owner_tab_refresh_resumes_only_matching_draft_without_mutating_saved_slots(): void {
		$conn     = $this->create_draft_db_fake( '2030-06-01 04:00:00.000000' );
		$timezone = 'Asia/Tehran';
		$conn->seed_scheduling_settings( 30, '09:00:00', '11:00:00', 'Asia/Tehran', 1 );

		$doctor_id   = $this->seed_doctor( $conn, 4, 1 );
		$doctor_uuid = Uuid::from_binary( $doctor_id );

		// Seed an off-grid preserved booked slot to verify start_or_resume_draft excludes off-grid rows from draft selection.
		$slots_repo = new DoctorSlotRepository( $conn, $this->create_config( $timezone ) );
		$off_grid   = $slots_repo->create_configured_slot(
			Uuid::generate_v4_binary(),
			$doctor_id,
			'2030-06-01',
			'09:15:00',
			InstantCodec::parse_db_utc( '2030-06-01 05:45:00.000000' ),
			InstantCodec::parse_db_utc( '2030-06-01 06:15:00.000000' ),
			SlotState::AVAILABLE,
			true
		);
		$conn->slots[ $off_grid->slot_id_binary() ]['state'] = SlotState::BOOKED;

		$owner_id = 42;
		$is_admin = true;
		$service  = $this->create_draft_service( $conn, $owner_id, $is_admin, $timezone );
		$cal_svc  = $this->create_calendar_service( $conn, $owner_id, $is_admin, $timezone );

		$started   = $service->start_or_resume_draft( $doctor_uuid );
		$tab_nonce = $started->minted_tab_nonce();
		$this->assertNotNull( $tab_nonce );
		$this->assertFalse( $started->resumed() );

		// Off-grid booked slot 09:15 must not be in initial canonical selection, while on-grid slots are present.
		foreach ( $started->draft()->selection() as $entry ) {
			$this->assertNotSame( '09:15', $entry['local_time'] );
		}

		// Edit draft; saved calendar and slots remain completely unchanged.
		$slots_before = $conn->slots;
		$desired      = [
			[
				'local_date' => '2030-06-01',
				'local_time' => '10:00',
				'enabled'    => true,
			],
		];
		$updated      = $service->update_draft( $started->draft()->draft_id(), $tab_nonce, $desired, 1 );
		$this->assertSame( 2, $updated->draft_revision() );
		$this->assertSame( $slots_before, $conn->slots );
		$this->assertSame( 4, $conn->revisions[ $doctor_id ]['revision'] );

		// Advance clock by 6 days 23 hours (still before 7-day idle expiry) and refresh.
		$conn->set_utc_now( '2030-06-08 03:00:00.000000' );
		$resumed = $service->start_or_resume_draft( $doctor_uuid, $tab_nonce );
		$this->assertTrue( $resumed->resumed() );
		$this->assertNull( $resumed->minted_tab_nonce() );
		$this->assertSame( $started->draft()->draft_id(), $resumed->draft()->draft_id() );
		$this->assertSame( 2, $resumed->draft()->draft_revision() );
		$this->assertSame( $desired, $resumed->draft()->selection() );

		// Public/saved load_calendar never reflects draft edits and never exposes draft data.
		$saved_grid = $cal_svc->load_calendar( $doctor_uuid )->to_array();
		$this->assertArrayNotHasKey( 'draft', $saved_grid );
		$this->assertArrayNotHasKey( 'drafts', $saved_grid );
		foreach ( $saved_grid['slots'] as $cell ) {
			if ( '2030-06-01' === $cell['local_date'] && '10:00' === $cell['local_time'] ) {
				$this->assertFalse( $cell['enabled'] );
			}
		}
	}

	/**
	 * Verifies TEST D2: navigate-away discard deletes only matching draft; preserve retains it; neither changes slots.
	 */
	public function test_d2_dirty_draft_discard_vs_preserve_isolation_without_slot_changes(): void {
		$conn     = $this->create_draft_db_fake( '2030-06-01 04:00:00.000000' );
		$timezone = 'Asia/Tehran';
		$conn->seed_scheduling_settings( 30, '09:00:00', '11:00:00', 'Asia/Tehran', 1 );

		$doctor_id   = $this->seed_doctor( $conn, 2, 1 );
		$doctor_uuid = Uuid::from_binary( $doctor_id );

		$owner_id = 42;
		$is_admin = true;
		$service  = $this->create_draft_service( $conn, $owner_id, $is_admin, $timezone );

		// Run 1: Tab A & Tab B both have dirty drafts; discard Tab A -> only Tab A deleted, Tab B & slots untouched.
		$tab_a = $service->start_or_resume_draft( $doctor_uuid );
		$tab_b = $service->start_or_resume_draft( $doctor_uuid );
		$service->update_draft(
			$tab_a->draft()->draft_id(),
			(string) $tab_a->minted_tab_nonce(),
			[
				[
					'local_date' => '2030-06-01',
					'local_time' => '09:00',
				],
			],
			1
		);
		$service->update_draft(
			$tab_b->draft()->draft_id(),
			(string) $tab_b->minted_tab_nonce(),
			[
				[
					'local_date' => '2030-06-01',
					'local_time' => '09:30',
				],
			],
			1
		);

		$slots_snapshot = $conn->slots;
		$service->discard_draft( $tab_a->draft()->draft_id(), (string) $tab_a->minted_tab_nonce() );

		$this->assertArrayNotHasKey( $tab_a->draft()->draft_id_binary(), $conn->drafts );
		$this->assertArrayHasKey( $tab_b->draft()->draft_id_binary(), $conn->drafts );
		$this->assertSame( $slots_snapshot, $conn->slots );
		$this->assertSame( 2, $conn->revisions[ $doctor_id ]['revision'] );

		// Run 2: Preserve choice on Tab B retains its dirty draft across navigation/reopen without changing slots.
		$reopened_b = $service->start_or_resume_draft( $doctor_uuid, (string) $tab_b->minted_tab_nonce() );
		$this->assertTrue( $reopened_b->resumed() );
		$this->assertSame( $tab_b->draft()->draft_id(), $reopened_b->draft()->draft_id() );
		$this->assertSame(
			[
				[
					'local_date' => '2030-06-01',
					'local_time' => '09:30',
					'enabled'    => true,
				],
			],
			$reopened_b->draft()->selection()
		);
		$this->assertSame( $slots_snapshot, $conn->slots );
	}

	/**
	 * Verifies TEST D3: same owner with two tab nonces gets two distinct rows and stale same-tab If-Match gets 409 draft_conflict.
	 */
	public function test_d3_same_owner_two_tabs_distinct_rows_and_if_match_cas_conflict(): void {
		$conn     = $this->create_draft_db_fake( '2030-06-01 04:00:00.000000' );
		$timezone = 'Asia/Tehran';
		$conn->seed_scheduling_settings( 30, '09:00:00', '11:00:00', 'Asia/Tehran', 1 );

		$doctor_id   = $this->seed_doctor( $conn, 5, 1 );
		$doctor_uuid = Uuid::from_binary( $doctor_id );

		$owner_id = 42;
		$is_admin = true;
		$service  = $this->create_draft_service( $conn, $owner_id, $is_admin, $timezone );

		$nonce_1 = Crypto::generate_token();
		$nonce_2 = Crypto::generate_token();

		$tab_1 = $service->start_or_resume_draft( $doctor_uuid, $nonce_1 );
		$tab_2 = $service->start_or_resume_draft( $doctor_uuid, $nonce_2 );

		$this->assertCount( 2, $conn->drafts );
		$this->assertNotSame( $tab_1->draft()->draft_id(), $tab_2->draft()->draft_id() );

		// Edit Tab 1 -> draft_revision becomes 2.
		$sel_1     = [
			[
				'local_date' => '2030-06-01',
				'local_time' => '09:00',
				'enabled'    => true,
			],
		];
		$updated_1 = $service->update_draft( $tab_1->draft()->draft_id(), $nonce_1, $sel_1, '1' );
		$this->assertSame( 2, $updated_1->draft_revision() );

		// Edit Tab 2 -> draft_revision becomes 2 independently; Tab 1 unaffected.
		$sel_2     = [
			[
				'local_date' => '2030-06-01',
				'local_time' => '10:30',
				'enabled'    => true,
			],
		];
		$updated_2 = $service->update_draft( $tab_2->draft()->draft_id(), $nonce_2, $sel_2, 'W/"1"' );
		$this->assertSame( 2, $updated_2->draft_revision() );
		$this->assertSame( $sel_1, $service->load_draft( $tab_1->draft()->draft_id(), $nonce_1 )->selection() );

		// Cross-tab access (Tab 1 draft ID with Tab 2 nonce) fails with 404.
		try {
			$service->load_draft( $tab_1->draft()->draft_id(), $nonce_2 );
			$this->fail( 'Expected 404 CalendarDraftException for cross-tab draft access.' );
		} catch ( CalendarDraftException $exception ) {
			$this->assertSame( 404, $exception->status_code() );
			$this->assertSame( CalendarDraftException::CODE_NOT_FOUND, $exception->error_code() );
		}

		// Stale same-tab autosave (If-Match=1 when draft_revision=2) fails with 409 draft_conflict and preserves revision 2.
		try {
			$service->update_draft(
				$tab_1->draft()->draft_id(),
				$nonce_1,
				[
					[
						'local_date' => '2030-06-01',
						'local_time' => '10:00',
					],
				],
				1
			);
			$this->fail( 'Expected 409 CalendarDraftException for stale draft_revision If-Match.' );
		} catch ( CalendarDraftException $exception ) {
			$this->assertSame( 409, $exception->status_code() );
			$this->assertSame( CalendarDraftException::CODE_DRAFT_CONFLICT, $exception->error_code() );
			$this->assertSame( 2, $exception->current_draft_revision() );
			$this->assertArrayNotHasKey( 'tab_nonce_hash', $exception->to_conflict_array() );
		}

		$reloaded_1 = $service->load_draft( $tab_1->draft()->draft_id(), $nonce_1 );
		$this->assertSame( 2, $reloaded_1->draft_revision() );
		$this->assertSame( $sel_1, $reloaded_1->selection() );
	}

	/**
	 * Verifies TEST D4: two administrators cannot read/update/discard/save each other's drafts even with draft ID + raw token; revoked capability is denied.
	 */
	public function test_d4_two_administrators_strict_isolation_and_capability_revocation(): void {
		$conn     = $this->create_draft_db_fake( '2030-06-01 04:00:00.000000' );
		$timezone = 'Asia/Tehran';
		$conn->seed_scheduling_settings( 30, '09:00:00', '11:00:00', 'Asia/Tehran', 1 );

		$doctor_id   = $this->seed_doctor( $conn, 1, 1 );
		$doctor_uuid = Uuid::from_binary( $doctor_id );

		$user_id   = 42;
		$is_admin  = true;
		$draft_svc = $this->create_draft_service( $conn, $user_id, $is_admin, $timezone );
		$cal_svc   = $this->create_calendar_service( $conn, $user_id, $is_admin, $timezone );

		// Admin 1 (user 42) creates and edits a draft.
		$nonce_1 = Crypto::generate_token();
		$start_1 = $draft_svc->start_or_resume_draft( $doctor_uuid, $nonce_1 );
		$draft_1 = $start_1->draft();
		$draft_svc->update_draft(
			$draft_1->draft_id(),
			$nonce_1,
			[
				[
					'local_date' => '2030-06-01',
					'local_time' => '09:00',
				],
			],
			1
		);

		// Switch to Admin 2 (user 99). Admin 2 has Admin 1's exact draft_id and raw tab nonce.
		$user_id = 99;
		foreach ( [
			static fn () => $draft_svc->load_draft( $draft_1->draft_id(), $nonce_1 ),
			static fn () => $draft_svc->update_draft( $draft_1->draft_id(), $nonce_1, [], 2 ),
			static fn () => $draft_svc->discard_draft( $draft_1->draft_id(), $nonce_1 ),
			static fn () => $draft_svc->save_draft( $draft_1->draft_id(), $nonce_1 ),
		] as $cross_admin_call ) {
			try {
				$cross_admin_call();
				$this->fail( 'Expected 404 CalendarDraftException for cross-administrator draft access.' );
			} catch ( CalendarDraftException $exception ) {
				$this->assertSame( 404, $exception->status_code() );
				$this->assertSame( CalendarDraftException::CODE_NOT_FOUND, $exception->error_code() );
			}
		}

		// Admin 2 calling start_or_resume_draft even with the same nonce string creates Admin 2's own separate row.
		$start_2 = $draft_svc->start_or_resume_draft( $doctor_uuid, $nonce_1 );
		$this->assertFalse( $start_2->resumed() );
		$this->assertNotSame( $draft_1->draft_id(), $start_2->draft()->draft_id() );
		$this->assertCount( 2, $conn->drafts );

		// Admin calendar load contains neither draft.
		$grid_array = $cal_svc->load_calendar( $doctor_uuid )->to_array();
		$this->assertArrayNotHasKey( 'draft', $grid_array );
		$this->assertArrayNotHasKey( 'drafts', $grid_array );

		// Revoke manage_options from Admin 1 -> all draft operations fail with 403 forbidden.
		$user_id  = 42;
		$is_admin = false;
		foreach ( [
			static fn () => $draft_svc->start_or_resume_draft( $doctor_uuid, $nonce_1 ),
			static fn () => $draft_svc->load_draft( $draft_1->draft_id(), $nonce_1 ),
			static fn () => $draft_svc->update_draft( $draft_1->draft_id(), $nonce_1, [], 2 ),
			static fn () => $draft_svc->discard_draft( $draft_1->draft_id(), $nonce_1 ),
			static fn () => $draft_svc->save_draft( $draft_1->draft_id(), $nonce_1 ),
		] as $revoked_call ) {
			try {
				$revoked_call();
				$this->fail( 'Expected 403 forbidden when manage_options is revoked.' );
			} catch ( CalendarDraftException $exception ) {
				$this->assertSame( 403, $exception->status_code() );
				$this->assertSame( CalendarDraftException::CODE_FORBIDDEN, $exception->error_code() );
			} catch ( DoctorCalendarException $exception ) {
				$this->assertSame( 403, $exception->status_code() );
				$this->assertSame( DoctorCalendarException::CODE_FORBIDDEN, $exception->error_code() );
			}
		}
	}

	/**
	 * Verifies TEST D5: 7-day expiry blocks access, double-run cleanup is idempotent without touching valid drafts or slots, and resume creates a fresh draft.
	 */
	public function test_d5_seven_day_expiry_cleanup_idempotence_and_fresh_resume(): void {
		$conn     = $this->create_draft_db_fake( '2030-06-01 04:00:00.000000' );
		$timezone = 'Asia/Tehran';
		$conn->seed_scheduling_settings( 30, '09:00:00', '11:00:00', 'Asia/Tehran', 1 );

		$doctor_id   = $this->seed_doctor( $conn, 3, 1 );
		$doctor_uuid = Uuid::from_binary( $doctor_id );

		$user_id  = 42;
		$is_admin = true;
		$service  = $this->create_draft_service( $conn, $user_id, $is_admin, $timezone );

		// Draft 1 created at 2030-06-01 04:00 -> expires 2030-06-08 04:00.
		$nonce_1 = Crypto::generate_token();
		$draft_1 = $service->start_or_resume_draft( $doctor_uuid, $nonce_1 )->draft();
		$this->assertSame( '2030-06-08T04:00:00.000000Z', InstantCodec::format_api_utc( $draft_1->expires_at() ) );

		// Draft 2 updated on day 3 (2030-06-04 04:00) -> expiry refreshes to 2030-06-11 04:00.
		$nonce_2 = Crypto::generate_token();
		$draft_2 = $service->start_or_resume_draft( $doctor_uuid, $nonce_2 )->draft();
		$conn->set_utc_now( '2030-06-04 04:00:00.000000' );
		$draft_2 = $service->update_draft(
			$draft_2->draft_id(),
			$nonce_2,
			[
				[
					'local_date' => '2030-06-05',
					'local_time' => '09:00',
				],
			],
			1
		);
		$this->assertSame( '2030-06-11T04:00:00.000000Z', InstantCodec::format_api_utc( $draft_2->expires_at() ) );

		// Move DB clock to exact expiry boundary of Draft 1 (2030-06-08 04:00:00.000000).
		$conn->set_utc_now( '2030-06-08 04:00:00.000000' );

		// Even before cleanup runs, expired Draft 1 cannot be loaded, updated, or saved.
		try {
			$service->load_draft( $draft_1->draft_id(), $nonce_1 );
			$this->fail( 'Expected 404 for expired draft at boundary.' );
		} catch ( CalendarDraftException $exception ) {
			$this->assertSame( 404, $exception->status_code() );
		}

		// Run bounded cleanup twice: first removes only Draft 1 (Draft 2 & slots untouched); second is a 0-row no-op.
		$slots_snapshot = $conn->slots;
		$this->assertSame( 1, $service->cleanup_expired_drafts( 100 ) );
		$this->assertSame( 0, $service->cleanup_expired_drafts( 100 ) );
		$this->assertArrayNotHasKey( $draft_1->draft_id_binary(), $conn->drafts );
		$this->assertArrayHasKey( $draft_2->draft_id_binary(), $conn->drafts );
		$this->assertSame( $slots_snapshot, $conn->slots );

		// Reopening Tab 1 after expiry creates a fresh draft from the saved calendar.
		$recreated = $service->start_or_resume_draft( $doctor_uuid, $nonce_1 );
		$this->assertFalse( $recreated->resumed() );
		$this->assertNotSame( $draft_1->draft_id(), $recreated->draft()->draft_id() );
		$this->assertSame( 1, $recreated->draft()->draft_revision() );
		$this->assertSame( $slots_snapshot, $conn->slots );

		// Also verify resume when expired row has NOT been cleaned up yet still replaces it cleanly without duplicate-key error.
		$conn->set_utc_now( '2030-06-16 04:00:00.000000' );
		$recreated_without_cleanup = $service->start_or_resume_draft( $doctor_uuid, $nonce_1 );
		$this->assertFalse( $recreated_without_cleanup->resumed() );
		$this->assertNotSame( $recreated->draft()->draft_id(), $recreated_without_cleanup->draft()->draft_id() );
	}

	/**
	 * Verifies no-op draft save deletes matching draft, direct save_calendar draft deletion, atomic rollback preservation, and selection/DTO safety.
	 */
	public function test_noop_save_rollback_preservation_and_selection_privacy_validation(): void {
		$conn     = $this->create_draft_db_fake( '2030-06-01 04:00:00.000000' );
		$timezone = 'Asia/Tehran';
		$conn->seed_scheduling_settings( 30, '09:00:00', '10:30:00', 'Asia/Tehran', 1 );

		$doctor_id   = $this->seed_doctor( $conn, 7, 1 );
		$doctor_uuid = Uuid::from_binary( $doctor_id );

		$user_id   = 42;
		$is_admin  = true;
		$draft_svc = $this->create_draft_service( $conn, $user_id, $is_admin, $timezone );
		$cal_svc   = $this->create_calendar_service( $conn, $user_id, $is_admin, $timezone );

		// 1. No-op draft save keeps calendar revision 7 and deletes only that draft.
		$nonce_1 = Crypto::generate_token();
		$draft_1 = $draft_svc->start_or_resume_draft( $doctor_uuid, $nonce_1 )->draft();
		$noop    = $draft_svc->save_draft( $draft_1->draft_id(), $nonce_1 );
		$this->assertFalse( $noop->changed() );
		$this->assertSame( 7, $noop->current_revision() );
		$this->assertTrue( $noop->draft_deleted() );
		$this->assertArrayNotHasKey( $draft_1->draft_id_binary(), $conn->drafts );

		// 2. Rollback during save_calendar_from_draft preserves the draft atomically.
		$nonce_2 = Crypto::generate_token();
		$draft_2 = $draft_svc->start_or_resume_draft( $doctor_uuid, $nonce_2 )->draft();
		$draft_svc->update_draft(
			$draft_2->draft_id(),
			$nonce_2,
			[
				[
					'local_date' => '2030-06-01',
					'local_time' => '09:00',
				],
			],
			1
		);
		$conn->fail_on_revision_increment = true;
		try {
			$draft_svc->save_draft( $draft_2->draft_id(), $nonce_2 );
			$this->fail( 'Expected DatabaseQueryException during simulated failure.' );
		} catch ( DatabaseQueryException $exception ) {
			$this->assertStringContainsString( 'simulated', strtolower( $exception->getMessage() ) );
		}
		$this->assertArrayHasKey( $draft_2->draft_id_binary(), $conn->drafts );
		$this->assertSame( 7, $conn->revisions[ $doctor_id ]['revision'] );

		// 3. Direct DoctorCalendarService::save_calendar with draft_id + tab_nonce deletes matching draft on success.
		$res = $cal_svc->save_calendar(
			$doctor_uuid,
			[
				[
					'local_date' => '2030-06-01',
					'local_time' => '09:00',
				],
			],
			7,
			1,
			$draft_2->draft_id(),
			$nonce_2
		);
		$this->assertTrue( $res->changed() );
		$this->assertSame( 8, $res->current_revision() );
		$this->assertTrue( $res->draft_deleted() );
		$this->assertArrayNotHasKey( $draft_2->draft_id_binary(), $conn->drafts );

		// 4. Rejects customer/hold extra keys, invalid If-Match headers, and never serializes tab_nonce_hash.
		$nonce_3 = Crypto::generate_token();
		$start_3 = $draft_svc->start_or_resume_draft( $doctor_uuid, $nonce_3 );
		$dto     = $start_3->draft()->to_array();
		$this->assertArrayNotHasKey( 'tab_nonce_hash', $dto );
		$this->assertArrayNotHasKey( 'minted_tab_nonce', $start_3->to_array() );

		foreach ( [ '', '*', '0', '-2', '"1', '1"', 'abc', null ] as $bad_if_match ) {
			try {
				$draft_svc->update_draft( $start_3->draft()->draft_id(), $nonce_3, [], $bad_if_match );
				$this->fail( 'Expected invalid_if_match CalendarDraftException.' );
			} catch ( CalendarDraftException $exception ) {
				$this->assertSame( 400, $exception->status_code() );
				$this->assertSame( CalendarDraftException::CODE_INVALID_IF_MATCH, $exception->error_code() );
			}
		}

		try {
			CalendarDraftSelection::normalize_and_encode(
				[
					[
						'local_date' => '2030-06-01',
						'local_time' => '09:00',
						'enabled'    => true,
						'mobile'     => '+989120000000',
					],
				]
			);
			$this->fail( 'Expected CalendarDraftException when customer/extra field is supplied.' );
		} catch ( CalendarDraftException $exception ) {
			$this->assertSame( 400, $exception->status_code() );
		}
	}

	/**
	 * Verifies tab-only save cleanup, cross-owner draft_id protection on save_calendar, migration helpers, and timezone mismatch gating.
	 */
	public function test_repository_migration_helpers_tab_only_cleanup_and_timezone_gate(): void {
		$conn     = $this->create_draft_db_fake( '2030-06-01 04:00:00.000000' );
		$timezone = 'Asia/Tehran';
		$conn->seed_scheduling_settings( 30, '09:00:00', '10:30:00', 'Asia/Tehran', 1 );

		$doctor_id   = $this->seed_doctor( $conn, 2, 1 );
		$doctor_uuid = Uuid::from_binary( $doctor_id );

		$user_id   = 42;
		$is_admin  = true;
		$config    = $this->create_config( $timezone );
		$repo      = new CalendarDraftRepository( $conn, $config );
		$draft_svc = $this->create_draft_service( $conn, $user_id, $is_admin, $timezone );
		$cal_svc   = $this->create_calendar_service( $conn, $user_id, $is_admin, $timezone );

		// 1. Admin 1 creates draft in Tab 1; Admin 2 creates draft in Tab 2.
		$nonce_1 = Crypto::generate_token();
		$draft_1 = $draft_svc->start_or_resume_draft( $doctor_uuid, $nonce_1 )->draft();

		$user_id = 99;
		$nonce_2 = Crypto::generate_token();
		$draft_2 = $draft_svc->start_or_resume_draft( $doctor_uuid, $nonce_2 )->draft();

		$this->assertSame( 2, $repo->count_unexpired() );

		// 2. save_calendar rejects draft_uuid without tab_nonce.
		$user_id = 42;
		try {
			$cal_svc->save_calendar( $doctor_uuid, [], 2, 1, $draft_1->draft_id(), null );
			$this->fail( 'Expected DoctorCalendarException when draft_uuid is passed without tab_nonce.' );
		} catch ( DoctorCalendarException $exception ) {
			$this->assertSame( 400, $exception->status_code() );
		}

		// 3. Admin 1 passing Admin 2's draft_id with Admin 1's nonce does NOT delete Admin 2's draft.
		$cross_save = $cal_svc->save_calendar(
			$doctor_uuid,
			[
				[
					'local_date' => '2030-06-01',
					'local_time' => '09:00',
				],
			],
			2,
			1,
			$draft_2->draft_id(),
			$nonce_1
		);
		$this->assertFalse( $cross_save->draft_deleted() );
		$this->assertArrayHasKey( $draft_2->draft_id_binary(), $conn->drafts );
		$this->assertArrayHasKey( $draft_1->draft_id_binary(), $conn->drafts );

		// 4. Passing tab_nonce without draft_id cleans up only matching (owner, doctor, tab_nonce).
		$tab_save = $cal_svc->save_calendar(
			$doctor_uuid,
			[
				[
					'local_date' => '2030-06-01',
					'local_time' => '09:30',
				],
			],
			3,
			1,
			null,
			$nonce_1
		);
		$this->assertTrue( $tab_save->draft_deleted() );
		$this->assertArrayNotHasKey( $draft_1->draft_id_binary(), $conn->drafts );
		$this->assertArrayHasKey( $draft_2->draft_id_binary(), $conn->drafts );
		$this->assertSame( 1, $repo->count_unexpired() );

		// 5. Timezone mismatch gate blocks start/load/update, while migration helper deletes all drafts.
		$timezone = 'Europe/Berlin';
		try {
			$user_id = 99;
			$draft_svc->load_draft( $draft_2->draft_id(), $nonce_2 );
			$this->fail( 'Expected TimezoneConfigurationException when WP timezone drifts.' );
		} catch ( TimezoneConfigurationException $exception ) {
			$this->assertNotEmpty( $exception->getMessage() );
		}

		$this->assertSame( 1, $repo->delete_all_for_timezone_migration() );
		$this->assertSame( 0, $repo->count_unexpired() );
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
	 * Creates CapabilityGuard stub bound to mutable admin flag.
	 *
	 * @param bool $is_admin Mutable admin capability flag reference.
	 * @return CapabilityGuard
	 */
	private function create_admin_guard( bool &$is_admin ): CapabilityGuard {
		return new CapabilityGuard(
			static function ( string $cap ) use ( &$is_admin ): bool {
				return $is_admin && 'manage_options' === $cap;
			},
			static function () use ( &$is_admin ): bool {
				return $is_admin;
			}
		);
	}

	/**
	 * Builds DoctorCalendarService wired with CalendarDraftRepository.
	 *
	 * @param QueryableDatabaseConnectionInterface $conn     Fake DB.
	 * @param int                                  $user_id  Mutable acting admin user ID reference.
	 * @param bool                                 $is_admin Mutable admin flag reference.
	 * @param string                               $timezone Mutable active WP timezone reference.
	 * @return DoctorCalendarService
	 */
	private function create_calendar_service(
		QueryableDatabaseConnectionInterface $conn,
		int &$user_id,
		bool &$is_admin,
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
			static function () use ( &$user_id ): int {
				return $user_id;
			},
			null,
			new CalendarDraftRepository( $conn, $config )
		);
	}

	/**
	 * Builds CalendarDraftService wired to the fake connection and DoctorCalendarService.
	 *
	 * @param QueryableDatabaseConnectionInterface $conn     Fake DB.
	 * @param int                                  $user_id  Mutable acting admin user ID reference.
	 * @param bool                                 $is_admin Mutable admin flag reference.
	 * @param string                               $timezone Mutable active WP timezone reference.
	 * @return CalendarDraftService
	 */
	private function create_draft_service(
		QueryableDatabaseConnectionInterface $conn,
		int &$user_id,
		bool &$is_admin,
		string &$timezone
	): CalendarDraftService {
		$config = $this->create_config( $timezone );
		$drafts = new CalendarDraftRepository( $conn, $config );
		$cal    = $this->create_calendar_service( $conn, $user_id, $is_admin, $timezone );

		return new CalendarDraftService(
			$conn,
			$drafts,
			$cal,
			new SchedulingSettingsRepository( $conn, $config ),
			new TransactionRunner( $conn ),
			$this->create_admin_guard( $is_admin ),
			new TimezoneAuthority( $config ),
			static function () use ( &$user_id ): int {
				return $user_id;
			}
		);
	}

	/**
	 * Seeds a doctor row + calendar revision directly in the fake DB.
	 *
	 * @param object $conn      Fake DB.
	 * @param int    $rev       Initial doctor calendar revision.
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
	 * Builds transactional in-memory fake DB supporting mc_calendar_drafts, settings, doctors, revisions, slots, holds, and clock advancement.
	 *
	 * @param string $utc_now_db Initial frozen DB UTC_TIMESTAMP(6) value.
	 * @return QueryableDatabaseConnectionInterface
	 */
	private function create_draft_db_fake( string $utc_now_db ): QueryableDatabaseConnectionInterface {
		return new class( $utc_now_db ) implements QueryableDatabaseConnectionInterface {
			/**
			 * Authoritative DB UTC clock.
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
			 * Stored private drafts keyed by binary draft_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $drafts = [];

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
			 * Constructor.
			 *
			 * @param string $utc_now_db Initial frozen DB UTC clock.
			 */
			public function __construct( string $utc_now_db ) {
				$this->utc_now_db = $utc_now_db;
			}

			/**
			 * Advances/sets DB UTC_TIMESTAMP(6) clock.
			 *
			 * @param string $utc_now_db UTC DATETIME(6) string.
			 * @return void
			 */
			public function set_utc_now( string $utc_now_db ): void {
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
			 * Executes raw transaction control statements with rollback restoration.
			 *
			 * @param string $sql SQL statement.
			 * @return int|bool
			 */
			public function query( string $sql ) {
				if ( 'START TRANSACTION' === $sql ) {
					$this->snapshot = [
						'settings_row' => $this->settings_row,
						'revisions'    => $this->revisions,
						'slots'        => $this->slots,
						'holds'        => $this->holds,
						'drafts'       => $this->drafts,
					];
				} elseif ( 'COMMIT' === $sql ) {
					$this->snapshot = null;
				} elseif ( 'ROLLBACK' === $sql ) {
					if ( null !== $this->snapshot ) {
						$this->settings_row = $this->snapshot['settings_row'];
						$this->revisions    = $this->snapshot['revisions'];
						$this->slots        = $this->snapshot['slots'];
						$this->holds        = $this->snapshot['holds'];
						$this->drafts       = $this->snapshot['drafts'];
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
			 * @throws DatabaseQueryException When simulating failure or unique-key violation.
			 */
			public function execute( string $sql, array $params = [] ): int {
				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_calendar_drafts`' ) ) {
					$owner = (int) $params[2];
					$doc   = (string) $params[1];
					$hash  = (string) $params[3];

					foreach ( $this->drafts as $existing ) {
						if ( (int) $existing['owner_user_id'] === $owner && $existing['doctor_id'] === $doc && $existing['tab_nonce_hash'] === $hash ) {
							throw new DatabaseQueryException( 'Duplicate entry for owner_doctor_tab', 1062, '23000' );
						}
					}

					$expires_at                          = $this->add_days_utc( $this->utc_now_db, (int) $params[7] );
					$this->drafts[ (string) $params[0] ] = [
						'draft_id'                 => $params[0],
						'doctor_id'                => $params[1],
						'owner_user_id'            => $owner,
						'tab_nonce_hash'           => $hash,
						'base_revision'            => (int) $params[4],
						'base_scheduling_revision' => (int) $params[5],
						'draft_revision'           => 1,
						'selection_json'           => (string) $params[6],
						'created_at'               => $this->utc_now_db,
						'updated_at'               => $this->utc_now_db,
						'expires_at'               => $expires_at,
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_calendar_drafts` SET `selection_json` = ?' ) ) {
					$draft_id  = (string) $params[4];
					$owner_id  = (int) $params[5];
					$hash      = (string) $params[6];
					$draft_rev = (int) $params[7];

					if ( ! isset( $this->drafts[ $draft_id ] ) ) {
						return 0;
					}

					$row = $this->drafts[ $draft_id ];
					if ( (int) $row['owner_user_id'] !== $owner_id
						|| $row['tab_nonce_hash'] !== $hash
						|| (int) $row['draft_revision'] !== $draft_rev
						|| $row['expires_at'] <= $this->utc_now_db
					) {
						return 0;
					}

					$this->drafts[ $draft_id ]['selection_json']           = (string) $params[0];
					$this->drafts[ $draft_id ]['base_revision']            = (int) $params[1];
					$this->drafts[ $draft_id ]['base_scheduling_revision'] = (int) $params[2];
					$this->drafts[ $draft_id ]['draft_revision']           = (int) $row['draft_revision'] + 1;
					$this->drafts[ $draft_id ]['updated_at']               = $this->utc_now_db;
					$this->drafts[ $draft_id ]['expires_at']               = $this->add_days_utc( $this->utc_now_db, (int) $params[3] );

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_calendar_drafts` WHERE `draft_id` = ? AND `owner_user_id` = ? AND `tab_nonce_hash` = ?' ) ) {
					$draft_id = (string) $params[0];
					if ( ! isset( $this->drafts[ $draft_id ] ) ) {
						return 0;
					}
					$row = $this->drafts[ $draft_id ];
					if ( (int) $row['owner_user_id'] !== (int) $params[1] || $row['tab_nonce_hash'] !== $params[2] ) {
						return 0;
					}
					unset( $this->drafts[ $draft_id ] );

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_calendar_drafts` WHERE `draft_id` = ? AND `doctor_id` = ? AND `owner_user_id` = ? AND `tab_nonce_hash` = ?' ) ) {
					$draft_id = (string) $params[0];
					if ( ! isset( $this->drafts[ $draft_id ] ) ) {
						return 0;
					}
					$row = $this->drafts[ $draft_id ];
					if ( $row['doctor_id'] !== $params[1]
						|| (int) $row['owner_user_id'] !== (int) $params[2]
						|| $row['tab_nonce_hash'] !== $params[3]
					) {
						return 0;
					}
					unset( $this->drafts[ $draft_id ] );

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_calendar_drafts` WHERE `owner_user_id` = ? AND `doctor_id` = ? AND `tab_nonce_hash` = ? AND `expires_at` <= UTC_TIMESTAMP(6)' ) ) {
					$deleted = 0;
					foreach ( $this->drafts as $id => $row ) {
						if ( (int) $row['owner_user_id'] === (int) $params[0]
							&& $row['doctor_id'] === $params[1]
							&& $row['tab_nonce_hash'] === $params[2]
							&& $row['expires_at'] <= $this->utc_now_db
						) {
							unset( $this->drafts[ $id ] );
							++$deleted;
						}
					}

					return $deleted;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_calendar_drafts` WHERE `owner_user_id` = ? AND `doctor_id` = ? AND `tab_nonce_hash` = ?' ) ) {
					$deleted = 0;
					foreach ( $this->drafts as $id => $row ) {
						if ( (int) $row['owner_user_id'] === (int) $params[0]
							&& $row['doctor_id'] === $params[1]
							&& $row['tab_nonce_hash'] === $params[2]
						) {
							unset( $this->drafts[ $id ] );
							++$deleted;
						}
					}

					return $deleted;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_calendar_drafts` WHERE `expires_at` <= UTC_TIMESTAMP(6)' ) ) {
					$limit   = (int) $params[0];
					$expired = [];
					foreach ( $this->drafts as $id => $row ) {
						if ( $row['expires_at'] <= $this->utc_now_db ) {
							$expired[ $id ] = $row;
						}
					}
					uasort(
						$expired,
						static fn ( array $a, array $b ): int => strcmp( (string) $a['expires_at'], (string) $b['expires_at'] )
					);
					$deleted = 0;
					foreach ( array_keys( $expired ) as $id ) {
						if ( $deleted >= $limit ) {
							break;
						}
						unset( $this->drafts[ $id ] );
						++$deleted;
					}

					return $deleted;
				}

				if ( 'DELETE FROM `wp_mc_calendar_drafts`' === $sql ) {
					$count        = count( $this->drafts );
					$this->drafts = [];

					return $count;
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

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_doctor_slots`' ) ) {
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
						'created_at'        => $this->utc_now_db,
						'updated_at'        => $this->utc_now_db,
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
					$this->slots[ $slot_id ]['updated_at'] = $this->utc_now_db;

					return 1;
				}

				return 0;
			}

			/**
			 * Executes SELECT queries against the in-memory tables.
			 *
			 * @param string            $sql    SQL query.
			 * @param array<int, mixed> $params Positional parameters.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_rows( string $sql, array $params = [] ): array {
				if ( false !== strpos( $sql, 'FROM `wp_mc_scheduling_settings`' ) ) {
					return null === $this->settings_row ? [] : [ $this->settings_row ];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctors` WHERE `doctor_id` = ?' ) ) {
					return isset( $this->doctors[ $params[0] ] ) ? [ $this->doctors[ $params[0] ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_calendar_revisions` WHERE `doctor_id` = ?' ) ) {
					return isset( $this->revisions[ $params[0] ] ) ? [ $this->revisions[ $params[0] ] ] : [];
				}

				if ( false !== strpos( $sql, 'SELECT COUNT(*) AS `draft_count` FROM `wp_mc_calendar_drafts` WHERE `expires_at` > UTC_TIMESTAMP(6)' ) ) {
					$count = 0;
					foreach ( $this->drafts as $row ) {
						if ( $row['expires_at'] > $this->utc_now_db ) {
							++$count;
						}
					}

					return [ [ 'draft_count' => $count ] ];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_calendar_drafts` WHERE `draft_id` = ? AND `owner_user_id` = ? AND `tab_nonce_hash` = ? AND `expires_at` > UTC_TIMESTAMP(6)' ) ) {
					$draft_id = (string) $params[0];
					if ( ! isset( $this->drafts[ $draft_id ] ) ) {
						return [];
					}
					$row = $this->drafts[ $draft_id ];
					if ( (int) $row['owner_user_id'] === (int) $params[1]
						&& $row['tab_nonce_hash'] === $params[2]
						&& $row['expires_at'] > $this->utc_now_db
					) {
						return [ $row ];
					}

					return [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_calendar_drafts` WHERE `owner_user_id` = ? AND `doctor_id` = ? AND `tab_nonce_hash` = ?' ) ) {
					foreach ( $this->drafts as $row ) {
						if ( (int) $row['owner_user_id'] === (int) $params[0]
							&& $row['doctor_id'] === $params[1]
							&& $row['tab_nonce_hash'] === $params[2]
						) {
							return [ $row ];
						}
					}

					return [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `doctor_id` = ? AND `local_date` BETWEEN ? AND ?' ) ) {
					$rows = [];
					foreach ( $this->slots as $row ) {
						if ( $row['doctor_id'] === $params[0] && $row['local_date'] >= (string) $params[1] && $row['local_date'] <= (string) $params[2] ) {
							$rows[] = $row;
						}
					}

					return $rows;
				}

				return [];
			}

			/**
			 * Adds exact days to a UTC DATETIME(6) string.
			 *
			 * @param string $utc_db UTC DATETIME(6) string.
			 * @param int    $days   Number of days.
			 * @return string
			 */
			private function add_days_utc( string $utc_db, int $days ): string {
				$dt = InstantCodec::parse_db_utc( $utc_db );

				return $dt->setTimezone( new DateTimeZone( 'UTC' ) )
					->modify( '+' . $days . ' days' )
					->format( InstantCodec::DB_DATETIME6_FORMAT );
			}
		};
	}
}
