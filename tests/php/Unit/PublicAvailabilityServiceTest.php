<?php
/**
 * Unit tests for PublicAvailabilityService, slot normalization/privacy, gating, and TZ-07..09/25 (IMP-021).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Booking\Availability\PublicAvailabilityException;
use MahanClinic\Booking\Booking\Availability\PublicAvailabilityGrid;
use MahanClinic\Booking\Booking\Availability\PublicAvailabilityService;
use MahanClinic\Booking\Booking\Availability\PublicAvailabilitySlotItem;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\LocalizedNameSet;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentRepository;
use MahanClinic\Booking\Booking\Scheduling\SchedulingMaintenanceStore;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Didar\FieldMap\ApprovedFixedFieldRegistry;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapRepository;
use MahanClinic\Booking\Didar\FieldMap\IntegrationReadinessEvaluator;
use MahanClinic\Booking\Didar\Settings\DidarSecretCipher;
use MahanClinic\Booking\Didar\Settings\DidarSettingsRepository;
use MahanClinic\Booking\Didar\Settings\DidarSettingsService;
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
 * Verifies local public availability shape, disabled normalization, privacy, gating, eligibility, and TZ-07..09/25.
 */
final class PublicAvailabilityServiceTest extends TestCase {

	/**
	 * Deterministic cipher master secret for local Didar readiness fixture.
	 *
	 * @var string
	 */
	private const TEST_MASTER_KEY = 'test-master-secret-for-imp-021-availability';

	/**
	 * Verifies API slot shape, REST schema mapping, privacy, disabled normalization across all nonselectable states, and no Didar/draft/context access.
	 */
	public function test_public_availability_shape_normalizes_all_nonselectable_states_and_never_leaks_reasons_drafts_or_crm(): void {
		$utc_now = '2030-01-15 06:30:00.000000'; // 10:00:00 Asia/Tehran (+03:30).
		$conn    = $this->create_availability_db_fake( $utc_now );
		$service = $this->create_service( $conn, 'Asia/Tehran' );

		$this->seed_ready_didar_config( $conn );
		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 4 );

		$doctor_a   = $this->seed_doctor( $conn, true, 9, 4 );
		$doctor_b   = $this->seed_doctor( $conn, true, 3, 4 );
		$service_id = $this->seed_service( $conn, true );
		$conn->seed_assignment( $service_id, $doctor_a );
		$conn->seed_assignment( $service_id, $doctor_b );

		$tehran = new DateTimeZone( 'Asia/Tehran' );

		// 1. Past-today available slot on 2030-01-15 09:00 (05:30Z <= 06:30Z) -> must be disabled, slot_id null.
		$past_slot = $this->seed_slot( $conn, $doctor_a, '2030-01-15', '09:00:00', 30, $tehran, SlotState::AVAILABLE, true );

		// 2. Exact boundary equal to utc_now: 2030-01-15 10:00 (06:30Z == 06:30Z) -> must be disabled (not strictly future).
		$now_slot = $this->seed_slot( $conn, $doctor_a, '2030-01-15', '10:00:00', 30, $tehran, SlotState::AVAILABLE, true );

		// 3. Future available unheld slot: 2030-01-15 10:30 (07:00Z > 06:30Z) -> must be selectable with slot_id.
		$open_slot = $this->seed_slot( $conn, $doctor_a, '2030-01-15', '10:30:00', 30, $tehran, SlotState::AVAILABLE, true );

		// 4. Future available slot with EXPIRED hold (expires_at == utc_now) -> must be selectable.
		$expired_held_slot = $this->seed_slot( $conn, $doctor_a, '2030-01-15', '11:00:00', 30, $tehran, SlotState::AVAILABLE, true );
		$conn->seed_hold( $expired_held_slot, 'ctx-expired', 'tok-expired', '2030-01-15 06:20:00.000000', $utc_now );

		// 5. Future available slot with ACTIVE hold (expires_at > utc_now) -> must be disabled with slot_id null.
		$active_held_slot = $this->seed_slot( $conn, $doctor_a, '2030-01-15', '11:30:00', 30, $tehran, SlotState::AVAILABLE, true );
		$conn->seed_hold( $active_held_slot, 'ctx-secret-visitor', 'raw-secret-hold-token', '2030-01-15 06:25:00.000000', '2030-01-15 06:35:00.000000' );

