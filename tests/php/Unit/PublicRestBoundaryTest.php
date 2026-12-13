<?php
/**
 * Unit tests for IMP-035 public REST read, hold, and CAPTCHA boundaries.
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Booking\Availability\PublicAvailabilityService;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\ExtraFieldMappingCheckerInterface;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentRepository;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentService;
use MahanClinic\Booking\Booking\Catalog\ServiceDomainService;
use MahanClinic\Booking\Booking\Catalog\ServiceRepository;
use MahanClinic\Booking\Booking\Scheduling\SchedulingMaintenanceStore;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\HoldContextRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldReleaseResult;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldService;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Booking\Terms\BookingTermsRepository;
use MahanClinic\Booking\Booking\Terms\BookingTermsService;
use MahanClinic\Booking\Captcha\ArithmeticCaptchaService;
use MahanClinic\Booking\Didar\FieldMap\ApprovedFixedFieldRegistry;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapRepository;
use MahanClinic\Booking\Didar\FieldMap\IntegrationReadinessEvaluator;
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
use MahanClinic\Booking\PublicApi\Controller\PublicCaptchaController;
use MahanClinic\Booking\PublicApi\Controller\PublicCatalogAndSlotsController;
use MahanClinic\Booking\PublicApi\Controller\PublicHoldsController;
use MahanClinic\Booking\PublicApi\Http\PublicReadinessGate;
use MahanClinic\Booking\PublicApi\Http\PublicRestResponse;
use MahanClinic\Booking\PublicApi\PublicBookingRoutes;
use MahanClinic\Booking\Support\Database\DatabaseQueryException;
use MahanClinic\Booking\Support\Database\DeadlockClassifier;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\SafeErrorEnvelope;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Uuid;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies route contracts, HTTPS/Origin/cookie/token/rate-limit enforcement,
 * readiness gating, zero data leaks, same-slot hold refresh preservation, release, and localized CAPTCHA.
 */
final class PublicRestBoundaryTest extends TestCase {

	/**
	 * Deterministic test secret for Didar cipher and HMAC form tokens.
	 *
	 * @var string
	 */
	private const TEST_SECRET = 'imp-035-public-rest-boundary-test-secret';

	/**
	 * Canonical HTTPS site URL for Origin checks.
	 *
	 * @var string
	 */
	private const SITE_URL = 'https://clinic.example';

	/**
	 * Verifies all expected public endpoints register under mahan-clinic/v1 without registering POST /bookings (IMP-049).
	 */
	public function test_route_registration_contracts_cover_public_routes_only(): void {
		$harness = $this->create_harness();

		$routes = $harness['routes']->get_routes();
		$paths  = array_map(
			static function ( RouteDefinition $route ): string {
				$methods = (array) $route->methods();
				sort( $methods );

				return implode( ',', $methods ) . ' ' . RouteRegistry::REST_NAMESPACE . $route->route();
			},
			$routes
		);

		$this->assertContains( 'GET mahan-clinic/v1/services', $paths );
		$this->assertContains( 'GET mahan-clinic/v1/services/(?P<service_id>[0-9a-fA-F-]{36})/doctors', $paths );
		$this->assertContains( 'GET mahan-clinic/v1/doctors/(?P<doctor_id>[0-9a-fA-F-]{36})/slots', $paths );
		$this->assertContains( 'POST mahan-clinic/v1/holds', $paths );
		$this->assertContains( 'DELETE mahan-clinic/v1/holds', $paths );
		$this->assertContains( 'POST mahan-clinic/v1/holds/release', $paths );
		$this->assertContains( 'POST mahan-clinic/v1/captcha', $paths );
		$this->assertNotContains( 'POST mahan-clinic/v1/bookings', $paths );

		foreach ( $routes as $route ) {
			$this->assertFalse( $route->is_admin() );
		}

		// Deactivated plugin blocks every registered route cleanly (permission_callback returns false/WP_Error, handler returns 503 mc_plugin_inactive).
		$harness['set_active']( false );
		$services_route = $this->find_route( $harness['routes'], 'GET', '/services' );
		$inactive_perm  = ( $services_route->permission_callback() )(
			SecurityRequest::create( 'GET', true, [], [], [], '198.51.100.10' )
		);
		$this->assertFalse( $inactive_perm );
		$inactive_cb = ( $services_route->callback() )(
			SecurityRequest::create( 'GET', true, [], [], [], '198.51.100.10' )
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $inactive_cb );
		$this->assertSame( 'mc_plugin_inactive', $inactive_cb->code() );
		$this->assertSame( 503, $inactive_cb->status() );
	}

	/**
	 * Verifies HTTPS, Origin/Referer/Sec-Fetch-Site CSRF, mc_booking_ctx + X-MC-Form-Token binding, and per-route rate limits.
	 */
	public function test_security_controls_enforce_https_origin_csrf_and_rate_limits(): void {
		$harness = $this->create_harness(
			'2030-05-01 06:00:00.000000',
			new RateLimitRule( 'public_read', 3, 60, RateLimitRule::KEY_IP ),
			new RateLimitRule( 'public_hold', 2, 60, RateLimitRule::KEY_IP_AND_CONTEXT ),
			new RateLimitRule( 'public_captcha', 2, 60, RateLimitRule::KEY_IP_AND_CONTEXT )
		);
		$seeded  = $this->seed_ready_catalog_and_slots( $harness['db'] );

		// 1. Plain HTTP rejected.
		$http_res = $this->dispatch(
			$harness['routes'],
			'GET',
			'/services',
			SecurityRequest::create( 'GET', false, [], [], [], '198.51.100.11' )
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $http_res );
		$this->assertSame( 'mc_https_required', $http_res->code() );
		$this->assertSame( 403, $http_res->status() );

		// 2. Cross-origin Origin header rejected.
		$evil_res = $this->dispatch(
			$harness['routes'],
			'GET',
			'/services',
			SecurityRequest::create(
				'GET',
				true,
				[ 'Origin' => 'https://evil.example' ],
				[],
				[],
				'198.51.100.11'
			)
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $evil_res );
		$this->assertSame( 'mc_origin_forbidden', $evil_res->code() );
		$this->assertSame( 403, $evil_res->status() );

		// 3. Bootstrap context via GET /services on HTTPS from allowed Origin.
		$bootstrap = $this->dispatch(
			$harness['routes'],
			'GET',
			'/services',
			SecurityRequest::create(
				'GET',
				true,
				[ 'Origin' => self::SITE_URL ],
				[],
				[],
				'198.51.100.20'
			)
		);
		$this->assertInstanceOf( PublicRestResponse::class, $bootstrap );
		$cookie_value = $this->extract_cookie_value( $bootstrap );
		$form_token   = (string) $bootstrap->data()['formToken'];

		// 4. POST /holds without Origin header fails fail-closed.
		$no_origin = $this->dispatch(
			$harness['routes'],
			'POST',
			'/holds',
			SecurityRequest::create(
				'POST',
				true,
				[ FormContextManager::FORM_TOKEN_HEADER => $form_token ],
				[ FormContextManager::COOKIE_NAME => $cookie_value ],
				[
					'slotId'   => $seeded['slot_1_id'],
					'doctorId' => $seeded['doctor_id'],
				],
				'198.51.100.20'
			)
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $no_origin );
		$this->assertSame( 'mc_origin_forbidden', $no_origin->code() );
		$this->assertSame( 403, $no_origin->status() );

		// 5. POST /captcha with missing cookie or mismatched form token fails.
		$missing_cookie = $this->dispatch(
			$harness['routes'],
			'POST',
			'/captcha',
			SecurityRequest::create(
				'POST',
				true,
				[
					'Origin'                              => self::SITE_URL,
					FormContextManager::FORM_TOKEN_HEADER => $form_token,
				],
				[],
				[ 'locale' => 'fa' ],
				'198.51.100.20'
			)
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $missing_cookie );
		$this->assertSame( 403, $missing_cookie->status() );

		$bad_token = $this->dispatch(
			$harness['routes'],
			'POST',
			'/captcha',
			SecurityRequest::create(
				'POST',
				true,
				[
					'Origin'                              => self::SITE_URL,
					FormContextManager::FORM_TOKEN_HEADER => 'forged-token',
				],
				[ FormContextManager::COOKIE_NAME => $cookie_value ],
				[ 'locale' => 'fa' ],
				'198.51.100.20'
			)
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $bad_token );
		$this->assertSame( 403, $bad_token->status() );

		// 6. Rate limiting runs once per dispatched request (permission_callback + callback does NOT double-count).
		// Request 2 & 3 on read bucket succeed (limit = 3; request #1 was bootstrap above); request #4 hits 429.
		for ( $i = 0; $i < 2; $i++ ) {
			$ok_read = $this->dispatch(
				$harness['routes'],
				'GET',
				'/services',
				SecurityRequest::create( 'GET', true, [ 'Origin' => self::SITE_URL ], [ FormContextManager::COOKIE_NAME => $cookie_value ], [], '198.51.100.20' )
			);
			$this->assertInstanceOf( PublicRestResponse::class, $ok_read );
		}

		$limited_read = $this->dispatch(
			$harness['routes'],
			'GET',
			'/services',
			SecurityRequest::create( 'GET', true, [ 'Origin' => self::SITE_URL ], [ FormContextManager::COOKIE_NAME => $cookie_value ], [], '198.51.100.20' )
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $limited_read );
		$this->assertSame( 'rate_limited', $limited_read->code() );
		$this->assertSame( 429, $limited_read->status() );

		// CAPTCHA bucket allows 2 valid requests and rejects 3rd with 429 rate_limited.
		for ( $j = 0; $j < 2; $j++ ) {
			$ok_captcha = $this->dispatch(
				$harness['routes'],
				'POST',
				'/captcha',
				SecurityRequest::create(
					'POST',
					true,
					[
						'Origin' => self::SITE_URL,
						FormContextManager::FORM_TOKEN_HEADER => $form_token,
					],
					[ FormContextManager::COOKIE_NAME => $cookie_value ],
					[ 'locale' => 'fa' ],
					'198.51.100.20'
				)
			);
			$this->assertInstanceOf( PublicRestResponse::class, $ok_captcha );
		}

		$limited_captcha = $this->dispatch(
			$harness['routes'],
			'POST',
			'/captcha',
			SecurityRequest::create(
				'POST',
				true,
				[
					'Origin'                              => self::SITE_URL,
					FormContextManager::FORM_TOKEN_HEADER => $form_token,
				],
				[ FormContextManager::COOKIE_NAME => $cookie_value ],
				[ 'locale' => 'fa' ],
				'198.51.100.20'
			)
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $limited_captcha );
		$this->assertSame( 'rate_limited', $limited_captcha->code() );
		$this->assertSame( 429, $limited_captcha->status() );
	}

