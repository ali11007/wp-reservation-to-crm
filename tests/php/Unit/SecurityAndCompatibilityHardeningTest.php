<?php
/**
 * Security, zero-CRM-read, redaction/log-scan, and compatibility hardening tests (IMP-042).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Admin\AdminCalendarAndIncidentRoutes;
use MahanClinic\Booking\Admin\AdminCatalogSettingsRoutes;
use MahanClinic\Booking\Admin\AdminSettingsPage;
use MahanClinic\Booking\Admin\Controller\AdminAssignmentsController;
use MahanClinic\Booking\Admin\Controller\AdminCalendarController;
use MahanClinic\Booking\Admin\Controller\AdminCalendarDraftsController;
use MahanClinic\Booking\Admin\Controller\AdminDidarController;
use MahanClinic\Booking\Admin\Controller\AdminDoctorsController;
use MahanClinic\Booking\Admin\Controller\AdminMaintenanceController;
use MahanClinic\Booking\Admin\Controller\AdminNeedsReviewController;
use MahanClinic\Booking\Admin\Controller\AdminSchedulingController;
use MahanClinic\Booking\Admin\Controller\AdminServicesController;
use MahanClinic\Booking\Admin\Controller\AdminTermsController;
use MahanClinic\Booking\Booking\Availability\PublicAvailabilityService;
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
use MahanClinic\Booking\Booking\Scheduling\GridConfiguration;
use MahanClinic\Booking\Booking\Scheduling\SchedulingMaintenanceStore;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsService;
use MahanClinic\Booking\Booking\Scheduling\SlotGridGenerator;
use MahanClinic\Booking\Booking\Scheduling\TimezoneMigrationService;
use MahanClinic\Booking\Booking\Slots\AdministrativeSlotInvalidator;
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
use MahanClinic\Booking\Didar\Deal\DealPayloadMapper;
use MahanClinic\Booking\Didar\FieldMap\ApprovedFieldDefinition;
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
use MahanClinic\Booking\Didar\Settings\DidarSettingsRecord;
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
use MahanClinic\Booking\Logging\RedactionPolicy;
use MahanClinic\Booking\PublicApi\BookingShortcode;
use MahanClinic\Booking\PublicApi\Controller\PublicBookingsController;
use MahanClinic\Booking\PublicApi\Controller\PublicCaptchaController;
use MahanClinic\Booking\PublicApi\Controller\PublicCatalogAndSlotsController;
use MahanClinic\Booking\PublicApi\Controller\PublicHoldsController;
use MahanClinic\Booking\PublicApi\Http\PublicReadinessGate;
use MahanClinic\Booking\PublicApi\Http\PublicRestResponse;
use MahanClinic\Booking\PublicApi\PublicBookingRoutes;
use MahanClinic\Booking\Support\AssetRegistry;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\Lifecycle\DatabaseCompatibilityProbeInterface;
use MahanClinic\Booking\Support\Lifecycle\InstallationException;
use MahanClinic\Booking\Support\Lifecycle\VersionedInstallChecker;
use MahanClinic\Booking\Support\Maintenance\MaintenanceJobRegistry;
use MahanClinic\Booking\Support\Maintenance\MaintenanceOperationsService;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\SafeErrorEnvelope;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Uuid;
use RuntimeException;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies IMP-042 penetration guards, zero-CRM availability reads, redaction/log scans, and build/platform compatibility.
 */
final class SecurityAndCompatibilityHardeningTest extends TestCase {

	/**
	 * Deterministic test HMAC/encryption secret.
	 *
	 * @var string
	 */
	private const TEST_SECRET = 'imp-042-hardening-test-secret-key-0123456789';

	/**
	 * Canonical site origin used for same-origin verification.
	 *
	 * @var string
	 */
	private const SITE_URL = 'https://clinic.example';

	/**
	 * Sentinel secret API key that must never appear in HTTP, HTML, asset, or log outputs.
	 *
	 * @var string
	 */
	private const SENTINEL_API_KEY = 'DIDAR_TOP_SECRET_API_KEY_987654';

	/**
	 * Sentinel Didar owner UUID that must never appear in public outputs or redacted logs.
	 *
	 * @var string
	 */
	private const SENTINEL_OWNER_ID = '99990001-1111-4111-8111-111111111111';

	/**
	 * Sentinel Didar pipeline UUID that must never appear in public outputs or redacted logs.
	 *
	 * @var string
	 */
	private const SENTINEL_PIPELINE_ID = '99990002-2222-4222-8222-222222222222';

	/**
	 * Sentinel Didar stage UUID that must never appear in public outputs or redacted logs.
	 *
	 * @var string
	 */
	private const SENTINEL_STAGE_ID = '99990003-3333-4333-8333-333333333333';