		// 6. Future non-available persisted states on 2030-01-16 -> all must normalize identically to disabled.
		$this->seed_slot( $conn, $doctor_a, '2030-01-16', '09:00:00', 30, $tehran, SlotState::UNAVAILABLE, false );
		$this->seed_slot( $conn, $doctor_a, '2030-01-16', '09:30:00', 30, $tehran, SlotState::BOOKED, true );
		$this->seed_slot( $conn, $doctor_a, '2030-01-16', '10:00:00', 30, $tehran, SlotState::BOOKING_IN_PROGRESS, true );
		$this->seed_slot( $conn, $doctor_a, '2030-01-16', '10:30:00', 30, $tehran, SlotState::NEEDS_REVIEW_LOCKED, true );
		// 2030-01-16 11:00 left unconfigured (no row).

		// 7. Off-grid slot (e.g. legacy 08:00) and beyond-horizon slot (day 31: 2030-02-14) -> must never appear.
		$this->seed_slot( $conn, $doctor_a, '2030-01-16', '08:00:00', 30, $tehran, SlotState::AVAILABLE, true );
		$this->seed_slot( $conn, $doctor_a, '2030-02-14', '09:00:00', 30, $tehran, SlotState::AVAILABLE, true );

		// 8. Another doctor's available slot -> must never appear in doctor_a's grid.
		$other_doc_slot = $this->seed_slot( $conn, $doctor_b, '2030-01-16', '11:30:00', 30, $tehran, SlotState::AVAILABLE, true );

		// 9. Private draft table entry -> must never be queried or exposed.
		$conn->drafts[] = [
			'doctor_id' => $doctor_a,
			'slot_time' => '2030-01-16 11:00',
		];

		$grid = $service->get_doctor_availability( Uuid::from_binary( $doctor_a ), Uuid::from_binary( $service_id ) );
		$this->assertInstanceOf( PublicAvailabilityGrid::class, $grid );
		$this->assertSame( Uuid::from_binary( $doctor_a ), $grid->doctor_id() );
		$this->assertSame( 9, $grid->revision() );
		$this->assertSame( 4, $grid->scheduling_revision() );
		$this->assertSame( 'Asia/Tehran', $grid->site_timezone() );
		$this->assertSame( 30, $grid->duration_minutes() );
		$this->assertCount( 30, $grid->horizon_dates() );
		$this->assertSame( '2030-01-15', $grid->horizon_dates()[0] );
		$this->assertSame( '2030-02-13', $grid->horizon_dates()[29] );

		// 30 days * 6 slots/day (09:00..12:00 step 30) = 180 slots.
		$this->assertCount( 180, $grid->slots() );

		// Verify individual normalized states.
		$s_past = $grid->find_slot( '2030-01-15', '09:00' );
		$this->assertNotNull( $s_past );
		$this->assertFalse( $s_past->is_selectable() );
		$this->assertSame( PublicAvailabilitySlotItem::STATUS_DISABLED, $s_past->status() );
		$this->assertNull( $s_past->slot_id() );

		$s_now = $grid->find_slot( '2030-01-15', '10:00' );
		$this->assertNotNull( $s_now );
		$this->assertFalse( $s_now->is_selectable() );
		$this->assertNull( $s_now->slot_id() );

		$s_open = $grid->find_slot( '2030-01-15', '10:30' );
		$this->assertNotNull( $s_open );
		$this->assertTrue( $s_open->is_selectable() );
		$this->assertSame( PublicAvailabilitySlotItem::STATUS_SELECTABLE, $s_open->status() );
		$this->assertSame( Uuid::from_binary( $open_slot ), $s_open->slot_id() );
		$this->assertSame( '2030-01-15T07:00:00.000000Z', $s_open->starts_at_utc() );
		$this->assertSame( '2030-01-15T07:30:00.000000Z', $s_open->ends_at_utc() );

		$s_expired_hold = $grid->find_slot( '2030-01-15', '11:00' );
		$this->assertNotNull( $s_expired_hold );
		$this->assertTrue( $s_expired_hold->is_selectable() );
		$this->assertSame( Uuid::from_binary( $expired_held_slot ), $s_expired_hold->slot_id() );

		$s_active_hold = $grid->find_slot( '2030-01-15', '11:30' );
		$this->assertNotNull( $s_active_hold );
		$this->assertFalse( $s_active_hold->is_selectable() );
		$this->assertSame( PublicAvailabilitySlotItem::STATUS_DISABLED, $s_active_hold->status() );
		$this->assertNull( $s_active_hold->slot_id() );