	/**
	 * Verifies disabled/incomplete Didar integration, maintenance mode, and timezone drift block every public route.
	 */
	public function test_disabled_incomplete_maintenance_and_timezone_mismatch_block_all_public_paths(): void {
		$harness = $this->create_harness();
		$seeded  = $this->seed_ready_catalog_and_slots( $harness['db'] );
		$ctx     = $this->bootstrap_session( $harness['routes'] );

		// Scenario A: Didar integration explicitly disabled.
		$harness['db']->didar_settings['is_enabled'] = 0;
		$this->assert_all_endpoints_gated( $harness['routes'], $seeded, $ctx, 'booking_unavailable' );

		// Scenario B: Re-enabled, but missing a required Didar fixed field mapping.
		$harness['db']->didar_settings['is_enabled'] = 1;
		$backup_maps                                 = $harness['db']->didar_field_map;
		unset( $harness['db']->didar_field_map[ ApprovedFixedFieldRegistry::KEY_DOCTOR_ID ] );
		$this->assert_all_endpoints_gated( $harness['routes'], $seeded, $ctx, 'booking_unavailable' );

		// Scenario C: Maps restored, but scheduling maintenance mode enabled.
		$harness['db']->didar_field_map = $backup_maps;
		$harness['set_maintenance']( true );
		$this->assert_all_endpoints_gated( $harness['routes'], $seeded, $ctx, 'scheduling_maintenance_mode' );

		// Scenario D: Maintenance disabled, but WordPress timezone drifted out of sync with scheduling mirror.
		$harness['set_maintenance']( false );
		$harness['set_wp_timezone']( 'America/New_York' );
		$this->assert_all_endpoints_gated( $harness['routes'], $seeded, $ctx, 'timezone_configuration_required' );
	}

	/**
	 * Verifies strict server-side ID validation, published-only mapped extras, active filtering, and zero data/reason leaks on slots.
	 */
	public function test_server_side_validation_and_zero_data_leaks_across_catalog_doctors_and_slots(): void {
		$harness = $this->create_harness();
		$seeded  = $this->seed_ready_catalog_and_slots( $harness['db'] );

		// 1. GET /services exposes only active service, only mapped compatible public extras (zero didar_key, zero unmapped/private extras).
		$services_res = $this->dispatch(
			$harness['routes'],
			'GET',
			'/services',
			SecurityRequest::create( 'GET', true, [ 'Origin' => self::SITE_URL ], [], [ 'locale' => 'fa' ], '198.51.100.30' )
		);
		$this->assertInstanceOf( PublicRestResponse::class, $services_res );
		$this->assertSame( 200, $services_res->status() );
		$headers = $services_res->headers();
		$this->assertSame( 'no-store, private', $headers['Cache-Control'] );
		$this->assertStringContainsString( 'HttpOnly', $headers['Set-Cookie'] );
		$this->assertStringContainsString( 'Secure', $headers['Set-Cookie'] );
		$this->assertStringContainsString( 'SameSite=Lax', $headers['Set-Cookie'] );

		$body = $services_res->data();
		$this->assertSame( 'Asia/Tehran', $body['siteTimezone'] );
		$this->assertNotEmpty( $body['formToken'] );
		$this->assertSame( [ 'fa' => 'شرایط رزرو نوبت' ], $body['terms'] );
		$this->assertCount( 1, $body['services'] );

		$pub_service = $body['services'][0];
		$this->assertSame( $seeded['service_id'], $pub_service['serviceId'] );
		$this->assertSame( 'any', $pub_service['genderRule'] );
		$this->assertCount( 1, $pub_service['extras'] );
		$this->assertSame( 'extra_notes', $pub_service['extras'][0]['key'] );

		$encoded_services = $this->encode_json( $body );
		$this->assertStringNotContainsString( $seeded['inactive_service_id'], $encoded_services );
		$this->assertStringNotContainsString( 'unmapped_extra', $encoded_services );
		$this->assertStringNotContainsString( 'private_mapped_extra', $encoded_services );
		$this->assertStringNotContainsString( 'didar_key', $encoded_services );
		$this->assertStringNotContainsString( 'didar-api-secret', $encoded_services );

		// 2. GET /services/{id}/doctors validates UUID, blocks inactive/unknown service, and filters inactive/unassigned doctors.
		$bad_service = $this->dispatch(
			$harness['routes'],
			'GET',
			'/services/(?P<service_id>[0-9a-fA-F-]{36})/doctors',
			SecurityRequest::create( 'GET', true, [ 'Origin' => self::SITE_URL ], [], [ 'service_id' => 'not-a-uuid' ], '198.51.100.30' )
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $bad_service );
		$this->assertSame( 'invalid_service_id', $bad_service->code() );
		$this->assertSame( 400, $bad_service->status() );

		$inactive_service = $this->dispatch(
			$harness['routes'],
			'GET',
			'/services/(?P<service_id>[0-9a-fA-F-]{36})/doctors',
			SecurityRequest::create( 'GET', true, [ 'Origin' => self::SITE_URL ], [], [ 'service_id' => $seeded['inactive_service_id'] ], '198.51.100.30' )
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $inactive_service );
		$this->assertSame( 'service_not_found', $inactive_service->code() );
		$this->assertSame( 404, $inactive_service->status() );

		$doctors_res = $this->dispatch(
			$harness['routes'],
			'GET',
			'/services/(?P<service_id>[0-9a-fA-F-]{36})/doctors',
			SecurityRequest::create( 'GET', true, [ 'Origin' => self::SITE_URL ], [], [ 'service_id' => $seeded['service_id'] ], '198.51.100.30' )
		);
		$this->assertInstanceOf( PublicRestResponse::class, $doctors_res );
		$this->assertCount( 1, $doctors_res->data()['doctors'] );
		$this->assertSame( $seeded['doctor_id'], $doctors_res->data()['doctors'][0]['doctorId'] );

		// 3. GET /doctors/{id}/slots validates assignment and exposes strictly selectable/disabled without reasons/owner/drafts/CRM fields.
		$wrong_pair = $this->dispatch(
			$harness['routes'],
			'GET',
			'/doctors/(?P<doctor_id>[0-9a-fA-F-]{36})/slots',
			SecurityRequest::create(
				'GET',
				true,
				[ 'Origin' => self::SITE_URL ],
				[],
				[
					'doctor_id' => $seeded['unassigned_doctor_id'],
					'serviceId' => $seeded['service_id'],
				],
				'198.51.100.30'
			)
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $wrong_pair );
		$this->assertSame( 'doctor_not_eligible', $wrong_pair->code() );

		$slots_res = $this->dispatch(
			$harness['routes'],
			'GET',
			'/doctors/(?P<doctor_id>[0-9a-fA-F-]{36})/slots',
			SecurityRequest::create(
				'GET',
				true,
				[ 'Origin' => self::SITE_URL ],
				[],
				[
					'doctor_id' => $seeded['doctor_id'],
					'serviceId' => $seeded['service_id'],
				],
				'198.51.100.30'
			)
		);
		$this->assertInstanceOf(
			PublicRestResponse::class,
			$slots_res,
			$slots_res instanceof SafeErrorEnvelope ? $slots_res->code() . ': ' . $slots_res->message() : ''
		);
		$slots_data = $slots_res->data();
		$this->assertSame( 'Asia/Tehran', $slots_data['siteTimezone'] );
		$this->assertCount( 30, $slots_data['horizonDates'] );

		$selectable = [];
		$disabled   = [];
		foreach ( $slots_data['slots'] as $slot ) {
			$this->assertContains( $slot['status'], [ 'selectable', 'disabled' ] );
			$this->assertArrayNotHasKey( 'reason', $slot );
			$this->assertArrayNotHasKey( 'holdToken', $slot );
			$this->assertArrayNotHasKey( 'holdOwner', $slot );
			$this->assertArrayNotHasKey( 'contextHash', $slot );
			$this->assertArrayNotHasKey( 'state', $slot );
			$this->assertSame( 'Asia/Tehran', $slot['siteTimezone'] );

			if ( 'selectable' === $slot['status'] ) {
				$this->assertTrue( $slot['selectable'] );
				$this->assertStringEndsWith( 'Z', (string) $slot['startsAt'] );
				$this->assertStringEndsWith( 'Z', (string) $slot['endsAt'] );
				$selectable[] = $slot['slotId'];
			} else {
				$this->assertFalse( $slot['selectable'] );
				$this->assertNull( $slot['slotId'] );
				$disabled[] = $slot;
			}
		}

		$this->assertSame( [ $seeded['slot_1_id'], $seeded['slot_2_id'] ], $selectable );
		$this->assertNotEmpty( $disabled );
	}

