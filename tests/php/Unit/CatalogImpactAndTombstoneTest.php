<?php
/**
 * Unit tests for catalog impact operations, warnings, exact invalidation, calendar conflicts, and immutable tombstones (IMP-020 / AC-007).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Booking\Catalog\BookedTombstoneRecord;
use MahanClinic\Booking\Booking\Catalog\BookedTombstoneRepository;
use MahanClinic\Booking\Booking\Catalog\CatalogImpactException;
use MahanClinic\Booking\Booking\Catalog\CatalogImpactService;
use MahanClinic\Booking\Booking\Catalog\CatalogImpactWarning;
use MahanClinic\Booking\Booking\Catalog\CatalogSlotInvalidationHook;
use MahanClinic\Booking\Booking\Catalog\CatalogValidationException;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\DoctorService;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentRepository;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentService;
use MahanClinic\Booking\Booking\Catalog\ServiceDomainService;
use MahanClinic\Booking\Booking\Catalog\ServiceRepository;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftRepository;
use MahanClinic\Booking\Booking\Scheduling\DoctorCalendarException;
use MahanClinic\Booking\Booking\Scheduling\DoctorCalendarService;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Slots\AdministrativeSlotInvalidator;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Uuid;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies AC-007 warnings, doctor/service deactivation & deletion, assignment removal, lock order, C5 conflicts, and tombstone retention.
 */
final class CatalogImpactAndTombstoneTest extends TestCase {

	/**
	 * AC-007 + Doctor deactivation: warns with future booked counts without customer data, removes eligibility/holds, bumps revision, preserves slots.
	 */
	public function test_doctor_deactivation_warns_invalidates_holds_preserves_slots_and_drops_eligibility(): void {
		$conn = $this->create_catalog_db_fake();
		$env  = $this->create_wired_services( $conn, true );

		$service = $env['service_domain']->create(
			[
				'fa' => 'قلب و عروق',
				'ar' => 'القلب',
				'en' => 'Cardiology',
			],
			true
		);
		$doctor  = $env['doctor_service']->create(
			[
				'fa' => 'دکتر رضایی',
				'ar' => 'د. رضائي',
				'en' => 'Dr. Rezaei',
			],
			true
		);
		$env['assignment_service']->assign( $service->service_id(), $doctor->doctor_id() );
		$rev_before = $conn->revisions[ $doctor->doctor_id_binary() ]['revision'];

		$s_held        = $this->seed_slot( $conn, $doctor->doctor_id_binary(), SlotState::AVAILABLE, true, '2035-06-01', '09:00:00', '2035-06-01 05:30:00.000000', '2035-06-01 06:00:00.000000' );
		$s_booked      = $this->seed_slot( $conn, $doctor->doctor_id_binary(), SlotState::BOOKED, true, '2035-06-01', '09:30:00', '2035-06-01 06:00:00.000000', '2035-06-01 06:30:00.000000' );
		$s_needs_rev   = $this->seed_slot( $conn, $doctor->doctor_id_binary(), SlotState::NEEDS_REVIEW_LOCKED, true, '2035-06-01', '10:00:00', '2035-06-01 06:30:00.000000', '2035-06-01 07:00:00.000000' );
		$s_past_booked = $this->seed_slot( $conn, $doctor->doctor_id_binary(), SlotState::BOOKED, true, '2020-01-01', '09:00:00', '2020-01-01 05:30:00.000000', '2020-01-01 06:00:00.000000' );
		unset( $s_past_booked );

		$ctx_hash = Crypto::hash_token( 'ctx-secret-customer-a' );
		$tok_hash = Crypto::hash_token( 'hold-token-a' );
		$this->seed_hold( $conn, $s_held, $ctx_hash, $tok_hash, '2035-05-01 00:00:00.000000', '2035-05-01 00:10:00.000000' );

		// Unconfirmed deactivation throws 409 with non-sensitive warning (AC-007).
		try {
			$env['impact_service']->deactivate_doctor( $doctor->doctor_id(), false );
			$this->fail( 'Expected CatalogImpactException requiring confirmation.' );
		} catch ( CatalogImpactException $exception ) {
			$this->assertSame( 409, $exception->getCode() );
			$this->assertSame( CatalogImpactException::CODE_CONFIRMATION_REQUIRED, $exception->error_code() );
			$warning = $exception->warning();
			$this->assertInstanceOf( CatalogImpactWarning::class, $warning );
			$this->assertTrue( $warning->requires_confirmation() );
			$this->assertTrue( $warning->can_proceed() );
			$this->assertSame( 1, $warning->active_holds_to_invalidate_count() );
			$this->assertSame( 1, $warning->future_booked_slots_count() );
			$this->assertSame( 1, $warning->future_needs_review_slots_count() );
			$this->assertSame( 1, $warning->future_unbooked_slots_count() );
			$this->assertSame( 0, $warning->tombstones_to_create_count() );
			$this->assertTrue( $warning->admin_notification_responsibility() );

			// Warning payload exposes zero hold-context/token/customer/CRM identifiers.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure unit test without WordPress core loaded.
			$serialized = json_encode( $warning->to_array() );
			$this->assertIsString( $serialized );
			$this->assertStringNotContainsString( bin2hex( $ctx_hash ), $serialized );
			$this->assertStringNotContainsString( 'hold-token-a', $serialized );
			$this->assertStringNotContainsString( 'customer', strtolower( str_replace( 'customers', '', $serialized ) ) );
		}

		// Doctor and hold still intact before confirmation.
		$this->assertTrue( $env['doctor_service']->is_eligible_for_booking( $doctor->doctor_id() ) );
		$this->assertArrayHasKey( $s_held, $conn->holds );

		// Confirm deactivation.
		$result = $env['impact_service']->deactivate_doctor( $doctor->doctor_id(), true );
		$this->assertTrue( $result->mutated() );
		$this->assertSame( 1, $result->holds_invalidated_count() );
		$this->assertFalse( $result->doctor()->is_active() );

		// Eligibility removed, holds deleted without touching mc_hold_contexts, slots preserved, revision bumped once.
		$this->assertFalse( $env['doctor_service']->is_eligible_for_booking( $doctor->doctor_id() ) );
		$this->assertSame( [], $env['assignment_service']->list_eligible_doctors_for_service_public( $service->service_id() ) );
		$this->assertSame( [], $conn->holds );
		$this->assertFalse( $conn->touched_hold_contexts );
		$this->assertSame( $rev_before + 1, $conn->revisions[ $doctor->doctor_id_binary() ]['revision'] );
		$this->assertArrayHasKey( $s_held, $conn->slots );
		$this->assertArrayHasKey( $s_booked, $conn->slots );
		$this->assertArrayHasKey( $s_needs_rev, $conn->slots );
		$this->assertSame( [], $conn->tombstones );

		// Second deactivation on already-inactive doctor is an idempotent no-op without bumping revision.
		$noop = $env['impact_service']->deactivate_doctor( $doctor->doctor_id(), false );
		$this->assertFalse( $noop->mutated() );
		$this->assertSame( $rev_before + 1, $conn->revisions[ $doctor->doctor_id_binary() ]['revision'] );
	}

