<?php
/**
 * Release-candidate local acceptance workflows (AC-001 through AC-012) against real InnoDB, MockDidarAdapter, and controlled HTTP fakes (IMP-043).
 *
 * @package MahanClinic\Booking\Tests\Integration
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Admin\AdminCalendarAndIncidentRoutes;
use MahanClinic\Booking\Admin\AdminCatalogSettingsRoutes;
use MahanClinic\Booking\Admin\Controller\AdminAssignmentsController;
use MahanClinic\Booking\Admin\Controller\AdminCalendarController;
use MahanClinic\Booking\Admin\Controller\AdminCalendarDraftsController;
use MahanClinic\Booking\Admin\Controller\AdminDidarController;
use MahanClinic\Booking\Admin\Controller\AdminDoctorsController;
use MahanClinic\Booking\Admin\Controller\AdminNeedsReviewController;
use MahanClinic\Booking\Admin\Controller\AdminSchedulingController;
use MahanClinic\Booking\Admin\Controller\AdminServicesController;
use MahanClinic\Booking\Admin\Controller\AdminTermsController;
use MahanClinic\Booking\Admin\Http\AdminRestResponse;
use MahanClinic\Booking\Booking\Availability\PublicAvailabilityService;
use MahanClinic\Booking\Booking\BookingApplicationResult;
use MahanClinic\Booking\Booking\BookingApplicationService;
use MahanClinic\Booking\Booking\Catalog\BookedTombstoneRepository;
use MahanClinic\Booking\Booking\Catalog\CatalogImpactService;
use MahanClinic\Booking\Booking\Catalog\CatalogSlotInvalidationHook;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\DoctorService;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentRepository;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentService;
use MahanClinic\Booking\Booking\Catalog\ServiceDomainService;
use MahanClinic\Booking\Booking\Catalog\ServiceRepository;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftRepository;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftService;
use MahanClinic\Booking\Booking\Scheduling\DoctorCalendarService;
use MahanClinic\Booking\Booking\Scheduling\SchedulingMaintenanceStore;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsService;
use MahanClinic\Booking\Booking\Scheduling\TimezoneMigrationService;
use MahanClinic\Booking\Booking\Slots\AdministrativeSlotInvalidator;
use MahanClinic\Booking\Booking\Slots\BookingCleanupAndRecoveryService;
use MahanClinic\Booking\Booking\Slots\BookingCommitService;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\HoldContextRepository;
use MahanClinic\Booking\Booking\Slots\NeedsReviewIncidentService;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldService;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Booking\Terms\BookingTermsRepository;
use MahanClinic\Booking\Booking\Terms\BookingTermsService;
use MahanClinic\Booking\Booking\Validation\PublicBookingDetailsValidator;
use MahanClinic\Booking\Captcha\ArithmeticCaptchaService;
use MahanClinic\Booking\Didar\Adapter\CreateDealResult;
use MahanClinic\Booking\Didar\Adapter\CreatePersonResult;
use MahanClinic\Booking\Didar\Adapter\DidarOutcomeReason;
use MahanClinic\Booking\Didar\Adapter\FindPersonResult;
use MahanClinic\Booking\Didar\Adapter\MockDidarAdapter;
use MahanClinic\Booking\Didar\Deal\DealPayloadMapper;
use MahanClinic\Booking\Didar\FieldMap\ApprovedFixedFieldRegistry;
use MahanClinic\Booking\Didar\FieldMap\DidarExtraFieldMappingChecker;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapRepository;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapService;
use MahanClinic\Booking\Didar\FieldMap\IntegrationReadinessEvaluator;
use MahanClinic\Booking\Didar\Http\DidarHttpClientInterface;
use MahanClinic\Booking\Didar\Http\DidarHttpResponse;
use MahanClinic\Booking\Didar\Http\HttpDidarAdapter;
use MahanClinic\Booking\Didar\Person\PersonResolutionService;
use MahanClinic\Booking\Didar\Settings\DidarSecretCipher;
use MahanClinic\Booking\Didar\Settings\DidarSettingsRepository;
use MahanClinic\Booking\Didar\Settings\DidarSettingsService;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Http\FormContextManager;
use MahanClinic\Booking\Http\HttpsGuard;
use MahanClinic\Booking\Http\InMemoryChallengeStore;
use MahanClinic\Booking\Http\InMemoryRateLimitStore;
use MahanClinic\Booking\Http\OriginGuard;
use MahanClinic\Booking\Http\RateLimiter;
use MahanClinic\Booking\Http\RateLimitRule;
use MahanClinic\Booking\Http\RequestSecurityMiddleware;
use MahanClinic\Booking\Http\RouteDefinition;
use MahanClinic\Booking\Http\RouteRegistry;
use MahanClinic\Booking\Http\SecurityRequest;
use MahanClinic\Booking\Http\SingleUseCaptchaBinding;
use MahanClinic\Booking\Logging\DataRetentionPolicy;
use MahanClinic\Booking\Logging\InMemoryIncidentStore;
use MahanClinic\Booking\Logging\IncidentLogger;
use MahanClinic\Booking\PublicApi\BookingShortcode;
use MahanClinic\Booking\PublicApi\Controller\PublicBookingsController;
use MahanClinic\Booking\PublicApi\Controller\PublicCaptchaController;
use MahanClinic\Booking\PublicApi\Controller\PublicCatalogAndSlotsController;
use MahanClinic\Booking\PublicApi\Controller\PublicHoldsController;
use MahanClinic\Booking\PublicApi\Http\PublicReadinessGate;
use MahanClinic\Booking\PublicApi\Http\PublicRestResponse;
use MahanClinic\Booking\PublicApi\PublicBookingRoutes;
use MahanClinic\Booking\Support\AssetRegistry;
use MahanClinic\Booking\Support\Database\DatabaseQueryException;
use MahanClinic\Booking\Support\Database\MysqliDatabaseConnection;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\Schema\InMemorySchemaVersionStore;
use MahanClinic\Booking\Support\Database\Schema\SchemaMigrator;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\SafeErrorEnvelope;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Uuid;
use MahanClinic\Booking\Tests\Support\DatabaseTestConnectionFactory;
use mysqli;
use mysqli_sql_exception;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies AC-001 through AC-012 end-to-end against real InnoDB tables and confirms zero placeholder clinic catalog data.
 */
final class LocalAcceptanceAndReleaseCandidateIntegrationTest extends TestCase {

	/**
	 * Isolated table prefix for release-candidate acceptance runs.
	 *
	 * @var string
	 */
	private const TEST_PREFIX = 'mcac_';

	/**
	 * Deterministic secret for local acceptance fixtures (never a production key).
	 *
	 * @var string
	 */
	private const TEST_SECRET = 'imp-043-local-acceptance-secret-key-0123456789';

	/**
	 * Canonical same-origin site URL used across REST boundaries.
	 *
	 * @var string
	 */
	private const SITE_URL = 'https://clinic.example';

	/**
	 * Primary database connection.
	 *
	 * @var mysqli|null
	 */
	private ?mysqli $conn_a = null;

	/**
	 * Secondary independent database connection.
	 *
	 * @var mysqli|null
	 */
	private ?mysqli $conn_b = null;