	/**
	 * Verifies hold acquisition, page-refresh same-slot hold reuse without rotation/extension,
	 * cross-context conflict privacy, cross-slot replacement, unexpected key rejection, and exact hold release.
	 */
	public function test_hold_acquisition_refresh_reuse_replacement_and_release(): void {
		$harness = $this->create_harness( '2030-05-01 06:00:00.000000' );
		$seeded  = $this->seed_ready_catalog_and_slots( $harness['db'] );
		$ctx_a   = $this->bootstrap_session( $harness['routes'], '198.51.100.40' );
		$ctx_b   = $this->bootstrap_session( $harness['routes'], '198.51.100.41' );

		// Reject unexpected parameter names (e.g., SourceId) server-side.
		$prev_cookie = $_COOKIE;
		$prev_server = $_SERVER;
		try {
			$_COOKIE[ FormContextManager::COOKIE_NAME ] = $ctx_a['cookie'];
			$_SERVER['HTTPS']                           = 'on';
			$_SERVER['REMOTE_ADDR']                     = '198.51.100.40';

			$unexpected_param = $this->dispatch(
				$harness['routes'],
				'POST',
				'/holds',
				$this->create_json_rest_request(
					'POST',
					[
						'Origin' => self::SITE_URL,
						FormContextManager::FORM_TOKEN_HEADER => $ctx_a['form_token'],
					],
					[
						'slotId'   => $seeded['slot_1_id'],
						'doctorId' => $seeded['doctor_id'],
						'SourceId' => 'unexpected',
					]
				)
			);
		} finally {
			$_COOKIE = $prev_cookie;
			$_SERVER = $prev_server;
		}
		$this->assertInstanceOf( SafeErrorEnvelope::class, $unexpected_param );
		$this->assertSame( 'invalid_request', $unexpected_param->code() );
		$this->assertSame( 400, $unexpected_param->status() );

		// Acquire hold on slot 1 for context A.
		$acquire_res = $this->dispatch(
			$harness['routes'],
			'POST',
			'/holds',
			SecurityRequest::create(
				'POST',
				true,
				[
					'Origin'                              => self::SITE_URL,
					FormContextManager::FORM_TOKEN_HEADER => $ctx_a['form_token'],
				],
				[ FormContextManager::COOKIE_NAME => $ctx_a['cookie'] ],
				[
					'slotId'    => $seeded['slot_1_id'],
					'doctorId'  => $seeded['doctor_id'],
					'serviceId' => $seeded['service_id'],
				],
				'198.51.100.40'
			)
		);
		$this->assertInstanceOf(
			PublicRestResponse::class,
			$acquire_res,
			$acquire_res instanceof SafeErrorEnvelope ? $acquire_res->code() . ': ' . $acquire_res->message() : ''
		);
		$this->assertSame( 201, $acquire_res->status() );
		$hold_data = $acquire_res->data();
		$this->assertSame( 'acquired', $hold_data['outcome'] );
		$this->assertFalse( $hold_data['reused'] );
		$this->assertSame( $seeded['slot_1_id'], $hold_data['slotId'] );
		$this->assertStringEndsWith( 'Z', $hold_data['issuedAt'] );
		$this->assertStringEndsWith( 'Z', $hold_data['expiresAt'] );
		$this->assertSame( 'Asia/Tehran', $hold_data['siteTimezone'] );
		$this->assertArrayNotHasKey( 'context_hash', $hold_data );
		$this->assertArrayNotHasKey( 'hold_token_hash', $hold_data );

		// Simulate page refresh 90 seconds later: GET /services preserves valid cookie & returns a fresh formToken.
		$harness['db']->utc_now = '2030-05-01 06:01:30.000000';
		$refresh_services       = $this->dispatch(
			$harness['routes'],
			'GET',
			'/services',
			SecurityRequest::create(
				'GET',
				true,
				[ 'Origin' => self::SITE_URL ],
				[ FormContextManager::COOKIE_NAME => $ctx_a['cookie'] ],
				[],
				'198.51.100.40'
			)
		);
		$this->assertInstanceOf( PublicRestResponse::class, $refresh_services );
		$this->assertArrayNotHasKey( 'Set-Cookie', $refresh_services->headers() );
		$refreshed_token = (string) $refresh_services->data()['formToken'];

		// POST /holds after refresh reuses exact same hold token & expiry without rotation or extension.
		$reused_res = $this->dispatch(
			$harness['routes'],
			'POST',
			'/holds',
			SecurityRequest::create(
				'POST',
				true,
				[
					'Origin'                              => self::SITE_URL,
					FormContextManager::FORM_TOKEN_HEADER => $refreshed_token,
				],
				[ FormContextManager::COOKIE_NAME => $ctx_a['cookie'] ],
				[
					'slotId'    => $seeded['slot_1_id'],
					'doctorId'  => $seeded['doctor_id'],
					'serviceId' => $seeded['service_id'],
					'holdId'    => $hold_data['holdId'],
				],
				'198.51.100.40'
			)
		);
		$this->assertInstanceOf( PublicRestResponse::class, $reused_res );
		$this->assertSame( 200, $reused_res->status() );
		$reused_data = $reused_res->data();
		$this->assertSame( 'reused', $reused_data['outcome'] );
		$this->assertTrue( $reused_data['reused'] );
		$this->assertSame( $hold_data['holdId'], $reused_data['holdId'] );
		$this->assertSame( $hold_data['expiresAt'], $reused_data['expiresAt'] );

		// Context B attempting to acquire held slot 1 gets generic 409 slot_unavailable without leaking owner.
		$conflict = $this->dispatch(
			$harness['routes'],
			'POST',
			'/holds',
			SecurityRequest::create(
				'POST',
				true,
				[
					'Origin'                              => self::SITE_URL,
					FormContextManager::FORM_TOKEN_HEADER => $ctx_b['form_token'],
				],
				[ FormContextManager::COOKIE_NAME => $ctx_b['cookie'] ],
				[
					'slotId'    => $seeded['slot_1_id'],
					'doctorId'  => $seeded['doctor_id'],
					'serviceId' => $seeded['service_id'],
				],
				'198.51.100.41'
			)
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $conflict );
		$this->assertSame( 'slot_unavailable', $conflict->code() );
		$this->assertSame( 409, $conflict->status() );

		// Context A replaces hold onto slot 2 cleanly, releasing slot 1.
		$replaced_res = $this->dispatch(
			$harness['routes'],
			'POST',
			'/holds',
			SecurityRequest::create(
				'POST',
				true,
				[
					'Origin'                              => self::SITE_URL,
					FormContextManager::FORM_TOKEN_HEADER => $refreshed_token,
				],
				[ FormContextManager::COOKIE_NAME => $ctx_a['cookie'] ],
				[
					'slotId'    => $seeded['slot_2_id'],
					'doctorId'  => $seeded['doctor_id'],
					'serviceId' => $seeded['service_id'],
					'holdId'    => $hold_data['holdId'],
				],
				'198.51.100.40'
			)
		);
		$this->assertInstanceOf( PublicRestResponse::class, $replaced_res );
		$this->assertSame( 201, $replaced_res->status() );
		$replaced_data = $replaced_res->data();
		$this->assertSame( 'replaced', $replaced_data['outcome'] );
		$this->assertTrue( $replaced_data['replaced'] );
		$this->assertNotSame( $hold_data['holdId'], $replaced_data['holdId'] );

		// Stale token release is a safe no-op (released = false).
		$stale_release = $this->dispatch(
			$harness['routes'],
			'DELETE',
			'/holds',
			SecurityRequest::create(
				'DELETE',
				true,
				[
					'Origin'                              => self::SITE_URL,
					FormContextManager::FORM_TOKEN_HEADER => $refreshed_token,
				],
				[ FormContextManager::COOKIE_NAME => $ctx_a['cookie'] ],
				[
					'slotId' => $seeded['slot_2_id'],
					'holdId' => $hold_data['holdId'],
					'reason' => SlotHoldReleaseResult::REASON_CANCEL,
				],
				'198.51.100.40'
			)
		);
		$this->assertInstanceOf( PublicRestResponse::class, $stale_release );
		$this->assertFalse( $stale_release->data()['released'] );

		// Current token release deletes the hold cleanly (released = true).
		$active_release = $this->dispatch(
			$harness['routes'],
			'DELETE',
			'/holds',
			SecurityRequest::create(
				'DELETE',
				true,
				[
					'Origin'                              => self::SITE_URL,
					FormContextManager::FORM_TOKEN_HEADER => $refreshed_token,
				],
				[ FormContextManager::COOKIE_NAME => $ctx_a['cookie'] ],
				[
					'slotId' => $seeded['slot_2_id'],
					'holdId' => $replaced_data['holdId'],
					'reason' => SlotHoldReleaseResult::REASON_CANCEL,
				],
				'198.51.100.40'
			)
		);
		$this->assertInstanceOf( PublicRestResponse::class, $active_release );
		$this->assertTrue( $active_release->data()['released'] );
		$this->assertSame( $seeded['slot_2_id'], $active_release->data()['slotId'] );
		$this->assertSame( SlotHoldReleaseResult::REASON_CANCEL, $active_release->data()['reason'] );
	}