	/**
	 * AC-007 + Doctor deletion: warns, blocks booking_in_progress, invalidates unbooked holds, removes unbooked slots, and preserves future terminal tombstones only.
	 */
	public function test_doctor_deletion_warns_blocks_commit_cleans_unbooked_and_creates_future_only_tombstones(): void {
		$conn = $this->create_catalog_db_fake();
		$env  = $this->create_wired_services( $conn, true );

		$doctor        = $env['doctor_service']->create(
			[
				'fa' => 'دکتر حسینی',
				'ar' => 'د. حسيني',
				'en' => 'Dr. Hosseini',
			],
			true
		);
		$s_avail_held  = $this->seed_slot( $conn, $doctor->doctor_id_binary(), SlotState::AVAILABLE, true, '2035-06-02', '09:00:00', '2035-06-02 05:30:00.000000', '2035-06-02 06:00:00.000000' );
		$s_unavail     = $this->seed_slot( $conn, $doctor->doctor_id_binary(), SlotState::UNAVAILABLE, false, '2035-06-02', '09:30:00', '2035-06-02 06:00:00.000000', '2035-06-02 06:30:00.000000' );
		$s_booked      = $this->seed_slot( $conn, $doctor->doctor_id_binary(), SlotState::BOOKED, true, '2035-06-02', '10:00:00', '2035-06-02 06:30:00.000000', '2035-06-02 07:00:00.000000' );
		$s_needs_rev   = $this->seed_slot( $conn, $doctor->doctor_id_binary(), SlotState::NEEDS_REVIEW_LOCKED, true, '2035-06-02', '10:30:00', '2035-06-02 07:00:00.000000', '2035-06-02 07:30:00.000000' );
		$s_in_prog     = $this->seed_slot( $conn, $doctor->doctor_id_binary(), SlotState::BOOKING_IN_PROGRESS, true, '2035-06-02', '11:00:00', '2035-06-02 07:30:00.000000', '2035-06-02 08:00:00.000000' );
		$s_past_booked = $this->seed_slot( $conn, $doctor->doctor_id_binary(), SlotState::BOOKED, true, '2020-01-02', '10:00:00', '2020-01-02 06:30:00.000000', '2020-01-02 07:00:00.000000' );

		$this->seed_hold( $conn, $s_avail_held, Crypto::hash_token( 'ctx-del' ), Crypto::hash_token( 'tok-del' ), '2035-05-01 00:00:00.000000', '2035-05-01 00:10:00.000000' );

		// Draft for this doctor must also be deleted with doctor config.
		$conn->drafts['d1'] = [ 'doctor_id' => $doctor->doctor_id_binary() ];

		// Active booking_in_progress blocks confirmed deletion and exposes warning details.
		$preview_blocked = $env['impact_service']->preview_doctor_deletion( $doctor->doctor_id() );
		$this->assertFalse( $preview_blocked->can_proceed() );
		$this->assertSame( CatalogImpactWarning::BLOCK_BOOKING_IN_PROGRESS, $preview_blocked->blocking_reason() );
		$this->assertSame( 1, $preview_blocked->future_in_progress_slots_count() );

		try {
			$env['impact_service']->delete_doctor( $doctor->doctor_id(), true );
			$this->fail( 'Expected CatalogImpactException when booking_in_progress exists.' );
		} catch ( CatalogImpactException $exception ) {
			$this->assertSame( 409, $exception->getCode() );
			$this->assertSame( CatalogImpactException::CODE_BOOKING_IN_PROGRESS_BLOCKED, $exception->error_code() );
			$this->assertArrayHasKey( $doctor->doctor_id_binary(), $conn->doctors );
			$this->assertArrayHasKey( $s_avail_held, $conn->holds );
		}

		// Clear in-progress lease -> unconfirmed deletion shows AC-007 warning.
		unset( $conn->slots[ $s_in_prog ] );
		try {
			$env['impact_service']->delete_doctor( $doctor->doctor_id(), false );
			$this->fail( 'Expected confirmation_required warning before doctor deletion.' );
		} catch ( CatalogImpactException $exception ) {
			$this->assertSame( CatalogImpactException::CODE_CONFIRMATION_REQUIRED, $exception->error_code() );
			$w = $exception->warning();
			$this->assertTrue( $w->can_proceed() );
			$this->assertSame( 1, $w->active_holds_to_invalidate_count() );
			$this->assertSame( 2, $w->future_unbooked_slots_count() );
			$this->assertSame( 1, $w->future_booked_slots_count() );
			$this->assertSame( 1, $w->future_needs_review_slots_count() );
			$this->assertSame( 2, $w->tombstones_to_create_count() );
			$this->assertTrue( $w->admin_notification_responsibility() );
		}

		// Confirm deletion: unbooked slots and holds deleted, past booked ignored, future terminal tombstones retained.
		$result = $env['impact_service']->delete_doctor( $doctor->doctor_id(), true );
		$this->assertTrue( $result->mutated() );
		$this->assertSame( 1, $result->holds_invalidated_count() );
		$this->assertSame( 2, $result->unbooked_slots_removed_count() );
		$this->assertSame( 2, $result->tombstones_created_count() );

		$this->assertSame( [], $conn->holds );
		$this->assertFalse( $conn->touched_hold_contexts );
		$this->assertSame( [], $conn->slots );
		$this->assertSame( [], $conn->doctors );
		$this->assertSame( [], $conn->revisions );
		$this->assertSame( [], $conn->drafts );

		// Only the 2 future terminal slots have tombstones; unbooked/past slots have none.
		$this->assertCount( 2, $conn->tombstones );
		$this->assertArrayHasKey( $s_booked, $conn->tombstones );
		$this->assertArrayHasKey( $s_needs_rev, $conn->tombstones );
		$this->assertArrayNotHasKey( $s_avail_held, $conn->tombstones );
		$this->assertArrayNotHasKey( $s_unavail, $conn->tombstones );
		$this->assertArrayNotHasKey( $s_past_booked, $conn->tombstones );

		$active_tombstones = $env['impact_service']->list_active_tombstones_for_admin();
		$this->assertCount( 2, $active_tombstones );
	}