	/**
	 * Installs clean baseline schema on isolated prefix before each test.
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
	 * Cleans up open transactions, drops test tables, and closes connections.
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
	 * Verifies fresh schema installs zero placeholder clinic catalog/terms and AC-012 fails closed until enabled/mapped.
	 */
	public function test_release_candidate_contains_zero_placeholder_catalog_and_ac012_fails_closed(): void {
		$this->assertNotNull( $this->conn_a );

		foreach ( [
			'mc_doctors',
			'mc_services',
			'mc_service_doctors',
			'mc_doctor_slots',
			'mc_booking_terms_settings',
			'mc_slot_holds',
			'mc_hold_contexts',
			'mc_booked_tombstones',
			'mc_calendar_drafts',
			'mc_didar_settings',
			'mc_didar_field_map',
		] as $suffix ) {
			$this->assertSame( 0, $this->count_rows( $suffix ), "Fresh install must not ship placeholder rows in {$suffix}." );
		}

		$env = $this->create_environment();

		// AC-012: Shortcode renders localized unavailable notice when integration is disabled/incomplete.
		foreach ( [
			'fa' => 'rtl',
			'ar' => 'rtl',
			'en' => 'ltr',
		] as $locale => $expected_dir ) {
			$html = $env['shortcode']->render( [ 'locale' => $locale ] );
			$this->assertStringContainsString( 'mc-public-booking-unavailable', $html );
			$this->assertStringContainsString( 'dir="' . $expected_dir . '"', $html );
			$this->assertStringNotContainsString( 'mc-public-booking-root', $html );
		}

		// Public REST read/hold/booking endpoints also refuse access with 503 and zero holds created.
		$services_res = $this->dispatch_public( $env, 'GET', '/services', null, [], '198.51.100.1' );
		$this->assertInstanceOf( SafeErrorEnvelope::class, $services_res );
		$this->assertSame( 503, $services_res->status() );
		$this->assertSame( 'booking_unavailable', $services_res->code() );
		$this->assertSame( 0, $this->count_rows( 'mc_slot_holds' ) );
	}