	/**
	 * Verifies localized single-use CAPTCHA generation without exposing expected answers or accepting invalid locales.
	 */
	public function test_localized_captcha_endpoint_issues_bound_challenges_without_leaking_answers(): void {
		$harness = $this->create_harness();
		$this->seed_ready_catalog_and_slots( $harness['db'] );
		$ctx = $this->bootstrap_session( $harness['routes'], '198.51.100.50' );

		$invalid_locale = $this->dispatch(
			$harness['routes'],
			'POST',
			'/captcha',
			SecurityRequest::create(
				'POST',
				true,
				[
					'Origin'                              => self::SITE_URL,
					FormContextManager::FORM_TOKEN_HEADER => $ctx['form_token'],
				],
				[ FormContextManager::COOKIE_NAME => $ctx['cookie'] ],
				[ 'locale' => 'de' ],
				'198.51.100.50'
			)
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $invalid_locale );
		$this->assertSame( 'invalid_locale', $invalid_locale->code() );
		$this->assertSame( 400, $invalid_locale->status() );

		foreach ( [
			'fa' => 'rtl',
			'ar' => 'rtl',
			'en' => 'ltr',
		] as $locale => $expected_dir ) {
			$res = $this->dispatch(
				$harness['routes'],
				'POST',
				'/captcha',
				SecurityRequest::create(
					'POST',
					true,
					[
						'Origin' => self::SITE_URL,
						FormContextManager::FORM_TOKEN_HEADER => $ctx['form_token'],
					],
					[ FormContextManager::COOKIE_NAME => $ctx['cookie'] ],
					[ 'locale' => $locale ],
					'198.51.100.50'
				)
			);
			$this->assertInstanceOf(
				PublicRestResponse::class,
				$res,
				$res instanceof SafeErrorEnvelope ? $res->code() . ': ' . $res->message() : ''
			);
			$this->assertSame( 201, $res->status() );
			$data = $res->data();
			$this->assertSame( $locale, $data['locale'] );
			$this->assertSame( $expected_dir, $data['direction'] );
			$this->assertNotEmpty( $data['challengeId'] );
			$this->assertNotEmpty( $data['prompt'] );
			$this->assertStringEndsWith( 'Z', (string) $data['expiresAt'] );
			$this->assertArrayNotHasKey( 'answer', $data );
			$this->assertArrayNotHasKey( 'expected_answer', $data );
		}
	}