	/**
	 * Penetrates all 52 registered public and admin REST routes to prove zero guard bypasses.
	 */
	public function test_all_registered_public_and_admin_routes_resist_auth_https_origin_context_and_rate_limit_bypass(): void {
		$harness   = $this->create_full_route_harness();
		$registry  = $harness['routes'];
		$all       = $registry->get_routes();
		$doctor_id = Uuid::generate_v4();
		$svc_id    = Uuid::generate_v4();

		$admin_routes  = [];
		$public_routes = [];
		foreach ( $all as $definition ) {
			if ( $definition->is_admin() ) {
				$admin_routes[] = $definition;
			} else {
				$public_routes[] = $definition;
			}
		}

		$this->assertCount( 60, $all, 'Expected 8 public routes + 52 admin routes across all registrars.' );
		$this->assertCount( 8, $public_routes );
		$this->assertCount( 52, $admin_routes );

		// 1. Every admin route enforces capability, HTTPS (ignoring forwarded headers), strict origin, and active state.
		foreach ( $admin_routes as $route ) {
			$methods = is_array( $route->methods() ) ? $route->methods() : [ $route->methods() ];
			$method  = $methods[0];
			$path    = $route->route();

			$this->assertSame( 0, strpos( $path, '/admin/' ), "Admin route must stay under /admin/: {$path}" );

			// Unauthenticated caller fails closed at permission_callback AND handler.
			$harness['set_actor']( false, false, true );
			$req_anon = SecurityRequest::create( $method, true, [ 'Origin' => self::SITE_URL ] );
			$this->assert_denied_with_status( $this->eval_permission( $route, $req_anon ), 401, $path );
			$this->assert_denied_with_status( $this->eval_handler( $route, $req_anon ), 401, $path );

			// Logged-in subscriber/editor without manage_options fails closed.
			$harness['set_actor']( true, false, true );
			$this->assert_denied_with_status( $this->eval_permission( $route, $req_anon ), 403, $path );
			$this->assert_denied_with_status( $this->eval_handler( $route, $req_anon ), 403, $path );

			// Admin capability + spoofed X-Forwarded-Proto over plain HTTP must still be denied.
			$harness['set_actor']( true, true, true );
			$req_http_spoof = SecurityRequest::create(
				$method,
				false,
				[
					'Origin'            => self::SITE_URL,
					'X-Forwarded-Proto' => 'https',
					'X-Forwarded-Ssl'   => 'on',
				]
			);
			$this->assert_denied_with_status( $this->eval_permission( $route, $req_http_spoof ), 403, $path );
			$this->assert_denied_with_status( $this->eval_handler( $route, $req_http_spoof ), 403, $path );

			// Cross-origin and Sec-Fetch-Site: cross-site attacks must be denied.
			$req_evil_origin = SecurityRequest::create(
				$method,
				true,
				[
					'Origin'         => 'https://evil.example',
					'Sec-Fetch-Site' => 'cross-site',
				]
			);
			$this->assert_denied_with_status( $this->eval_permission( $route, $req_evil_origin ), 403, $path );
			$this->assert_denied_with_status( $this->eval_handler( $route, $req_evil_origin ), 403, $path );

			// Mutating admin routes reject missing Origin and missing Referer.
			if ( 'GET' !== $method ) {
				$req_no_origin = SecurityRequest::create( $method, true );
				$this->assert_denied_with_status( $this->eval_permission( $route, $req_no_origin ), 403, $path );
				$this->assert_denied_with_status( $this->eval_handler( $route, $req_no_origin ), 403, $path );
			}

			// Inactive plugin denies route safely with 503.
			$harness['set_actor']( true, true, false );
			$req_valid_admin = SecurityRequest::create( $method, true, [ 'Origin' => self::SITE_URL ] );
			$this->assert_denied_with_status( $this->eval_permission( $route, $req_valid_admin ), 503, $path );
			$this->assert_denied_with_status( $this->eval_handler( $route, $req_valid_admin ), 503, $path );
		}

		// Restore active plugin state as anonymous visitor for public route penetration checks.
		$harness['set_actor']( false, false, true );

		$ctx_manager = $harness['form_context_manager'];
		$this->assertInstanceOf( FormContextManager::class, $ctx_manager );
		$ctx_a       = $ctx_manager->issue_context();
		$ctx_b       = $ctx_manager->issue_context();
		$cookie_name = $ctx_manager->cookie_name();

		// 2. Every public route enforces HTTPS, same-origin, active plugin, and context/rate-limit rules.
		foreach ( $public_routes as $route ) {
			$methods = is_array( $route->methods() ) ? $route->methods() : [ $route->methods() ];
			$method  = $methods[0];
			$path    = $route->route();

			$this->assertFalse( 0 === strpos( $path, '/admin/' ), "Public route must never reside under /admin/: {$path}" );

			// Insecure HTTP + forwarded TLS headers rejected.
			$req_http = SecurityRequest::create(
				$method,
				false,
				[
					'Origin'            => self::SITE_URL,
					'X-Forwarded-Proto' => 'https',
				]
			);
			$this->assert_denied_with_status( $this->eval_permission( $route, $req_http ), 403, $path );
			$this->assert_denied_with_status( $this->eval_handler( $route, $req_http ), 403, $path );

			// Spoofed userinfo origin, null origin, and cross-site header rejected.
			foreach (
				[
					[ 'Origin' => 'https://user:pass@clinic.example' ],
					[ 'Origin' => 'null' ],
					[
						'Origin'         => self::SITE_URL,
						'Sec-Fetch-Site' => 'cross-site',
					],
				] as $bad_headers
			) {
				$req_bad_origin = SecurityRequest::create( $method, true, $bad_headers );
				$this->assert_denied_with_status( $this->eval_permission( $route, $req_bad_origin ), 403, $path );
				$this->assert_denied_with_status( $this->eval_handler( $route, $req_bad_origin ), 403, $path );
			}

			// Mutating public routes enforce strict Origin + SameSite context cookie + bound formToken + rate limits.
			if ( 'GET' !== $method ) {
				$req_no_origin = SecurityRequest::create(
					$method,
					true,
					[],
					[ $cookie_name => $ctx_a['raw_cookie_value'] ],
					[
						'form_token' => $ctx_a['form_token'],
						'doctorId'   => $doctor_id,
						'serviceId'  => $svc_id,
					]
				);
				$this->assert_denied_with_status( $this->eval_permission( $route, $req_no_origin ), 403, $path );

				$req_no_cookie = SecurityRequest::create(
					$method,
					true,
					[ 'Origin' => self::SITE_URL ],
					[],
					[ 'form_token' => $ctx_a['form_token'] ]
				);
				$this->assert_denied_with_status( $this->eval_permission( $route, $req_no_cookie ), 403, $path );

				$req_forged_cookie = SecurityRequest::create(
					$method,
					true,
					[ 'Origin' => self::SITE_URL ],
					[ $cookie_name => 'forged.cookie.value' ],
					[ 'form_token' => $ctx_a['form_token'] ]
				);
				$this->assert_denied_with_status( $this->eval_permission( $route, $req_forged_cookie ), 403, $path );

				// Stolen form_token from context B paired with context A cookie must fail closed.
				$req_cross_ctx = SecurityRequest::create(
					$method,
					true,
					[ 'Origin' => self::SITE_URL ],
					[ $cookie_name => $ctx_a['raw_cookie_value'] ],
					[ 'form_token' => $ctx_b['form_token'] ]
				);
				$this->assert_denied_with_status( $this->eval_permission( $route, $req_cross_ctx ), 403, $path );

				// Spoofing X-Forwarded-For does not evade IP rate limit bound to REMOTE_ADDR.
				$rate_ctx  = $ctx_manager->issue_context();
				$throttled = false;
				for ( $attempt = 1; $attempt <= 6; $attempt++ ) {
					$req_burst = SecurityRequest::create(
						$method,
						true,
						[
							'Origin'          => self::SITE_URL,
							'X-Forwarded-For' => '203.0.113.' . ( 10 + $attempt ),
						],
						[ $cookie_name => $rate_ctx['raw_cookie_value'] ],
						[ 'form_token' => $rate_ctx['form_token'] ],
						'198.51.100.77'
					);
					$res       = $this->eval_handler( $route, $req_burst );
					if ( $res instanceof SafeErrorEnvelope && 429 === $res->status() ) {
						$this->assertSame( 'rate_limited', $res->code() );
						$throttled = true;
						break;
					}
				}
				$this->assertTrue( $throttled, "Expected IP+context rate limit denial (429) on {$method} {$path}" );
			}
		}
	}