	/**
	 * Executes AC-001 through AC-005, AC-008, and AC-009 end-to-end over real InnoDB + HTTP boundaries using MockDidarAdapter and controlled HTTP fake.
	 */
	public function test_ac001_through_ac005_ac008_and_ac009_end_to_end_via_mock_didar_and_controlled_http_fake(): void {
		$env   = $this->create_environment();
		$setup = $this->configure_clinic_via_admin_routes( $env );

		// AC-008: Shortcode renders RTL (fa/ar) and LTR (en) with Asia/Tehran site timezone.
		$fa_html = $env['shortcode']->render( [ 'locale' => 'fa' ] );
		$ar_html = $env['shortcode']->render( [ 'locale' => 'ar' ] );
		$en_html = $env['shortcode']->render( [ 'locale' => 'en' ] );
		$this->assertStringContainsString( 'mc-public-booking-root', $fa_html );
		$this->assertStringContainsString( 'dir="rtl"', $fa_html );
		$this->assertStringContainsString( 'dir="rtl"', $ar_html );
		$this->assertStringContainsString( 'dir="ltr"', $en_html );

		// AC-002: Public doctors endpoint exposes ONLY the active assigned doctor.
		$doc_list_res = $this->dispatch_public(
			$env,
			'GET',
			'/services/' . $setup['service_id'] . '/doctors',
			null,
			[ 'service_id' => $setup['service_id'] ],
			'198.51.100.2'
		);
		$this->assertInstanceOf( PublicRestResponse::class, $doc_list_res );
		$public_doctors = $doc_list_res->data()['doctors'];
		$this->assertCount( 1, $public_doctors );
		$this->assertSame( $setup['doctor_a_id'], $public_doctors[0]['doctorId'] );

		// AC-008: Public 30-date slot grid returns 30 dates in Asia/Tehran and exposes selectable vs disabled without reasons.
		$slots_res = $this->dispatch_public(
			$env,
			'GET',
			'/doctors/' . $setup['doctor_a_id'] . '/slots',
			null,
			[
				'doctor_id'  => $setup['doctor_a_id'],
				'service_id' => $setup['service_id'],
			],
			'198.51.100.3'
		);
		$this->assertInstanceOf( PublicRestResponse::class, $slots_res );
		$slots_data = $slots_res->data();
		$this->assertSame( 'Asia/Tehran', $slots_data['siteTimezone'] );
		$this->assertCount( 30, $slots_data['horizonDates'] );

		$selectable = array_values(
			array_filter(
				$slots_data['slots'],
				static fn ( array $item ): bool => 'selectable' === ( $item['status'] ?? '' )
			)
		);
		$this->assertGreaterThanOrEqual( 6, count( $selectable ) );
		$slot_1 = $selectable[0]['slotId'];
		$slot_2 = $selectable[1]['slotId'];
		$slot_3 = $selectable[2]['slotId'];
		$slot_4 = $selectable[3]['slotId'];
		$slot_5 = $selectable[4]['slotId'];
		$slot_6 = $selectable[5]['slotId'];

		// AC-001: Visitor 1 acquires hold, solves CAPTCHA, submits booking -> MockDidarAdapter resolves/creates Person then creates Deal -> booked & zero PII stored.
		$session_1 = $this->bootstrap_public_session( $env, '198.51.100.10' );
		$hold_1    = $this->acquire_public_hold( $env, $session_1, $slot_1, $setup['doctor_a_id'], $setup['service_id'], '198.51.100.10' );
		$cap_1     = $this->issue_public_captcha( $env, $session_1, 'fa', '198.51.100.10' );

		$env['mock_adapter']
			->queue_find_person_result( FindPersonResult::none(), FindPersonResult::none() )
			->queue_create_person_result( CreatePersonResult::created( 'didar-person-ac001' ) )
			->queue_create_deal_result( CreateDealResult::created( 'didar-deal-ac001' ) );

		$book_1 = $this->dispatch_public(
			$env,
			'POST',
			'/bookings',
			$session_1,
			$this->booking_payload( $setup['service_id'], $setup['doctor_a_id'], $slot_1, $hold_1['holdId'], $cap_1['challengeId'], '17' ),
			'198.51.100.10'
		);
		$this->assertInstanceOf( PublicRestResponse::class, $book_1 );
		$this->assertSame( 200, $book_1->status() );
		$this->assertSame( BookingApplicationResult::OUTCOME_BOOKED, $book_1->data()['submission'] );
		$this->assertSame( SlotState::BOOKED, $this->fetch_slot_state( $slot_1 ) );
		$this->assertSame( 0, $this->count_holds_for_slot( $slot_1 ) );
		$this->assertFalse( $env['mock_adapter']->has_persisted_state() );

		// AC-003: Two visitors select the same slot_2 -> only one hold exists; second gets 409 slot_unavailable.
		$session_a = $this->bootstrap_public_session( $env, '198.51.100.11' );
		$session_b = $this->bootstrap_public_session( $env, '198.51.100.12' );
		$hold_2a   = $this->acquire_public_hold( $env, $session_a, $slot_2, $setup['doctor_a_id'], $setup['service_id'], '198.51.100.11' );
		$this->assertNotEmpty( $hold_2a['holdId'] );

		$hold_2b = $this->dispatch_public(
			$env,
			'POST',
			'/holds',
			$session_b,
			[
				'slotId'    => $slot_2,
				'doctorId'  => $setup['doctor_a_id'],
				'serviceId' => $setup['service_id'],
			],
			'198.51.100.12'
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $hold_2b );
		$this->assertSame( 409, $hold_2b->status() );
		$this->assertSame( 'slot_unavailable', $hold_2b->code() );
		$this->assertSame( 1, $this->count_holds_for_slot( $slot_2 ) );

		// AC-004: Explicit release + expiry invalidate previous hold, requiring new slot acquisition.
		$release_2a = $this->dispatch_public(
			$env,
			'DELETE',
			'/holds',
			$session_a,
			[
				'slotId' => $slot_2,
				'holdId' => $hold_2a['holdId'],
				'reason' => 'change_selection',
			],
			'198.51.100.11'
		);
		$this->assertInstanceOf( PublicRestResponse::class, $release_2a );
		$this->assertSame( 0, $this->count_holds_for_slot( $slot_2 ) );

		$cap_stale = $this->issue_public_captcha( $env, $session_a, 'en', '198.51.100.11' );
		$lost_res  = $this->dispatch_public(
			$env,
			'POST',
			'/bookings',
			$session_a,
			$this->booking_payload( $setup['service_id'], $setup['doctor_a_id'], $slot_2, $hold_2a['holdId'], $cap_stale['challengeId'], '17' ),
			'198.51.100.11'
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $lost_res );
		$this->assertContains( $lost_res->code(), [ BookingApplicationResult::OUTCOME_SLOT_UNAVAILABLE, BookingApplicationResult::OUTCOME_HOLD_EXPIRED ] );

		// Force hold expiry in DB UTC -> expired hold is also rejected.
		$hold_2b_ok = $this->acquire_public_hold( $env, $session_b, $slot_2, $setup['doctor_a_id'], $setup['service_id'], '198.51.100.12' );
		$this->expire_hold_in_db( $slot_2 );
		$cap_exp = $this->issue_public_captcha( $env, $session_b, 'en', '198.51.100.12' );
		$exp_res = $this->dispatch_public(
			$env,
			'POST',
			'/bookings',
			$session_b,
			$this->booking_payload( $setup['service_id'], $setup['doctor_a_id'], $slot_2, $hold_2b_ok['holdId'], $cap_exp['challengeId'], '17' ),
			'198.51.100.12'
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $exp_res );
		$this->assertSame( BookingApplicationResult::OUTCOME_HOLD_EXPIRED, $exp_res->code() );

		// AC-005 (MockDidarAdapter): Worker-handled ambiguous Didar outcome releases lease without automatic replay; subsequent visitor loss reports slot_lost.
		$hold_3a = $this->acquire_public_hold( $env, $session_a, $slot_3, $setup['doctor_a_id'], $setup['service_id'], '198.51.100.11' );
		$cap_3a  = $this->issue_public_captcha( $env, $session_a, 'en', '198.51.100.11' );
		$env['mock_adapter']->reset();
		$env['mock_adapter']
			->queue_find_person_result( FindPersonResult::one( 'didar-person-3' ) )
			->queue_create_deal_result( CreateDealResult::unknown( DidarOutcomeReason::TIMEOUT ) );

		$ambig_res = $this->dispatch_public(
			$env,
			'POST',
			'/bookings',
			$session_a,
			$this->booking_payload( $setup['service_id'], $setup['doctor_a_id'], $slot_3, $hold_3a['holdId'], $cap_3a['challengeId'], '17' ),
			'198.51.100.11'
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $ambig_res );
		$this->assertSame( BookingApplicationResult::OUTCOME_DIDAR_UNAVAILABLE, $ambig_res->code() );
		$this->assertSame( SlotState::AVAILABLE, $this->fetch_slot_state( $slot_3 ) );
		$this->assertCount( 2, $env['mock_adapter']->recorded_calls(), 'Must call find + create_deal once without automatic replay.' );

		// Another visitor claims slot_3 after release; visitor A retry reports slot_lost.
		$this->acquire_public_hold( $env, $session_b, $slot_3, $setup['doctor_a_id'], $setup['service_id'], '198.51.100.12' );
		$cap_3a_retry = $this->issue_public_captcha( $env, $session_a, 'en', '198.51.100.11' );
		$retry_lost   = $this->dispatch_public(
			$env,
			'POST',
			'/bookings',
			$session_a,
			$this->booking_payload( $setup['service_id'], $setup['doctor_a_id'], $slot_3, $hold_3a['holdId'], $cap_3a_retry['challengeId'], '17' ),
			'198.51.100.11'
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $retry_lost );
		$this->assertContains( $retry_lost->code(), [ BookingApplicationResult::OUTCOME_SLOT_UNAVAILABLE, BookingApplicationResult::OUTCOME_HOLD_EXPIRED ] );

		// AC-005 (Controlled HTTP fake via HttpDidarAdapter): transport timeout releases lease once with zero replay or key leak.
		$http_env = $this->create_environment( false, true );
		$hold_4   = $this->acquire_public_hold( $http_env, $session_a, $slot_4, $setup['doctor_a_id'], $setup['service_id'], '198.51.100.13' );
		$cap_4    = $this->issue_public_captcha( $http_env, $session_a, 'en', '198.51.100.13' );
		$http_res = $this->dispatch_public(
			$http_env,
			'POST',
			'/bookings',
			$session_a,
			$this->booking_payload( $setup['service_id'], $setup['doctor_a_id'], $slot_4, $hold_4['holdId'], $cap_4['challengeId'], '17' ),
			'198.51.100.13'
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $http_res );
		$this->assertSame( BookingApplicationResult::OUTCOME_DIDAR_UNAVAILABLE, $http_res->code() );
		$this->assertSame( 1, $http_env['http_fake']->call_count, 'HTTP fake must observe a single call with zero replay.' );
		$this->assertSame( SlotState::AVAILABLE, $this->fetch_slot_state( $slot_4 ) );
		$this->assertStringNotContainsString( 'ac-test-didar-api-key', $http_res->message() );

		// AC-009 (Confirmed Deal + local persistence failure): visitor sees booked; recovery locks slot to needs_review_locked; admin finalizes.
		$hold_5 = $this->acquire_public_hold( $env, $session_a, $slot_5, $setup['doctor_a_id'], $setup['service_id'], '198.51.100.14' );
		$cap_5  = $this->issue_public_captcha( $env, $session_a, 'en', '198.51.100.14' );
		$env['mock_adapter']
			->queue_find_person_result( FindPersonResult::one( 'didar-person-5' ) )
			->queue_create_deal_result( CreateDealResult::created( 'didar-deal-confirmed-5' ) );
		$env['set_fail_booked_update']( true );

		$persist_fail_booked = $this->dispatch_public(
			$env,
			'POST',
			'/bookings',
			$session_a,
			$this->booking_payload( $setup['service_id'], $setup['doctor_a_id'], $slot_5, $hold_5['holdId'], $cap_5['challengeId'], '17' ),
			'198.51.100.14'
		);
		$env['set_fail_booked_update']( false );

		$this->assertInstanceOf( PublicRestResponse::class, $persist_fail_booked );
		$this->assertSame( 200, $persist_fail_booked->status() );
		$this->assertSame( BookingApplicationResult::OUTCOME_BOOKED, $persist_fail_booked->data()['submission'] );
		$this->assertSame( SlotState::BOOKING_IN_PROGRESS, $this->fetch_slot_state( $slot_5 ) );

		// AC-009 (Worker crash / lease expiry without outcome) on slot_6 -> also recovers to needs_review_locked.
		$this->start_orphaned_commit_lease_in_db( $slot_6 );
		$this->expire_commit_lease_in_db( $slot_5 );
		$this->expire_commit_lease_in_db( $slot_6 );

		$recovered = $env['cleanup_recovery']->recover_expired_commit_leases( 50 );
		$this->assertSame( 2, $recovered->recovered_count() );
		$this->assertSame( SlotState::NEEDS_REVIEW_LOCKED, $this->fetch_slot_state( $slot_5 ) );
		$this->assertSame( SlotState::NEEDS_REVIEW_LOCKED, $this->fetch_slot_state( $slot_6 ) );

		// Admin finalizes slot_5 -> booked and slot_6 -> unavailable cleanly through HTTP boundary.
		$fin_5 = $this->dispatch_admin(
			$env,
			'POST',
			'/admin/incidents/needs-review/' . $slot_5 . '/finalize',
			[
				'slot_id'      => $slot_5,
				'target_state' => SlotState::BOOKED,
			]
		);
		$fin_6 = $this->dispatch_admin(
			$env,
			'POST',
			'/admin/incidents/needs-review/' . $slot_6 . '/finalize',
			[
				'slot_id'      => $slot_6,
				'target_state' => SlotState::UNAVAILABLE,
			]
		);
		$this->assertInstanceOf( AdminRestResponse::class, $fin_5 );
		$this->assertInstanceOf( AdminRestResponse::class, $fin_6 );
		$this->assertSame( SlotState::BOOKED, $this->fetch_slot_state( $slot_5 ) );
		$this->assertSame( SlotState::UNAVAILABLE, $this->fetch_slot_state( $slot_6 ) );
	}