	/**
	 * AC-007 + Service deactivation & deletion: warns, removes eligibility, invalidates assigned doctors' holds, bumps revisions, and preserves slots.
	 */
	public function test_service_deactivation_and_deletion_warn_invalidate_holds_bump_revisions_and_preserve_other_services(): void {
		$conn = $this->create_catalog_db_fake();
		$env  = $this->create_wired_services( $conn, true );

		$svc_a = $env['service_domain']->create(
			[
				'fa' => 'دندانپزشکی',
				'ar' => 'طب الأسنان',
				'en' => 'Dental',
			],
			true
		);
		$svc_b = $env['service_domain']->create(
			[
				'fa' => 'ارتودنسی',
				'ar' => 'تقويم الأسنان',
				'en' => 'Orthodontics',
			],
			true
		);
		$doc_1 = $env['doctor_service']->create(
			[
				'fa' => 'دکتر یک',
				'ar' => 'د. واحد',
				'en' => 'Dr. One',
			],
			true
		);
		$doc_2 = $env['doctor_service']->create(
			[
				'fa' => 'دکتر دو',
				'ar' => 'د. اثنان',
				'en' => 'Dr. Two',
			],
			true
		);

		$env['assignment_service']->assign( $svc_a->service_id(), $doc_1->doctor_id() );
		$env['assignment_service']->assign( $svc_a->service_id(), $doc_2->doctor_id() );
		$env['assignment_service']->assign( $svc_b->service_id(), $doc_1->doctor_id() );

		$rev1_before = $conn->revisions[ $doc_1->doctor_id_binary() ]['revision'];
		$rev2_before = $conn->revisions[ $doc_2->doctor_id_binary() ]['revision'];

		$s1_avail  = $this->seed_slot( $conn, $doc_1->doctor_id_binary(), SlotState::AVAILABLE, true, '2035-06-03', '09:00:00', '2035-06-03 05:30:00.000000', '2035-06-03 06:00:00.000000' );
		$s1_booked = $this->seed_slot( $conn, $doc_1->doctor_id_binary(), SlotState::BOOKED, true, '2035-06-03', '09:30:00', '2035-06-03 06:00:00.000000', '2035-06-03 06:30:00.000000' );
		$s2_avail  = $this->seed_slot( $conn, $doc_2->doctor_id_binary(), SlotState::AVAILABLE, true, '2035-06-03', '10:00:00', '2035-06-03 06:30:00.000000', '2035-06-03 07:00:00.000000' );

		$this->seed_hold( $conn, $s1_avail, Crypto::hash_token( 'ctx-s1' ), Crypto::hash_token( 'tok-s1' ), '2035-05-01 00:00:00.000000', '2035-05-01 00:10:00.000000' );
		$this->seed_hold( $conn, $s2_avail, Crypto::hash_token( 'ctx-s2' ), Crypto::hash_token( 'tok-s2' ), '2035-05-01 00:00:00.000000', '2035-05-01 00:10:00.000000' );

		// Deactivate service A without confirmation -> 409 warning with booked/hold counts.
		try {
			$env['impact_service']->deactivate_service( $svc_a->service_id(), false );
			$this->fail( 'Expected CatalogImpactException before service deactivation.' );
		} catch ( CatalogImpactException $exception ) {
			$w = $exception->warning();
			$this->assertSame( 409, $exception->getCode() );
			$this->assertSame( 2, $w->active_holds_to_invalidate_count() );
			$this->assertSame( 1, $w->future_booked_slots_count() );
			$this->assertSame( 2, $w->assigned_related_count() );
			$this->assertTrue( $w->admin_notification_responsibility() );
		}

		// Confirm deactivation of service A.
		$deact_res = $env['impact_service']->deactivate_service( $svc_a->service_id(), true );
		$this->assertTrue( $deact_res->mutated() );
		$this->assertFalse( $deact_res->service()->is_active() );
		$this->assertSame( 2, $deact_res->holds_invalidated_count() );
		$this->assertSame( [], $conn->holds );
		$this->assertFalse( $conn->touched_hold_contexts );
		$this->assertSame( $rev1_before + 1, $conn->revisions[ $doc_1->doctor_id_binary() ]['revision'] );
		$this->assertSame( $rev2_before + 1, $conn->revisions[ $doc_2->doctor_id_binary() ]['revision'] );
		$this->assertNull( $env['service_domain']->find_active_for_public( $svc_a->service_id() ) );
		$this->assertFalse( $env['assignment_service']->is_pair_eligible_for_public_booking( $svc_a->service_id(), $doc_1->doctor_id() ) );
		$this->assertTrue( $env['assignment_service']->is_pair_eligible_for_public_booking( $svc_b->service_id(), $doc_1->doctor_id() ) );

		// Re-seed holds and test confirmed deletion of service B (preserves doc_1's slots and svc_a assignments!).
		$this->seed_hold( $conn, $s1_avail, Crypto::hash_token( 'ctx-sb' ), Crypto::hash_token( 'tok-sb' ), '2035-05-01 00:00:00.000000', '2035-05-01 00:10:00.000000' );
		try {
			$env['impact_service']->delete_service( $svc_b->service_id(), false );
			$this->fail( 'Expected CatalogImpactException before service deletion.' );
		} catch ( CatalogImpactException $exception ) {
			$this->assertSame( CatalogImpactException::CODE_CONFIRMATION_REQUIRED, $exception->error_code() );
			$this->assertSame( 1, $exception->warning()->active_holds_to_invalidate_count() );
			$this->assertSame( 1, $exception->warning()->future_booked_slots_count() );
		}

		$del_res = $env['impact_service']->delete_service( $svc_b->service_id(), true );
		$this->assertTrue( $del_res->mutated() );
		$this->assertSame( 1, $del_res->holds_invalidated_count() );
		$this->assertNull( $env['service_domain']->get_for_admin( $svc_b->service_id() ) );
		$this->assertSame( [], $conn->holds );
		$this->assertArrayHasKey( $s1_avail, $conn->slots );
		$this->assertArrayHasKey( $s1_booked, $conn->slots );
		$this->assertSame( $rev1_before + 2, $conn->revisions[ $doc_1->doctor_id_binary() ]['revision'] );
		$this->assertCount( 2, $env['assignment_service']->list_assigned_doctors_for_admin( $svc_a->service_id() ) );
	}

	/**
	 * Assignment removal & multi-doctor sync: warns, removes pair eligibility, invalidates holds, preserves other-service slots, and maintains canonical lock order.
	 */
	public function test_assignment_removal_and_sync_warn_invalidate_holds_and_preserve_canonical_lock_order(): void {
		$conn = $this->create_catalog_db_fake();
		$env  = $this->create_wired_services( $conn, true );

		$svc_a = $env['service_domain']->create(
			[
				'fa' => 'چشم',
				'ar' => 'العيون',
				'en' => 'Eye',
			],
			true
		);
		$svc_b = $env['service_domain']->create(
			[
				'fa' => 'گوش',
				'ar' => 'الأنف والأذن',
				'en' => 'ENT',
			],
			true
		);

		$d_pair = Uuid::sort_binary( [ Uuid::generate_v4_binary(), Uuid::generate_v4_binary() ] );
		$doc_1  = $env['doctor_service']->create(
			[
				'fa' => 'دکتر الف',
				'ar' => 'د. ألف',
				'en' => 'Dr. Alpha',
			],
			true
		);
		$doc_2  = $env['doctor_service']->create(
			[
				'fa' => 'دکتر ب',
				'ar' => 'د. باء',
				'en' => 'Dr. Beta',
			],
			true
		);
		unset( $d_pair );

		$env['assignment_service']->assign( $svc_a->service_id(), $doc_1->doctor_id() );
		$env['assignment_service']->assign( $svc_a->service_id(), $doc_2->doctor_id() );
		$env['assignment_service']->assign( $svc_b->service_id(), $doc_1->doctor_id() );

		$s1_avail = $this->seed_slot( $conn, $doc_1->doctor_id_binary(), SlotState::AVAILABLE, true, '2035-06-04', '09:00:00', '2035-06-04 05:30:00.000000', '2035-06-04 06:00:00.000000' );
		$s2_avail = $this->seed_slot( $conn, $doc_2->doctor_id_binary(), SlotState::AVAILABLE, true, '2035-06-04', '10:00:00', '2035-06-04 06:30:00.000000', '2035-06-04 07:00:00.000000' );
		$this->seed_hold( $conn, $s1_avail, Crypto::hash_token( 'ctx-1' ), Crypto::hash_token( 'tok-1' ), '2035-05-01 00:00:00.000000', '2035-05-01 00:10:00.000000' );
		$this->seed_hold( $conn, $s2_avail, Crypto::hash_token( 'ctx-2' ), Crypto::hash_token( 'tok-2' ), '2035-05-01 00:00:00.000000', '2035-05-01 00:10:00.000000' );

		// Single assignment removal requires confirmation when assignment exists.
		try {
			$env['impact_service']->remove_assignment( $svc_b->service_id(), $doc_1->doctor_id(), false );
			$this->fail( 'Expected CatalogImpactException for unconfirmed assignment removal.' );
		} catch ( CatalogImpactException $exception ) {
			$this->assertSame( 409, $exception->getCode() );
			$this->assertSame( 1, $exception->warning()->active_holds_to_invalidate_count() );
		}

		$rem_res = $env['impact_service']->remove_assignment( $svc_b->service_id(), $doc_1->doctor_id(), true );
		$this->assertTrue( $rem_res->mutated() );
		$this->assertSame( 1, $rem_res->holds_invalidated_count() );
		$this->assertArrayNotHasKey( $s1_avail, $conn->holds );
		// Doc 2 hold untouched, doc 1 slot preserved for svc_a.
		$this->assertArrayHasKey( $s2_avail, $conn->holds );
		$this->assertArrayHasKey( $s1_avail, $conn->slots );
		$this->assertFalse( $env['assignment_service']->is_pair_eligible_for_public_booking( $svc_b->service_id(), $doc_1->doctor_id() ) );
		$this->assertTrue( $env['assignment_service']->is_pair_eligible_for_public_booking( $svc_a->service_id(), $doc_1->doctor_id() ) );

		// Re-seed hold on s1 and test multi-doctor sync removing both doc_1 and doc_2 from svc_a.
		$this->seed_hold( $conn, $s1_avail, Crypto::hash_token( 'ctx-1b' ), Crypto::hash_token( 'tok-1b' ), '2035-05-01 00:00:00.000000', '2035-05-01 00:10:00.000000' );
		$conn->lock_log = [];

		$sync_res = $env['impact_service']->sync_service_doctors( $svc_a->service_id(), [], true );
		$this->assertTrue( $sync_res->mutated() );
		$this->assertSame( 2, $sync_res->holds_invalidated_count() );
		$this->assertSame( [], $conn->holds );
		$this->assertFalse( $conn->touched_hold_contexts );

		// Verify all calendar_revisions locks occurred BEFORE any doctor_slots/slot_holds locks in sync_service_doctors.
		$last_rev_idx   = -1;
		$first_slot_idx = PHP_INT_MAX;
		foreach ( $conn->lock_log as $idx => $entry ) {
			if ( 0 === strpos( $entry, 'rev:' ) ) {
				$last_rev_idx = $idx;
			} elseif ( 0 === strpos( $entry, 'slots:' ) ) {
				$first_slot_idx = min( $first_slot_idx, $idx );
			}
		}
		$this->assertGreaterThanOrEqual( 0, $last_rev_idx );
		$this->assertLessThan( $first_slot_idx, $last_rev_idx );
	}