	/**
	 * Proves selected-doctor 30-date public reads issue zero CRM HTTP calls and hide drafts/hold owners/state reasons.
	 */
	public function test_selected_doctor_30_date_public_reads_make_zero_crm_calls_and_hide_drafts_and_reasons(): void {
		$harness  = $this->create_full_route_harness( true );
		$http_spy = $harness['didar_http_spy'];
		$svc_id   = $harness['seeded_service_id'];
		$doc_id   = $harness['seeded_doctor_id'];

		$registry = $harness['routes'];
		$this->assertInstanceOf( RouteRegistry::class, $registry );

		$get_services = $this->find_route( $registry, '/services', 'GET' );
		$get_doctors  = $this->find_route( $registry, '/services/', 'GET' );
		$get_slots    = $this->find_route( $registry, '/doctors/', 'GET' );

		$res_services = $this->eval_handler(
			$get_services,
			SecurityRequest::create( 'GET', true, [ 'Origin' => self::SITE_URL ], [], [ 'locale' => 'fa' ], '198.51.100.10' )
		);
		$this->assertInstanceOf( PublicRestResponse::class, $res_services );
		$this->assertSame( 200, $res_services->status() );

		$res_doctors = $this->eval_handler(
			$get_doctors,
			SecurityRequest::create(
				'GET',
				true,
				[ 'Origin' => self::SITE_URL ],
				[],
				[ 'service_id' => $svc_id ],
				'198.51.100.11'
			)
		);
		$this->assertInstanceOf( PublicRestResponse::class, $res_doctors );
		$this->assertSame( 200, $res_doctors->status() );

		$res_slots = $this->eval_handler(
			$get_slots,
			SecurityRequest::create(
				'GET',
				true,
				[ 'Origin' => self::SITE_URL ],
				[],
				[
					'doctor_id'  => $doc_id,
					'service_id' => $svc_id,
				],
				'198.51.100.12'
			)
		);
		$this->assertInstanceOf( PublicRestResponse::class, $res_slots );
		$this->assertSame( 200, $res_slots->status() );

		// Crucial IMP-042 / PERF-001 guarantee: zero Didar CRM calls on public catalog or 30-date slot reads.
		$this->assertSame( 0, $http_spy->call_count, 'Public catalog and 30-date availability reads must never call Didar CRM.' );

		$grid_body = $res_slots->data();
		$this->assertCount( 30, $grid_body['horizonDates'] );
		$this->assertNotEmpty( $grid_body['slots'] );

		$selectable_count = 0;
		$disabled_count   = 0;
		foreach ( $grid_body['slots'] as $item ) {
			$this->assertContains( $item['status'], [ 'selectable', 'disabled' ] );
			$this->assertArrayNotHasKey( 'reason', $item );
			$this->assertArrayNotHasKey( 'state', $item );
			$this->assertArrayNotHasKey( 'contextHash', $item );

			if ( 'selectable' === $item['status'] ) {
				++$selectable_count;
				$this->assertArrayHasKey( 'slotId', $item );
			} else {
				++$disabled_count;
				$this->assertNull( $item['slotId'] );
			}
		}

		$this->assertSame( 1, $selectable_count, 'Only the unheld future available slot should be selectable.' );
		$this->assertGreaterThan( 1, $disabled_count, 'Held, booked, needs_review_locked, disabled, and draft-only positions must all appear uniformly disabled.' );

		// Scan full public JSON payloads for any internal status names or sentinel secrets.
		$serialized = $this->encode_json(
			[
				'services' => $res_services->data(),
				'doctors'  => $res_doctors->data(),
				'slots'    => $grid_body,
			]
		);
		$this->assert_contains_no_sentinels(
			$serialized,
			[
				self::SENTINEL_API_KEY,
				self::SENTINEL_OWNER_ID,
				self::SENTINEL_PIPELINE_ID,
				self::SENTINEL_STAGE_ID,
				'Field_9999_SecretCompany',
				'needs_review_locked',
				'committing_locked',
				'draft_payload',
				'apikey',
			]
		);
	}