	/**
	 * Asserts every public endpoint returns 503 with the expected machine error code under unhealthy gating.
	 *
	 * @param RouteRegistry         $routes        Registered public routes.
	 * @param array<string, string> $seeded        Seeded UUID fixtures.
	 * @param array<string, string> $ctx           Bootstrapped cookie & form token.
	 * @param string                $expected_code Expected SafeErrorEnvelope code.
	 * @return void
	 */
	private function assert_all_endpoints_gated(
		RouteRegistry $routes,
		array $seeded,
		array $ctx,
		string $expected_code
	): void {
		$cases = [
			[
				'GET',
				'/services',
				SecurityRequest::create( 'GET', true, [ 'Origin' => self::SITE_URL ], [], [], '198.51.100.90' ),
			],
			[
				'GET',
				'/services/(?P<service_id>[0-9a-fA-F-]{36})/doctors',
				SecurityRequest::create( 'GET', true, [ 'Origin' => self::SITE_URL ], [], [ 'service_id' => $seeded['service_id'] ], '198.51.100.90' ),
			],
			[
				'GET',
				'/doctors/(?P<doctor_id>[0-9a-fA-F-]{36})/slots',
				SecurityRequest::create(
					'GET',
					true,
					[ 'Origin' => self::SITE_URL ],
					[],
					[
						'doctor_id' => $seeded['doctor_id'],
						'serviceId' => $seeded['service_id'],
					],
					'198.51.100.90'
				),
			],
			[
				'POST',
				'/holds',
				SecurityRequest::create(
					'POST',
					true,
					[
						'Origin' => self::SITE_URL,
						FormContextManager::FORM_TOKEN_HEADER => $ctx['form_token'],
					],
					[ FormContextManager::COOKIE_NAME => $ctx['cookie'] ],
					[
						'slotId'    => $seeded['slot_1_id'],
						'doctorId'  => $seeded['doctor_id'],
						'serviceId' => $seeded['service_id'],
					],
					'198.51.100.90'
				),
			],
			[
				'DELETE',
				'/holds',
				SecurityRequest::create(
					'DELETE',
					true,
					[
						'Origin' => self::SITE_URL,
						FormContextManager::FORM_TOKEN_HEADER => $ctx['form_token'],
					],
					[ FormContextManager::COOKIE_NAME => $ctx['cookie'] ],
					[
						'slotId' => $seeded['slot_1_id'],
						'holdId' => 'dummy-token',
					],
					'198.51.100.90'
				),
			],
			[
				'POST',
				'/captcha',
				SecurityRequest::create(
					'POST',
					true,
					[
						'Origin' => self::SITE_URL,
						FormContextManager::FORM_TOKEN_HEADER => $ctx['form_token'],
					],
					[ FormContextManager::COOKIE_NAME => $ctx['cookie'] ],
					[ 'locale' => 'fa' ],
					'198.51.100.90'
				),
			],
		];

		foreach ( $cases as $case ) {
			$res = $this->dispatch( $routes, $case[0], $case[1], $case[2] );
			$this->assertInstanceOf( SafeErrorEnvelope::class, $res, $case[0] . ' ' . $case[1] );
			$this->assertSame( $expected_code, $res->code(), $case[0] . ' ' . $case[1] );
			$this->assertSame( 503, $res->status(), $case[0] . ' ' . $case[1] );
		}
	}

	/**
	 * Bootstraps cookie + form token via GET /services.
	 *
	 * @param RouteRegistry $routes Route registry.
	 * @param string        $ip     Client IP.
	 * @return array{cookie:string,form_token:string}
	 */
	private function bootstrap_session( RouteRegistry $routes, string $ip = '198.51.100.15' ): array {
		$res = $this->dispatch(
			$routes,
			'GET',
			'/services',
			SecurityRequest::create( 'GET', true, [ 'Origin' => self::SITE_URL ], [], [], $ip )
		);
		$this->assertInstanceOf(
			PublicRestResponse::class,
			$res,
			$res instanceof SafeErrorEnvelope ? $res->code() . ': ' . $res->message() : ''
		);

		return [
			'cookie'     => $this->extract_cookie_value( $res ),
			'form_token' => (string) $res->data()['formToken'],
		];
	}

	/**
	 * Extracts raw mc_booking_ctx cookie value from Set-Cookie response header.
	 *
	 * @param PublicRestResponse $response Response containing Set-Cookie.
	 * @return string
	 */
	private function extract_cookie_value( PublicRestResponse $response ): string {
		$headers = $response->headers();
		$this->assertArrayHasKey( 'Set-Cookie', $headers );
		$prefix = FormContextManager::COOKIE_NAME . '=';
		$this->assertSame( 0, strpos( $headers['Set-Cookie'], $prefix ) );

		$after_prefix = substr( $headers['Set-Cookie'], strlen( $prefix ) );
		$semi_pos     = strpos( $after_prefix, ';' );
		$raw_val      = false === $semi_pos ? $after_prefix : substr( $after_prefix, 0, $semi_pos );

		return rawurldecode( $raw_val );
	}

	/**
	 * Dispatches permission_callback followed by callback (matching WordPress REST dispatch).
	 *
	 * @param RouteRegistry $routes  Route registry.
	 * @param string        $method  HTTP method.
	 * @param string        $route   Exact registered route pattern.
	 * @param object        $request SecurityRequest or WP_REST_Request-style object.
	 * @return mixed
	 */
	private function dispatch( RouteRegistry $routes, string $method, string $route, object $request ) {
		$def  = $this->find_route( $routes, $method, $route );
		$perm = ( $def->permission_callback() )( $request );
		if ( true !== $perm ) {
			return $perm;
		}

		return ( $def->callback() )( $request );
	}

	/**
	 * Finds a registered route definition by method and pattern.
	 *
	 * @param RouteRegistry $routes Route registry.
	 * @param string        $method HTTP method.
	 * @param string        $route  Route pattern.
	 * @return RouteDefinition
	 */
	private function find_route( RouteRegistry $routes, string $method, string $route ): RouteDefinition {
		foreach ( $routes->get_routes() as $def ) {
			if ( $def->route() === $route && in_array( strtoupper( $method ), (array) $def->methods(), true ) ) {
				return $def;
			}
		}

		$this->fail( sprintf( 'Route %s %s was not registered.', $method, $route ) );
	}