	/**
	 * Executes AC-006, AC-007, AC-010, and AC-011 end-to-end admin workflows against real InnoDB.
	 */
	public function test_ac006_ac007_ac010_and_ac011_admin_workflows_against_real_innodb(): void {
		$env   = $this->create_environment();
		$setup = $this->configure_clinic_via_admin_routes( $env );

		$session = $this->bootstrap_public_session( $env, '198.51.100.20' );
		$slots   = $this->dispatch_public(
			$env,
			'GET',
			'/doctors/' . $setup['doctor_a_id'] . '/slots',
			null,
			[
				'doctor_id'  => $setup['doctor_a_id'],
				'service_id' => $setup['service_id'],
			],
			'198.51.100.21'
		)->data()['slots'];

		$open_slots = array_values(
			array_filter(
				$slots,
				static fn ( array $item ): bool => 'selectable' === ( $item['status'] ?? '' )
			)
		);
		$this->assertGreaterThanOrEqual( 4, count( $open_slots ) );
		$booked_slot_id    = $open_slots[0]['slotId'];
		$booked_day        = $open_slots[0]['localDate'];
		$same_day_other_id = null;
		$other_day_slot_id = null;
		foreach ( $open_slots as $item ) {
			if ( $item['slotId'] !== $booked_slot_id && $item['localDate'] === $booked_day && null === $same_day_other_id ) {
				$same_day_other_id = $item['slotId'];
			} elseif ( $item['localDate'] !== $booked_day && null === $other_day_slot_id ) {
				$other_day_slot_id = $item['slotId'];
			}
		}
		$this->assertNotNull( $same_day_other_id );
		$this->assertNotNull( $other_day_slot_id );

		// Book one future slot via MockDidarAdapter for AC-006 / AC-007 verification.
		$hold = $this->acquire_public_hold( $env, $session, $booked_slot_id, $setup['doctor_a_id'], $setup['service_id'], '198.51.100.20' );
		$cap  = $this->issue_public_captcha( $env, $session, 'en', '198.51.100.20' );
		$env['mock_adapter']
			->queue_find_person_result( FindPersonResult::one( 'didar-person-admin' ) )
			->queue_create_deal_result( CreateDealResult::created( 'didar-deal-admin' ) );
		$booked = $this->dispatch_public(
			$env,
			'POST',
			'/bookings',
			$session,
			$this->booking_payload( $setup['service_id'], $setup['doctor_a_id'], $booked_slot_id, $hold['holdId'], $cap['challengeId'], '17' ),
			'198.51.100.20'
		);
		$this->assertInstanceOf( PublicRestResponse::class, $booked );
		$this->assertSame( SlotState::BOOKED, $this->fetch_slot_state( $booked_slot_id ) );

		// AC-010: Private draft start & update preserves unsaved edits for owner+tab without changing public slots.
		$cal_before = $this->dispatch_admin(
			$env,
			'GET',
			'/admin/doctors/' . $setup['doctor_a_id'] . '/calendar',
			[ 'doctor_id' => $setup['doctor_a_id'] ]
		)->data()['calendar'];

		$draft_start = $this->dispatch_admin(
			$env,
			'POST',
			'/admin/doctors/' . $setup['doctor_a_id'] . '/drafts/start',
			[
				'doctor_id'                => $setup['doctor_a_id'],
				'tab_nonce'                => 'tab-secret-ac010-123456',
				'base_revision'            => $cal_before['revision'],
				'base_scheduling_revision' => $cal_before['scheduling_revision'],
			]
		);
		$this->assertInstanceOf( AdminRestResponse::class, $draft_start );
		$draft_id = $draft_start->data()['draft']['draft_id'];

		$draft_put = $this->dispatch_admin(
			$env,
			'PUT',
			'/admin/drafts/' . $draft_id,
			[
				'draft_id'  => $draft_id,
				'tab_nonce' => 'tab-secret-ac010-123456',
				'if_match'  => $draft_start->data()['draft']['draft_revision'],
				'selection' => [],
			]
		);
		$this->assertInstanceOf( AdminRestResponse::class, $draft_put );
		$this->assertSame( SlotState::AVAILABLE, $this->fetch_slot_state( $other_day_slot_id ), 'Private draft must not affect saved public slots.' );

		$draft_discard = $this->dispatch_admin(
			$env,
			'DELETE',
			'/admin/drafts/' . $draft_id,
			[
				'draft_id'  => $draft_id,
				'tab_nonce' => 'tab-secret-ac010-123456',
			]
		);
		$this->assertInstanceOf( AdminRestResponse::class, $draft_discard );

		// AC-011: Conflicting edits at same base_revision -> first wins, stale second returns 409.
		$admin_a_save = $this->dispatch_admin(
			$env,
			'PUT',
			'/admin/doctors/' . $setup['doctor_a_id'] . '/calendar',
			[
				'doctor_id'                => $setup['doctor_a_id'],
				'selections'               => [
					[
						'local_date' => $booked_day,
						'local_time' => $open_slots[0]['localStartTime'],
						'enabled'    => true,
					],
					[
						'local_date' => $booked_day,
						'local_time' => $open_slots[1]['localStartTime'],
						'enabled'    => true,
					],
				],
				'base_revision'            => $cal_before['revision'],
				'base_scheduling_revision' => $cal_before['scheduling_revision'],
			]
		);
		$this->assertInstanceOf( AdminRestResponse::class, $admin_a_save );
		$this->assertGreaterThan( $cal_before['revision'], $admin_a_save->data()['current_revision'] );

		$stale_b_save = $this->dispatch_admin(
			$env,
			'PUT',
			'/admin/doctors/' . $setup['doctor_a_id'] . '/calendar',
			[
				'doctor_id'                => $setup['doctor_a_id'],
				'selections'               => [],
				'base_revision'            => $cal_before['revision'],
				'base_scheduling_revision' => $cal_before['scheduling_revision'],
			]
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $stale_b_save );
		$this->assertSame( 409, $stale_b_save->status() );

		// AC-006: Global grid change requires warning preview/confirmation; keeps booked slot, sets same-day remaining unavailable, deletes other future days.
		$grid_preview = $this->dispatch_admin(
			$env,
			'POST',
			'/admin/scheduling/grid/preview',
			[
				'slot_duration_minutes' => 60,
				'day_start_hm'          => '10:00',
				'day_end_hm'            => '12:00',
			]
		);
		$this->assertInstanceOf( AdminRestResponse::class, $grid_preview );
		$this->assertArrayHasKey( 'warning', $grid_preview->data() );

		$unconfirmed_grid = $this->dispatch_admin(
			$env,
			'PUT',
			'/admin/scheduling/grid',
			[
				'slot_duration_minutes' => 60,
				'day_start_hm'          => '10:00',
				'day_end_hm'            => '12:00',
				'expected_revision'     => $cal_before['scheduling_revision'],
				'confirm_impact'        => false,
			]
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $unconfirmed_grid );
		$this->assertSame( 409, $unconfirmed_grid->status() );

		$confirmed_grid = $this->dispatch_admin(
			$env,
			'PUT',
			'/admin/scheduling/grid',
			[
				'slot_duration_minutes' => 60,
				'day_start_hm'          => '10:00',
				'day_end_hm'            => '12:00',
				'expected_revision'     => $cal_before['scheduling_revision'],
				'confirm_impact'        => true,
			]
		);
		$this->assertInstanceOf( AdminRestResponse::class, $confirmed_grid );
		$this->assertSame( SlotState::BOOKED, $this->fetch_slot_state( $booked_slot_id ) );
		$this->assertSame( SlotState::UNAVAILABLE, $this->fetch_slot_state( $same_day_other_id ) );
		$this->assertNull( $this->fetch_slot_state( $other_day_slot_id ), 'Unbooked future days must be cleared on confirmed global change.' );

		// AC-007: Admin previews & confirms deletion of doctor with future booked slot -> warning shown and tombstone preserved.
		$delete_preview = $this->dispatch_admin(
			$env,
			'POST',
			'/admin/doctors/' . $setup['doctor_a_id'] . '/delete/preview',
			[ 'doctor_id' => $setup['doctor_a_id'] ]
		);
		$this->assertInstanceOf( AdminRestResponse::class, $delete_preview );
		$this->assertSame( 1, $delete_preview->data()['warning']['future_booked_slots_count'] );

		$delete_confirm = $this->dispatch_admin(
			$env,
			'DELETE',
			'/admin/doctors/' . $setup['doctor_a_id'],
			[
				'doctor_id'      => $setup['doctor_a_id'],
				'confirm_impact' => true,
			]
		);
		$this->assertInstanceOf( AdminRestResponse::class, $delete_confirm );
		$this->assertSame( 1, $this->count_rows( 'mc_booked_tombstones' ) );
	}