	/**
	 * Scans HTTP outputs, shortcode/admin HTML shells, SafeErrorEnvelope, and incident logs for zero key/query/raw CRM/PII leaks.
	 */
	public function test_no_secrets_queries_raw_crm_payloads_or_pii_leak_across_endpoints_html_or_incident_logs(): void {
		$harness  = $this->create_full_route_harness( true );
		$registry = $harness['routes'];

		$logger = $harness['incident_logger'];
		$this->assertInstanceOf( IncidentLogger::class, $logger );

		$incident_store = $harness['incident_store'];
		$this->assertInstanceOf( InMemoryIncidentStore::class, $incident_store );

		// Log an incident stuffed with forbidden keys, secret query URLs, raw CRM payloads, and customer PII.
		$logger->log(
			DataRetentionPolicy::INCIDENT_DEAL_FAILURE,
			'didar_http_500',
			'Request failed for https://api.didar.ir/api/deal/save_v2?apikey=' . self::SENTINEL_API_KEY . ' customer +989129998877',
			[
				'endpoint_url'     => 'https://api.didar.ir/api/deal/save_v2?apikey=' . self::SENTINEL_API_KEY,
				'api_key'          => self::SENTINEL_API_KEY,
				'ciphertext'       => 'v1:encrypted-secret',
				'key_version'      => 1,
				'raw_response'     => '{"PersonId":777888,"DealId":888777666}',
				'headers'          => [ 'Authorization' => 'Bearer ' . self::SENTINEL_API_KEY ],
				'owner_id'         => self::SENTINEL_OWNER_ID,
				'pipeline_id'      => self::SENTINEL_PIPELINE_ID,
				'stage_id'         => self::SENTINEL_STAGE_ID,
				'field_key'        => 'Field_9999_SecretCompany',
				'first_name'       => 'Zahra',
				'last_name'        => 'Mohammadi',
				'mobile'           => '+989129998877',
				'booking_attempts' => 2,
			],
			'error',
			'+989129998877',
			'Asia/Tehran'
		);

		$logged_entries = [];
		foreach ( $incident_store->select_recent( 20, new DateTimeImmutable( '2026-06-01 08:00:00.000000', new DateTimeZone( 'UTC' ) ) ) as $entry ) {
			$logged_entries[] = $entry->to_array();
		}
		$logged_json = $this->encode_json( $logged_entries );

		// SafeErrorEnvelope::from_throwable() strips secret URLs/messages cleanly.
		$throwable_envelope = SafeErrorEnvelope::from_throwable(
			new RuntimeException(
				'POST https://api.didar.ir/api/contact/save?apikey=' . self::SENTINEL_API_KEY . ' failed for +989129998877'
			)
		);
		$throwable_json     = $this->encode_json( $throwable_envelope->to_array() );

		// Admin Didar settings & field-map endpoints redact secret API key and ciphertext.
		$harness['set_actor']( true, true, true );
		$didar_get  = $this->find_route( $registry, '/admin/didar/settings', 'GET' );
		$didar_res  = $this->eval_handler(
			$didar_get,
			SecurityRequest::create( 'GET', true, [ 'Origin' => self::SITE_URL ] )
		);
		$didar_json = $this->encode_json( $didar_res->data() );

		// Admin settings HTML shell and public shortcode HTML shell contain zero Didar secrets or field keys.
		$admin_page = new AdminSettingsPage(
			$harness['capability_guard'],
			new AssetRegistry(
				dirname( __DIR__, 3 ),
				self::SITE_URL . '/wp-content/plugins/mahan-clinic-booking',
				'0.1.0',
				static fn (): bool => true
			)
		);
		ob_start();
		$admin_page->render_page();
		$admin_html = (string) ob_get_clean();

		$shortcode   = new BookingShortcode(
			new AssetRegistry(
				dirname( __DIR__, 3 ),
				self::SITE_URL . '/wp-content/plugins/mahan-clinic-booking',
				'0.1.0',
				static fn (): bool => true
			),
			static fn (): bool => true,
			$harness['readiness_gate']
		);
		$public_html = $shortcode->render( [ 'locale' => 'en' ] );

		$this->assertStringContainsString( RedactionPolicy::REDACTED_QUERY, $logged_json );
		$this->assertStringContainsString( RedactionPolicy::REDACTED_MOBILE, $logged_json );
		$this->assertStringContainsString( 'mc-public-booking-root', $public_html );
		$this->assertStringContainsString( 'mc-booking-settings-admin', $admin_html );

		$sentinels = [
			self::SENTINEL_API_KEY,
			'v1:encrypted-secret',
			'PersonId',
			'DealId',
			'777888',
			'888777666',
			'Zahra',
			'Mohammadi',
			'+989129998877',
			'09129998877',
			'apikey=' . self::SENTINEL_API_KEY,
		];

		$this->assert_contains_no_sentinels( $logged_json, $sentinels );
		$this->assert_contains_no_sentinels( $throwable_json, $sentinels );
		$this->assert_contains_no_sentinels( $didar_json, $sentinels );
		$this->assert_contains_no_sentinels( $admin_html, $sentinels );
		$this->assert_contains_no_sentinels( $public_html, $sentinels );

		$this->assert_contains_no_sentinels(
			$logged_json . "\n" . $throwable_json . "\n" . $admin_html . "\n" . $public_html,
			[
				self::SENTINEL_OWNER_ID,
				self::SENTINEL_PIPELINE_ID,
				self::SENTINEL_STAGE_ID,
				'Field_9999_SecretCompany',
			]
		);
	}

	/**
	 * Records and enforces PHP/WP/database compatibility baselines and verifies complete built admin/public frontend assets.
	 */
	public function test_php_wp_db_compatibility_baseline_and_built_frontend_assets(): void {
		$root_dir = dirname( __DIR__, 3 );

		// 1. Composer PHP baseline matches VersionedInstallChecker >= 7.4.0.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local composer.json manifest.
		$composer_raw = file_get_contents( $root_dir . '/composer.json' );
		$this->assertIsString( $composer_raw );
		$composer_json = json_decode( $composer_raw, true );
		$this->assertIsArray( $composer_json );
		$this->assertSame( '>=7.4', $composer_json['require']['php'] ?? null );

		// 2. Engine + PHP compatibility matrix.
		$supported_cases = [
			[ '7.4.33', '5.7.44-log', true ],
			[ '8.0.30', '8.0.46-0ubuntu0.24.04.6', true ],
			[ '8.2.20', '10.3.39-MariaDB', true ],
			[ '8.3.12', '10.11.8-MariaDB', true ],
			[ '8.3.12', '11.4.2-MariaDB', true ],
		];

		foreach ( $supported_cases as $case ) {
			[ $php_ver, $db_ver, $innodb ] = $case;
			$checker                       = new VersionedInstallChecker(
				$this->make_db_probe( $db_ver, $innodb ),
				[],
				$php_ver,
				static fn () => false
			);
			$checker->check();
			$this->assertSame( 'versioned_install_checker', $checker->name() );
		}

		$rejected_cases = [
			[ '7.3.33', '8.0.46', true ],
			[ '7.4.33', '5.6.51', true ],
			[ '8.1.0', '10.2.44-MariaDB', true ],
			[ '8.1.0', '8.0.46', false ],
		];

		foreach ( $rejected_cases as $case ) {
			[ $php_ver, $db_ver, $innodb ] = $case;
			$checker                       = new VersionedInstallChecker(
				$this->make_db_probe( $db_ver, $innodb ),
				[],
				$php_ver,
				static fn () => false
			);
			$threw                         = false;
			try {
				$checker->check();
			} catch ( InstallationException $exception ) {
				unset( $exception );
				$threw = true;
			}
			$this->assertTrue( $threw, "Expected InstallationException for {$php_ver} / {$db_ver}" );
		}

		// 3. Built assets exist for BOTH admin and public entrypoints after single-command wp-scripts build.
		$expected_artifacts = [
			'admin.js',
			'admin.css',
			'admin-rtl.css',
			'admin.asset.php',
			'public.js',
			'public.css',
			'public-rtl.css',
			'public.asset.php',
		];

		foreach ( $expected_artifacts as $artifact ) {
			$full_path = $root_dir . '/assets/build/' . $artifact;
			$this->assertFileExists( $full_path, "Built asset missing: {$artifact}" );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading built local bundle artifact.
			$contents = file_get_contents( $full_path );
			$this->assertIsString( $contents );
			$this->assertNotSame( '', trim( $contents ), "Built asset is empty: {$artifact}" );
			$this->assert_contains_no_sentinels(
				$contents,
				[
					self::SENTINEL_API_KEY,
					'apikey=',
				]
			);
		}
	}

	/**
	 * Asserts permission callback denial matches expected HTTP status.
	 *
	 * @param mixed  $result          Permission callback return value.
	 * @param int    $expected_status Expected HTTP status code.
	 * @param string $route_label     Route path for diagnostics.
	 * @return void
	 */
	private function assert_denied_with_status( $result, int $expected_status, string $route_label ): void {
		$this->assertInstanceOf( SafeErrorEnvelope::class, $result, "Expected SafeErrorEnvelope denial on {$route_label}" );
		$this->assertSame( $expected_status, $result->status(), "Unexpected status on {$route_label}" );
	}