		// Every nonselectable condition on 2030-01-16 produces an identical disabled shape (only timestamps differ by slot position).
		foreach ( [ '09:00', '09:30', '10:00', '10:30', '11:00', '11:30' ] as $hm ) {
			$item = $grid->find_slot( '2030-01-16', $hm );
			$this->assertNotNull( $item );
			$this->assertFalse( $item->is_selectable() );
			$this->assertSame( PublicAvailabilitySlotItem::STATUS_DISABLED, $item->status() );
			$this->assertNull( $item->slot_id() );
			$this->assertSame(
				[ 'slotId', 'localDate', 'localStartTime', 'siteTimezone', 'startsAt', 'endsAt', 'status', 'selectable' ],
				array_keys( $item->to_rest_array() )
			);
		}

		// Off-grid, beyond-horizon, and other-doctor slots are absent.
		$this->assertNull( $grid->find_slot( '2030-01-16', '08:00' ) );
		$this->assertNull( $grid->find_slot( '2030-02-14', '09:00' ) );
		$this->assertNull( $grid->find_selectable_slot_by_id( Uuid::from_binary( $other_doc_slot ) ) );
		$this->assertNull( $grid->find_selectable_slot_by_id( Uuid::from_binary( $past_slot ) ) );
		$this->assertNull( $grid->find_selectable_slot_by_id( Uuid::from_binary( $now_slot ) ) );