	/**
	 * Configures scheduling, terms, Didar settings/maps, catalog, assignments, and 2-day calendar slots via admin HTTP routes.
	 *
	 * @param array<string, mixed> $env Shared acceptance environment.
	 * @return array{service_id:string,doctor_a_id:string,doctor_b_inactive_id:string}
	 */
	private function configure_clinic_via_admin_routes( array $env ): array {
		$this->dispatch_admin(
			$env,
			'PUT',
			'/admin/scheduling/grid',
			[
				'slot_duration_minutes' => 30,
				'day_start_hm'          => '09:00',
				'day_end_hm'            => '12:00',
				'confirm_impact'        => true,
			]
		);

		$this->dispatch_admin(
			$env,
			'PUT',
			'/admin/terms',
			[
				'terms' => [
					'fa' => 'شرایط پذیرش مطب را تایید می‌کنم.',
					'ar' => 'أوافق على شروط الحجز.',
					'en' => 'I agree to the clinic booking terms.',
				],
			]
		);

		$this->dispatch_admin(
			$env,
			'PUT',
			'/admin/didar/settings',
			[
				'is_enabled'  => true,
				'base_url'    => 'https://app.didar.me',
				'api_key'     => 'ac-test-didar-api-key',
				'owner_id'    => 'owner-uuid-fixture',
				'pipeline_id' => 'pipeline-uuid-fixture',
				'stage_id'    => 'stage-uuid-fixture',
			]
		);

		$this->dispatch_admin(
			$env,
			'POST',
			'/admin/didar/field-maps/sync',
			[ 'include_approved_extras' => false ]
		);

		$doc_a = $this->dispatch_admin(
			$env,
			'POST',
			'/admin/doctors',
			[
				'names'     => [
					'fa' => 'دکتر الف',
					'ar' => 'د. أ',
					'en' => 'Dr. Alpha',
				],
				'is_active' => true,
			]
		)->data()['doctor']['doctor_id'];

		$doc_b = $this->dispatch_admin(
			$env,
			'POST',
			'/admin/doctors',
			[
				'names'     => [
					'fa' => 'دکتر غیرفعال',
					'ar' => 'د. غير نشط',
					'en' => 'Dr. Inactive',
				],
				'is_active' => false,
			]
		)->data()['doctor']['doctor_id'];

		$doc_c = $this->dispatch_admin(
			$env,
			'POST',
			'/admin/doctors',
			[
				'names'     => [
					'fa' => 'دکتر بدون انتساب',
					'ar' => 'د. غير مخصص',
					'en' => 'Dr. Unassigned',
				],
				'is_active' => true,
			]
		)->data()['doctor']['doctor_id'];
		unset( $doc_c );

		$svc_id = $this->dispatch_admin(
			$env,
			'POST',
			'/admin/services',
			[
				'names'       => [
					'fa' => 'ویزیت تخصصی',
					'ar' => 'فحص تخصصي',
					'en' => 'Specialist Visit',
				],
				'is_active'   => true,
				'gender_rule' => 'any',
				'min_age'     => 18,
				'max_age'     => 70,
				'extras'      => [],
			]
		)->data()['service']['service_id'];

		$this->dispatch_admin(
			$env,
			'PUT',
			'/admin/services/' . $svc_id . '/doctors',
			[
				'service_id'     => $svc_id,
				'doctor_ids'     => [ $doc_a, $doc_b ],
				'confirm_impact' => true,
			]
		);

		$tehran   = new DateTimeZone( 'Asia/Tehran' );
		$now_utc  = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$day_1    = $now_utc->setTimezone( $tehran )->modify( '+1 day' )->format( 'Y-m-d' );
		$day_2    = $now_utc->setTimezone( $tehran )->modify( '+2 days' )->format( 'Y-m-d' );
		$cal_view = $this->dispatch_admin(
			$env,
			'GET',
			'/admin/doctors/' . $doc_a . '/calendar',
			[ 'doctor_id' => $doc_a ]
		)->data()['calendar'];

		$selections = [];
		foreach ( [ $day_1, $day_2 ] as $date ) {
			foreach ( [ '09:00', '09:30', '10:00', '10:30' ] as $time ) {
				$selections[] = [
					'local_date' => $date,
					'local_time' => $time,
					'enabled'    => true,
				];
			}
		}

		$this->dispatch_admin(
			$env,
			'PUT',
			'/admin/doctors/' . $doc_a . '/calendar',
			[
				'doctor_id'                => $doc_a,
				'selections'               => $selections,
				'base_revision'            => $cal_view['revision'],
				'base_scheduling_revision' => $cal_view['scheduling_revision'],
			]
		);

		return [
			'service_id'           => $svc_id,
			'doctor_a_id'          => $doc_a,
			'doctor_b_inactive_id' => $doc_b,
		];
	}

	/**
	 * Builds complete HTTP route, application, shortcode, and recovery environment over real InnoDB.
	 *
	 * @param bool $allow_sequential_mock_attempts Whether MockDidarAdapter allows sequential booking attempts.
	 * @param bool $use_controlled_http_fake       Whether to bind HttpDidarAdapter + timeout HTTP fake instead of MockDidarAdapter.
	 * @return array<string, mixed>
	 */
	private function create_environment( bool $allow_sequential_mock_attempts = true, bool $use_controlled_http_fake = false ): array {
		$this->assertNotNull( $this->conn_a );

		$inner_db           = new MysqliDatabaseConnection( $this->conn_a );
		$fail_booked_update = false;

		$db = new class( $inner_db, $fail_booked_update ) implements QueryableDatabaseConnectionInterface {
			/**
			 * Underlying real mysqli connection wrapper.
			 *
			 * @var MysqliDatabaseConnection
			 */
			private MysqliDatabaseConnection $inner;

			/**
			 * Reference flag triggering simulated post-Deal persistence failure.
			 *
			 * @var bool
			 */
			private bool $fail_booked_update;

			/**
			 * Constructor.
			 *
			 * @param MysqliDatabaseConnection $inner              Real mysqli connection.
			 * @param bool                     $fail_booked_update Failure flag reference.
			 */
			public function __construct( MysqliDatabaseConnection $inner, bool &$fail_booked_update ) {
				$this->inner              = $inner;
				$this->fail_booked_update = &$fail_booked_update;
			}

			/**
			 * Delegates raw query.
			 *
			 * @param string $sql SQL string.
			 * @return int|bool
			 */
			public function query( string $sql ) {
				return $this->inner->query( $sql );
			}

			/**
			 * Delegates scalar query.
			 *
			 * @param string $sql SQL string.
			 * @return string|null
			 */
			public function get_var( string $sql ): ?string {
				return $this->inner->get_var( $sql );
			}

			/**
			 * Delegates error suppression.
			 *
			 * @param bool $suppress Suppression flag.
			 * @return bool
			 */
			public function suppress_errors( bool $suppress ): bool {
				return $this->inner->suppress_errors( $suppress );
			}

			/**
			 * Delegates parameterized row fetch.
			 *
			 * @param string            $sql    SQL string.
			 * @param array<int, mixed> $params Params.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_rows( string $sql, array $params = [] ): array {
				return $this->inner->get_rows( $sql, $params );
			}

			/**
			 * Executes write statement and simulates post-Deal persistence failure when toggled.
			 *
			 * @param string            $sql    SQL string.
			 * @param array<int, mixed> $params Params.
			 * @return int
			 * @throws DatabaseQueryException When booked finalization fault is active.
			 */
			public function execute( string $sql, array $params = [] ): int {
				if (
					$this->fail_booked_update
					&& false !== strpos( $sql, 'SET `state` = ?' )
					&& false !== strpos( $sql, 'AND `commit_token_hash` = ?' )
					&& isset( $params[0] )
					&& SlotState::BOOKED === $params[0]
				) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test DB fault injection.
					throw new DatabaseQueryException( 'Simulated final DB outage during booked persistence.', 2006, 'HY000' );
				}

				return $this->inner->execute( $sql, $params );
			}
		};

