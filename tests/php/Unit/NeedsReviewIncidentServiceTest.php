<?php
/**
 * Unit tests for NeedsReviewIncidentService, TEST F3, authorization, and audit redaction (IMP-026).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Booking\BookingDomainServices;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Slots\AdministrativeSlotInvalidator;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\InvalidationPlan;
use MahanClinic\Booking\Booking\Slots\NeedsReviewDiagnostics;
use MahanClinic\Booking\Booking\Slots\NeedsReviewFinalizationException;
use MahanClinic\Booking\Booking\Slots\NeedsReviewIncidentService;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Logging\DataRetentionPolicy;
use MahanClinic\Booking\Logging\IncidentEntry;
use MahanClinic\Booking\Logging\IncidentLogger;
use MahanClinic\Booking\Logging\InMemoryIncidentStore;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Time\LocalDateTimeProjector;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Uuid;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Exercises manage_options capability gating, booked|unavailable finalization, no-reopen/early-delete invariants, and redacted audit/diagnostics.
 */
final class NeedsReviewIncidentServiceTest extends TestCase {

	/**
	 * Deterministic cipher master secret for incident log retention tests.
	 *
	 * @var string
	 */
	private const TEST_MASTER_KEY = 'test-master-secret-for-imp-026-incident';

	/**
	 * Verifies unauthorized users (anonymous or lacking manage_options) are denied across all operations with zero writes/logs.
	 */
	public function test_authorization_denies_anonymous_and_non_admin_callers(): void {
		$conn = $this->create_incident_db_fake( '2030-01-15 06:00:00.000000' );
		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 7 );
		$doc_id = $this->seed_doctor( $conn, 7, 7 );
		$slot_s = $this->seed_slot( $conn, $doc_id, '2030-01-16', '09:00:00', 30, new DateTimeZone( 'Asia/Tehran' ), SlotState::NEEDS_REVIEW_LOCKED, true );

		$store  = new InMemoryIncidentStore();
		$logger = new IncidentLogger( $store, new DataRetentionPolicy( self::TEST_MASTER_KEY ) );

		$logged_in = false;
		$can_cap   = false;
		$guard     = new CapabilityGuard(
			static function ( string $cap ) use ( &$can_cap ): bool {
				return CapabilityGuard::ADMIN_CAPABILITY === $cap && $can_cap;
			},
			static function () use ( &$logged_in ): bool {
				return $logged_in;
			}
		);

		$svc       = $this->create_incident_service( $conn, 'Asia/Tehran', $guard, $logger, 99 );
		$slot_uuid = Uuid::from_binary( $slot_s );
		$doc_uuid  = Uuid::from_binary( $doc_id );

		// 1. Anonymous caller denied.
		foreach (
			[
				static fn () => $svc->list_needs_review_slots(),
				static fn () => $svc->get_diagnostics(),
				static fn () => $svc->finalize_slot( $slot_uuid, SlotState::BOOKED ),
			] as $call
		) {
			try {
				$call();
				$this->fail( 'Expected NeedsReviewFinalizationException::forbidden() for anonymous caller.' );
			} catch ( NeedsReviewFinalizationException $exception ) {
				$this->assertSame( NeedsReviewFinalizationException::CODE_FORBIDDEN, $exception->error_code() );
				$this->assertSame( 403, $exception->getCode() );
			}
		}

		// 2. Authenticated non-admin (e.g. subscriber/editor without manage_options) denied.
		$logged_in = true;
		foreach (
			[
				static fn () => $svc->list_needs_review_slots( $doc_uuid ),
				static fn () => $svc->get_diagnostics( $doc_uuid ),
				static fn () => $svc->finalize_slot( $slot_uuid, SlotState::UNAVAILABLE ),
			] as $call
		) {
			try {
				$call();
				$this->fail( 'Expected NeedsReviewFinalizationException::forbidden() for non-manage_options caller.' );
			} catch ( NeedsReviewFinalizationException $exception ) {
				$this->assertSame( NeedsReviewFinalizationException::CODE_FORBIDDEN, $exception->error_code() );
				$this->assertSame( 403, $exception->getCode() );
			}
		}