	/**
	 * Asserts none of the disallowed strings appear in the scanned output corpus.
	 *
	 * @param string   $corpus    Serialized output buffer.
	 * @param string[] $sentinels Forbidden secret/PII/CRM strings.
	 * @return void
	 */
	private function assert_contains_no_sentinels( string $corpus, array $sentinels ): void {
		foreach ( $sentinels as $sentinel ) {
			$this->assertFalse(
				false !== strpos( $corpus, $sentinel ),
				"Forbidden sentinel leaked in output/logs: {$sentinel}"
			);
		}
	}

	/**
	 * Invokes a route permission_callback cleanly.
	 *
	 * @param RouteDefinition $route   Route definition.
	 * @param SecurityRequest $request Incoming request snapshot.
	 * @return mixed
	 */
	private function eval_permission( RouteDefinition $route, SecurityRequest $request ) {
		try {
			return ( $route->permission_callback() )( $request );
		} catch ( RuntimeException $exception ) {
			$status = in_array( (int) $exception->getCode(), [ 401, 403, 503 ], true )
				? (int) $exception->getCode()
				: 403;

			return SafeErrorEnvelope::make( 'rest_forbidden', $exception->getMessage(), $status );
		}
	}

	/**
	 * Invokes a route handler callback cleanly.
	 *
	 * @param RouteDefinition $route   Route definition.
	 * @param SecurityRequest $request Incoming request snapshot.
	 * @return mixed
	 */
	private function eval_handler( RouteDefinition $route, SecurityRequest $request ) {
		return ( $route->callback() )( $request );
	}

	/**
	 * Finds a registered route matching path prefix and HTTP method.
	 *
	 * @param RouteRegistry $registry Registered route registry.
	 * @param string        $prefix   Route path prefix.
	 * @param string        $method   Uppercase HTTP method.
	 * @return RouteDefinition
	 */
	private function find_route( RouteRegistry $registry, string $prefix, string $method ): RouteDefinition {
		foreach ( $registry->get_routes() as $definition ) {
			$methods = is_array( $definition->methods() ) ? $definition->methods() : [ $definition->methods() ];
			if ( 0 === strpos( $definition->route(), $prefix ) && in_array( $method, $methods, true ) ) {
				if ( '/services' === $prefix && '/services' !== $definition->route() ) {
					continue;
				}
				return $definition;
			}
		}

		$this->fail( "Missing registered route {$method} {$prefix}" );
	}

	/**
	 * Encodes JSON cleanly under PHPCS.
	 *
	 * @param mixed $value Arbitrary array/scalar value.
	 * @return string
	 */
	private function encode_json( $value ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure-PHP test scanner outside WP runtime.
		$json = json_encode( $value );
		$this->assertIsString( $json );

		return $json;
	}

	/**
	 * Builds a mock DatabaseCompatibilityProbeInterface for VersionedInstallChecker tests.
	 *
	 * @param string $version_info Server version string.
	 * @param bool   $innodb       Whether InnoDB engine is supported.
	 * @return DatabaseCompatibilityProbeInterface
	 */
	private function make_db_probe( string $version_info, bool $innodb ): DatabaseCompatibilityProbeInterface {
		return new class( $version_info, $innodb ) implements DatabaseCompatibilityProbeInterface {
			/**
			 * Server version string.
			 *
			 * @var string
			 */
			private string $version_info;

			/**
			 * InnoDB flag.
			 *
			 * @var bool
			 */
			private bool $innodb;

			/**
			 * Constructor.
			 *
			 * @param string $version_info Server version string.
			 * @param bool   $innodb       InnoDB availability flag.
			 */
			public function __construct( string $version_info, bool $innodb ) {
				$this->version_info = $version_info;
				$this->innodb       = $innodb;
			}

			/**
			 * Returns server version string.
			 *
			 * @return string
			 */
			public function server_version(): string {
				return $this->version_info;
			}

			/**
			 * Returns InnoDB support status.
			 *
			 * @return bool
			 */
			public function is_innodb_supported(): bool {
				return $this->innodb;
			}
		};
	}