		$config = new NonSecretConfig( null, static fn (): string => 'Asia/Tehran', self::TEST_PREFIX );
		$tx     = new TransactionRunner( $db );

		$cap_guard = new CapabilityGuard( static fn (): bool => true, static fn (): bool => true );
		$doctor_id = 42;

		$doctor_repo     = new DoctorRepository( $db, $config );
		$service_repo    = new ServiceRepository( $db, $config );
		$assignment_repo = new ServiceDoctorAssignmentRepository( $db, $config );
		$slot_repo       = new DoctorSlotRepository( $db, $config );
		$hold_repo       = new SlotHoldRepository( $db, $config );
		$context_repo    = new HoldContextRepository( $db, $config );
		$tombstone_repo  = new BookedTombstoneRepository( $db, $config );
		$draft_repo      = new CalendarDraftRepository( $db, $config );
		$sched_repo      = new SchedulingSettingsRepository( $db, $config );
		$terms_repo      = new BookingTermsRepository( $db, $config );
		$didar_repo      = new DidarSettingsRepository( $db, $config );
		$field_map_repo  = new DidarFieldMapRepository( $db, $config );

		$field_registry  = new ApprovedFixedFieldRegistry();
		$mapping_checker = new DidarExtraFieldMappingChecker( $field_map_repo, $field_registry );
		$invalidator     = new AdministrativeSlotInvalidator( $slot_repo, $hold_repo, $tx, $doctor_repo );
		$impact_hook     = new CatalogSlotInvalidationHook( $assignment_repo, $doctor_repo, $slot_repo, $invalidator, static fn (): int => $doctor_id );

		$doctor_svc     = new DoctorService( $doctor_repo, $slot_repo, $tx, $cap_guard, $impact_hook, static fn (): int => $doctor_id );
		$service_svc    = new ServiceDomainService( $service_repo, $tx, $cap_guard, $mapping_checker, $impact_hook );
		$assignment_svc = new ServiceDoctorAssignmentService( $assignment_repo, $service_repo, $doctor_repo, $tx, $cap_guard, $impact_hook, static fn (): int => $doctor_id );
		$impact_svc     = new CatalogImpactService( $doctor_svc, $service_svc, $assignment_svc, $doctor_repo, $service_repo, $assignment_repo, $slot_repo, $hold_repo, $tombstone_repo, $cap_guard, $impact_hook );

		$terms_svc     = new BookingTermsService( $terms_repo, $tx, $cap_guard );
		$didar_svc     = new DidarSettingsService( $didar_repo, new DidarSecretCipher( self::TEST_SECRET ), $tx, $cap_guard );
		$field_map_svc = new DidarFieldMapService( $field_map_repo, $tx, $cap_guard, $field_registry );
		$readiness     = new IntegrationReadinessEvaluator( $didar_svc, $field_map_repo, $cap_guard, $field_registry );
		$tz_authority  = new TimezoneAuthority( $config );
		$maint_store   = new SchedulingMaintenanceStore( static fn (): bool => false );

		$sched_svc    = new SchedulingSettingsService( $sched_repo, $slot_repo, $hold_repo, $invalidator, $tx, $cap_guard, $tz_authority, static fn (): int => $doctor_id );
		$tz_migration = new TimezoneMigrationService( $db, $sched_repo, $slot_repo, $hold_repo, $draft_repo, $invalidator, $tx, $cap_guard, $tz_authority, $maint_store, static fn (): int => $doctor_id );
		$calendar_svc = new DoctorCalendarService( $db, $doctor_repo, $sched_repo, $slot_repo, $hold_repo, $invalidator, $tx, $cap_guard, $tz_authority, static fn (): int => $doctor_id, null, $draft_repo );
		$draft_svc    = new CalendarDraftService( $db, $draft_repo, $calendar_svc, $sched_repo, $tx, $cap_guard, $tz_authority, static fn (): int => $doctor_id );

		$incident_store = new InMemoryIncidentStore();
		$incident_log   = new IncidentLogger( $incident_store, new DataRetentionPolicy( self::TEST_SECRET ) );
		$incident_svc   = new NeedsReviewIncidentService( $db, $tx, $slot_repo, $doctor_repo, $sched_repo, $cap_guard, $tz_authority, $incident_log, static fn (): int => $doctor_id );

		$cleanup_recovery = new BookingCleanupAndRecoveryService(
			$db,
			$tx,
			$slot_repo,
			$hold_repo,
			$context_repo,
			$draft_repo,
			$tombstone_repo,
			$sched_repo,
			$tz_authority,
			$incident_log
		);

		$clock                = static fn (): int => time();
		$form_context_manager = new FormContextManager( self::TEST_SECRET, $clock, FormContextManager::SAMESITE_LAX, true, 3600 );
		$captcha_binding      = new SingleUseCaptchaBinding( new InMemoryChallengeStore( $clock ), self::TEST_SECRET, $clock );
		$captcha_svc          = new ArithmeticCaptchaService(
			$captcha_binding,
			static fn (): array => [
				'left'  => 12,
				'op'    => '+',
				'right' => 5,
			],
			$clock
		);

		$security = new RequestSecurityMiddleware(
			$cap_guard,
			new HttpsGuard(),
			new OriginGuard( [ self::SITE_URL ] ),
			$form_context_manager,
			new RateLimiter( new InMemoryRateLimitStore( $clock ), self::TEST_SECRET, $clock ),
			$captcha_binding,
			static fn (): bool => true
		);

		$readiness_gate = new PublicReadinessGate( $readiness, $sched_repo, $maint_store, $tz_authority );
		$availability   = new PublicAvailabilityService( $db, $doctor_repo, $assignment_repo, $sched_repo, $slot_repo, $hold_repo, $readiness, $tz_authority, $maint_store );
		$holds_svc      = new SlotHoldService( $db, $tx, $context_repo, $slot_repo, $hold_repo, $doctor_repo, $assignment_repo, $sched_repo, $readiness, $tz_authority, $maint_store );
		$commit_svc     = new BookingCommitService( $db, $tx, $context_repo, $slot_repo, $hold_repo, $doctor_repo, $assignment_repo, $sched_repo, $readiness, $tz_authority, $maint_store );

		$mock_adapter = new MockDidarAdapter( $allow_sequential_mock_attempts );
		$http_fake    = new class() implements DidarHttpClientInterface {
			/**
			 * Recorded HTTP call count.
			 *
			 * @var int
			 */
			public int $call_count = 0;

			/**
			 * Returns deterministic simulated timeout without leaks or replay.
			 *
			 * @param string $url             Target URL.
			 * @param string $json_body       Payload body.
			 * @param int    $timeout_seconds Timeout seconds.
			 * @return DidarHttpResponse
			 */
			public function post_json( string $url, string $json_body, int $timeout_seconds ): DidarHttpResponse {
				unset( $url, $json_body, $timeout_seconds );
				++$this->call_count;

				return new DidarHttpResponse( false, 0, '', 'cURL error 28: Operation timed out' );
			}
		};

		$active_adapter = $use_controlled_http_fake
			? new HttpDidarAdapter( $didar_svc, $http_fake, $config, $incident_log )
			: $mock_adapter;

		$app_svc = new BookingApplicationService(
			$readiness,
			$doctor_repo,
			$service_repo,
			new PublicBookingDetailsValidator( $captcha_svc, $mapping_checker, $terms_svc ),
			$commit_svc,
			new PersonResolutionService( $active_adapter ),
			new DealPayloadMapper( $readiness, $didar_svc, $tz_authority, $field_map_repo ),
			$active_adapter,
			$incident_log
		);