	/**
	 * Constructs the complete public REST wiring over an in-memory database fake and guards.
	 *
	 * @param string             $utc_now            Initial simulated UTC clock.
	 * @param RateLimitRule|null $read_rate_limit    Optional read rate-limit override.
	 * @param RateLimitRule|null $hold_rate_limit    Optional hold rate-limit override.
	 * @param RateLimitRule|null $captcha_rate_limit Optional captcha rate-limit override.
	 * @return array<string, mixed>
	 */
	private function create_harness(
		string $utc_now = '2030-05-01 06:00:00.000000',
		?RateLimitRule $read_rate_limit = null,
		?RateLimitRule $hold_rate_limit = null,
		?RateLimitRule $captcha_rate_limit = null
	): array {
		$is_active   = true;
		$maintenance = false;
		$wp_timezone = 'Asia/Tehran';

		$config = new NonSecretConfig(
			static function ( string $option_name, $default_value ) use ( &$maintenance ) {
				if ( NonSecretConfig::OPTION_MAINTENANCE_MODE === $option_name ) {
					return $maintenance;
				}

				return $default_value;
			},
			static function () use ( &$wp_timezone ): string {
				return $wp_timezone;
			},
			'wp_'
		);
		$db     = $this->create_public_db_fake( $utc_now );

		$tx = new TransactionRunner( $db );

		$cap_guard = new CapabilityGuard(
			static function (): bool {
				return false;
			},
			static function (): bool {
				return false;
			}
		);

		$tz_authority = new TimezoneAuthority( $config );

		$maintenance_store = new SchedulingMaintenanceStore(
			static function ( string $option_name, $default_value ) use ( &$maintenance ) {
				unset( $option_name, $default_value );

				return $maintenance;
			},
			static function ( string $option_name, bool $value ) use ( &$maintenance ): bool {
				unset( $option_name );
				$maintenance = $value;

				return true;
			}
		);

		$service_repo    = new ServiceRepository( $db, $config );
		$doctor_repo     = new DoctorRepository( $db, $config );
		$assignment_repo = new ServiceDoctorAssignmentRepository( $db, $config );
		$settings_repo   = new SchedulingSettingsRepository( $db, $config );
		$slot_repo       = new DoctorSlotRepository( $db, $config );
		$hold_repo       = new SlotHoldRepository( $db, $config );
		$context_repo    = new HoldContextRepository( $db, $config );
		$terms_repo      = new BookingTermsRepository( $db, $config );
		$didar_repo      = new DidarSettingsRepository( $db, $config );
		$field_map_repo  = new DidarFieldMapRepository( $db, $config );

		$didar_settings = new DidarSettingsService(
			$didar_repo,
			new DidarSecretCipher( self::TEST_SECRET ),
			$tx,
			$cap_guard
		);

		$readiness = new IntegrationReadinessEvaluator(
			$didar_settings,
			$field_map_repo,
			$cap_guard
		);

		$extra_checker = new class( $field_map_repo ) implements ExtraFieldMappingCheckerInterface {

			/**
			 * Field map repo.
			 *
			 * @var DidarFieldMapRepository
			 */
			private DidarFieldMapRepository $repo;

			/**
			 * Constructor.
			 *
			 * @param DidarFieldMapRepository $repo Field-map repo.
			 */
			public function __construct( DidarFieldMapRepository $repo ) {
				$this->repo = $repo;
			}

			/**
			 * Permits extras only when mapped in repository as optional TextBox.
			 *
			 * @param string $local_key Extra field key.
			 * @return bool
			 */
			public function is_extra_key_mapped_and_compatible( string $local_key ): bool {
				$row = $this->repo->find_by_local_key( $local_key );

				return null !== $row && 'TextBox' === $row->expected_type() && ! $row->is_required();
			}
		};
		$services      = new ServiceDomainService( $service_repo, $tx, $cap_guard, $extra_checker );
		$assignments   = new ServiceDoctorAssignmentService( $assignment_repo, $service_repo, $doctor_repo, $tx, $cap_guard );
		$terms         = new BookingTermsService( $terms_repo, $tx, $cap_guard );

		$availability = new PublicAvailabilityService(
			$db,
			$doctor_repo,
			$assignment_repo,
			$settings_repo,
			$slot_repo,
			$hold_repo,
			$readiness,
			$tz_authority,
			$maintenance_store,
			static function () use ( $db ): DateTimeImmutable {
				return InstantCodec::parse_db_utc( $db->utc_now );
			}
		);

		$holds = new SlotHoldService(
			$db,
			$tx,
			$context_repo,
			$slot_repo,
			$hold_repo,
			$doctor_repo,
			$assignment_repo,
			$settings_repo,
			$readiness,
			$tz_authority,
			$maintenance_store,
			static function () use ( $db ): DateTimeImmutable {
				return InstantCodec::parse_db_utc( $db->utc_now );
			}
		);

		$clock = static function () use ( $db ): int {
			return InstantCodec::parse_db_utc( $db->utc_now )->getTimestamp();
		};

		$form_context_manager = new FormContextManager(
			self::TEST_SECRET,
			$clock,
			FormContextManager::SAMESITE_LAX,
			true,
			3600,
			FormContextManager::COOKIE_NAME
		);

		$challenge_store = new InMemoryChallengeStore( $clock );
		$captcha_binding = new SingleUseCaptchaBinding( $challenge_store, self::TEST_SECRET, $clock );
		$captcha_service = new ArithmeticCaptchaService( $captcha_binding );

		$rate_limiter = new RateLimiter(
			new InMemoryRateLimitStore( $clock ),
			self::TEST_SECRET
		);

		$security = new RequestSecurityMiddleware(
			$cap_guard,
			new HttpsGuard(),
			new OriginGuard( [ self::SITE_URL ] ),
			$form_context_manager,
			$rate_limiter,
			$captcha_binding,
			static function () use ( &$is_active ): bool {
				return $is_active;
			}
		);

		$readiness_gate = new PublicReadinessGate(
			$readiness,
			$settings_repo,
			$maintenance_store,
			$tz_authority
		);

		$routes    = new RouteRegistry(
			$cap_guard,
			static function () use ( &$is_active ): bool {
				return $is_active;
			}
		);
		$registrar = new PublicBookingRoutes(
			$security,
			new PublicCatalogAndSlotsController(
				$security,
				$readiness_gate,
				$services,
				$assignments,
				$terms,
				$availability,
				$form_context_manager
			),
			new PublicHoldsController(
				$security,
				$readiness_gate,
				$holds
			),
			new PublicCaptchaController(
				$security,
				$readiness_gate,
				$captcha_service
			),
			$read_rate_limit,
			$hold_rate_limit,
			$captcha_rate_limit
		);
		$registrar->register_routes( $routes );

		return [
			'db'              => $db,
			'routes'          => $routes,
			'set_active'      => static function ( bool $value ) use ( &$is_active ): void {
				$is_active = $value;
			},
			'set_maintenance' => static function ( bool $value ) use ( &$maintenance ): void {
				$maintenance = $value;
			},
			'set_wp_timezone' => static function ( string $value ) use ( &$wp_timezone ): void {
				$wp_timezone = $value;
			},
		];
	}