	/**
	 * C5 + BR-025: Calendar load reflects cleared holds and bumped revision after assignment removal, rejecting stale saves with 409.
	 */
	public function test_calendar_load_and_stale_save_reflect_catalog_impact_revisions_and_holds(): void {
		$conn = $this->create_catalog_db_fake();
		$env  = $this->create_wired_services( $conn, true );

		$conn->settings_row = [
			'settings_id'      => 1,
			'duration_minutes' => 30,
			'day_start'        => '09:00:00',
			'day_end'          => '10:00:00',
			'site_timezone'    => 'Asia/Tehran',
			'revision'         => 1,
			'created_at'       => '2030-01-01 00:00:00.000000',
			'updated_at'       => '2030-01-01 00:00:00.000000',
		];

		$service = $env['service_domain']->create(
			[
				'fa' => 'پوست',
				'ar' => 'الجلدية',
				'en' => 'Dermatology',
			],
			true
		);
		$doctor  = $env['doctor_service']->create(
			[
				'fa' => 'دکتر امیری',
				'ar' => 'د. أميري',
				'en' => 'Dr. Amiri',
			],
			true
		);
		$env['assignment_service']->assign( $service->service_id(), $doctor->doctor_id() );

		$s_held = $this->seed_slot( $conn, $doctor->doctor_id_binary(), SlotState::AVAILABLE, true, '2035-06-01', '09:00:00', '2035-06-01 05:30:00.000000', '2035-06-01 06:00:00.000000' );
		$this->seed_hold( $conn, $s_held, Crypto::hash_token( 'ctx-c5' ), Crypto::hash_token( 'tok-c5' ), '2035-05-01 00:00:00.000000', '2035-05-01 00:10:00.000000' );

		$calendar = new DoctorCalendarService(
			$conn,
			$env['doctor_repo'],
			new SchedulingSettingsRepository( $conn, $env['config'] ),
			$env['slot_repo'],
			$env['hold_repo'],
			$env['invalidator'],
			new TransactionRunner( $conn ),
			$env['guard'],
			new TimezoneAuthority( new NonSecretConfig( null, static fn (): string => 'Asia/Tehran', 'wp_' ) ),
			static fn (): int => 42,
			static fn (): DateTimeImmutable => new DateTimeImmutable( '2035-06-01 04:00:00', new DateTimeZone( 'UTC' ) ),
			new CalendarDraftRepository( $conn, $env['config'] )
		);

		// Load at rev=2: slot shows effective 'held' (BR-025).
		$loaded_before = $calendar->load_calendar( $doctor->doctor_id() );
		$this->assertSame( 2, $loaded_before->revision() );
		$held_item = $this->find_item_by_slot_id( $loaded_before->slots(), Uuid::from_binary( $s_held ) );
		$this->assertNotNull( $held_item );
		$this->assertSame( SlotState::DERIVED_HELD, $held_item->effective_state() );
		$this->assertTrue( $held_item->is_held() );

		// Remove assignment -> rev bumps to 3 and hold is deleted.
		$env['impact_service']->remove_assignment( $service->service_id(), $doctor->doctor_id(), true );

		$loaded_after = $calendar->load_calendar( $doctor->doctor_id() );
		$this->assertSame( 3, $loaded_after->revision() );
		$after_item = $this->find_item_by_slot_id( $loaded_after->slots(), Uuid::from_binary( $s_held ) );
		$this->assertNotNull( $after_item );
		$this->assertSame( SlotState::AVAILABLE, $after_item->effective_state() );
		$this->assertFalse( $after_item->is_held() );

		// Stale save carrying base_revision=2 fails with 409 calendar_conflict (C5).
		try {
			$calendar->save_calendar(
				$doctor->doctor_id(),
				[
					[
						'local_date' => '2035-06-01',
						'local_time' => '09:30',
						'enabled'    => true,
					],
				],
				2,
				1
			);
			$this->fail( 'Expected DoctorCalendarException 409 conflict after assignment removal.' );
		} catch ( DoctorCalendarException $exception ) {
			$this->assertSame( 409, $exception->getCode() );
			$this->assertSame( DoctorCalendarException::CODE_CONFLICT, $exception->error_code() );
			$this->assertSame( 3, $exception->current_revision() );
		}
	}

