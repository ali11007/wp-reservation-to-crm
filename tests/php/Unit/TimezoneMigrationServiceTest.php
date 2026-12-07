<?php
/**
 * Unit tests for timezone mismatch gate, maintenance mode, non-sensitive preview, and controlled UTC-preserving migration (TZ-17..23 / IMP-018).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\LocalizedNameSet;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftException;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftRepository;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftSelection;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftService;
use MahanClinic\Booking\Booking\Scheduling\DoctorCalendarException;
use MahanClinic\Booking\Booking\Scheduling\DoctorCalendarService;
use MahanClinic\Booking\Booking\Scheduling\SchedulingGateStatus;
use MahanClinic\Booking\Booking\Scheduling\SchedulingMaintenanceStore;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsException;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsService;
use MahanClinic\Booking\Booking\Scheduling\TimezoneMigrationException;
use MahanClinic\Booking\Booking\Scheduling\TimezoneMigrationPreview;
use MahanClinic\Booking\Booking\Scheduling\TimezoneMigrationService;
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
use MahanClinic\Booking\Support\Time\TimezoneGateState;
use MahanClinic\Booking\Support\Uuid;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies TZ-17 through TZ-23, mismatch/maintenance gating, lock order, and privacy guarantees.
 */
final class TimezoneMigrationServiceTest extends TestCase {

	/**
	 * Verifies TZ-17: confirmed migration with zero future slots/holds/terminals/drafts updates mirror and scheduling revisions atomically.
	 */
	public function test_tz17_confirmed_migration_with_empty_schedule_updates_mirror_and_revisions_atomically(): void {
		$conn        = $this->create_migration_db_fake( '2030-06-01 04:00:00.000000' );
		$timezone    = 'Asia/Tehran';
		$maintenance = false;
		$is_admin    = true;
		$maint_log   = [];

		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 2 );
		$doc_id = $this->seed_doctor( $conn, 5, 2 );

		$mig_svc = $this->create_migration_service( $conn, $is_admin, $timezone, $maintenance, $maint_log );

		// Healthy initially.
		$initial_gate = $mig_svc->evaluate_scheduling_gate();
		$this->assertTrue( $initial_gate->is_open() );
		$this->assertSame( SchedulingGateStatus::CODE_OK, $initial_gate->status_code() );

		// Change WordPress timezone directly to Europe/Berlin -> mismatch gate activates immediately.
		$timezone = 'Europe/Berlin';
		$gate     = $mig_svc->evaluate_scheduling_gate();
		$this->assertFalse( $gate->is_open() );
		$this->assertTrue( $gate->is_mirror_mismatch() );
		$this->assertSame( TimezoneConfigurationException::ERROR_CODE, $gate->status_code() );
		$this->assertSame( 'Asia/Tehran', $gate->timezone_gate()->mirror_timezone() );
		$this->assertSame( 'Europe/Berlin', $gate->timezone_gate()->wp_timezone() );

		// Unconfirmed migration cannot bypass preview/confirmation.
		try {
			$mig_svc->migrate_timezone( false );
			$this->fail( 'Expected 409 confirmation_required when confirm_migration=false.' );
		} catch ( TimezoneMigrationException $exception ) {
			$this->assertSame( 409, $exception->status_code() );
			$this->assertSame( TimezoneMigrationException::CODE_CONFIRMATION_REQUIRED, $exception->error_code() );
			$this->assertNotNull( $exception->preview() );
		}

		// Confirmed migration updates mirror, increments global scheduling revision, syncs live doctors, and toggles maintenance mode cleanly.
		$result = $mig_svc->migrate_timezone( true, 2 );
		$this->assertSame( 'Asia/Tehran', $result->previous_timezone() );
		$this->assertSame( 'Europe/Berlin', $result->new_timezone() );
		$this->assertSame( 2, $result->previous_scheduling_revision() );
		$this->assertSame( 3, $result->new_scheduling_revision() );
		$this->assertSame( 0, $result->migrated_slot_count() );
		$this->assertSame( [], $result->affected_doctor_ids() );