	/**
	 * Seeds a complete ready Didar config, active/inactive services with extras, doctors, terms, and horizon slots.
	 *
	 * @param object $db In-memory DB fake.
	 * @return array<string, string>
	 */
	private function seed_ready_catalog_and_slots( object $db ): array {
		$cipher     = new DidarSecretCipher( self::TEST_SECRET );
		$ciphertext = $cipher->encrypt( 'didar-api-secret-xyz', DidarSecretCipher::CURRENT_KEY_VERSION );

		$db->didar_settings = [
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

		$registry            = new ApprovedFixedFieldRegistry();
		$db->didar_field_map = [];
		foreach ( $registry->fixed_definitions() as $definition ) {
			$db->didar_field_map[ $definition->local_key() ] = [
				'local_key'     => $definition->local_key(),
				'didar_key'     => $definition->didar_key(),
				'expected_type' => $definition->expected_type(),
				'is_required'   => 1,
				'verified_at'   => '2030-01-01 00:00:00.000000',
				'created_at'    => '2030-01-01 00:00:00.000000',
				'updated_at'    => '2030-01-01 00:00:00.000000',
			];
		}

		// Two extra field maps: one public/published, one marked private in service schema.
		$db->didar_field_map['extra_notes']          = [
			'local_key'     => 'extra_notes',
			'didar_key'     => 'DealField_999',
			'expected_type' => 'TextBox',
			'is_required'   => 0,
			'verified_at'   => '2030-01-01 00:00:00.000000',
			'created_at'    => '2030-01-01 00:00:00.000000',
			'updated_at'    => '2030-01-01 00:00:00.000000',
		];
		$db->didar_field_map['private_mapped_extra'] = [
			'local_key'     => 'private_mapped_extra',
			'didar_key'     => 'DealField_998',
			'expected_type' => 'TextBox',
			'is_required'   => 0,
			'verified_at'   => '2030-01-01 00:00:00.000000',
			'created_at'    => '2030-01-01 00:00:00.000000',
			'updated_at'    => '2030-01-01 00:00:00.000000',
		];

		$db->scheduling_settings = [
			'settings_id'      => 1,
			'duration_minutes' => 30,
			'day_start'        => '10:00:00',
			'day_end'          => '12:00:00',
			'site_timezone'    => 'Asia/Tehran',
			'revision'         => 1,
			'created_at'       => '2030-01-01 00:00:00.000000',
			'updated_at'       => '2030-01-01 00:00:00.000000',
		];

		$db->terms = [
			'settings_id' => 1,
			'terms_fa'    => 'شرایط رزرو نوبت',
			'terms_ar'    => 'شروط الحجز',
			'terms_en'    => 'Booking terms apply.',
			'created_at'  => '2030-01-01 00:00:00.000000',
			'updated_at'  => '2030-01-01 00:00:00.000000',
		];

		$service_id          = '11111111-1111-4111-8111-111111111111';
		$inactive_service_id = '11111111-1111-4111-8111-222222222222';
		$doctor_id           = '22222222-2222-4222-8222-111111111111';
		$inactive_doctor_id  = '22222222-2222-4222-8222-222222222222';
		$unassigned_doc_id   = '22222222-2222-4222-8222-333333333333';
		$slot_1_id           = '33333333-3333-4333-8333-111111111111';
		$slot_2_id           = '33333333-3333-4333-8333-222222222222';
		$booked_slot_id      = '33333333-3333-4333-8333-333333333333';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure unit test fixture serialization without WP.
		$fields_json = json_encode(
			[
				[
					'key'       => 'extra_notes',
					'type'      => 'text',
					'labels'    => [
						'fa' => 'توضیحات',
						'ar' => 'ملاحظات',
						'en' => 'Notes',
					],
					'required'  => false,
					'is_public' => true,
				],
				[
					'key'       => 'unmapped_extra',
					'type'      => 'text',
					'labels'    => [
						'fa' => 'فیلد نگاشت‌نشده',
						'ar' => 'حقل غير مربوط',
						'en' => 'Unmapped',
					],
					'required'  => false,
					'is_public' => true,
				],
				[
					'key'       => 'private_mapped_extra',
					'type'      => 'text',
					'labels'    => [
						'fa' => 'فیلد خصوصی',
						'ar' => 'حقل خاص',
						'en' => 'Private',
					],
					'required'  => false,
					'is_public' => false,
				],
			]
		);

		$db->services[ Uuid::to_binary( $service_id ) ] = [
			'service_id'  => Uuid::to_binary( $service_id ),
			'name_fa'     => 'ویزیت پوست',
			'name_ar'     => 'استشارة الجلدية',
			'name_en'     => 'Dermatology Visit',
			'is_active'   => 1,
			'gender_rule' => 'any',
			'min_age'     => 18,
			'max_age'     => 70,
			'fields_json' => false !== $fields_json ? $fields_json : '[]',
			'created_at'  => '2030-01-01 00:00:00.000000',
			'updated_at'  => '2030-01-01 00:00:00.000000',
		];

		$db->services[ Uuid::to_binary( $inactive_service_id ) ] = [
			'service_id'  => Uuid::to_binary( $inactive_service_id ),
			'name_fa'     => 'سرویس غیرفعال',
			'name_ar'     => 'خدمة معطلة',
			'name_en'     => 'Inactive Service',
			'is_active'   => 0,
			'gender_rule' => 'any',
			'min_age'     => null,
			'max_age'     => null,
			'fields_json' => '[]',
			'created_at'  => '2030-01-02 00:00:00.000000',
			'updated_at'  => '2030-01-02 00:00:00.000000',
		];

		foreach ( [
			[ $doctor_id, 'دکتر سارا', 'د. سارة', 'Dr. Sara', 1, '2030-01-01 00:00:00.000000' ],
			[ $inactive_doctor_id, 'دکتر غیرفعال', 'د. معطل', 'Dr. Off', 0, '2030-01-02 00:00:00.000000' ],
			[ $unassigned_doc_id, 'دکتر آزاد', 'د. غير معين', 'Dr. Free', 1, '2030-01-03 00:00:00.000000' ],
		] as $doc ) {
			$bin                   = Uuid::to_binary( $doc[0] );
			$db->doctors[ $bin ]   = [
				'doctor_id'  => $bin,
				'name_fa'    => $doc[1],
				'name_ar'    => $doc[2],
				'name_en'    => $doc[3],
				'is_active'  => $doc[4],
				'created_at' => $doc[5],
				'updated_at' => $doc[5],
			];
			$db->revisions[ $bin ] = [
				'doctor_id'           => $bin,
				'revision'            => 1,
				'scheduling_revision' => 1,
				'updated_at'          => $doc[5],
			];
		}

		$db->assignments = [
			[
				'service_id' => Uuid::to_binary( $service_id ),
				'doctor_id'  => Uuid::to_binary( $doctor_id ),
			],
			[
				'service_id' => Uuid::to_binary( $service_id ),
				'doctor_id'  => Uuid::to_binary( $inactive_doctor_id ),
			],
		];

		// 2030-05-01 06:00:00 UTC is 2030-05-01 09:30:00 Asia/Tehran (+03:30).
		// Local 10:00 -> 06:30:00 UTC; 10:30 -> 07:00:00 UTC; 11:00 (booked) -> 07:30:00 UTC.
		$tehran = new DateTimeZone( 'Asia/Tehran' );
		$utc    = new DateTimeZone( 'UTC' );

		$slot_specs = [
			[ $slot_1_id, '2030-05-01', '10:00:00', 1, SlotState::AVAILABLE ],
			[ $slot_2_id, '2030-05-01', '10:30:00', 1, SlotState::AVAILABLE ],
			[ $booked_slot_id, '2030-05-01', '11:00:00', 1, SlotState::BOOKED ],
		];

		foreach ( $slot_specs as $spec ) {
			$start_local = new DateTimeImmutable( $spec[1] . ' ' . $spec[2], $tehran );
			$end_local   = $start_local->modify( '+30 minutes' );
			$slot_bin    = Uuid::to_binary( $spec[0] );

			$db->slots[ $slot_bin ] = [
				'slot_id'             => $slot_bin,
				'doctor_id'           => Uuid::to_binary( $doctor_id ),
				'local_date'          => $spec[1],
				'local_start_time'    => $spec[2],
				'starts_at_utc'       => InstantCodec::format_db_utc( $start_local->setTimezone( $utc ) ),
				'ends_at_utc'         => InstantCodec::format_db_utc( $end_local->setTimezone( $utc ) ),
				'enabled'             => $spec[3],
				'state'               => $spec[4],
				'scheduling_revision' => 1,
				'calendar_revision'   => 1,
				'created_at'          => '2030-01-01 00:00:00.000000',
				'updated_at'          => '2030-01-01 00:00:00.000000',
			];
		}

		return [
			'service_id'           => $service_id,
			'inactive_service_id'  => $inactive_service_id,
			'doctor_id'            => $doctor_id,
			'unassigned_doctor_id' => $unassigned_doc_id,
			'slot_1_id'            => $slot_1_id,
			'slot_2_id'            => $slot_2_id,
		];
	}

	/**
	 * Creates an in-memory QueryableDatabaseConnectionInterface handling catalog, terms, slots, and holds SQL cleanly.
	 *
	 * @param string $utc_now Initial UTC clock string.
	 * @return QueryableDatabaseConnectionInterface
	 */
	private function create_public_db_fake( string $utc_now ): QueryableDatabaseConnectionInterface {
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
			 * Global scheduling settings row.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $scheduling_settings = null;

			/**
			 * Terms row.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $terms = null;

			/**
			 * Services keyed by binary service_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $services = [];

			/**
			 * Doctors keyed by binary doctor_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $doctors = [];

			/**
			 * Calendar revisions keyed by binary doctor_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $revisions = [];

			/**
			 * Assignments list.
			 *
			 * @var array<int, array{service_id:string,doctor_id:string}>
			 */
			public array $assignments = [];

			/**
			 * Doctor slots keyed by binary slot_id.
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
			 * Rollback snapshot.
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
			 * Executes session/transaction statements.
			 *
			 * @param string $sql SQL string.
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

					return true;
				}

				if ( 'ROLLBACK' === $sql ) {
					if ( null !== $this->snapshot ) {
						$this->contexts = $this->snapshot['contexts'];
						$this->holds    = $this->snapshot['holds'];
						$this->slots    = $this->snapshot['slots'];
						$this->snapshot = null;
					}

					return true;
				}

				return true;
			}

			/**
			 * Error suppression toggle.
			 *
			 * @param bool $suppress Suppress flag.
			 * @return bool
			 */
			public function suppress_errors( bool $suppress ): bool {
				unset( $suppress );

				return false;
			}

			/**
			 * Scalar DB query.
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
			 * Parameterized DML execution for hold contexts and slot holds.
			 *
			 * @param string       $sql    SQL query.
			 * @param array<mixed> $params Parameters.
			 * @return int
			 * @throws DatabaseQueryException When simulated constraint triggers.
			 */
			public function execute( string $sql, array $params = [] ): int {
				if ( false !== strpos( $sql, 'SET time_zone =' ) ) {
					$this->session_tz = '+00:00';

					return 0;
				}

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
					if ( false !== strpos( $sql, 'AND `current_slot_id` = ?' ) && $this->contexts[ $ctx_hash ]['current_slot_id'] !== (string) $params[3] ) {
						return 0;
					}

					$this->contexts[ $ctx_hash ]['current_slot_id'] = $new_slot_id;
					$this->contexts[ $ctx_hash ]['updated_at']      = $updated_at;

					return 1;
				}

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_slot_holds`' ) ) {
					$slot_id   = (string) $params[0];
					$ctx_hash  = (string) $params[1];
					$tok_hash  = (string) $params[2];
					$issued    = (string) $params[3];
					$base_time = (string) $params[4];
					$minutes   = (int) $params[5];

					if ( isset( $this->holds[ $slot_id ] ) ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test constraint error.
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
					if ( $row['context_hash'] !== $ctx_hash || $row['hold_token_hash'] !== $old_tok_hash || $row['expires_at'] <= $expiry_cutoff ) {
						return 0;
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

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_slot_holds`' ) && false !== strpos( $sql, 'AND `hold_token_hash` = ?' ) ) {
					$slot_id  = (string) $params[0];
					$ctx_hash = (string) $params[1];
					$tok_hash = (string) $params[2];
					if ( isset( $this->holds[ $slot_id ] ) && $this->holds[ $slot_id ]['context_hash'] === $ctx_hash && $this->holds[ $slot_id ]['hold_token_hash'] === $tok_hash ) {
						unset( $this->holds[ $slot_id ] );

						return 1;
					}

					return 0;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_slot_holds`' ) && false !== strpos( $sql, 'AND `expires_at` <= ?' ) ) {
					$slot_id  = (string) $params[0];
					$ctx_hash = (string) $params[1];
					$cutoff   = (string) $params[2];
					if ( isset( $this->holds[ $slot_id ] ) && $this->holds[ $slot_id ]['context_hash'] === $ctx_hash && $this->holds[ $slot_id ]['expires_at'] <= $cutoff ) {
						unset( $this->holds[ $slot_id ] );

						return 1;
					}

					return 0;
				}

				return 0;
			}

			/**
			 * Executes SELECT queries for catalog, terms, scheduling, slots, and holds.
			 *
			 * @param string       $sql    SQL query.
			 * @param array<mixed> $params Query parameters.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_rows( string $sql, array $params = [] ): array {
				if ( false !== strpos( $sql, 'FROM `wp_mc_didar_settings`' ) ) {
					return null !== $this->didar_settings ? [ $this->didar_settings ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_didar_field_map` WHERE `local_key` = ?' ) ) {
					$local_key = (string) $params[0];

					return isset( $this->didar_field_map[ $local_key ] ) ? [ $this->didar_field_map[ $local_key ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_didar_field_map`' ) ) {
					return array_values( $this->didar_field_map );
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_scheduling_settings`' ) ) {
					return null !== $this->scheduling_settings ? [ $this->scheduling_settings ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_booking_terms_settings`' ) ) {
					return null !== $this->terms ? [ $this->terms ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_services` WHERE `is_active` = 1' ) ) {
					return array_values(
						array_filter(
							$this->services,
							static function ( array $row ): bool {
								return 1 === (int) $row['is_active'];
							}
						)
					);
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_services` WHERE `service_id` = ?' ) ) {
					$service_id = (string) $params[0];

					return isset( $this->services[ $service_id ] ) ? [ $this->services[ $service_id ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctors` d INNER JOIN `wp_mc_service_doctors` sd' ) ) {
					$service_id = (string) $params[0];
					if ( ! isset( $this->services[ $service_id ] ) || 1 !== (int) $this->services[ $service_id ]['is_active'] ) {
						return [];
					}
					$rows = [];
					foreach ( $this->assignments as $pair ) {
						if ( $pair['service_id'] === $service_id && isset( $this->doctors[ $pair['doctor_id'] ] ) && 1 === (int) $this->doctors[ $pair['doctor_id'] ]['is_active'] ) {
							$rows[] = $this->doctors[ $pair['doctor_id'] ];
						}
					}

					return $rows;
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

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctors` WHERE `doctor_id` = ?' ) ) {
					$doctor_id = (string) $params[0];

					return isset( $this->doctors[ $doctor_id ] ) ? [ $this->doctors[ $doctor_id ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_calendar_revisions` WHERE `doctor_id` = ?' ) ) {
					$doctor_id = (string) $params[0];

					return isset( $this->revisions[ $doctor_id ] ) ? [ $this->revisions[ $doctor_id ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `doctor_id` = ? AND `local_date` BETWEEN' ) ) {
					$doctor_id = (string) $params[0];
					$start     = (string) $params[1];
					$end       = (string) $params[2];
					$state     = (string) $params[3];
					$utc_min   = (string) $params[4];

					$rows = [];
					foreach ( $this->slots as $slot ) {
						if (
							$slot['doctor_id'] === $doctor_id
							&& $slot['local_date'] >= $start
							&& $slot['local_date'] <= $end
							&& 1 === (int) $slot['enabled']
							&& $slot['state'] === $state
							&& $slot['starts_at_utc'] > $utc_min
						) {
							$rows[] = $slot;
						}
					}

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_slot_holds` WHERE `slot_id` IN' ) && false !== strpos( $sql, 'AND `expires_at` >' ) ) {
					$cutoff = false !== strpos( $sql, 'UTC_TIMESTAMP(6)' ) ? $this->utc_now : (string) end( $params );
					$rows   = [];
					foreach ( $this->holds as $slot_id => $hold ) {
						if ( in_array( $slot_id, $params, true ) && $hold['expires_at'] > $cutoff ) {
							$rows[] = [ 'slot_id' => $slot_id ];
						}
					}

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_hold_contexts` WHERE `context_hash` = ? FOR UPDATE' ) ) {
					$ctx_hash = (string) $params[0];

					return isset( $this->contexts[ $ctx_hash ] ) ? [ $this->contexts[ $ctx_hash ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `slot_id` IN' ) && false !== strpos( $sql, 'FOR UPDATE' ) ) {
					$rows = [];
					foreach ( $params as $slot_id ) {
						if ( isset( $this->slots[ (string) $slot_id ] ) ) {
							$rows[] = $this->slots[ (string) $slot_id ];
						}
					}

					return $rows;
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_slot_holds` WHERE `slot_id` IN' ) && false !== strpos( $sql, 'FOR UPDATE' ) ) {
					$rows = [];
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

				return [];
			}
		};
	}

	/**
	 * Builds a lightweight WP_REST_Request-compatible object for JSON payload testing.
	 *
	 * @param string               $method      HTTP method.
	 * @param array<string,string> $headers     HTTP headers.
	 * @param array<string,mixed>  $json_params Parsed JSON body params.
	 * @return object
	 */
	private function create_json_rest_request( string $method, array $headers, array $json_params ): object {
		return new class( $method, $headers, $json_params ) {

			/**
			 * HTTP method.
			 *
			 * @var string
			 */
			private string $method;

			/**
			 * Request headers.
			 *
			 * @var array<string, string>
			 */
			private array $headers;

			/**
			 * Parsed JSON body params.
			 *
			 * @var array<string, mixed>
			 */
			private array $json_params;

			/**
			 * Constructor.
			 *
			 * @param string               $method      HTTP method.
			 * @param array<string,string> $headers     HTTP headers.
			 * @param array<string,mixed>  $json_params JSON body params.
			 */
			public function __construct( string $method, array $headers, array $json_params ) {
				$this->method      = $method;
				$this->headers     = $headers;
				$this->json_params = $json_params;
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
			 * Returns headers keyed cleanly for WP_REST_Request normalization.
			 *
			 * @return array<string, string>
			 */
			public function get_headers(): array {
				return $this->headers;
			}

			/**
			 * Returns merged params.
			 *
			 * @return array<string, mixed>
			 */
			public function get_params(): array {
				return $this->json_params;
			}

			/**
			 * Returns JSON body params.
			 *
			 * @return array<string, mixed>
			 */
			public function get_json_params(): array {
				return $this->json_params;
			}

			/**
			 * Returns empty URL params.
			 *
			 * @return array<string, mixed>
			 */
			public function get_url_params(): array {
				return [];
			}
		};
	}

	/**
	 * Encodes test data safely with wp_json_encode or native json_encode.
	 *
	 * @param mixed $data Data to encode.
	 * @return string
	 */
	private function encode_json( $data ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure unit test fallback when WP is unloaded.
		$encoded = function_exists( 'wp_json_encode' ) ? wp_json_encode( $data ) : json_encode( $data );

		return is_string( $encoded ) ? $encoded : '';
	}
}