	/**
	 * Verifies tombstone immutability, UTC retention until ends_at_utc, and forbidden customer/CRM field rejection.
	 */
	public function test_tombstone_immutability_utc_retention_and_privacy_guards(): void {
		$conn   = $this->create_catalog_db_fake();
		$config = new NonSecretConfig( null, null, 'wp_' );
		$repo   = new BookedTombstoneRepository( $conn, $config );
		$docs   = new DoctorRepository( $conn, $config );
		$slots  = new DoctorSlotRepository( $conn, $config );

		$doc_a = $docs->insert_with_calendar_revision(
			Uuid::generate_v4_binary(),
			\MahanClinic\Booking\Booking\Catalog\LocalizedNameSet::from_array(
				[
					'fa' => 'دکتر اول',
					'ar' => 'د. أول',
					'en' => 'Dr. First',
				]
			),
			true
		);
		$doc_b = $docs->insert_with_calendar_revision(
			Uuid::generate_v4_binary(),
			\MahanClinic\Booking\Booking\Catalog\LocalizedNameSet::from_array(
				[
					'fa' => 'دکتر دوم',
					'ar' => 'د. ثاني',
					'en' => 'Dr. Second',
				]
			),
			true
		);

		$future_id = $this->seed_slot( $conn, $doc_a->doctor_id_binary(), SlotState::BOOKED, true, '2035-07-01', '09:00:00', '2035-07-01 05:30:00.000000', '2035-07-01 06:00:00.000000' );
		$past_id   = $this->seed_slot( $conn, $doc_a->doctor_id_binary(), SlotState::NEEDS_REVIEW_LOCKED, true, '2020-01-01', '09:00:00', '2020-01-01 05:30:00.000000', '2020-01-01 06:00:00.000000' );

		$future_slot = $slots->find_by_id( $future_id );
		$past_slot   = $slots->find_by_id( $past_id );

		$first = $repo->insert_immutable_for_doctor_deletion( $doc_a, $future_slot );
		$this->assertSame( 'Dr. First', $first->doctor_names()->en() );
		$this->assertSame( SlotState::BOOKED, $first->terminal_state() );

		// Attempting to overwrite the same slot_id with a different doctor name preserves the original immutable tombstone.
		$second = $repo->insert_immutable_for_doctor_deletion( $doc_b, $future_slot );
		$this->assertSame( $first->tombstone_id(), $second->tombstone_id() );
		$this->assertSame( 'Dr. First', $second->doctor_names()->en() );

		// Also insert a past tombstone directly to test UTC-based retention cleanup.
		$repo->insert_immutable_for_doctor_deletion( $doc_a, $past_slot );
		$this->assertCount( 2, $conn->tombstones );

		// Active admin listing returns only ends_at_utc > UTC_TIMESTAMP(6).
		$active = $repo->list_active_for_admin();
		$this->assertCount( 1, $active );
		$this->assertSame( $first->tombstone_id(), $active[0]->tombstone_id() );

		// Bounded cleanup removes only expired tombstones (ends_at_utc <= UTC_TIMESTAMP(6)) and preserves future ones.
		$deleted_count = $repo->delete_past_tombstones_batch( 100 );
		$this->assertSame( 1, $deleted_count );
		$this->assertCount( 1, $conn->tombstones );
		$this->assertArrayHasKey( $future_id, $conn->tombstones );
		$this->assertArrayNotHasKey( $past_id, $conn->tombstones );

		// Forbidden customer/CRM field check rejects tainted tombstone rows.
		$this->expectException( CatalogValidationException::class );
		BookedTombstoneRecord::from_row(
			array_merge(
				$conn->tombstones[ $future_id ],
				[ 'customer_mobile' => '+989121234567' ]
			)
		);
	}

	/**
	 * Non-administrators receive 403 on all CatalogImpactService methods and ServiceDomainService::deactivate.
	 */
	public function test_non_admin_authorization_is_denied_on_catalog_impact_operations(): void {
		$conn = $this->create_catalog_db_fake();
		$env  = $this->create_wired_services( $conn, false );
		$uuid = Uuid::generate_v4();

		$calls = [
			static fn () => $env['impact_service']->preview_doctor_deactivation( $uuid ),
			static fn () => $env['impact_service']->preview_doctor_deletion( $uuid ),
			static fn () => $env['impact_service']->preview_service_deactivation( $uuid ),
			static fn () => $env['impact_service']->preview_service_deletion( $uuid ),
			static fn () => $env['impact_service']->preview_assignment_removal( $uuid, $uuid ),
			static fn () => $env['impact_service']->preview_service_assignments_sync( $uuid, [] ),
			static fn () => $env['impact_service']->deactivate_doctor( $uuid, true ),
			static fn () => $env['impact_service']->delete_doctor( $uuid, true ),
			static fn () => $env['impact_service']->deactivate_service( $uuid, true ),
			static fn () => $env['impact_service']->delete_service( $uuid, true ),
			static fn () => $env['impact_service']->remove_assignment( $uuid, $uuid, true ),
			static fn () => $env['impact_service']->sync_service_doctors( $uuid, [], true ),
			static fn () => $env['impact_service']->list_active_tombstones_for_admin(),
		];

		foreach ( $calls as $call ) {
			try {
				$call();
				$this->fail( 'Expected 403 CatalogImpactException.' );
			} catch ( CatalogImpactException $exception ) {
				$this->assertSame( 403, $exception->getCode() );
				$this->assertSame( CatalogImpactException::CODE_FORBIDDEN, $exception->error_code() );
			}
		}

		try {
			$env['service_domain']->deactivate( $uuid );
			$this->fail( 'Expected 403 CatalogValidationException.' );
		} catch ( CatalogValidationException $exception ) {
			$this->assertSame( 403, $exception->getCode() );
		}
	}

	/**
	 * Finds a grid item by canonical slot UUID.
	 *
	 * @param array<int, \MahanClinic\Booking\Booking\Scheduling\DoctorCalendarSlotItem> $items   Grid items.
	 * @param string                                                                     $slot_id Canonical slot UUID.
	 * @return \MahanClinic\Booking\Booking\Scheduling\DoctorCalendarSlotItem|null
	 */
	private function find_item_by_slot_id( array $items, string $slot_id ): ?\MahanClinic\Booking\Booking\Scheduling\DoctorCalendarSlotItem {
		foreach ( $items as $item ) {
			if ( $item->slot_id() === $slot_id ) {
				return $item;
			}
		}

		return null;
	}

	/**
	 * Seeds a slot row directly into the in-memory DB fake.
	 *
	 * @param object $conn       DB fake.
	 * @param string $doctor_bin 16-byte doctor UUID.
	 * @param string $state      Slot state.
	 * @param bool   $enabled    Enabled flag.
	 * @param string $local_date Local date.
	 * @param string $local_time Local time.
	 * @param string $starts_utc Starts UTC.
	 * @param string $ends_utc   Ends UTC.
	 * @return string 16-byte slot UUID.
	 */
	private function seed_slot(
		object $conn,
		string $doctor_bin,
		string $state,
		bool $enabled,
		string $local_date,
		string $local_time,
		string $starts_utc,
		string $ends_utc
	): string {
		$slot_id                 = Uuid::generate_v4_binary();
		$conn->slots[ $slot_id ] = [
			'slot_id'           => $slot_id,
			'doctor_id'         => $doctor_bin,
			'local_date'        => $local_date,
			'local_start_time'  => $local_time,
			'starts_at_utc'     => $starts_utc,
			'ends_at_utc'       => $ends_utc,
			'state'             => $state,
			'enabled'           => $enabled ? 1 : 0,
			'commit_token_hash' => SlotState::BOOKING_IN_PROGRESS === $state ? str_repeat( "\xaa", 32 ) : null,
			'commit_started_at' => SlotState::BOOKING_IN_PROGRESS === $state ? '2035-06-02 07:29:00.000000' : null,
			'commit_expires_at' => SlotState::BOOKING_IN_PROGRESS === $state ? '2035-06-02 07:31:00.000000' : null,
			'created_at'        => '2030-01-01 00:00:00.000000',
			'updated_at'        => '2030-01-01 00:00:00.000000',
		];

		return $slot_id;
	}