		// Zero DB queries/writes and zero audit log entries created on denial.
		$this->assertSame( 0, $conn->query_count );
		$this->assertSame( SlotState::NEEDS_REVIEW_LOCKED, $conn->slots[ $slot_s ]['state'] );
		$this->assertSame( [], $logger->recent_incidents( 10 ) );
	}

	/**
	 * TEST F3: Only booked|unavailable finalization succeeds; reopen/release/enable/early-delete and re-finalization are rejected.
	 */
	public function test_f3_only_booked_or_unavailable_finalization_succeeds_and_rejects_reopen_or_early_delete(): void {
		$conn = $this->create_incident_db_fake( '2030-01-15 06:00:00.000000' );
		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 7 );
		$doc_id = $this->seed_doctor( $conn, 7, 7 );
		$tehran = new DateTimeZone( 'Asia/Tehran' );

		$slot_1     = $this->seed_slot( $conn, $doc_id, '2030-01-16', '09:00:00', 30, $tehran, SlotState::NEEDS_REVIEW_LOCKED, true );
		$slot_2     = $this->seed_slot( $conn, $doc_id, '2030-01-16', '09:30:00', 30, $tehran, SlotState::NEEDS_REVIEW_LOCKED, true );
		$slot_avail = $this->seed_slot( $conn, $doc_id, '2030-01-16', '10:00:00', 30, $tehran, SlotState::AVAILABLE, true );

		$store  = new InMemoryIncidentStore();
		$logger = new IncidentLogger(
			$store,
			new DataRetentionPolicy( self::TEST_MASTER_KEY ),
			static function () use ( $conn ): DateTimeImmutable {
				return InstantCodec::parse_db_utc( $conn->utc_now );
			}
		);
		$guard  = $this->create_authorized_guard();
		$svc    = $this->create_incident_service( $conn, 'Asia/Tehran', $guard, $logger, 42 );

		$slot_1_uuid = Uuid::from_binary( $slot_1 );
		$slot_2_uuid = Uuid::from_binary( $slot_2 );
		$doc_uuid    = Uuid::from_binary( $doc_id );

		// Disallow reopening, held/unconfigured, release, delete, or empty target states.
		foreach (
			[
				SlotState::AVAILABLE,
				SlotState::DERIVED_HELD,
				SlotState::DERIVED_UNCONFIGURED,
				SlotState::BOOKING_IN_PROGRESS,
				SlotState::NEEDS_REVIEW_LOCKED,
				'release',
				'enable',
				'delete',
				'',
			] as $forbidden_target
		) {
			try {
				$svc->finalize_slot( $slot_1_uuid, $forbidden_target );
				$this->fail( "Expected target state '{$forbidden_target}' to be rejected." );
			} catch ( NeedsReviewFinalizationException $exception ) {
				$this->assertSame( NeedsReviewFinalizationException::CODE_INVALID_TARGET_STATE, $exception->error_code() );
				$this->assertSame( 400, $exception->getCode() );
			}
		}

		// Invalidator cannot disable or delete future needs_review_locked before end.
		$slot_repo   = new DoctorSlotRepository( $conn );
		$invalidator = new AdministrativeSlotInvalidator( $slot_repo, new SlotHoldRepository( $conn ), new TransactionRunner( $conn ) );
		$inv_res     = $invalidator->invalidate(
			new InvalidationPlan(
				[
					$slot_1 => InvalidationPlan::ACTION_DISABLE,
					$slot_2 => InvalidationPlan::ACTION_UNCONFIGURE,
				]
			)
		);
		$this->assertCount( 2, $inv_res->preserved_terminal_slot_ids() );
		$this->assertSame( SlotState::NEEDS_REVIEW_LOCKED, $conn->slots[ $slot_1 ]['state'] );

		// Cannot finalize an available slot through incident finalization.
		try {
			$svc->finalize_slot( Uuid::from_binary( $slot_avail ), SlotState::BOOKED );
			$this->fail( 'Expected available slot to fail needs-review finalization.' );
		} catch ( NeedsReviewFinalizationException $exception ) {
			$this->assertSame( NeedsReviewFinalizationException::CODE_SLOT_NOT_LOCKED, $exception->error_code() );
			$this->assertSame( 409, $exception->getCode() );
		}

		// Expected doctor mismatch returns 404 without mutating state.
		try {
			$svc->finalize_slot( $slot_1_uuid, SlotState::BOOKED, Uuid::generate_v4() );
			$this->fail( 'Expected doctor mismatch to fail with 404.' );
		} catch ( NeedsReviewFinalizationException $exception ) {
			$this->assertSame( NeedsReviewFinalizationException::CODE_NOT_FOUND, $exception->error_code() );
			$this->assertSame( 404, $exception->getCode() );
		}

		// Finalize slot 1 -> booked (verifying revision lock precedes slot lock and revision increments once).
		$conn->lock_log = [];
		$res_booked     = $svc->finalize_slot( $slot_1_uuid, SlotState::BOOKED, $doc_uuid );
		$this->assertSame( [ 'calendar_revision', 'doctor_slots' ], $conn->lock_log );
		$this->assertSame( SlotState::NEEDS_REVIEW_LOCKED, $res_booked->previous_state() );
		$this->assertSame( SlotState::BOOKED, $res_booked->final_state() );
		$this->assertTrue( $res_booked->enabled() );
		$this->assertSame( 8, $res_booked->doctor_revision() );
		$this->assertSame( SlotState::BOOKED, $conn->slots[ $slot_1 ]['state'] );
		$this->assertSame( 8, $conn->revisions[ $doc_id ]['revision'] );
		$this->assertSame( 42, $conn->revisions[ $doc_id ]['updated_by_user_id'] );

		// Re-finalizing already-booked slot 1 fails with 409 conflict.
		try {
			$svc->finalize_slot( $slot_1_uuid, SlotState::UNAVAILABLE );
			$this->fail( 'Expected already-booked slot to reject re-finalization.' );
		} catch ( NeedsReviewFinalizationException $exception ) {
			$this->assertSame( NeedsReviewFinalizationException::CODE_SLOT_NOT_LOCKED, $exception->error_code() );
			$this->assertSame( 409, $exception->getCode() );
		}

		// Finalize slot 2 -> unavailable (enabled becomes 0, revision increments to 9).
		$res_unavail = $svc->finalize_slot( $slot_2_uuid, SlotState::UNAVAILABLE );
		$this->assertSame( SlotState::UNAVAILABLE, $res_unavail->final_state() );
		$this->assertFalse( $res_unavail->enabled() );
		$this->assertSame( 9, $res_unavail->doctor_revision() );
		$this->assertSame( SlotState::UNAVAILABLE, $conn->slots[ $slot_2 ]['state'] );
		$this->assertSame( 0, (int) $conn->slots[ $slot_2 ]['enabled'] );

		$res_arr = $res_unavail->to_array();
		$this->assertSame( '2030-01-15T06:00:00.000000Z', $res_arr['finalized_at_utc'] );
		$this->assertArrayNotHasKey( 'deal_id', $res_arr );
		$this->assertArrayNotHasKey( 'mobile', $res_arr );
	}

	/**
	 * Verifies diagnostics and audit logs never contain CRM payloads, customer data, or encrypted mobiles.
	 */
	public function test_diagnostics_and_audit_logs_are_redacted_and_filter_properly(): void {
		$conn = $this->create_incident_db_fake( '2030-01-15 10:00:00.000000' );
		$conn->seed_scheduling_settings( 30, '09:00:00', '12:00:00', 'Asia/Tehran', 7 );
		$doc_a  = $this->seed_doctor( $conn, 7, 7 );
		$doc_b  = $this->seed_doctor( $conn, 3, 7 );
		$tehran = new DateTimeZone( 'Asia/Tehran' );

		$future_a = $this->seed_slot( $conn, $doc_a, '2030-01-16', '09:00:00', 30, $tehran, SlotState::NEEDS_REVIEW_LOCKED, true );
		$past_a   = $this->seed_slot( $conn, $doc_a, '2030-01-14', '09:00:00', 30, $tehran, SlotState::NEEDS_REVIEW_LOCKED, true );
		$future_b = $this->seed_slot( $conn, $doc_b, '2030-01-16', '10:00:00', 30, $tehran, SlotState::NEEDS_REVIEW_LOCKED, true );

		$store  = new InMemoryIncidentStore();
		$logger = new IncidentLogger(
			$store,
			new DataRetentionPolicy( self::TEST_MASTER_KEY ),
			static function () use ( $conn ): DateTimeImmutable {
				return InstantCodec::parse_db_utc( $conn->utc_now );
			}
		);

		// Seed a Person failure incident carrying an encrypted mobile AND a commit recovery incident;
		// diagnostics must NEVER expose the Person failure or any encrypted_mobile field.
		$logger->log_person_failure( 'person_timeout', 'Didar lookup failed', '+989121234567', [ 'deal_id' => 'secret-deal' ], 'Asia/Tehran' );
		$logger->log(
			'commit_lease_recovery',
			'commit_lease_expired_needs_review',
			'Recovered expired commit lease.',
			[
				'slot_id'   => Uuid::from_binary( $future_a ),
				'doctor_id' => Uuid::from_binary( $doc_a ),
			],
			IncidentEntry::SEVERITY_CRITICAL,
			null,
			'Asia/Tehran'
		);

		$svc = $this->create_incident_service( $conn, 'Asia/Tehran', $this->create_authorized_guard(), $logger, 77 );

		// List future-only vs all for doc_a.
		$all_a    = $svc->list_needs_review_slots( Uuid::from_binary( $doc_a ), true );
		$future_l = $svc->list_needs_review_slots( Uuid::from_binary( $doc_a ), false );
		$this->assertCount( 2, $all_a );
		$this->assertCount( 1, $future_l );
		$this->assertSame( Uuid::from_binary( $future_a ), $future_l[0]->slot_id() );

		// Finalize past_a -> unavailable and inspect diagnostics for doc_a.
		$svc->finalize_slot( Uuid::from_binary( $past_a ), SlotState::UNAVAILABLE );

		$diag_all = $svc->get_diagnostics();
		$this->assertInstanceOf( NeedsReviewDiagnostics::class, $diag_all );
		$this->assertSame( 2, $diag_all->total_locked_count() );
		$this->assertSame( 2, $diag_all->future_locked_count() );
		$this->assertSame( 0, $diag_all->past_pending_cleanup_count() );
		$this->assertSame( 'Asia/Tehran', $diag_all->site_timezone() );
		$this->assertSame( 'ok', $diag_all->timezone_gate_code() );

		$diag_a = $svc->get_diagnostics( Uuid::from_binary( $doc_a ) );
		$this->assertSame( 1, $diag_a->total_locked_count() );
		$this->assertCount( 2, $diag_a->recent_audit_events() ); // 1 recovery + 1 finalization for doc_a; excludes Person failure & doc_b.

		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure-PHP unit test serialization check.
		$encoded = json_encode( $diag_a->to_array() );
		$this->assertIsString( $encoded );
		$this->assertStringNotContainsString( '+989121234567', $encoded );
		$this->assertStringNotContainsString( 'encrypted_mobile', $encoded );
		$this->assertStringNotContainsString( 'secret-deal', $encoded );
		$this->assertStringNotContainsString( 'deal_id', $encoded );
		$this->assertStringNotContainsString( 'person_id', $encoded );

		foreach ( $diag_a->recent_audit_events() as $event ) {
			$this->assertArrayNotHasKey( 'encrypted_mobile', $event );
			$this->assertContains( $event['incident_type'], [ 'commit_lease_recovery', 'needs_review_finalization' ] );
		}

		// Check finalization audit entry fields.
		$finalization_events = array_values(
			array_filter(
				$diag_a->recent_audit_events(),
				static fn ( array $e ): bool => 'needs_review_finalization' === $e['incident_type']
			)
		);
		$this->assertCount( 1, $finalization_events );
		$this->assertSame( 'incident_finalized_unavailable', $finalization_events[0]['error_code'] );
		$this->assertSame( 77, $finalization_events[0]['context']['actor_user_id'] ?? null );
		$this->assertSame( SlotState::UNAVAILABLE, $finalization_events[0]['context']['final_state'] ?? null );
		$this->assertArrayHasKey( 'starts_at_utc', $finalization_events[0]['context'] );
		$this->assertArrayHasKey( 'ends_at_utc', $finalization_events[0]['context'] );
		$this->assertSame( Uuid::from_binary( $future_b ), $diag_all->slots()[1]->slot_id() );
	}

	/**
	 * Verifies BookingDomainServices exposes needs_review_incidents() and minimal slot-only fixtures work without calendar_revision row.
	 */
	public function test_domain_services_wiring_and_slot_only_finalization_without_revision_row(): void {
		$conn     = $this->create_incident_db_fake( '2030-01-15 06:00:00.000000' );
		$doc_id   = Uuid::generate_v4_binary(); // No mc_calendar_revisions row seeded.
		$slot_id  = $this->seed_slot( $conn, $doc_id, '2030-01-16', '09:00:00', 30, new DateTimeZone( 'Asia/Tehran' ), SlotState::NEEDS_REVIEW_LOCKED, true );
		$guard    = $this->create_authorized_guard();
		$services = new BookingDomainServices( $conn, $guard );

		$incident_svc = $services->needs_review_incidents();
		$this->assertInstanceOf( NeedsReviewIncidentService::class, $incident_svc );

		$result = $incident_svc->finalize_slot( Uuid::from_binary( $slot_id ), SlotState::BOOKED );
		$this->assertSame( SlotState::BOOKED, $result->final_state() );
		$this->assertNull( $result->doctor_revision() );
		$this->assertSame( SlotState::BOOKED, $conn->slots[ $slot_id ]['state'] );
	}

	/**
	 * Builds NeedsReviewIncidentService against the fake DB connection.
	 *
	 * @param object              $conn    Fake DB connection.
	 * @param string              $wp_tz   WordPress timezone string.
	 * @param CapabilityGuard     $guard   Capability guard.
	 * @param IncidentLogger|null $logger  Optional incident logger.
	 * @param int|null            $user_id Optional acting WP user ID.
	 * @return NeedsReviewIncidentService
	 */
	private function create_incident_service(
		object $conn,
		string $wp_tz,
		CapabilityGuard $guard,
		?IncidentLogger $logger = null,
		?int $user_id = null
	): NeedsReviewIncidentService {
		return new NeedsReviewIncidentService(
			$conn,
			new TransactionRunner( $conn ),
			new DoctorSlotRepository( $conn ),
			new DoctorRepository( $conn ),
			new SchedulingSettingsRepository( $conn ),
			$guard,
			$this->create_timezone_authority( $wp_tz ),
			$logger,
			static function () use ( $user_id ): int {
				return $user_id ?? 0;
			}
		);
	}

	/**
	 * Creates authorized manage_options CapabilityGuard.
	 *
	 * @return CapabilityGuard
	 */
	private function create_authorized_guard(): CapabilityGuard {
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
	 * Seeds a doctor and its calendar revision row.
	 *
	 * @param object $conn      Fake DB connection.
	 * @param int    $rev       Calendar revision.
	 * @param int    $sched_rev Global scheduling revision.
	 * @return string 16-byte binary doctor UUID.
	 */
	private function seed_doctor( object $conn, int $rev, int $sched_rev ): string {
		$doctor_id                     = Uuid::generate_v4_binary();
		$conn->doctors[ $doctor_id ]   = [
			'doctor_id'  => $doctor_id,
			'name_fa'    => 'دکتر تست',
			'name_ar'    => 'طبيب اختبار',
			'name_en'    => 'Dr. Incident',
			'is_active'  => 1,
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
	 * Seeds a slot projected from site-local date and time.
	 *
	 * @param object       $conn         Fake DB connection.
	 * @param string       $doctor_id    16-byte binary doctor UUID.
	 * @param string       $local_date   YYYY-MM-DD local date.
	 * @param string       $local_time   HH:mm:ss local start time.
	 * @param int          $duration_min Slot duration in minutes.
	 * @param DateTimeZone $tz           Clinic timezone.
	 * @param string       $state        Persisted state.
	 * @param bool         $enabled      Enabled flag.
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
		bool $enabled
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
			'commit_token_hash' => null,
			'commit_started_at' => null,
			'commit_expires_at' => null,
			'created_at'        => '2030-01-01 00:00:00.000000',
			'updated_at'        => '2030-01-01 00:00:00.000000',
		];

		return $slot_id;
	}

	/**
	 * Creates a queryable DB fake for NeedsReviewIncidentService tests.
	 *
	 * @param string $initial_utc_now Initial DB UTC_TIMESTAMP(6).
	 * @return QueryableDatabaseConnectionInterface
	 */
	private function create_incident_db_fake( string $initial_utc_now ): QueryableDatabaseConnectionInterface {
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
			 * Count of queries/executes executed after setup.
			 *
			 * @var int
			 */
			public int $query_count = 0;

			/**
			 * Scheduling settings row.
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
			 * Recorded lock acquisitions.
			 *
			 * @var string[]
			 */
			public array $lock_log = [];

			/**
			 * Transaction rollback snapshots.
			 *
			 * @var array<int, array<string, array<string, array<string, mixed>>>>
			 */
			private array $snapshot_stack = [];

			/**
			 * Constructor.
			 *
			 * @param string $utc_now Initial DB UTC clock.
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
			 * Executes raw TX control statements.
			 *
			 * @param string $sql SQL statement.
			 * @return int|bool
			 */
			public function query( string $sql ) {
				++$this->query_count;
				if ( false !== strpos( $sql, 'SET time_zone =' ) ) {
					$this->session_tz = '+00:00';

					return 0;
				}

				if ( 'START TRANSACTION' === $sql ) {
					$this->snapshot_stack[] = [
						'slots'     => $this->slots,
						'revisions' => $this->revisions,
						'holds'     => $this->holds,
					];

					return true;
				}

				if ( 'COMMIT' === $sql ) {
					array_pop( $this->snapshot_stack );

					return true;
				}

				if ( 'ROLLBACK' === $sql ) {
					$snap = array_pop( $this->snapshot_stack );
					if ( null !== $snap ) {
						$this->slots     = $snap['slots'];
						$this->revisions = $snap['revisions'];
						$this->holds     = $snap['holds'];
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
			 * @param array<mixed> $params Parameters.
			 * @return int
			 */
			public function execute( string $sql, array $params = [] ): int {
				++$this->query_count;
				if ( false !== strpos( $sql, 'SET time_zone =' ) ) {
					$this->session_tz = '+00:00';

					return 0;
				}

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

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_calendar_revisions` SET `revision` = `revision` + 1' ) ) {
					$user_id = $params[0];
					$doc_id  = (string) $params[1];
					if ( isset( $this->revisions[ $doc_id ] ) ) {
						$this->revisions[ $doc_id ]['revision']           = (int) $this->revisions[ $doc_id ]['revision'] + 1;
						$this->revisions[ $doc_id ]['updated_by_user_id'] = $user_id;
						$this->revisions[ $doc_id ]['updated_at']         = $this->utc_now;

						return 1;
					}

					return 0;
				}

				return 0;
			}

			/**
			 * Executes SELECT queries.
			 *
			 * @param string       $sql    SQL query.
			 * @param array<mixed> $params Parameters.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_rows( string $sql, array $params = [] ): array {
				++$this->query_count;

				if ( false !== strpos( $sql, 'FROM `wp_mc_scheduling_settings`' ) ) {
					return null !== $this->scheduling_settings ? [ $this->scheduling_settings ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_calendar_revisions` WHERE `doctor_id` = ?' ) ) {
					if ( false !== strpos( $sql, 'FOR UPDATE' ) ) {
						$this->lock_log[] = 'calendar_revision';
					}
					$doc_id = (string) $params[0];

					return isset( $this->revisions[ $doc_id ] ) ? [ $this->revisions[ $doc_id ] ] : [];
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

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `state` = ?' ) ) {
					$state       = (string) $params[0];
					$doc_filter  = false !== strpos( $sql, '`doctor_id` = ?' ) ? (string) $params[1] : null;
					$only_future = false !== strpos( $sql, '`ends_at_utc` >' );
					$rows        = [];
					foreach ( $this->slots as $slot ) {
						if ( $slot['state'] !== $state ) {
							continue;
						}
						if ( null !== $doc_filter && $slot['doctor_id'] !== $doc_filter ) {
							continue;
						}
						if ( $only_future && $slot['ends_at_utc'] <= $this->utc_now ) {
							continue;
						}
						$rows[] = $slot;
					}
					usort(
						$rows,
						static function ( array $a, array $b ): int {
							$cmp = strcmp( $a['starts_at_utc'], $b['starts_at_utc'] );

							return 0 !== $cmp ? $cmp : strcmp( $a['slot_id'], $b['slot_id'] );
						}
					);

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

				return [];
			}
		};
	}
}