		// Verify privacy of serialized payload: no hold owner, token, reason, state, draft, or CRM secrets.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure-PHP fallback when WordPress wp_json_encode() is unavailable.
		$rest_json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $grid->to_rest_array() ) : json_encode( $grid->to_rest_array() );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure-PHP fallback when WordPress wp_json_encode() is unavailable.
		$dto_json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $grid->to_array() ) : json_encode( $grid->to_array() );
		$this->assertIsString( $rest_json );
		$this->assertIsString( $dto_json );
		foreach (
			[
				'ctx-secret-visitor',
				'raw-secret-hold-token',
				'Field_8783_',
				'secret-api-key',
				'owner-01',
				'pipe-01',
				'stage-01',
				'didar.me',
				'persisted_state',
				'effective_state',
				'is_held',
				'booking_in_progress',
				'needs_review_locked',
				'unconfigured',
				'omitted_dst',
				'draft',
			] as $forbidden_fragment
		) {
			$this->assertStringNotContainsString( $forbidden_fragment, $rest_json );
			$this->assertStringNotContainsString( $forbidden_fragment, $dto_json );
		}

		// Verify indexed public SQL query was executed and mc_calendar_drafts / mc_hold_contexts were never touched.
		$this->assertTrue( $conn->used_public_slot_query );
		$this->assertFalse( $conn->touched_drafts_table );
		$this->assertFalse( $conn->touched_hold_contexts_table );
	}

	/**
	 * Verifies TZ-07 (local midnight rollover), TZ-08 (exact 30 local dates across DST), TZ-09 (UTC/local date mismatch), TZ-25 (explicit UTC Z), and TZ-02 (PHP tz independence).
	 */
	public function test_tz02_tz07_tz08_tz09_and_tz25_horizon_midnight_dst_mismatch_and_explicit_z(): void {
		$original_php_tz = date_default_timezone_get();

		try {
			// TZ-02: PHP default timezone differs from WordPress site timezone.
			// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Deliberately tests TZ-02 isolation from PHP default timezone.
			date_default_timezone_set( 'Pacific/Auckland' );

			// 1. TZ-07: 1 microsecond before Tehran midnight (2030-01-15T20:29:59.999999Z = 2030-01-15 23:59:59.999999 +03:30).
			$conn_before = $this->create_availability_db_fake( '2030-01-15 20:29:59.999999' );
			$this->seed_ready_didar_config( $conn_before );
			$conn_before->seed_scheduling_settings( 30, '01:00:00', '02:00:00', 'Asia/Tehran', 1 );
			$doc_tehran = $this->seed_doctor( $conn_before, true, 1, 1 );
			$tehran     = new DateTimeZone( 'Asia/Tehran' );

			// TZ-09: Slot on 2030-01-16 01:30 +03:30 is 2030-01-15T22:00:00.000000Z (UTC date Jan 15, local date Jan 16).
			$mismatch_slot = $this->seed_slot( $conn_before, $doc_tehran, '2030-01-16', '01:30:00', 30, $tehran, SlotState::AVAILABLE, true );
			// Day 30 (2030-02-13) included; Day 31 (2030-02-14 01:30 +03:30 = 2030-02-13T22:00:00Z) has UTC date Feb 13 (<720h!) but local_date Feb 14 -> must be ABSENT.
			$day30_slot = $this->seed_slot( $conn_before, $doc_tehran, '2030-02-13', '01:30:00', 30, $tehran, SlotState::AVAILABLE, true );
			$day31_slot = $this->seed_slot( $conn_before, $doc_tehran, '2030-02-14', '01:30:00', 30, $tehran, SlotState::AVAILABLE, true );

			$service_before = $this->create_service( $conn_before, 'Asia/Tehran' );
			$grid_before    = $service_before->get_doctor_availability( Uuid::from_binary( $doc_tehran ) );

			$this->assertSame( '2030-01-15', $grid_before->horizon_dates()[0] );
			$this->assertSame( '2030-02-13', $grid_before->horizon_dates()[29] );
			$this->assertCount( 30, $grid_before->horizon_dates() );

			$found_mismatch = $grid_before->find_slot( '2030-01-16', '01:30' );
			$this->assertNotNull( $found_mismatch );
			$this->assertTrue( $found_mismatch->is_selectable() );
			$this->assertSame( Uuid::from_binary( $mismatch_slot ), $found_mismatch->slot_id() );
			$this->assertSame( '2030-01-15T22:00:00.000000Z', $found_mismatch->starts_at_utc() );
			$this->assertSame( '2030-01-15T22:30:00.000000Z', $found_mismatch->ends_at_utc() );

			$found_day30 = $grid_before->find_slot( '2030-02-13', '01:30' );
			$this->assertNotNull( $found_day30 );
			$this->assertSame( Uuid::from_binary( $day30_slot ), $found_day30->slot_id() );
			$this->assertNull( $grid_before->find_slot( '2030-02-14', '01:30' ) );
			$this->assertNull( $grid_before->find_selectable_slot_by_id( Uuid::from_binary( $day31_slot ) ) );

			// 2. TZ-07: At Tehran midnight (2030-01-15T20:30:00.000000Z = 2030-01-16 00:00:00 +03:30), horizon shifts forward by 1 day.
			$conn_after          = clone $conn_before;
			$conn_after->utc_now = '2030-01-15 20:30:00.000000';
			$service_after       = $this->create_service( $conn_after, 'Asia/Tehran' );
			$grid_after          = $service_after->get_doctor_availability( Uuid::from_binary( $doc_tehran ) );
			$this->assertSame( '2030-01-16', $grid_after->horizon_dates()[0] );
			$this->assertSame( '2030-02-14', $grid_after->horizon_dates()[29] );
			$this->assertNull( $grid_after->find_slot( '2030-01-15', '01:30' ) );
			$found_day31 = $grid_after->find_slot( '2030-02-14', '01:30' );
			$this->assertNotNull( $found_day31 );
			$this->assertSame( Uuid::from_binary( $day31_slot ), $found_day31->slot_id() );

			// 3. TZ-08 & DST omission + TZ-09 negative UTC offset in America/New_York across spring transition (2030-03-10).
			$conn_ny = $this->create_availability_db_fake( '2030-03-01 04:30:00.000000' ); // 2030-02-28 23:30:00 EST (UTC date Mar 1, local date Feb 28!).
			$this->seed_ready_didar_config( $conn_ny );
			$conn_ny->seed_scheduling_settings( 30, '01:00:00', '04:00:00', 'America/New_York', 1 );
			$doc_ny = $this->seed_doctor( $conn_ny, true, 1, 1 );
			$ny     = new DateTimeZone( 'America/New_York' );

			// 2030-03-10 01:30 EST (-05:00) and 2030-03-10 03:00 EDT (-04:00) straddle spring gap 02:00..02:59.
			$slot_pre_gap  = $this->seed_slot( $conn_ny, $doc_ny, '2030-03-10', '01:30:00', 30, $ny, SlotState::AVAILABLE, true );
			$slot_post_gap = $this->seed_slot( $conn_ny, $doc_ny, '2030-03-10', '03:00:00', 30, $ny, SlotState::AVAILABLE, true );

			$service_ny = $this->create_service( $conn_ny, 'America/New_York' );
			$grid_ny    = $service_ny->get_doctor_availability( Uuid::from_binary( $doc_ny ) );

			$this->assertCount( 30, $grid_ny->horizon_dates() );
			$this->assertSame( '2030-02-28', $grid_ny->horizon_dates()[0] );
			$this->assertSame( '2030-03-29', $grid_ny->horizon_dates()[29] );
			$this->assertNull( $grid_ny->find_slot( '2030-03-10', '02:00' ) );
			$this->assertNull( $grid_ny->find_slot( '2030-03-10', '02:30' ) );
			$this->assertSame( Uuid::from_binary( $slot_pre_gap ), $grid_ny->find_slot( '2030-03-10', '01:30' )->slot_id() );
			$this->assertSame( Uuid::from_binary( $slot_post_gap ), $grid_ny->find_slot( '2030-03-10', '03:00' )->slot_id() );

			// TZ-25: Every instant field in both PHP DTO and REST array ends with explicit UTC 'Z' and 6 fractional digits.
			foreach ( $grid_ny->slots() as $slot_item ) {
				$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/', $slot_item->starts_at_utc() );
				$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/', $slot_item->ends_at_utc() );
				$this->assertSame( 'America/New_York', $slot_item->site_timezone() );
			}
		} finally {
			// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Restores previous PHP default timezone after test.
			date_default_timezone_set( $original_php_tz );
		}
	}

	/**
	 * Verifies eligibility enforcement (inactive doctor, missing doctor, inactive service, unassigned pair, malformed UUID).
	 */
	public function test_rejects_ineligible_doctors_unassigned_service_pairs_and_invalid_uuids(): void {
		$conn    = $this->create_availability_db_fake( '2030-01-15 06:00:00.000000' );
		$service = $this->create_service( $conn, 'Asia/Tehran' );
		$this->seed_ready_didar_config( $conn );
		$conn->seed_scheduling_settings( 30, '09:00:00', '10:00:00', 'Asia/Tehran', 1 );

		$active_doc   = $this->seed_doctor( $conn, true, 1, 1 );
		$inactive_doc = $this->seed_doctor( $conn, false, 1, 1 );
		$active_svc   = $this->seed_service( $conn, true );
		$inactive_svc = $this->seed_service( $conn, false );

		$conn->seed_assignment( $active_svc, $active_doc );
		$conn->seed_assignment( $inactive_svc, $active_doc );

		// Malformed doctor UUID.
		try {
			$service->get_doctor_availability( 'not-a-uuid' );
			$this->fail( 'Expected invalid_doctor_id exception.' );
		} catch ( PublicAvailabilityException $exception ) {
			$this->assertSame( PublicAvailabilityException::CODE_INVALID_DOCTOR_ID, $exception->error_code() );
			$this->assertSame( 400, $exception->status_code() );
		}

		// Malformed service UUID.
		try {
			$service->get_doctor_availability( Uuid::from_binary( $active_doc ), 'bad-service-uuid' );
			$this->fail( 'Expected invalid_service_id exception.' );
		} catch ( PublicAvailabilityException $exception ) {
			$this->assertSame( PublicAvailabilityException::CODE_INVALID_SERVICE_ID, $exception->error_code() );
			$this->assertSame( 400, $exception->status_code() );
		}

		// Inactive doctor.
		try {
			$service->get_doctor_availability( Uuid::from_binary( $inactive_doc ) );
			$this->fail( 'Expected doctor_not_eligible for inactive doctor.' );
		} catch ( PublicAvailabilityException $exception ) {
			$this->assertSame( PublicAvailabilityException::CODE_DOCTOR_NOT_ELIGIBLE, $exception->error_code() );
			$this->assertSame( 404, $exception->status_code() );
		}

		// Missing doctor UUID.
		try {
			$service->get_doctor_availability( Uuid::generate_v4() );
			$this->fail( 'Expected doctor_not_eligible for nonexistent doctor.' );
		} catch ( PublicAvailabilityException $exception ) {
			$this->assertSame( PublicAvailabilityException::CODE_DOCTOR_NOT_ELIGIBLE, $exception->error_code() );
		}

		// Active doctor paired with inactive service.
		try {
			$service->get_doctor_availability( Uuid::from_binary( $active_doc ), Uuid::from_binary( $inactive_svc ) );
			$this->fail( 'Expected doctor_not_eligible for inactive service.' );
		} catch ( PublicAvailabilityException $exception ) {
			$this->assertSame( PublicAvailabilityException::CODE_DOCTOR_NOT_ELIGIBLE, $exception->error_code() );
		}

		// Active doctor not assigned to another active service.
		$other_active_svc = $this->seed_service( $conn, true );
		try {
			$service->get_doctor_availability( Uuid::from_binary( $active_doc ), Uuid::from_binary( $other_active_svc ) );
			$this->fail( 'Expected doctor_not_eligible for unassigned service-doctor pair.' );
		} catch ( PublicAvailabilityException $exception ) {
			$this->assertSame( PublicAvailabilityException::CODE_DOCTOR_NOT_ELIGIBLE, $exception->error_code() );
		}
	}

	/**
	 * Verifies gating on unhealthy Didar readiness, maintenance mode, uninitialized scheduling, and WordPress timezone/mirror errors.
	 */
	public function test_gates_unhealthy_integration_maintenance_uninitialized_and_timezone_configurations(): void {
		// 1. Disabled Didar integration -> 503 booking_unavailable.
		$conn = $this->create_availability_db_fake( '2030-01-15 06:00:00.000000' );
		$conn->seed_scheduling_settings( 30, '09:00:00', '10:00:00', 'Asia/Tehran', 1 );
		$doctor_id = $this->seed_doctor( $conn, true, 1, 1 );
		$service   = $this->create_service( $conn, 'Asia/Tehran' );

		try {
			$service->get_doctor_availability( Uuid::from_binary( $doctor_id ) );
			$this->fail( 'Expected booking_unavailable when Didar integration is unconfigured.' );
		} catch ( PublicAvailabilityException $exception ) {
			$this->assertSame( PublicAvailabilityException::CODE_BOOKING_UNAVAILABLE, $exception->error_code() );
			$this->assertSame( 503, $exception->status_code() );
			$envelope = $exception->to_safe_envelope()->to_array();
			$this->assertSame( 'booking_unavailable', $envelope['code'] );
			$this->assertSame( 503, $envelope['data']['status'] );
		}

		// 2. Ready Didar settings but missing required field map -> 503 booking_unavailable.
		$this->seed_ready_didar_config( $conn, true );
		try {
			$service->get_doctor_availability( Uuid::from_binary( $doctor_id ) );
			$this->fail( 'Expected booking_unavailable when required fixed field map is missing.' );
		} catch ( PublicAvailabilityException $exception ) {
			$this->assertSame( PublicAvailabilityException::CODE_BOOKING_UNAVAILABLE, $exception->error_code() );
		}

		// 3. Maintenance mode active -> 503 scheduling_maintenance_mode.
		$this->seed_ready_didar_config( $conn, false );
		$maintenance_service = $this->create_service( $conn, 'Asia/Tehran', true );
		try {
			$maintenance_service->get_doctor_availability( Uuid::from_binary( $doctor_id ) );
			$this->fail( 'Expected scheduling_maintenance_mode.' );
		} catch ( PublicAvailabilityException $exception ) {
			$this->assertSame( PublicAvailabilityException::CODE_MAINTENANCE, $exception->error_code() );
			$this->assertSame( 503, $exception->status_code() );
		}

		// 4. Scheduling settings uninitialized -> 503 scheduling_uninitialized.
		$conn->scheduling_settings = null;
		try {
			$service->get_doctor_availability( Uuid::from_binary( $doctor_id ) );
			$this->fail( 'Expected scheduling_uninitialized.' );
		} catch ( PublicAvailabilityException $exception ) {
			$this->assertSame( PublicAvailabilityException::CODE_UNINITIALIZED, $exception->error_code() );
			$this->assertSame( 503, $exception->status_code() );
		}

		// 5. Fixed-offset or mirror-mismatched WordPress timezone -> TimezoneConfigurationException.
		$conn->seed_scheduling_settings( 30, '09:00:00', '10:00:00', 'Asia/Tehran', 1 );
		foreach ( [ '+03:30', '', 'Europe/London' ] as $bad_wp_tz ) {
			$tz_gated_service = $this->create_service( $conn, $bad_wp_tz );
			try {
				$tz_gated_service->get_doctor_availability( Uuid::from_binary( $doctor_id ) );
				$this->fail( "Expected TimezoneConfigurationException for WP timezone '{$bad_wp_tz}'." );
			} catch ( TimezoneConfigurationException $exception ) {
				$this->assertSame( TimezoneConfigurationException::ERROR_CODE, $exception->error_code() );
			}
		}
	}

	/**
	 * Constructs a PublicAvailabilityService backed by the in-memory fake connection.
	 *
	 * @param QueryableDatabaseConnectionInterface $conn             Fake DB connection.
	 * @param string                               $wp_timezone      WordPress wp_timezone_string() value.
	 * @param bool                                 $maintenance_mode Whether maintenance mode option is enabled.
	 * @return PublicAvailabilityService
	 */
	private function create_service(
		QueryableDatabaseConnectionInterface $conn,
		string $wp_timezone,
		bool $maintenance_mode = false
	): PublicAvailabilityService {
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

		return new PublicAvailabilityService(
			$conn,
			new DoctorRepository( $conn, $config ),
			new ServiceDoctorAssignmentRepository( $conn, $config ),
			new SchedulingSettingsRepository( $conn, $config ),
			new DoctorSlotRepository( $conn, $config ),
			new SlotHoldRepository( $conn, $config ),
			$readiness,
			$tz_authority,
			$maintenance_store
		);
	}

	/**
	 * Seeds enabled Didar settings and all 11 required fixed field mappings (optionally omitting one for failure testing).
	 *
	 * @param object $conn               Fake DB connection.
	 * @param bool   $omit_one_fixed_map Whether to omit one required fixed field map.
	 * @return void
	 */
	private function seed_ready_didar_config( object $conn, bool $omit_one_fixed_map = false ): void {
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
		$skipped               = false;

		foreach ( $registry->fixed_definitions() as $definition ) {
			if ( $omit_one_fixed_map && ! $skipped ) {
				$skipped = true;
				continue;
			}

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
	 * @param object $conn          Fake DB connection.
	 * @param bool   $is_active     Active flag.
	 * @param int    $revision      Doctor calendar revision.
	 * @param int    $sched_rev     Global scheduling revision.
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

		$is_in_progress = SlotState::BOOKING_IN_PROGRESS === $state;

		$conn->slots[ $slot_id ] = [
			'slot_id'           => $slot_id,
			'doctor_id'         => $doctor_id,
			'local_date'        => $local_date,
			'local_start_time'  => $local_hms,
			'starts_at_utc'     => InstantCodec::format_db_utc( $starts_utc ),
			'ends_at_utc'       => InstantCodec::format_db_utc( $ends_utc ),
			'state'             => $state,
			'enabled'           => $enabled ? 1 : 0,
			'commit_token_hash' => $is_in_progress ? Crypto::hash_token( 'commit-secret' ) : null,
			'commit_started_at' => $is_in_progress ? '2030-01-15 06:00:00.000000' : null,
			'commit_expires_at' => $is_in_progress ? '2030-01-15 06:02:00.000000' : null,
			'created_at'        => '2030-01-01 00:00:00.000000',
			'updated_at'        => '2030-01-01 00:00:00.000000',
		];

		return $slot_id;
	}

	/**
	 * Creates an in-memory queryable DB fake honoring UTC session checks, indexed public slot queries, holds, and catalog joins.
	 *
	 * @param string $utc_now Authoritative DB UTC_TIMESTAMP(6) string.
	 * @return QueryableDatabaseConnectionInterface
	 */
	private function create_availability_db_fake( string $utc_now ): QueryableDatabaseConnectionInterface {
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
			 * Holds keyed by binary slot_id.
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
			 * Drafts fixture array (must never be read).
			 *
			 * @var array<int, array<string, mixed>>
			 */
			public array $drafts = [];

			/**
			 * Tracks whether indexed public slot query was invoked.
			 *
			 * @var bool
			 */
			public bool $used_public_slot_query = false;

			/**
			 * Tracks whether mc_calendar_drafts was touched.
			 *
			 * @var bool
			 */
			public bool $touched_drafts_table = false;

			/**
			 * Tracks whether mc_hold_contexts was touched.
			 *
			 * @var bool
			 */
			public bool $touched_hold_contexts_table = false;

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
			 * Seeds a mc_slot_holds row.
			 *
			 * @param string $slot_id    16-byte binary slot UUID.
			 * @param string $raw_ctx    Raw context secret.
			 * @param string $raw_token  Raw hold token.
			 * @param string $issued_at  UTC DATETIME(6).
			 * @param string $expires_at UTC DATETIME(6).
			 * @return void
			 */
			public function seed_hold(
				string $slot_id,
				string $raw_ctx,
				string $raw_token,
				string $issued_at,
				string $expires_at
			): void {
				$this->holds[ $slot_id ] = [
					'slot_id'         => $slot_id,
					'context_hash'    => Crypto::hash_token( $raw_ctx ),
					'hold_token_hash' => Crypto::hash_token( $raw_token ),
					'issued_at'       => $issued_at,
					'expires_at'      => $expires_at,
				];
			}

			/**
			 * Begins transaction.
			 *
			 * @return void
			 */
			public function begin_transaction(): void {
			}

			/**
			 * Commits transaction.
			 *
			 * @return void
			 */
			public function commit(): void {
			}

			/**
			 * Rolls back transaction.
			 *
			 * @return void
			 */
			public function rollback(): void {
			}

			/**
			 * Executes raw SQL statement.
			 *
			 * @param string $sql SQL statement.
			 * @return int|bool
			 */
			public function query( string $sql ) {
				return $this->execute( $sql );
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
			 * Executes non-query statement.
			 *
			 * @param string       $sql    SQL query.
			 * @param array<mixed> $params Parameters.
			 * @return int
			 * @throws DatabaseQueryException When a write query is attempted on the read-only availability path.
			 */
			public function execute( string $sql, array $params = [] ): int {
				unset( $params );

				if ( false !== strpos( $sql, 'SET time_zone =' ) ) {
					$this->session_tz = '+00:00';

					return 0;
				}

				throw new DatabaseQueryException( 'Public availability query must be strictly read-only.' );
			}

			/**
			 * Returns single scalar value.
			 *
			 * @param string       $sql    SQL query.
			 * @param array<mixed> $params Parameters.
			 * @return string|null
			 */
			public function get_var( string $sql, array $params = [] ): ?string {
				unset( $params );

				if ( 'SELECT @@session.time_zone' === $sql ) {
					return $this->session_tz;
				}

				if ( 'SELECT UTC_TIMESTAMP(6)' === $sql ) {
					return $this->utc_now;
				}

				return null;
			}

			/**
			 * Executes read queries against in-memory tables.
			 *
			 * @param string       $sql    SQL query.
			 * @param array<mixed> $params Parameters.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_rows( string $sql, array $params = [] ): array {
				if ( false !== strpos( $sql, 'mc_calendar_drafts' ) ) {
					$this->touched_drafts_table = true;
				}

				if ( false !== strpos( $sql, 'mc_hold_contexts' ) ) {
					$this->touched_hold_contexts_table = true;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_didar_settings`' ) ) {
					return null !== $this->didar_settings ? [ $this->didar_settings ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_didar_field_map`' ) ) {
					return array_values( $this->didar_field_map );
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_scheduling_settings`' ) ) {
					return null !== $this->scheduling_settings ? [ $this->scheduling_settings ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_service_doctors` sd' ) && false !== strpos( $sql, 's.`is_active` = 1 AND d.`is_active` = 1' ) ) {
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

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctors` WHERE `doctor_id` = ?' ) ) {
					$doctor_id = (string) $params[0];

					return isset( $this->doctors[ $doctor_id ] ) ? [ $this->doctors[ $doctor_id ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_calendar_revisions` WHERE `doctor_id` = ?' ) ) {
					$doctor_id = (string) $params[0];

					return isset( $this->revisions[ $doctor_id ] ) ? [ $this->revisions[ $doctor_id ] ] : [];
				}

				if (
					false !== strpos( $sql, 'FROM `wp_mc_doctor_slots`' )
					&& false !== strpos( $sql, 'AND `enabled` = 1 AND `state` = ? AND `starts_at_utc` > ?' )
				) {
					$this->used_public_slot_query = true;
					$doctor_id                    = (string) $params[0];
					$start_date                   = (string) $params[1];
					$end_date                     = (string) $params[2];
					$state                        = (string) $params[3];
					$utc_cutoff                   = (string) $params[4];

					$matched = [];
					foreach ( $this->slots as $row ) {
						if (
							$row['doctor_id'] === $doctor_id
							&& $row['local_date'] >= $start_date
							&& $row['local_date'] <= $end_date
							&& 1 === (int) $row['enabled']
							&& $row['state'] === $state
							&& $row['starts_at_utc'] > $utc_cutoff
						) {
							$matched[] = $row;
						}
					}

					usort(
						$matched,
						static function ( array $a, array $b ): int {
							$date_cmp = strcmp( (string) $a['local_date'], (string) $b['local_date'] );

							return 0 !== $date_cmp ? $date_cmp : strcmp( (string) $a['local_start_time'], (string) $b['local_start_time'] );
						}
					);

					return $matched;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_slot_holds` WHERE `slot_id` IN' ) ) {
					$has_explicit_cutoff = false !== strpos( $sql, 'AND `expires_at` > ?' );
					$cutoff              = $has_explicit_cutoff ? (string) $params[ count( $params ) - 1 ] : $this->utc_now;
					$slot_ids            = $has_explicit_cutoff ? array_slice( $params, 0, count( $params ) - 1 ) : $params;
					$id_set              = array_fill_keys( $slot_ids, true );

					$rows = [];
					foreach ( $this->holds as $hold ) {
						if ( isset( $id_set[ $hold['slot_id'] ] ) && $hold['expires_at'] > $cutoff ) {
							$rows[] = [ 'slot_id' => $hold['slot_id'] ];
						}
					}

					return $rows;
				}

				return [];
			}
		};
	}
}