	/**
	 * Seeds a hold and its context pointer into the in-memory DB fake.
	 *
	 * @param object $conn         DB fake.
	 * @param string $slot_id      16-byte slot UUID.
	 * @param string $context_hash 32-byte context hash.
	 * @param string $token_hash   32-byte token hash.
	 * @param string $issued_at    Issued UTC.
	 * @param string $expires_at   Expires UTC.
	 * @return void
	 */
	private function seed_hold(
		object $conn,
		string $slot_id,
		string $context_hash,
		string $token_hash,
		string $issued_at,
		string $expires_at
	): void {
		$conn->hold_contexts[ $context_hash ] = [
			'context_hash'    => $context_hash,
			'current_slot_id' => $slot_id,
			'created_at'      => $issued_at,
			'updated_at'      => $issued_at,
		];
		$conn->holds[ $slot_id ]              = [
			'slot_id'         => $slot_id,
			'context_hash'    => $context_hash,
			'hold_token_hash' => $token_hash,
			'issued_at'       => $issued_at,
			'expires_at'      => $expires_at,
		];
	}

	/**
	 * Wires all catalog, slot, invalidation, tombstone, and impact services on one DB fake.
	 *
	 * @param QueryableDatabaseConnectionInterface $conn     DB fake.
	 * @param bool                                 $is_admin Capability flag.
	 * @return array<string, mixed>
	 */
	private function create_wired_services( QueryableDatabaseConnectionInterface $conn, bool $is_admin ): array {
		$config = new NonSecretConfig( null, null, 'wp_' );
		$guard  = new CapabilityGuard(
			static fn ( string $cap ): bool => $is_admin && CapabilityGuard::ADMIN_CAPABILITY === $cap,
			static fn (): bool => $is_admin
		);

		$tx           = new TransactionRunner( $conn );
		$doctor_repo  = new DoctorRepository( $conn, $config );
		$service_repo = new ServiceRepository( $conn, $config );
		$assign_repo  = new ServiceDoctorAssignmentRepository( $conn, $config );
		$slot_repo    = new DoctorSlotRepository( $conn, $config );
		$hold_repo    = new SlotHoldRepository( $conn, $config );
		$tomb_repo    = new BookedTombstoneRepository( $conn, $config );
		$invalidator  = new AdministrativeSlotInvalidator( $slot_repo, $hold_repo, $tx, $doctor_repo );
		$actor_fn     = static fn (): int => 42;

		$hook = new CatalogSlotInvalidationHook(
			$assign_repo,
			$doctor_repo,
			$slot_repo,
			$invalidator,
			$actor_fn
		);

		$doctor_service     = new DoctorService( $doctor_repo, $slot_repo, $tx, $guard, $hook, $actor_fn );
		$service_domain     = new ServiceDomainService( $service_repo, $tx, $guard, null, $hook );
		$assignment_service = new ServiceDoctorAssignmentService(
			$assign_repo,
			$service_repo,
			$doctor_repo,
			$tx,
			$guard,
			$hook,
			$actor_fn
		);

		$impact_service = new CatalogImpactService(
			$doctor_service,
			$service_domain,
			$assignment_service,
			$doctor_repo,
			$service_repo,
			$assign_repo,
			$slot_repo,
			$hold_repo,
			$tomb_repo,
			$guard,
			$hook
		);

		return [
			'config'             => $config,
			'guard'              => $guard,
			'doctor_repo'        => $doctor_repo,
			'service_repo'       => $service_repo,
			'assign_repo'        => $assign_repo,
			'slot_repo'          => $slot_repo,
			'hold_repo'          => $hold_repo,
			'tomb_repo'          => $tomb_repo,
			'invalidator'        => $invalidator,
			'hook'               => $hook,
			'doctor_service'     => $doctor_service,
			'service_domain'     => $service_domain,
			'assignment_service' => $assignment_service,
			'impact_service'     => $impact_service,
		];
	}