	/**
	 * Constructs all 3 REST registrars with shared middleware, spy HTTP transport, and seeded availability fixture.
	 *
	 * @param bool $seed_ready Whether to seed valid active settings, Didar settings, service, doctor, and 30-date slots.
	 * @return array<string, mixed>
	 */
	private function create_full_route_harness( bool $seed_ready = false ): array {
		$is_logged_in = true;
		$can_manage   = true;
		$is_active    = true;
		$actor_id     = 42;
		$unix_now     = 1765000000;
		$utc_now_str  = '2026-06-01 03:00:00.000000';

		$cap_guard = new CapabilityGuard(
			static function () use ( &$can_manage ): bool {
				return $can_manage;
			},
			static function () use ( &$is_logged_in ): bool {
				return $is_logged_in;
			}
		);

		$set_actor = static function ( bool $logged_in, bool $manage, bool $active ) use ( &$is_logged_in, &$can_manage, &$is_active ): void {
			$is_logged_in = $logged_in;
			$can_manage   = $manage;
			$is_active    = $active;
		};

		$unix_clock = static function () use ( &$unix_now ): int {
			return $unix_now;
		};

		$utc_clock = static function () use ( &$utc_now_str ): DateTimeImmutable {
			return new DateTimeImmutable( $utc_now_str, new DateTimeZone( 'UTC' ) );
		};

		$svc_uuid = '11111111-1111-4111-8111-111111111111';
		$doc_uuid = '22222222-2222-4222-8222-222222222222';
		$svc_bin  = Uuid::to_binary( $svc_uuid );
		$doc_bin  = Uuid::to_binary( $doc_uuid );

		$cipher          = new DidarSecretCipher( self::TEST_SECRET );
		$encrypted_key   = $seed_ready ? $cipher->encrypt( self::SENTINEL_API_KEY ) : '';
		$seeded_slots    = [];
		$seeded_holds    = [];
		$grid_config     = new GridConfiguration( 30, '09:00', '10:00' );
		$site_tz         = 'Asia/Tehran';
		$horizon_samples = SlotGridGenerator::generate_horizon_grid(
			$grid_config,
			$utc_clock(),
			new DateTimeZone( $site_tz )
		);

		if ( $seed_ready ) {
			$candidates = $horizon_samples->candidates();
			foreach ( $candidates as $idx => $candidate ) {
				$slot_bin = Uuid::generate_v4_binary();
				$state    = SlotState::AVAILABLE;
				$enabled  = 1;

				if ( 1 === $idx ) {
					$state   = SlotState::BOOKED;
					$enabled = 0;
				} elseif ( 2 === $idx ) {
					$state   = SlotState::NEEDS_REVIEW_LOCKED;
					$enabled = 0;
				} elseif ( 3 === $idx ) {
					$enabled = 0;
				} elseif ( 4 === $idx ) {
					$seeded_holds[ $slot_bin ] = true;
				} elseif ( $idx > 4 ) {
					$enabled = 0;
				}

				$seeded_slots[] = [
					'slot_id'           => $slot_bin,
					'doctor_id'         => $doc_bin,
					'local_date'        => $candidate->local_date(),
					'local_start_time'  => $candidate->local_start_time(),
					'starts_at_utc'     => $candidate->db_starts_at_utc(),
					'ends_at_utc'       => $candidate->db_ends_at_utc(),
					'enabled'           => $enabled,
					'state'             => $state,
					'commit_token_hash' => null,
					'commit_started_at' => null,
					'commit_expires_at' => null,
					'created_at'        => $utc_now_str,
					'updated_at'        => $utc_now_str,
				];
			}
		}

		$didar_http_spy = new class() implements DidarHttpClientInterface {
			/**
			 * Recorded HTTP POST call count.
			 *
			 * @var int
			 */
			public int $call_count = 0;

			/**
			 * Records any Didar HTTP call attempt.
			 *
			 * @param string $url             Target URL.
			 * @param string $json_body       Payload body.
			 * @param int    $timeout_seconds Timeout.
			 * @return DidarHttpResponse
			 */
			public function post_json( string $url, string $json_body, int $timeout_seconds ): DidarHttpResponse {
				unset( $url, $json_body, $timeout_seconds );
				++$this->call_count;

				return new DidarHttpResponse( true, 500, '{}', '' );
			}
		};

		$db = new class( $seed_ready, $svc_bin, $doc_bin, $encrypted_key, $seeded_slots, $seeded_holds, $utc_now_str ) implements QueryableDatabaseConnectionInterface {
			/**
			 * Flag indicating whether fixture data should be returned.
			 *
			 * @var bool
			 */
			private bool $seeded;

			/**
			 * Seeded binary service UUID.
			 *
			 * @var string
			 */
			private string $svc_bin;

			/**
			 * Seeded binary doctor UUID.
			 *
			 * @var string
			 */
			private string $doc_bin;

			/**
			 * Encrypted sentinel API key.
			 *
			 * @var string
			 */
			private string $encrypted_key;

			/**
			 * Seeded doctor slot rows.
			 *
			 * @var array<int, array<string, mixed>>
			 */
			private array $slots;

			/**
			 * Active held slot_id map.
			 *
			 * @var array<string, bool>
			 */
			private array $holds;

			/**
			 * Fixed UTC timestamp string.
			 *
			 * @var string
			 */
			private string $utc_now;

			/**
			 * Constructor.
			 *
			 * @param bool                             $seeded        Seed flag.
			 * @param string                           $svc_bin       Service binary ID.
			 * @param string                           $doc_bin       Doctor binary ID.
			 * @param string                           $encrypted_key Encrypted Didar API key.
			 * @param array<int, array<string, mixed>> $slots         Seeded slot rows.
			 * @param array<string, bool>              $holds         Held slot IDs.
			 * @param string                           $utc_now       UTC timestamp string.
			 */
			public function __construct(
				bool $seeded,
				string $svc_bin,
				string $doc_bin,
				string $encrypted_key,
				array $slots,
				array $holds,
				string $utc_now
			) {
				$this->seeded        = $seeded;
				$this->svc_bin       = $svc_bin;
				$this->doc_bin       = $doc_bin;
				$this->encrypted_key = $encrypted_key;
				$this->slots         = $slots;
				$this->holds         = $holds;
				$this->utc_now       = $utc_now;
			}

			/**
			 * Executes raw SQL statement.
			 *
			 * @param string $sql SQL string.
			 * @return bool
			 */
			public function query( string $sql ): bool {
				unset( $sql );
				return true;
			}

			/**
			 * Toggles database error output suppression.
			 *
			 * @param bool $suppress Suppression flag.
			 * @return bool
			 */
			public function suppress_errors( bool $suppress ): bool {
				unset( $suppress );
				return false;
			}

			/**
			 * Returns scalar query result.
			 *
			 * @param string $sql SQL string.
			 * @return string|null
			 */
			public function get_var( string $sql ): ?string {
				if ( false !== strpos( $sql, 'UTC_TIMESTAMP' ) ) {
					return $this->utc_now;
				}
				if ( false !== strpos( $sql, '@@session.time_zone' ) ) {
					return '+00:00';
				}
				return null;
			}

			/**
			 * Returns result rows list.
			 *
			 * @param string            $sql    SQL string.
			 * @param array<int, mixed> $params Bound parameters.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_rows( string $sql, array $params = [] ): array {
				unset( $params );
				if ( ! $this->seeded ) {
					return [];
				}
				if ( false !== strpos( $sql, 'mc_didar_settings' ) ) {
					return [
						[
							'settings_id'        => 1,
							'is_enabled'         => 1,
							'base_url'           => DidarSettingsRecord::DEFAULT_BASE_URL,
							'api_key_ciphertext' => $this->encrypted_key,
							'key_version'        => DidarSecretCipher::CURRENT_KEY_VERSION,
							'owner_id'           => SecurityAndCompatibilityHardeningTest::SENTINEL_OWNER_ID_VALUE(),
							'pipeline_id'        => SecurityAndCompatibilityHardeningTest::SENTINEL_PIPELINE_ID_VALUE(),
							'stage_id'           => SecurityAndCompatibilityHardeningTest::SENTINEL_STAGE_ID_VALUE(),
							'created_at'         => $this->utc_now,
							'updated_at'         => $this->utc_now,
						],
					];
				}
				if ( false !== strpos( $sql, 'mc_didar_field_map' ) ) {
					$registry = new ApprovedFixedFieldRegistry(
						[
							'company_name' => new ApprovedFieldDefinition(
								'company_name',
								'Field_9999_SecretCompany',
								'Company',
								ApprovedFieldDefinition::TYPE_TEXTBOX,
								false,
								false
							),
						]
					);
					$rows     = [];
					foreach ( $registry->all_definitions() as $definition ) {
						$rows[] = [
							'local_key'     => $definition->local_key(),
							'didar_key'     => $definition->didar_key(),
							'expected_type' => $definition->expected_type(),
							'is_required'   => $definition->is_required() ? 1 : 0,
							'verified_at'   => $this->utc_now,
							'created_at'    => $this->utc_now,
							'updated_at'    => $this->utc_now,
						];
					}
					return $rows;
				}
				if ( false !== strpos( $sql, 'mc_scheduling_settings' ) ) {
					return [
						[
							'settings_id'      => 1,
							'duration_minutes' => 30,
							'day_start'        => '09:00:00',
							'day_end'          => '10:00:00',
							'site_timezone'    => 'Asia/Tehran',
							'revision'         => 1,
							'created_at'       => $this->utc_now,
							'updated_at'       => $this->utc_now,
						],
					];
				}
				if ( false !== strpos( $sql, 'mc_booking_terms' ) ) {
					return [
						[
							'settings_id' => 1,
							'terms_fa'    => 'لطفا ۱۵ دقیقه زودتر حضور داشته باشید.',
							'terms_ar'    => 'يرجى الحضور قبل الموعد.',
							'terms_en'    => 'Please arrive 15 minutes early.',
							'created_at'  => $this->utc_now,
							'updated_at'  => $this->utc_now,
						],
					];
				}
				if ( false !== strpos( $sql, 'mc_calendar_revisions' ) ) {
					return [
						[
							'doctor_id'           => $this->doc_bin,
							'revision'            => 1,
							'scheduling_revision' => 1,
						],
					];
				}
				if ( false !== strpos( $sql, 'mc_doctors' ) && false === strpos( $sql, 'mc_service_doctors' ) ) {
					return [
						[
							'doctor_id'  => $this->doc_bin,
							'name_fa'    => 'دکتر تست',
							'name_ar'    => 'دكتور اختبار',
							'name_en'    => 'Dr Test',
							'is_active'  => 1,
							'created_at' => $this->utc_now,
							'updated_at' => $this->utc_now,
						],
					];
				}
				if ( false !== strpos( $sql, 'mc_service_doctors' ) ) {
					return [
						[
							'doctor_id'  => $this->doc_bin,
							'service_id' => $this->svc_bin,
							'name_fa'    => 'دکتر تست',
							'name_ar'    => 'دكتور اختبار',
							'name_en'    => 'Dr Test',
							'is_active'  => 1,
							'created_at' => $this->utc_now,
							'updated_at' => $this->utc_now,
						],
					];
				}
				if ( false !== strpos( $sql, 'mc_services' ) ) {
					return [
						[
							'service_id'  => $this->svc_bin,
							'name_fa'     => 'مشاوره',
							'name_ar'     => 'استشارة',
							'name_en'     => 'Consultation',
							'is_active'   => 1,
							'gender_rule' => 'any',
							'min_age'     => null,
							'max_age'     => null,
							'fields_json' => '[]',
							'created_at'  => $this->utc_now,
							'updated_at'  => $this->utc_now,
						],
					];
				}
				if ( false !== strpos( $sql, 'mc_doctor_slots' ) ) {
					$filtered = [];
					foreach ( $this->slots as $slot ) {
						if ( 1 === (int) $slot['enabled'] && SlotState::AVAILABLE === $slot['state'] ) {
							$filtered[] = $slot;
						}
					}
					return $filtered;
				}
				if ( false !== strpos( $sql, 'mc_slot_holds' ) ) {
					$rows = [];
					foreach ( $this->holds as $slot_id_bin => $flag ) {
						if ( $flag ) {
							$rows[] = [ 'slot_id' => $slot_id_bin ];
						}
					}
					return $rows;
				}
				return [];
			}

			/**
			 * Executes write statement.
			 *
			 * @param string            $query  SQL string.
			 * @param array<int, mixed> $params Bound parameters.
			 * @return int
			 */
			public function execute( string $query, array $params = [] ): int {
				unset( $query, $params );
				return 0;
			}

			/**
			 * Transaction no-op start.
			 *
			 * @return void
			 */
			public function begin_transaction(): void {
			}

			/**
			 * Transaction no-op commit.
			 *
			 * @return void
			 */
			public function commit(): void {
			}

			/**
			 * Transaction no-op rollback.
			 *
			 * @return void
			 */
			public function rollback(): void {
			}
		};

		$maint_mode = false;
		$config     = new NonSecretConfig(
			static function ( string $name, $fallback = null ) use ( &$maint_mode ) {
				if ( NonSecretConfig::OPTION_MAINTENANCE_MODE === $name ) {
					return $maint_mode;
				}
				return $fallback;
			},
			static fn (): string => 'Asia/Tehran',
			'wp_'
		);

		$tx              = new TransactionRunner( $db );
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

		$field_registry = new ApprovedFixedFieldRegistry(
			[
				'company_name' => new ApprovedFieldDefinition(
					'company_name',
					'Field_9999_SecretCompany',
					'Company',
					ApprovedFieldDefinition::TYPE_TEXTBOX,
					false,
					false
				),
			]
		);

		$mapping_checker = new DidarExtraFieldMappingChecker( $field_map_repo, $field_registry );
		$invalidator     = new AdministrativeSlotInvalidator( $slot_repo, $hold_repo, $tx, $doctor_repo );
		$impact_hook     = new CatalogSlotInvalidationHook( $assignment_repo, $doctor_repo, $slot_repo, $invalidator, static fn (): int => $actor_id );

		$doctor_service     = new DoctorService( $doctor_repo, $slot_repo, $tx, $cap_guard, $impact_hook, static fn (): int => $actor_id );
		$service_domain     = new ServiceDomainService( $service_repo, $tx, $cap_guard, $mapping_checker, $impact_hook );
		$assignment_service = new ServiceDoctorAssignmentService( $assignment_repo, $service_repo, $doctor_repo, $tx, $cap_guard, $impact_hook, static fn (): int => $actor_id );
		$impact_service     = new CatalogImpactService( $doctor_service, $service_domain, $assignment_service, $doctor_repo, $service_repo, $assignment_repo, $slot_repo, $hold_repo, $tombstone_repo, $cap_guard, $impact_hook );

		$terms_service     = new BookingTermsService( $terms_repo, $tx, $cap_guard );
		$didar_service     = new DidarSettingsService( $didar_repo, $cipher, $tx, $cap_guard );
		$field_map_service = new DidarFieldMapService( $field_map_repo, $tx, $cap_guard, $field_registry );
		$readiness_eval    = new IntegrationReadinessEvaluator( $didar_service, $field_map_repo, $cap_guard, $field_registry );

		$tz_authority = new TimezoneAuthority( $config );
		$maint_store  = new SchedulingMaintenanceStore(
			static fn (): bool => $maint_mode,
			static function ( string $n, bool $flag ) use ( &$maint_mode ): bool {
				unset( $n );
				$maint_mode = $flag;
				return true;
			}
		);

		$sched_service  = new SchedulingSettingsService( $sched_repo, $slot_repo, $hold_repo, $invalidator, $tx, $cap_guard, $tz_authority, static fn (): int => $actor_id );
		$tz_migration   = new TimezoneMigrationService( $db, $sched_repo, $slot_repo, $hold_repo, $draft_repo, $invalidator, $tx, $cap_guard, $tz_authority, $maint_store, static fn (): int => $actor_id, $utc_clock );
		$calendar_svc   = new DoctorCalendarService( $db, $doctor_repo, $sched_repo, $slot_repo, $hold_repo, $invalidator, $tx, $cap_guard, $tz_authority, static fn (): int => $actor_id, $utc_clock, $draft_repo );
		$draft_svc      = new CalendarDraftService( $db, $draft_repo, $calendar_svc, $sched_repo, $tx, $cap_guard, $tz_authority, static fn (): int => $actor_id, $utc_clock );
		$incident_store = new InMemoryIncidentStore();
		$incident_log   = new IncidentLogger( $incident_store, new DataRetentionPolicy( self::TEST_SECRET ), $utc_clock );
		$incident_svc   = new NeedsReviewIncidentService( $db, $tx, $slot_repo, $doctor_repo, $sched_repo, $cap_guard, $tz_authority, $incident_log, static fn (): int => $actor_id, $utc_clock );

		$form_context_manager = new FormContextManager( self::TEST_SECRET, $unix_clock, FormContextManager::SAMESITE_LAX, true, 3600 );
		$captcha_binding      = new SingleUseCaptchaBinding( new InMemoryChallengeStore( $unix_clock ), self::TEST_SECRET, $unix_clock );
		$captcha_service      = new ArithmeticCaptchaService( $captcha_binding, null, $unix_clock );

		$security = new RequestSecurityMiddleware(
			$cap_guard,
			new HttpsGuard(),
			new OriginGuard( [ self::SITE_URL ] ),
			$form_context_manager,
			new RateLimiter( new InMemoryRateLimitStore( $unix_clock ), self::TEST_SECRET, $unix_clock ),
			$captcha_binding,
			static function () use ( &$is_active ): bool {
				return $is_active;
			}
		);

		$readiness_gate = new PublicReadinessGate( $readiness_eval, $sched_repo, $maint_store, $tz_authority );
		$availability   = new PublicAvailabilityService( $db, $doctor_repo, $assignment_repo, $sched_repo, $slot_repo, $hold_repo, $readiness_eval, $tz_authority, $maint_store, $utc_clock );
		$holds_service  = new SlotHoldService( $db, $tx, $context_repo, $slot_repo, $hold_repo, $doctor_repo, $assignment_repo, $sched_repo, $readiness_eval, $tz_authority, $maint_store, $utc_clock );
		$commit_service = new BookingCommitService( $db, $tx, $context_repo, $slot_repo, $hold_repo, $doctor_repo, $assignment_repo, $sched_repo, $readiness_eval, $tz_authority, $maint_store, $utc_clock );

		$http_adapter = new HttpDidarAdapter( $didar_service, $didar_http_spy, $config, $incident_log );
		$app_service  = new BookingApplicationService(
			$readiness_eval,
			$doctor_repo,
			$service_repo,
			new PublicBookingDetailsValidator( $captcha_service, $mapping_checker, $terms_service ),
			$commit_service,
			new PersonResolutionService( $http_adapter ),
			new DealPayloadMapper( $readiness_eval, $didar_service, $tz_authority, $field_map_repo ),
			$http_adapter,
			$incident_log
		);

		$maint_registry = new MaintenanceJobRegistry( static fn (): bool => $is_active, $incident_log );
		$maint_ops      = new MaintenanceOperationsService( $maint_registry, $cap_guard, $incident_log );

		$routes = new RouteRegistry(
			$cap_guard,
			static function () use ( &$is_active ): bool {
				return $is_active;
			}
		);

		$tight_rate_limit = new RateLimitRule( 'hardening_test', 2, 60, RateLimitRule::KEY_IP_AND_CONTEXT );

		( new AdminCatalogSettingsRoutes(
			$security,
			new AdminDoctorsController( $security, $doctor_service, $impact_service ),
			new AdminServicesController( $security, $service_domain, $impact_service, $field_map_service, $mapping_checker ),
			new AdminAssignmentsController( $security, $assignment_service, $impact_service, $mapping_checker ),
			new AdminTermsController( $security, $terms_service ),
			new AdminDidarController( $security, $didar_service, $readiness_eval, $field_map_service ),
			new AdminSchedulingController( $security, $sched_service, $tz_migration )
		) )->register_routes( $routes );

		( new AdminCalendarAndIncidentRoutes(
			$security,
			new AdminCalendarController( $security, $calendar_svc ),
			new AdminCalendarDraftsController( $security, $draft_svc ),
			new AdminNeedsReviewController( $security, $incident_svc ),
			new AdminMaintenanceController( $security, $maint_ops )
		) )->register_routes( $routes );

		( new PublicBookingRoutes(
			$security,
			new PublicCatalogAndSlotsController( $security, $readiness_gate, $service_domain, $assignment_service, $terms_service, $availability, $form_context_manager ),
			new PublicHoldsController( $security, $readiness_gate, $holds_service ),
			new PublicCaptchaController( $security, $readiness_gate, $captcha_service ),
			null,
			$tight_rate_limit,
			$tight_rate_limit,
			new PublicBookingsController( $security, $readiness_gate, $app_service ),
			$tight_rate_limit
		) )->register_routes( $routes );

		return [
			'routes'               => $routes,
			'set_actor'            => $set_actor,
			'form_context_manager' => $form_context_manager,
			'didar_http_spy'       => $didar_http_spy,
			'seeded_service_id'    => $svc_uuid,
			'seeded_doctor_id'     => $doc_uuid,
			'incident_logger'      => $incident_log,
			'incident_store'       => $incident_store,
			'capability_guard'     => $cap_guard,
			'readiness_gate'       => $readiness_gate,
		];
	}

	/**
	 * Exposes sentinel owner UUID to anonymous stub class.
	 *
	 * @return string
	 */
	public static function SENTINEL_OWNER_ID_VALUE(): string {
		return self::SENTINEL_OWNER_ID;
	}

	/**
	 * Exposes sentinel pipeline UUID to anonymous stub class.
	 *
	 * @return string
	 */
	public static function SENTINEL_PIPELINE_ID_VALUE(): string {
		return self::SENTINEL_PIPELINE_ID;
	}

	/**
	 * Exposes sentinel stage UUID to anonymous stub class.
	 *
	 * @return string
	 */
	public static function SENTINEL_STAGE_ID_VALUE(): string {
		return self::SENTINEL_STAGE_ID;
	}
}