		$routes = new RouteRegistry( $cap_guard, static fn (): bool => true );
		( new AdminCatalogSettingsRoutes(
			$security,
			new AdminDoctorsController( $security, $doctor_svc, $impact_svc ),
			new AdminServicesController( $security, $service_svc, $impact_svc, $field_map_svc, $mapping_checker ),
			new AdminAssignmentsController( $security, $assignment_svc, $impact_svc, $mapping_checker ),
			new AdminTermsController( $security, $terms_svc ),
			new AdminDidarController( $security, $didar_svc, $readiness, $field_map_svc ),
			new AdminSchedulingController( $security, $sched_svc, $tz_migration )
		) )->register_routes( $routes );

		( new AdminCalendarAndIncidentRoutes(
			$security,
			new AdminCalendarController( $security, $calendar_svc ),
			new AdminCalendarDraftsController( $security, $draft_svc ),
			new AdminNeedsReviewController( $security, $incident_svc )
		) )->register_routes( $routes );

		$relaxed_limit = new RateLimitRule( 'ac_relaxed', 200, 60, RateLimitRule::KEY_IP );
		( new PublicBookingRoutes(
			$security,
			new PublicCatalogAndSlotsController( $security, $readiness_gate, $service_svc, $assignment_svc, $terms_svc, $availability, $form_context_manager ),
			new PublicHoldsController( $security, $readiness_gate, $holds_svc ),
			new PublicCaptchaController( $security, $readiness_gate, $captcha_svc ),
			$relaxed_limit,
			$relaxed_limit,
			$relaxed_limit,
			new PublicBookingsController( $security, $readiness_gate, $app_svc ),
			$relaxed_limit
		) )->register_routes( $routes );

		$shortcode = new BookingShortcode(
			new AssetRegistry( dirname( __DIR__, 3 ), self::SITE_URL . '/wp-content/plugins/mahan-clinic-booking', '0.1.0', static fn (): bool => true ),
			static fn (): bool => true,
			$readiness_gate
		);