	/**
	 * Builds a rich stateful in-memory DB fake supporting catalog, revisions, slots, holds, hold_contexts, drafts, and tombstones.
	 *
	 * @return QueryableDatabaseConnectionInterface
	 */
	private function create_catalog_db_fake(): QueryableDatabaseConnectionInterface {
		return new class() implements QueryableDatabaseConnectionInterface {
			/**
			 * Doctors table rows.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $doctors = [];

			/**
			 * Services table rows.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $services = [];

			/**
			 * Service-doctor assignments.
			 *
			 * @var array<string, array<string, mixed>>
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
			 * Active holds keyed by binary slot_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $holds = [];

			/**
			 * Hold contexts keyed by binary context_hash.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $hold_contexts = [];

			/**
			 * Calendar drafts.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $drafts = [];

			/**
			 * Terminal tombstones keyed by binary slot_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $tombstones = [];

			/**
			 * Global scheduling settings row.
			 *
			 * @var array<string, mixed>
			 */
			public array $settings_row = [ 'revision' => 1 ];

			/**
			 * Recorded FOR UPDATE lock sequence.
			 *
			 * @var string[]
			 */
			public array $lock_log = [];

			/**
			 * Whether mc_hold_contexts was referenced by any query.
			 *
			 * @var bool
			 */
			public bool $touched_hold_contexts = false;

			/**
			 * Simulated DB UTC clock.
			 *
			 * @var string
			 */
			public string $utc_now = '2030-01-01 00:00:00.000000';

			/**
			 * Monotonic timestamp counter.
			 *
			 * @var int
			 */
			private int $seq = 1;

			/**
			 * Executes raw SQL control statements.
			 *
			 * @param string $sql SQL statement.
			 * @return bool
			 */
			public function query( string $sql ) {
				unset( $sql );

				return true;
			}

			/**
			 * Returns scalar SQL results.
			 *
			 * @param string $sql SQL statement.
			 * @return string|null
			 */
			public function get_var( string $sql ): ?string {
				if ( false !== strpos( $sql, '@@session.time_zone' ) ) {
					return '+00:00';
				}

				if ( 'SELECT UTC_TIMESTAMP(6)' === $sql ) {
					return $this->utc_now;
				}

				return null;
			}

			/**
			 * Executes SELECT queries.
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
					return isset( $this->settings_row['duration_minutes'] ) ? [ $this->settings_row ] : [ [ 'revision' => $this->settings_row['revision'] ?? 1 ] ];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctors`' ) && false === strpos( $sql, 'mc_service_doctors' ) ) {
					if ( false !== strpos( $sql, 'WHERE `doctor_id` = ?' ) ) {
						$id = (string) $params[0];

						return isset( $this->doctors[ $id ] ) ? [ $this->doctors[ $id ] ] : [];
					}

					if ( false !== strpos( $sql, 'WHERE `is_active` = 1' ) ) {
						return array_values( array_filter( $this->doctors, static fn ( array $r ): bool => 1 === (int) $r['is_active'] ) );
					}

					return array_values( $this->doctors );
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_services`' ) && false === strpos( $sql, 'mc_service_doctors' ) ) {
					if ( false !== strpos( $sql, 'WHERE `service_id` = ?' ) ) {
						$id = (string) $params[0];

						return isset( $this->services[ $id ] ) ? [ $this->services[ $id ] ] : [];
					}

					if ( false !== strpos( $sql, 'WHERE `is_active` = 1' ) ) {
						return array_values( array_filter( $this->services, static fn ( array $r ): bool => 1 === (int) $r['is_active'] ) );
					}

					return array_values( $this->services );
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_calendar_revisions`' ) ) {
					$id = (string) $params[0];
					if ( false !== strpos( $sql, 'FOR UPDATE' ) ) {
						$this->lock_log[] = 'rev:' . bin2hex( $id );
					}

					return isset( $this->revisions[ $id ] ) ? [ $this->revisions[ $id ] ] : [];
				}

				if ( false !== strpos( $sql, 'SELECT `service_id`, `doctor_id` FROM `wp_mc_service_doctors`' ) ) {
					$key = $params[0] . $params[1];

					return isset( $this->assignments[ $key ] ) ? [ $this->assignments[ $key ] ] : [];
				}

				if ( false !== strpos( $sql, 'SELECT `doctor_id` FROM `wp_mc_service_doctors` WHERE `service_id` = ?' ) ) {
					$rows = [];
					foreach ( $this->assignments as $a ) {
						if ( $a['service_id'] === $params[0] ) {
							$rows[] = [ 'doctor_id' => $a['doctor_id'] ];
						}
					}
					usort( $rows, static fn ( array $a, array $b ): int => strcmp( (string) $a['doctor_id'], (string) $b['doctor_id'] ) );

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctors` d INNER JOIN `wp_mc_service_doctors` sd' ) && false !== strpos( $sql, 's.`is_active` = 1 AND d.`is_active` = 1' ) ) {
					$svc = $this->services[ $params[0] ] ?? null;
					if ( null === $svc || 1 !== (int) $svc['is_active'] ) {
						return [];
					}
					$rows = [];
					foreach ( $this->assignments as $a ) {
						if ( $a['service_id'] === $params[0] ) {
							$doc = $this->doctors[ $a['doctor_id'] ] ?? null;
							if ( null !== $doc && 1 === (int) $doc['is_active'] ) {
								$rows[] = $doc;
							}
						}
					}

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctors` d INNER JOIN `wp_mc_service_doctors` sd' ) ) {
					$rows = [];
					foreach ( $this->assignments as $a ) {
						if ( $a['service_id'] === $params[0] ) {
							$doc = $this->doctors[ $a['doctor_id'] ] ?? null;
							if ( null !== $doc ) {
								$rows[] = $doc;
							}
						}
					}

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_services` s INNER JOIN `wp_mc_service_doctors` sd' ) ) {
					$rows = [];
					foreach ( $this->assignments as $a ) {
						if ( $a['doctor_id'] === $params[0] ) {
							$svc = $this->services[ $a['service_id'] ] ?? null;
							if ( null !== $svc ) {
								$rows[] = $svc;
							}
						}
					}

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_service_doctors` sd INNER JOIN `wp_mc_services` s' ) ) {
					$key = $params[0] . $params[1];
					$svc = $this->services[ $params[0] ] ?? null;
					$doc = $this->doctors[ $params[1] ] ?? null;
					if ( ! isset( $this->assignments[ $key ] ) || null === $svc || null === $doc ) {
						return [];
					}
					if ( 1 !== (int) $svc['is_active'] || 1 !== (int) $doc['is_active'] ) {
						return [];
					}

					return [ [ 'doctor_id' => $doc['doctor_id'] ] ];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots`' ) ) {
					$rows = $this->filter_slot_rows( $sql, $params );
					if ( false !== strpos( $sql, 'FOR UPDATE' ) ) {
						$this->lock_log[] = 'slots:' . implode( ',', array_map( static fn ( array $r ): string => bin2hex( $r['slot_id'] ), $rows ) );
					}

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_slot_holds`' ) ) {
					$rows = [];
					foreach ( $params as $slot_id ) {
						if ( ! isset( $this->holds[ $slot_id ] ) ) {
							continue;
						}
						$hold = $this->holds[ $slot_id ];
						if ( false !== strpos( $sql, '`expires_at` > UTC_TIMESTAMP(6)' ) && $hold['expires_at'] <= $this->utc_now ) {
							continue;
						}
						$rows[] = $hold;
					}
					usort( $rows, static fn ( array $a, array $b ): int => strcmp( (string) $a['slot_id'], (string) $b['slot_id'] ) );
					if ( false !== strpos( $sql, 'FOR UPDATE' ) ) {
						$this->lock_log[] = 'holds:' . implode( ',', array_map( static fn ( array $r ): string => bin2hex( $r['slot_id'] ), $rows ) );
					}

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_booked_tombstones`' ) ) {
					if ( false !== strpos( $sql, 'WHERE `slot_id` = ?' ) ) {
						$sid = (string) $params[0];

						return isset( $this->tombstones[ $sid ] ) ? [ $this->tombstones[ $sid ] ] : [];
					}

					if ( false !== strpos( $sql, 'WHERE `tombstone_id` = ?' ) ) {
						$tid = (string) $params[0];
						foreach ( $this->tombstones as $row ) {
							if ( $row['tombstone_id'] === $tid ) {
								return [ $row ];
							}
						}

						return [];
					}

					if ( false !== strpos( $sql, '`ends_at_utc` > UTC_TIMESTAMP(6)' ) ) {
						return array_values(
							array_filter(
								$this->tombstones,
								fn ( array $r ): bool => $r['ends_at_utc'] > $this->utc_now
							)
						);
					}

					return array_values( $this->tombstones );
				}

				return [];
			}

			/**
			 * Executes DML statements against in-memory tables.
			 *
			 * @param string            $sql    SQL query.
			 * @param array<int, mixed> $params Positional parameters.
			 * @return int
			 */
			public function execute( string $sql, array $params = [] ): int {
				if ( false !== strpos( $sql, 'mc_hold_contexts' ) ) {
					$this->touched_hold_contexts = true;
				}

				$now = $this->next_ts();

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_doctors`' ) ) {
					$this->doctors[ $params[0] ] = [
						'doctor_id'    => $params[0],
						'name_fa'      => $params[1],
						'name_ar'      => $params[2],
						'name_en'      => $params[3],
						'is_active'    => (int) $params[4],
						'thumbnail_id' => $params[5],
						'created_at'   => $now,
						'updated_at'   => $now,
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_doctors`' ) ) {
					$id = $params[5];
					if ( ! isset( $this->doctors[ $id ] ) ) {
						return 0;
					}
					$this->doctors[ $id ]['name_fa']      = $params[0];
					$this->doctors[ $id ]['name_ar']      = $params[1];
					$this->doctors[ $id ]['name_en']      = $params[2];
					$this->doctors[ $id ]['is_active']    = (int) $params[3];
					$this->doctors[ $id ]['thumbnail_id'] = $params[4];

					return 1;
				}

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_services`' ) ) {
					$this->services[ $params[0] ] = [
						'service_id'   => $params[0],
						'name_fa'      => $params[1],
						'name_ar'      => $params[2],
						'name_en'      => $params[3],
						'is_active'    => (int) $params[4],
						'thumbnail_id' => $params[5],
						'gender_rule'  => $params[6],
						'min_age'      => $params[7],
						'max_age'      => $params[8],
						'fields_json'  => $params[9],
						'created_at'   => $now,
						'updated_at'   => $now,
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_services`' ) ) {
					$id = $params[9];
					if ( ! isset( $this->services[ $id ] ) ) {
						return 0;
					}
					$this->services[ $id ]['name_fa']      = $params[0];
					$this->services[ $id ]['name_ar']      = $params[1];
					$this->services[ $id ]['name_en']      = $params[2];
					$this->services[ $id ]['is_active']    = (int) $params[3];
					$this->services[ $id ]['thumbnail_id'] = $params[4];
					$this->services[ $id ]['gender_rule']  = $params[5];
					$this->services[ $id ]['min_age']      = $params[6];
					$this->services[ $id ]['max_age']      = $params[7];
					$this->services[ $id ]['fields_json']  = $params[8];

					return 1;
				}

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_calendar_revisions`' ) ) {
					$this->revisions[ $params[0] ] = [
						'doctor_id'           => $params[0],
						'revision'            => 1,
						'scheduling_revision' => (int) $params[1],
						'updated_by_user_id'  => $params[2],
						'updated_at'          => $now,
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_calendar_revisions` SET `revision` = `revision` + 1' ) ) {
					$id = $params[1];
					if ( ! isset( $this->revisions[ $id ] ) ) {
						return 0;
					}
					++$this->revisions[ $id ]['revision'];
					$this->revisions[ $id ]['updated_by_user_id'] = $params[0];

					return 1;
				}

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_service_doctors`' ) ) {
					$key                       = $params[0] . $params[1];
					$this->assignments[ $key ] = [
						'service_id' => $params[0],
						'doctor_id'  => $params[1],
						'created_at' => $now,
						'updated_at' => $now,
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_service_doctors` WHERE `service_id` = ? AND `doctor_id` = ?' ) ) {
					$key = $params[0] . $params[1];
					if ( ! isset( $this->assignments[ $key ] ) ) {
						return 0;
					}
					unset( $this->assignments[ $key ] );

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_service_doctors` WHERE `service_id` = ?' ) ) {
					$count = 0;
					foreach ( $this->assignments as $k => $a ) {
						if ( $a['service_id'] === $params[0] ) {
							unset( $this->assignments[ $k ] );
							++$count;
						}
					}

					return $count;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_service_doctors` WHERE `doctor_id` = ?' ) ) {
					$count = 0;
					foreach ( $this->assignments as $k => $a ) {
						if ( $a['doctor_id'] === $params[0] ) {
							unset( $this->assignments[ $k ] );
							++$count;
						}
					}