		$this->assertSame( 'Europe/Berlin', $conn->settings_row['site_timezone'] );
		$this->assertSame( 3, $conn->settings_row['revision'] );
		$this->assertSame( 5, $conn->revisions[ $doc_id ]['revision'] );
		$this->assertSame( 3, $conn->revisions[ $doc_id ]['scheduling_revision'] );
		$this->assertSame( [ true, false ], $maint_log );
		$this->assertFalse( $maintenance );
		$this->assertTrue( $mig_svc->evaluate_scheduling_gate()->is_open() );
	}

	/**
	 * Verifies TZ-18, TZ-19, TZ-21, TZ-22: preview classification, UTC-preserving reprojection, terminal immutability, hold/draft invalidation, and revisions.
	 */
	public function test_tz18_tz19_tz21_tz22_preview_migration_utc_preservation_holds_terminals_and_drafts(): void {
		$conn        = $this->create_migration_db_fake( '2030-06-01 04:00:00.000000' );
		$timezone    = 'Asia/Tehran';
		$maintenance = false;
		$is_admin    = true;
		$maint_log   = [];

		$conn->seed_scheduling_settings( 30, '09:00:00', '13:00:00', 'Asia/Tehran', 4 );
		$doc_affected   = $this->seed_doctor( $conn, 7, 4 );
		$doc_unaffected = $this->seed_doctor( $conn, 9, 4 );

		$slots_repo = new DoctorSlotRepository( $conn, $this->create_config( $timezone, $maintenance ) );

		// S1: available + active hold -> Tehran 09:00 (05:30Z) => New York 01:30 EDT (off new 09:00-13:00 grid!).
		$s1_start = InstantCodec::parse_db_utc( '2030-06-01 05:30:00.123456' );
		$s1_end   = InstantCodec::parse_db_utc( '2030-06-01 06:00:00.123456' );
		$s1       = $slots_repo->create_configured_slot(
			Uuid::generate_v4_binary(),
			$doc_affected,
			'2030-06-01',
			'09:00:00',
			$s1_start,
			$s1_end,
			SlotState::AVAILABLE,
			true
		);
		$conn->seed_hold(
			$s1->slot_id_binary(),
			Crypto::hash_token( 'ctx-active' ),
			Crypto::hash_token( 'tok-active' ),
			'2030-06-01 03:55:00.000000',
			'2030-06-01 04:05:00.000000'
		);

		// S2: unavailable + expired hold -> Tehran 10:00 (06:30Z) => New York 02:30 EDT.
		$s2_start = InstantCodec::parse_db_utc( '2030-06-01 06:30:00.000000' );
		$s2_end   = InstantCodec::parse_db_utc( '2030-06-01 07:00:00.000000' );
		$s2       = $slots_repo->create_configured_slot(
			Uuid::generate_v4_binary(),
			$doc_affected,
			'2030-06-01',
			'10:00:00',
			$s2_start,
			$s2_end,
			SlotState::UNAVAILABLE,
			false
		);
		$conn->seed_hold(
			$s2->slot_id_binary(),
			Crypto::hash_token( 'ctx-expired' ),
			Crypto::hash_token( 'tok-expired' ),
			'2030-06-01 03:30:00.000000',
			'2030-06-01 03:40:00.000000'
		);

		// S3: future booked terminal row -> Tehran 00:30 (2030-05-31 21:00Z) => New York 2030-05-31 17:00 EDT (outside new horizon & grid!).
		$s3_start = InstantCodec::parse_db_utc( '2030-05-31 21:00:00.000000' );
		$s3_end   = InstantCodec::parse_db_utc( '2030-06-01 05:00:00.000000' );
		$s3       = $slots_repo->create_configured_slot(
			Uuid::generate_v4_binary(),
			$doc_affected,
			'2030-06-01',
			'00:30:00',
			$s3_start,
			$s3_end,
			SlotState::AVAILABLE,
			true
		);
		$conn->slots[ $s3->slot_id_binary() ]['state'] = SlotState::BOOKED;

		// S4: future needs_review_locked terminal row -> Tehran 16:30 (13:00Z) => New York 2030-06-01 09:00 EDT (on new grid).
		$s4_start = InstantCodec::parse_db_utc( '2030-06-01 13:00:00.000000' );
		$s4_end   = InstantCodec::parse_db_utc( '2030-06-01 13:30:00.000000' );
		$s4       = $slots_repo->create_configured_slot(
			Uuid::generate_v4_binary(),
			$doc_affected,
			'2030-06-01',
			'16:30:00',
			$s4_start,
			$s4_end,
			SlotState::AVAILABLE,
			true
		);
		$conn->slots[ $s4->slot_id_binary() ]['state'] = SlotState::NEEDS_REVIEW_LOCKED;

		// Seed private calendar draft before timezone drift.
		$drafts_repo = new CalendarDraftRepository( $conn, $this->create_config( $timezone, $maintenance ) );
		$encoded     = CalendarDraftSelection::normalize_and_encode(
			[
				[
					'local_date' => '2030-06-01',
					'local_time' => '09:00',
					'enabled'    => true,
				],
			]
		);
		$draft       = $drafts_repo->create_draft(
			Uuid::generate_v4_binary(),
			$doc_affected,
			42,
			Crypto::hash_token( Crypto::generate_token() ),
			7,
			4,
			$encoded['json']
		);

		// Directly change WordPress timezone to America/New_York without migration.
		$timezone = 'America/New_York';

		$mig_svc   = $this->create_migration_service( $conn, $is_admin, $timezone, $maintenance, $maint_log );
		$cal_svc   = $this->create_calendar_service( $conn, $is_admin, $timezone, $maintenance );
		$sched_svc = $this->create_settings_service( $conn, $is_admin, $timezone, $maintenance );
		$draft_svc = $this->create_draft_service( $conn, $is_admin, $timezone, $maintenance );

		// Mismatch gate blocks scheduling reads and writes across services.
		foreach ( [
			static fn () => $cal_svc->load_calendar( Uuid::from_binary( $doc_affected ) ),
			static fn () => $cal_svc->save_calendar( Uuid::from_binary( $doc_affected ), [], 7, 4 ),
			static fn () => $sched_svc->save_global_grid( 30, '09:00', '12:00', true, 4 ),
			static fn () => $draft_svc->load_draft( $draft->draft_id(), Crypto::generate_token() ),
		] as $gated_op ) {
			try {
				$gated_op();
				$this->fail( 'Expected TimezoneConfigurationException on mirror mismatch.' );
			} catch ( TimezoneConfigurationException $exception ) {
				$this->assertSame( TimezoneConfigurationException::ERROR_CODE, $exception->error_code() );
				$this->assertSame( TimezoneGateState::REASON_MIRROR_MISMATCH, $exception->gate_state()->reason() );
			}
		}

		// Preview classifies all future rows, holds (active vs expired), drafts, terminal rows, off-grid/horizon rows, and Didar notice.
		$preview = $mig_svc->preview_migration();
		$this->assertTrue( $preview->mismatch_active() );
		$this->assertTrue( $preview->can_migrate() );
		$this->assertFalse( $preview->blocked_by_in_progress() );
		$this->assertSame( 'Asia/Tehran', $preview->current_mirror_timezone() );
		$this->assertSame( 'America/New_York', $preview->target_wp_timezone() );
		$this->assertSame( 4, $preview->total_future_slots() );
		$this->assertSame( 1, $preview->available_count() );
		$this->assertSame( 1, $preview->unavailable_count() );
		$this->assertSame( 1, $preview->active_hold_count() );
		$this->assertSame( 1, $preview->expired_hold_count() );
		$this->assertSame( 0, $preview->booking_in_progress_count() );
		$this->assertSame( 1, $preview->booked_count() );
		$this->assertSame( 1, $preview->needs_review_locked_count() );
		$this->assertSame( 1, $preview->draft_count() );
		$this->assertTrue( $preview->will_invalidate_active_holds() );
		$this->assertTrue( $preview->will_delete_drafts() );
		$this->assertCount( 4, $preview->changed_projections() );
		$this->assertCount( 2, $preview->terminal_slots() );
		$this->assertCount( 3, $preview->off_grid_or_out_of_horizon_slots() );

		$preview_array = $preview->to_array();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure-PHP fallback when WordPress wp_json_encode() is unavailable.
		$preview_json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $preview_array ) : json_encode( $preview_array );
		$this->assertIsString( $preview_json );
		$this->assertStringContainsString( TimezoneMigrationPreview::CRM_OWNERSHIP_NOTICE, $preview_json );
		$this->assertStringNotContainsString( 'ctx-active', $preview_json );
		$this->assertStringNotContainsString( 'tok-active', $preview_json );

		// Confirmed migration executes atomically.
		$conn->lock_log = [];
		$result         = $mig_svc->migrate_timezone( true, 4 );
		$this->assertSame( 'Asia/Tehran', $result->previous_timezone() );
		$this->assertSame( 'America/New_York', $result->new_timezone() );
		$this->assertSame( 4, $result->previous_scheduling_revision() );
		$this->assertSame( 5, $result->new_scheduling_revision() );
		$this->assertSame( 4, $result->migrated_slot_count() );
		$this->assertSame( 4, $result->reprojected_slot_count() );
		$this->assertSame( 2, $result->preserved_terminal_slot_count() );
		$this->assertSame( 2, $result->invalidated_hold_count() );
		$this->assertSame( 1, $result->deleted_draft_count() );
		$this->assertSame( [ Uuid::from_binary( $doc_affected ) ], $result->affected_doctor_ids() );

		// Verify canonical lock order: settings -> all_calendar_revisions -> future_slots -> holds -> drafts.
		$this->assertSame( 'settings', $conn->lock_log[0] );
		$this->assertSame( 'all_calendar_revisions', $conn->lock_log[1] );
		$this->assertSame( 'all_future_slots', $conn->lock_log[2] );
		$this->assertSame( 'holds_by_slot_ids', $conn->lock_log[3] );
		$this->assertFalse( $conn->touched_hold_contexts );

		// Holds and drafts are gone; old hold tokens cannot be used.
		$this->assertSame( [], $conn->holds );
		$this->assertSame( [], $conn->drafts );

		// UTC instants (including microseconds) and durable states remain byte-for-byte unchanged; local projections updated.
		$r1 = $slots_repo->find_by_id( $s1->slot_id_binary() );
		$r2 = $slots_repo->find_by_id( $s2->slot_id_binary() );
		$r3 = $slots_repo->find_by_id( $s3->slot_id_binary() );
		$r4 = $slots_repo->find_by_id( $s4->slot_id_binary() );

		$this->assertSame( '2030-06-01 05:30:00.123456', InstantCodec::format_db_utc( $r1->starts_at_utc() ) );
		$this->assertSame( '2030-06-01', $r1->local_date() );
		$this->assertSame( '01:30:00', $r1->local_start_time() );
		$this->assertSame( SlotState::AVAILABLE, $r1->state() );

		$this->assertSame( '2030-06-01 06:30:00.000000', InstantCodec::format_db_utc( $r2->starts_at_utc() ) );
		$this->assertSame( '2030-06-01', $r2->local_date() );
		$this->assertSame( '02:30:00', $r2->local_start_time() );
		$this->assertSame( SlotState::UNAVAILABLE, $r2->state() );
		$this->assertFalse( $r2->enabled() );

		$this->assertSame( '2030-05-31 21:00:00.000000', InstantCodec::format_db_utc( $r3->starts_at_utc() ) );
		$this->assertSame( '2030-05-31', $r3->local_date() );
		$this->assertSame( '17:00:00', $r3->local_start_time() );
		$this->assertSame( SlotState::BOOKED, $r3->state() );

		$this->assertSame( '2030-06-01 13:00:00.000000', InstantCodec::format_db_utc( $r4->starts_at_utc() ) );
		$this->assertSame( '2030-06-01', $r4->local_date() );
		$this->assertSame( '09:00:00', $r4->local_start_time() );
		$this->assertSame( SlotState::NEEDS_REVIEW_LOCKED, $r4->state() );

		// Affected doctor bumped once (7 -> 8) & synced to sched=5; unaffected doctor stayed 9 & synced to sched=5.
		$this->assertSame( 8, $conn->revisions[ $doc_affected ]['revision'] );
		$this->assertSame( 5, $conn->revisions[ $doc_affected ]['scheduling_revision'] );
		$this->assertSame( 9, $conn->revisions[ $doc_unaffected ]['revision'] );
		$this->assertSame( 5, $conn->revisions[ $doc_unaffected ]['scheduling_revision'] );
		$this->assertFalse( $maintenance );
	}

	/**
	 * Verifies TZ-20: booking_in_progress blocks migration and leaves commit leases, holds, drafts, and mirror untouched.
	 */
	public function test_tz20_booking_in_progress_blocks_migration_without_altering_commit_lease(): void {
		$conn        = $this->create_migration_db_fake( '2030-06-01 04:00:00.000000' );
		$timezone    = 'Asia/Tehran';
		$maintenance = false;
		$is_admin    = true;
		$maint_log   = [];

		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 2 );
		$doc_id = $this->seed_doctor( $conn, 3, 2 );

		$slots_repo  = new DoctorSlotRepository( $conn, $this->create_config( $timezone, $maintenance ) );
		$s_prog      = $slots_repo->create_configured_slot(
			Uuid::generate_v4_binary(),
			$doc_id,
			'2030-06-01',
			'09:00:00',
			InstantCodec::parse_db_utc( '2030-06-01 05:30:00.000000' ),
			InstantCodec::parse_db_utc( '2030-06-01 06:00:00.000000' ),
			SlotState::AVAILABLE,
			true
		);
		$commit_hash = Crypto::hash_token( 'lease-token-1' );
		$conn->slots[ $s_prog->slot_id_binary() ]['state']             = SlotState::BOOKING_IN_PROGRESS;
		$conn->slots[ $s_prog->slot_id_binary() ]['commit_token_hash'] = $commit_hash;
		$conn->slots[ $s_prog->slot_id_binary() ]['commit_started_at'] = '2030-06-01 03:59:30.000000';
		$conn->slots[ $s_prog->slot_id_binary() ]['commit_expires_at'] = '2030-06-01 04:01:30.000000';

		$timezone = 'Europe/Berlin';
		$mig_svc  = $this->create_migration_service( $conn, $is_admin, $timezone, $maintenance, $maint_log );

		$preview = $mig_svc->preview_migration();
		$this->assertFalse( $preview->can_migrate() );
		$this->assertTrue( $preview->blocked_by_in_progress() );
		$this->assertContains( 'booking_in_progress', $preview->blocking_reasons() );
		$this->assertSame( 1, $preview->booking_in_progress_count() );
		$this->assertCount( 1, $preview->in_progress_slots() );

		$slots_before = $conn->slots;
		try {
			$mig_svc->migrate_timezone( true, 2 );
			$this->fail( 'Expected 409 migration_blocked_booking_in_progress.' );
		} catch ( TimezoneMigrationException $exception ) {
			$this->assertSame( 409, $exception->status_code() );
			$this->assertSame( TimezoneMigrationException::CODE_BLOCKED_IN_PROGRESS, $exception->error_code() );
		}

		$this->assertSame( $slots_before, $conn->slots );
		$this->assertSame( 'Asia/Tehran', $conn->settings_row['site_timezone'] );
		$this->assertSame( 2, $conn->settings_row['revision'] );
		$this->assertFalse( $maintenance );
	}

	/**
	 * Verifies TZ-23: injected DB failure during migration rolls back slots, holds, drafts, revisions, and mirror; mismatch gate remains active.
	 */
	public function test_tz23_injected_write_failure_rolls_back_all_mutations_and_keeps_mismatch_gate_active(): void {
		$conn        = $this->create_migration_db_fake( '2030-06-01 04:00:00.000000' );
		$timezone    = 'Asia/Tehran';
		$maintenance = false;
		$is_admin    = true;
		$maint_log   = [];

		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 4 );
		$doc_id     = $this->seed_doctor( $conn, 7, 4 );
		$slots_repo = new DoctorSlotRepository( $conn, $this->create_config( $timezone, $maintenance ) );

		$s1 = $slots_repo->create_configured_slot(
			Uuid::generate_v4_binary(),
			$doc_id,
			'2030-06-01',
			'09:00:00',
			InstantCodec::parse_db_utc( '2030-06-01 05:30:00.000000' ),
			InstantCodec::parse_db_utc( '2030-06-01 06:00:00.000000' ),
			SlotState::AVAILABLE,
			true
		);
		$conn->seed_hold(
			$s1->slot_id_binary(),
			Crypto::hash_token( 'ctx-rb' ),
			Crypto::hash_token( 'tok-rb' ),
			'2030-06-01 03:55:00.000000',
			'2030-06-01 04:05:00.000000'
		);

		$drafts_repo = new CalendarDraftRepository( $conn, $this->create_config( $timezone, $maintenance ) );
		$encoded     = CalendarDraftSelection::normalize_and_encode( [] );
		$drafts_repo->create_draft(
			Uuid::generate_v4_binary(),
			$doc_id,
			42,
			Crypto::hash_token( Crypto::generate_token() ),
			7,
			4,
			$encoded['json']
		);

		$timezone                    = 'Europe/Berlin';
		$conn->fail_on_mirror_update = true;
		$slots_snapshot              = $conn->slots;
		$holds_snapshot              = $conn->holds;
		$drafts_snapshot             = $conn->drafts;
		$revisions_snapshot          = $conn->revisions;
		$settings_snapshot           = $conn->settings_row;

		$mig_svc = $this->create_migration_service( $conn, $is_admin, $timezone, $maintenance, $maint_log );

		try {
			$mig_svc->migrate_timezone( true, 4 );
			$this->fail( 'Expected DatabaseQueryException on simulated mirror update failure.' );
		} catch ( DatabaseQueryException $exception ) {
			$this->assertStringContainsString( 'simulated', strtolower( $exception->getMessage() ) );
		}

		// All tables rolled back atomically; mismatch gate remains active.
		$this->assertSame( $slots_snapshot, $conn->slots );
		$this->assertSame( $holds_snapshot, $conn->holds );
		$this->assertSame( $drafts_snapshot, $conn->drafts );
		$this->assertSame( $revisions_snapshot, $conn->revisions );
		$this->assertSame( $settings_snapshot, $conn->settings_row );
		$this->assertFalse( $maintenance );

		$gate = $mig_svc->evaluate_scheduling_gate();
		$this->assertFalse( $gate->is_open() );
		$this->assertTrue( $gate->is_mirror_mismatch() );
	}

	/**
	 * Verifies maintenance mode blocks new admin writes and authorization/fixed-offset/CAS checks apply strictly.
	 */
	public function test_maintenance_mode_blocks_admin_writes_and_auth_cas_validation_checks(): void {
		$conn        = $this->create_migration_db_fake( '2030-06-01 04:00:00.000000' );
		$timezone    = 'Asia/Tehran';
		$maintenance = true;
		$is_admin    = true;
		$maint_log   = [];

		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 2 );
		$doc_id   = $this->seed_doctor( $conn, 5, 2 );
		$doc_uuid = Uuid::from_binary( $doc_id );

		$mig_svc   = $this->create_migration_service( $conn, $is_admin, $timezone, $maintenance, $maint_log );
		$cal_svc   = $this->create_calendar_service( $conn, $is_admin, $timezone, $maintenance );
		$sched_svc = $this->create_settings_service( $conn, $is_admin, $timezone, $maintenance );
		$draft_svc = $this->create_draft_service( $conn, $is_admin, $timezone, $maintenance );

		$gate = $mig_svc->evaluate_scheduling_gate();
		$this->assertFalse( $gate->is_open() );
		$this->assertSame( SchedulingGateStatus::CODE_MAINTENANCE, $gate->status_code() );

		try {
			$cal_svc->save_calendar( $doc_uuid, [], 5, 2 );
			$this->fail( 'Expected 503 maintenance_mode on DoctorCalendarService::save_calendar.' );
		} catch ( DoctorCalendarException $exception ) {
			$this->assertSame( 503, $exception->status_code() );
			$this->assertSame( DoctorCalendarException::CODE_MAINTENANCE, $exception->error_code() );
		}

		try {
			$sched_svc->save_global_grid( 60, '09:00', '12:00', true, 2 );
			$this->fail( 'Expected 503 maintenance_mode on SchedulingSettingsService::save_global_grid.' );
		} catch ( SchedulingSettingsException $exception ) {
			$this->assertSame( 503, $exception->status_code() );
			$this->assertSame( SchedulingSettingsException::CODE_MAINTENANCE, $exception->error_code() );
		}

		try {
			$draft_svc->start_or_resume_draft( $doc_uuid );
			$this->fail( 'Expected 503 maintenance_mode on CalendarDraftService::start_or_resume_draft.' );
		} catch ( CalendarDraftException $exception ) {
			$this->assertSame( 503, $exception->status_code() );
			$this->assertSame( CalendarDraftException::CODE_MAINTENANCE, $exception->error_code() );
		}

		// Fixed-offset WP timezone rejects preview & migration with TimezoneConfigurationException.
		$maintenance = false;
		$timezone    = '+03:30';
		try {
			$mig_svc->preview_migration();
			$this->fail( 'Expected TimezoneConfigurationException for fixed offset.' );
		} catch ( TimezoneConfigurationException $exception ) {
			$this->assertSame( TimezoneGateState::REASON_FIXED_OFFSET, $exception->gate_state()->reason() );
		}

		// Stale expected_scheduling_revision returns 409 conflict without mutating settings.
		$timezone = 'Europe/Berlin';
		try {
			$mig_svc->migrate_timezone( true, 1 );
			$this->fail( 'Expected 409 scheduling_conflict.' );
		} catch ( TimezoneMigrationException $exception ) {
			$this->assertSame( 409, $exception->status_code() );
			$this->assertSame( TimezoneMigrationException::CODE_CONFLICT, $exception->error_code() );
		}

		// Non-admin receives 403 forbidden.
		$is_admin = false;
		try {
			$mig_svc->preview_migration();
			$this->fail( 'Expected 403 forbidden.' );
		} catch ( TimezoneMigrationException $exception ) {
			$this->assertSame( 403, $exception->status_code() );
			$this->assertSame( TimezoneMigrationException::CODE_FORBIDDEN, $exception->error_code() );
		}
	}

	/**
	 * Creates NonSecretConfig bound to mutable timezone and maintenance references.
	 *
	 * @param string $timezone    Reference to active WP timezone string.
	 * @param bool   $maintenance Reference to active maintenance mode boolean.
	 * @return NonSecretConfig
	 */
	private function create_config( string &$timezone, bool &$maintenance ): NonSecretConfig {
		return new NonSecretConfig(
			static function ( string $option, $fallback ) use ( &$maintenance ) {
				if ( NonSecretConfig::OPTION_MAINTENANCE_MODE === $option ) {
					return $maintenance;
				}

				return $fallback;
			},
			static function () use ( &$timezone ): string {
				return $timezone;
			},
			'wp_'
		);
	}

	/**
	 * Creates CapabilityGuard stub bound to mutable admin flag.
	 *
	 * @param bool $is_admin Mutable admin capability flag.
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
	 * Builds TimezoneMigrationService wired to mutable option/timezone state and fake DB.
	 *
	 * @param QueryableDatabaseConnectionInterface $conn        Fake DB.
	 * @param bool                                 $is_admin    Mutable admin flag.
	 * @param string                               $timezone    Mutable WP timezone.
	 * @param bool                                 $maintenance Mutable maintenance flag.
	 * @param array<int, bool>                     $maint_log   Maintenance transitions log.
	 * @return TimezoneMigrationService
	 */
	private function create_migration_service(
		QueryableDatabaseConnectionInterface $conn,
		bool &$is_admin,
		string &$timezone,
		bool &$maintenance,
		array &$maint_log
	): TimezoneMigrationService {
		$config      = $this->create_config( $timezone, $maintenance );
		$doctors     = new DoctorRepository( $conn, $config );
		$slots       = new DoctorSlotRepository( $conn, $config );
		$holds       = new SlotHoldRepository( $conn, $config );
		$drafts      = new CalendarDraftRepository( $conn, $config );
		$tx          = new TransactionRunner( $conn );
		$invalidator = new AdministrativeSlotInvalidator( $slots, $holds, $tx, $doctors );

		$store = new SchedulingMaintenanceStore(
			static function ( string $option, $fallback ) use ( &$maintenance ) {
				return NonSecretConfig::OPTION_MAINTENANCE_MODE === $option ? $maintenance : $fallback;
			},
			static function ( string $option, bool $value, bool $autoload ) use ( &$maintenance, &$maint_log ): bool {
				if ( NonSecretConfig::OPTION_MAINTENANCE_MODE !== $option || false !== $autoload ) {
					return false;
				}
				$maintenance = $value;
				$maint_log[] = $value;

				return true;
			}
		);

		return new TimezoneMigrationService(
			$conn,
			new SchedulingSettingsRepository( $conn, $config ),
			$slots,
			$holds,
			$drafts,
			$invalidator,
			$tx,
			$this->create_admin_guard( $is_admin ),
			new TimezoneAuthority( $config ),
			$store,
			static fn (): int => 42
		);
	}

	/**
	 * Builds DoctorCalendarService wired to the fake DB.
	 *
	 * @param QueryableDatabaseConnectionInterface $conn        Fake DB.
	 * @param bool                                 $is_admin    Mutable admin flag.
	 * @param string                               $timezone    Mutable WP timezone.
	 * @param bool                                 $maintenance Mutable maintenance flag.
	 * @return DoctorCalendarService
	 */
	private function create_calendar_service(
		QueryableDatabaseConnectionInterface $conn,
		bool &$is_admin,
		string &$timezone,
		bool &$maintenance
	): DoctorCalendarService {
		$config      = $this->create_config( $timezone, $maintenance );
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
			static fn (): int => 42,
			null,
			new CalendarDraftRepository( $conn, $config )
		);
	}

	/**
	 * Builds SchedulingSettingsService wired to the fake DB.
	 *
	 * @param QueryableDatabaseConnectionInterface $conn        Fake DB.
	 * @param bool                                 $is_admin    Mutable admin flag.
	 * @param string                               $timezone    Mutable WP timezone.
	 * @param bool                                 $maintenance Mutable maintenance flag.
	 * @return SchedulingSettingsService
	 */
	private function create_settings_service(
		QueryableDatabaseConnectionInterface $conn,
		bool &$is_admin,
		string &$timezone,
		bool &$maintenance
	): SchedulingSettingsService {
		$config      = $this->create_config( $timezone, $maintenance );
		$doctors     = new DoctorRepository( $conn, $config );
		$slots       = new DoctorSlotRepository( $conn, $config );
		$holds       = new SlotHoldRepository( $conn, $config );
		$tx          = new TransactionRunner( $conn );
		$invalidator = new AdministrativeSlotInvalidator( $slots, $holds, $tx, $doctors );

		return new SchedulingSettingsService(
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
	 * Builds CalendarDraftService wired to the fake DB.
	 *
	 * @param QueryableDatabaseConnectionInterface $conn        Fake DB.
	 * @param bool                                 $is_admin    Mutable admin flag.
	 * @param string                               $timezone    Mutable WP timezone.
	 * @param bool                                 $maintenance Mutable maintenance flag.
	 * @return CalendarDraftService
	 */
	private function create_draft_service(
		QueryableDatabaseConnectionInterface $conn,
		bool &$is_admin,
		string &$timezone,
		bool &$maintenance
	): CalendarDraftService {
		$config = $this->create_config( $timezone, $maintenance );

		return new CalendarDraftService(
			$conn,
			new CalendarDraftRepository( $conn, $config ),
			$this->create_calendar_service( $conn, $is_admin, $timezone, $maintenance ),
			new SchedulingSettingsRepository( $conn, $config ),
			new TransactionRunner( $conn ),
			$this->create_admin_guard( $is_admin ),
			new TimezoneAuthority( $config ),
			static fn (): int => 42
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
	 * Builds transactional in-memory fake DB supporting settings, revisions, slots, holds, drafts, and lock tracking.
	 *
	 * @param string $utc_now_db Frozen DB UTC_TIMESTAMP(6) clock.
	 * @return QueryableDatabaseConnectionInterface
	 */
	private function create_migration_db_fake( string $utc_now_db ): QueryableDatabaseConnectionInterface {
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
			 * Stored doctor rows.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $doctors = [];

			/**
			 * Stored calendar revisions.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $revisions = [];

			/**
			 * Stored doctor slots.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $slots = [];

			/**
			 * Stored slot holds.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $holds = [];

			/**
			 * Stored calendar drafts.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $drafts = [];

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
			 * Injects a failure when updating site_timezone mirror.
			 *
			 * @var bool
			 */
			public bool $fail_on_mirror_update = false;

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
			 * Seeds a hold row.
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
				$this->holds[ $slot_id ] = [
					'slot_id'         => $slot_id,
					'context_hash'    => $context_hash,
					'hold_token_hash' => $token_hash,
					'issued_at'       => $issued_at,
					'expires_at'      => $expires_at,
				];
			}

			/**
			 * Executes transaction control statements.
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
			 * @throws DatabaseQueryException When simulating write failure.
			 */
			public function execute( string $sql, array $params = [] ): int {
				if ( false !== strpos( $sql, 'mc_hold_contexts' ) ) {
					$this->touched_hold_contexts = true;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_scheduling_settings` SET `site_timezone` = ?, `revision` = `revision` + 1' ) ) {
					if ( $this->fail_on_mirror_update ) {
						$this->fail_on_mirror_update = false;
						throw new DatabaseQueryException( 'Simulated mirror update failure', 1205, 'HY000' );
					}

					$this->settings_row['site_timezone'] = (string) $params[0];
					$this->settings_row['revision']      = (int) $this->settings_row['revision'] + 1;
					$this->settings_row['updated_at']    = $this->utc_now_db;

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

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_doctor_slots` SET `local_date` = ?, `local_start_time` = ?' ) ) {
					$slot_id = $params[2];
					if ( ! isset( $this->slots[ $slot_id ] ) ) {
						return 0;
					}

					$this->slots[ $slot_id ]['local_date']       = (string) $params[0];
					$this->slots[ $slot_id ]['local_start_time'] = (string) $params[1];
					$this->slots[ $slot_id ]['updated_at']       = $this->utc_now_db;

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

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_calendar_drafts`' ) ) {
					$this->drafts[ (string) $params[0] ] = [
						'draft_id'                 => $params[0],
						'doctor_id'                => $params[1],
						'owner_user_id'            => (int) $params[2],
						'tab_nonce_hash'           => (string) $params[3],
						'base_revision'            => (int) $params[4],
						'base_scheduling_revision' => (int) $params[5],
						'draft_revision'           => 1,
						'selection_json'           => (string) $params[6],
						'created_at'               => $this->utc_now_db,
						'updated_at'               => $this->utc_now_db,
						'expires_at'               => '2030-06-08 04:00:00.000000',
					];

					return 1;
				}

				if ( 'DELETE FROM `wp_mc_calendar_drafts`' === $sql ) {
					$count        = count( $this->drafts );
					$this->drafts = [];

					return $count;
				}

				return 0;
			}

			/**
			 * Executes SELECT queries and records lock order.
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

				if ( false !== strpos( $sql, 'FROM `wp_mc_calendar_revisions` ORDER BY `doctor_id` ASC FOR UPDATE' ) ) {
					$this->lock_log[] = 'all_calendar_revisions';
					$rows             = array_values( $this->revisions );
					usort(
						$rows,
						static fn ( array $a, array $b ): int => strcmp( (string) $a['doctor_id'], (string) $b['doctor_id'] )
					);

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `ends_at_utc` > UTC_TIMESTAMP(6)' ) ) {
					if ( false !== strpos( $sql, 'FOR UPDATE' ) ) {
						$this->lock_log[] = 'all_future_slots';
					}

					$rows = [];
					foreach ( $this->slots as $slot ) {
						if ( $slot['ends_at_utc'] > $this->utc_now_db ) {
							$rows[] = $slot;
						}
					}

					usort(
						$rows,
						static fn ( array $a, array $b ): int => strcmp( (string) $a['slot_id'], (string) $b['slot_id'] )
					);

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `slot_id` = ?' ) ) {
					return isset( $this->slots[ $params[0] ] ) ? [ $this->slots[ $params[0] ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_slot_holds` WHERE `slot_id` IN (' ) ) {
					if ( false !== strpos( $sql, 'FOR UPDATE' ) ) {
						$this->lock_log[] = 'holds_by_slot_ids';
					}

					$rows = [];
					foreach ( $params as $slot_id ) {
						if ( isset( $this->holds[ $slot_id ] ) ) {
							$rows[] = $this->holds[ $slot_id ];
						}
					}

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_calendar_drafts` WHERE `draft_id` = ?' ) ) {
					return isset( $this->drafts[ $params[0] ] ) ? [ $this->drafts[ $params[0] ] ] : [];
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

				if ( false !== strpos( $sql, 'SELECT COUNT(*) AS `draft_count` FROM `wp_mc_calendar_drafts`' ) ) {
					return [ [ 'draft_count' => count( $this->drafts ) ] ];
				}

				return [];
			}
		};
	}
}