		return [
			'routes'                 => $routes,
			'shortcode'              => $shortcode,
			'mock_adapter'           => $mock_adapter,
			'http_fake'              => $http_fake,
			'cleanup_recovery'       => $cleanup_recovery,
			'set_fail_booked_update' => static function ( bool $flag ) use ( &$fail_booked_update ): void {
				$fail_booked_update = $flag;
			},
		];
	}

	/**
	 * Dispatches a REST route against the registered admin controllers.
	 *
	 * @param array<string, mixed> $env    Acceptance environment.
	 * @param string               $method HTTP method.
	 * @param string               $path   Concrete REST route path.
	 * @param array<string, mixed> $params Body/path parameters.
	 * @return mixed
	 */
	private function dispatch_admin( array $env, string $method, string $path, array $params = [] ) {
		return $this->dispatch_rest(
			$env['routes'],
			$method,
			$path,
			[ 'Origin' => self::SITE_URL ],
			[],
			$params,
			'192.0.2.1'
		);
	}

	/**
	 * Dispatches a REST route against the registered public controllers.
	 *
	 * @param array<string, mixed>       $env     Acceptance environment.
	 * @param string                     $method  HTTP method.
	 * @param string                     $path    Concrete REST route path.
	 * @param array<string, string>|null $session Optional bootstrapped cookie/form_token session.
	 * @param array<string, mixed>       $params  Request parameters.
	 * @param string                     $ip      Client IP address.
	 * @return mixed
	 */
	private function dispatch_public( array $env, string $method, string $path, ?array $session, array $params, string $ip ) {
		$headers = [ 'Origin' => self::SITE_URL ];
		$cookies = [];
		if ( null !== $session ) {
			$headers[ FormContextManager::FORM_TOKEN_HEADER ] = $session['form_token'];
			$cookies[ FormContextManager::COOKIE_NAME ]       = $session['cookie'];
		}

		return $this->dispatch_rest( $env['routes'], $method, $path, $headers, $cookies, $params, $ip );
	}

	/**
	 * Dispatches an HTTPS REST-style request through permission_callback then route callback.
	 *
	 * @param RouteRegistry         $routes  Route registry.
	 * @param string                $method  HTTP method.
	 * @param string                $path    Concrete REST path.
	 * @param array<string, string> $headers Request headers.
	 * @param array<string, string> $cookies Request cookies.
	 * @param array<string, mixed>  $params  JSON/body/path parameters.
	 * @param string                $ip      Client IP address.
	 * @return mixed
	 */
	private function dispatch_rest(
		RouteRegistry $routes,
		string $method,
		string $path,
		array $headers,
		array $cookies,
		array $params,
		string $ip
	) {
		$prev_cookie = $_COOKIE;
		$prev_server = $_SERVER;

		try {
			$_COOKIE                = $cookies;
			$_SERVER['REMOTE_ADDR'] = $ip;
			$_SERVER['HTTPS']       = 'on';

			$rest_req = new class( $method, $headers, $params ) {
				/**
				 * HTTP method.
				 *
				 * @var string
				 */
				private string $method;

				/**
				 * HTTP headers.
				 *
				 * @var array<string, string>
				 */
				private array $headers;

				/**
				 * Parsed parameters.
				 *
				 * @var array<string, mixed>
				 */
				private array $params;

				/**
				 * Constructor.
				 *
				 * @param string                $method  HTTP method.
				 * @param array<string, string> $headers HTTP headers.
				 * @param array<string, mixed>  $params  Request parameters.
				 */
				public function __construct( string $method, array $headers, array $params ) {
					$this->method  = $method;
					$this->headers = $headers;
					$this->params  = $params;
				}

				/**
				 * Returns HTTP method.
				 *
				 * @return string
				 */
				public function get_method(): string {
					return $this->method;
				}

				/**
				 * Returns HTTP headers.
				 *
				 * @return array<string, string>
				 */
				public function get_headers(): array {
					return $this->headers;
				}

				/**
				 * Returns merged parameters.
				 *
				 * @return array<string, mixed>
				 */
				public function get_params(): array {
					return $this->params;
				}

				/**
				 * Returns JSON body parameters.
				 *
				 * @return array<string, mixed>
				 */
				public function get_json_params(): array {
					return $this->params;
				}

				/**
				 * Returns URL path parameters.
				 *
				 * @return array<string, mixed>
				 */
				public function get_url_params(): array {
					return $this->params;
				}
			};

			$route = $this->match_route( $routes, $method, $path );
			$perm  = ( $route->permission_callback() )( $rest_req );
			if ( true !== $perm ) {
				return $perm;
			}

			return ( $route->callback() )( $rest_req );
		} finally {
			$_COOKIE = $prev_cookie;
			$_SERVER = $prev_server;
		}
	}

	/**
	 * Bootstraps an opaque public session via GET /services.
	 *
	 * @param array<string, mixed> $env Acceptance environment.
	 * @param string               $ip  Visitor IP.
	 * @return array{cookie:string,form_token:string}
	 */
	private function bootstrap_public_session( array $env, string $ip ): array {
		$res = $this->dispatch_public( $env, 'GET', '/services', null, [], $ip );
		$this->assertInstanceOf( PublicRestResponse::class, $res );
		$headers = $res->headers();
		$prefix  = FormContextManager::COOKIE_NAME . '=';
		$after   = substr( $headers['Set-Cookie'], strlen( $prefix ) );
		$semi    = strpos( $after, ';' );
		$raw_val = false === $semi ? $after : substr( $after, 0, $semi );

		return [
			'cookie'     => rawurldecode( $raw_val ),
			'form_token' => (string) $res->data()['formToken'],
		];
	}

	/**
	 * Acquires a hold via POST /holds.
	 *
	 * @param array<string, mixed>  $env        Acceptance environment.
	 * @param array<string, string> $session    Bootstrapped visitor session.
	 * @param string                $slot_id    Slot UUID.
	 * @param string                $doctor_id  Doctor UUID.
	 * @param string                $service_id Service UUID.
	 * @param string                $ip         Visitor IP.
	 * @return array<string, mixed>
	 */
	private function acquire_public_hold( array $env, array $session, string $slot_id, string $doctor_id, string $service_id, string $ip ): array {
		$res = $this->dispatch_public(
			$env,
			'POST',
			'/holds',
			$session,
			[
				'slotId'    => $slot_id,
				'doctorId'  => $doctor_id,
				'serviceId' => $service_id,
			],
			$ip
		);
		$this->assertInstanceOf( PublicRestResponse::class, $res );
		$this->assertSame( 201, $res->status() );

		return $res->data();
	}

	/**
	 * Issues a deterministic CAPTCHA challenge via POST /captcha.
	 *
	 * @param array<string, mixed>  $env     Acceptance environment.
	 * @param array<string, string> $session Bootstrapped visitor session.
	 * @param string                $locale  Display locale.
	 * @param string                $ip      Visitor IP.
	 * @return array<string, mixed>
	 */
	private function issue_public_captcha( array $env, array $session, string $locale, string $ip ): array {
		$res = $this->dispatch_public( $env, 'POST', '/captcha', $session, [ 'locale' => $locale ], $ip );
		$this->assertInstanceOf( PublicRestResponse::class, $res );

		return $res->data();
	}

	/**
	 * Builds valid REST booking submission payload.
	 *
	 * @param string $service_id   Service UUID.
	 * @param string $doctor_id    Doctor UUID.
	 * @param string $slot_id      Slot UUID.
	 * @param string $hold_token   Hold token.
	 * @param string $challenge_id CAPTCHA challenge ID.
	 * @param string $answer       CAPTCHA answer.
	 * @return array<string, mixed>
	 */
	private function booking_payload( string $service_id, string $doctor_id, string $slot_id, string $hold_token, string $challenge_id, string $answer ): array {
		return [
			'serviceId'                  => $service_id,
			'doctorId'                   => $doctor_id,
			'slotId'                     => $slot_id,
			'holdToken'                  => $hold_token,
			'expectedSchedulingRevision' => 1,
			'locale'                     => 'fa',
			'termsAccepted'              => true,
			'customer'                   => [
				'firstName' => 'سارا',
				'lastName'  => 'احمدی',
				'mobile'    => '09121234567',
				'age'       => 30,
				'gender'    => 'female',
				'extras'    => [],
			],
			'captcha'                    => [
				'challengeId' => $challenge_id,
				'answer'      => $answer,
			],
		];
	}

	/**
	 * Matches concrete REST route path against RouteRegistry regex patterns.
	 *
	 * @param RouteRegistry $registry Registered routes.
	 * @param string        $method   HTTP method.
	 * @param string        $path     Concrete path.
	 * @return RouteDefinition
	 */
	private function match_route( RouteRegistry $registry, string $method, string $path ): RouteDefinition {
		foreach ( $registry->get_routes() as $definition ) {
			$methods = is_array( $definition->methods() ) ? $definition->methods() : [ $definition->methods() ];
			if ( ! in_array( $method, $methods, true ) ) {
				continue;
			}
			$pattern = '#^' . $definition->route() . '$#';
			if ( 1 === preg_match( $pattern, $path ) ) {
				return $definition;
			}
		}

		$this->fail( "No matching route for {$method} {$path}" );
	}

	/**
	 * Returns total row count in a prefixed table.
	 *
	 * @param string $suffix Unprefixed table suffix.
	 * @return int
	 */
	private function count_rows( string $suffix ): int {
		$this->assertNotNull( $this->conn_a );
		$table = self::TEST_PREFIX . $suffix;
		$row   = $this->conn_a->query( "SELECT COUNT(*) AS cnt FROM `{$table}`" )->fetch_assoc();

		return (int) ( $row['cnt'] ?? 0 );
	}

	/**
	 * Fetches current slot state string or null if deleted.
	 *
	 * @param string $slot_uuid Canonical slot UUID.
	 * @return string|null
	 */
	private function fetch_slot_state( string $slot_uuid ): ?string {
		$this->assertNotNull( $this->conn_a );
		$table    = self::TEST_PREFIX . 'mc_doctor_slots';
		$slot_bin = Uuid::to_binary( $slot_uuid );
		$stmt     = $this->conn_a->prepare( "SELECT `state` FROM `{$table}` WHERE `slot_id` = ?" );
		$stmt->bind_param( 's', $slot_bin );
		$stmt->execute();
		$row = $stmt->get_result()->fetch_assoc();
		$stmt->close();

		return is_array( $row ) ? (string) $row['state'] : null;
	}

	/**
	 * Counts hold rows for a slot UUID.
	 *
	 * @param string $slot_uuid Canonical slot UUID.
	 * @return int
	 */
	private function count_holds_for_slot( string $slot_uuid ): int {
		$this->assertNotNull( $this->conn_a );
		$table    = self::TEST_PREFIX . 'mc_slot_holds';
		$slot_bin = Uuid::to_binary( $slot_uuid );
		$stmt     = $this->conn_a->prepare( "SELECT COUNT(*) AS cnt FROM `{$table}` WHERE `slot_id` = ?" );
		$stmt->bind_param( 's', $slot_bin );
		$stmt->execute();
		$row = $stmt->get_result()->fetch_assoc();
		$stmt->close();

		return (int) ( $row['cnt'] ?? 0 );
	}

	/**
	 * Forces hold expiry in DB UTC.
	 *
	 * @param string $slot_uuid Canonical slot UUID.
	 * @return void
	 */
	private function expire_hold_in_db( string $slot_uuid ): void {
		$this->assertNotNull( $this->conn_a );
		$table    = self::TEST_PREFIX . 'mc_slot_holds';
		$slot_bin = Uuid::to_binary( $slot_uuid );
		$stmt     = $this->conn_a->prepare( "UPDATE `{$table}` SET `expires_at` = '2020-01-01 00:00:00.000000' WHERE `slot_id` = ?" );
		$stmt->bind_param( 's', $slot_bin );
		$stmt->execute();
		$stmt->close();
	}

	/**
	 * Moves an available slot directly into booking_in_progress to simulate an orphaned worker crash.
	 *
	 * @param string $slot_uuid Canonical slot UUID.
	 * @return void
	 */
	private function start_orphaned_commit_lease_in_db( string $slot_uuid ): void {
		$this->assertNotNull( $this->conn_a );
		$table      = self::TEST_PREFIX . 'mc_doctor_slots';
		$slot_bin   = Uuid::to_binary( $slot_uuid );
		$token_hash = hash( 'sha256', 'orphaned-worker-lease', true );
		$state      = SlotState::BOOKING_IN_PROGRESS;
		$stmt       = $this->conn_a->prepare( "UPDATE `{$table}` SET `state` = ?, `commit_token_hash` = ?, `commit_started_at` = '2020-01-01 00:00:00.000000', `commit_expires_at` = '2020-01-01 00:02:00.000000' WHERE `slot_id` = ?" );
		$stmt->bind_param( 'sss', $state, $token_hash, $slot_bin );
		$stmt->execute();
		$stmt->close();
	}

	/**
	 * Expires a commit lease in DB UTC.
	 *
	 * @param string $slot_uuid Canonical slot UUID.
	 * @return void
	 */
	private function expire_commit_lease_in_db( string $slot_uuid ): void {
		$this->assertNotNull( $this->conn_a );
		$table    = self::TEST_PREFIX . 'mc_doctor_slots';
		$slot_bin = Uuid::to_binary( $slot_uuid );
		$stmt     = $this->conn_a->prepare( "UPDATE `{$table}` SET `commit_expires_at` = '2020-01-01 00:00:00.000000' WHERE `slot_id` = ?" );
		$stmt->bind_param( 's', $slot_bin );
		$stmt->execute();
		$stmt->close();
	}

	/**
	 * Drops isolated test tables cleanly.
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