					return $count;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_services` WHERE `service_id` = ?' ) ) {
					if ( ! isset( $this->services[ $params[0] ] ) ) {
						return 0;
					}
					unset( $this->services[ $params[0] ] );

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_slot_holds`' ) ) {
					$sid = $params[0];
					if ( ! isset( $this->holds[ $sid ] ) ) {
						return 0;
					}
					$hold = $this->holds[ $sid ];
					if ( $hold['context_hash'] !== $params[1] || $hold['hold_token_hash'] !== $params[2] ) {
						return 0;
					}
					unset( $this->holds[ $sid ] );

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_doctor_slots` WHERE `slot_id` = ?' ) ) {
					$sid = $params[0];
					if ( ! isset( $this->slots[ $sid ] ) ) {
						return 0;
					}
					unset( $this->slots[ $sid ] );

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_doctor_slots` WHERE `doctor_id` = ?' ) ) {
					$count = 0;
					foreach ( $this->slots as $sid => $row ) {
						if ( $row['doctor_id'] === $params[0] ) {
							unset( $this->slots[ $sid ] );
							++$count;
						}
					}

					return $count;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_calendar_drafts` WHERE `doctor_id` = ?' ) ) {
					$count = 0;
					foreach ( $this->drafts as $k => $row ) {
						if ( $row['doctor_id'] === $params[0] ) {
							unset( $this->drafts[ $k ] );
							++$count;
						}
					}

					return $count;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_calendar_revisions` WHERE `doctor_id` = ?' ) ) {
					if ( ! isset( $this->revisions[ $params[0] ] ) ) {
						return 0;
					}
					unset( $this->revisions[ $params[0] ] );

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_doctors` WHERE `doctor_id` = ?' ) ) {
					if ( ! isset( $this->doctors[ $params[0] ] ) ) {
						return 0;
					}
					unset( $this->doctors[ $params[0] ] );

					return 1;
				}

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_booked_tombstones`' ) ) {
					$sid                      = (string) $params[1];
					$this->tombstones[ $sid ] = [
						'tombstone_id'    => $params[0],
						'slot_id'         => $sid,
						'doctor_id'       => $params[2],
						'service_id'      => null,
						'doctor_name_fa'  => $params[3],
						'doctor_name_ar'  => $params[4],
						'doctor_name_en'  => $params[5],
						'service_name_fa' => null,
						'service_name_ar' => null,
						'service_name_en' => null,
						'starts_at_utc'   => $params[6],
						'ends_at_utc'     => $params[7],
						'terminal_state'  => $params[8],
						'created_at'      => $now,
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_booked_tombstones` WHERE `ends_at_utc` <= UTC_TIMESTAMP(6)' ) ) {
					$limit   = (int) $params[0];
					$deleted = 0;
					foreach ( $this->tombstones as $sid => $row ) {
						if ( $deleted >= $limit ) {
							break;
						}
						if ( $row['ends_at_utc'] <= $this->utc_now ) {
							unset( $this->tombstones[ $sid ] );
							++$deleted;
						}
					}

					return $deleted;
				}

				return 0;
			}

			/**
			 * Toggles database error suppression.
			 *
			 * @param bool $suppress Suppression state.
			 * @return bool
			 */
			public function suppress_errors( bool $suppress ): bool {
				unset( $suppress );

				return false;
			}

			/**
			 * Filters and sorts in-memory slot rows.
			 *
			 * @param string            $sql    SQL query.
			 * @param array<int, mixed> $params Positional parameters.
			 * @return array<int, array<string, mixed>>
			 */
			private function filter_slot_rows( string $sql, array $params ): array {
				$rows = array_values( $this->slots );

				if ( false !== strpos( $sql, 'WHERE `slot_id` = ?' ) ) {
					$rows = isset( $this->slots[ $params[0] ] ) ? [ $this->slots[ $params[0] ] ] : [];
				} elseif ( false !== strpos( $sql, 'WHERE `slot_id` IN' ) ) {
					$set  = array_flip( $params );
					$rows = array_values( array_filter( $rows, static fn ( array $r ): bool => isset( $set[ $r['slot_id'] ] ) ) );
				} elseif ( false !== strpos( $sql, 'WHERE `doctor_id` IN' ) ) {
					$set  = array_flip( $params );
					$rows = array_values( array_filter( $rows, static fn ( array $r ): bool => isset( $set[ $r['doctor_id'] ] ) ) );
				} elseif ( false !== strpos( $sql, 'WHERE `doctor_id` = ? AND `local_date` BETWEEN ? AND ?' ) ) {
					$rows = array_values(
						array_filter(
							$rows,
							static fn ( array $r ): bool => $r['doctor_id'] === $params[0]
								&& $r['local_date'] >= $params[1]
								&& $r['local_date'] <= $params[2]
						)
					);
				} elseif ( false !== strpos( $sql, 'WHERE `doctor_id` = ?' ) ) {
					$rows = array_values( array_filter( $rows, static fn ( array $r ): bool => $r['doctor_id'] === $params[0] ) );
				}

				if ( false !== strpos( $sql, '`ends_at_utc` > UTC_TIMESTAMP(6)' ) ) {
					$rows = array_values( array_filter( $rows, fn ( array $r ): bool => $r['ends_at_utc'] > $this->utc_now ) );
				}

				if ( false !== strpos( $sql, 'ORDER BY `slot_id` ASC' ) ) {
					usort( $rows, static fn ( array $a, array $b ): int => strcmp( (string) $a['slot_id'], (string) $b['slot_id'] ) );
				}

				return $rows;
			}

			/**
			 * Generates monotonic UTC timestamp string.
			 *
			 * @return string
			 */
			private function next_ts(): string {
				return sprintf( '2030-01-01 00:00:00.%06d', $this->seq++ );
			}
		};
	}
}
