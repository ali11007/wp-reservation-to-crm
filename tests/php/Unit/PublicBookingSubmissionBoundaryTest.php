<?php
/**
 * Unit tests for IMP-049 POST /bookings REST boundary contracts, security controls, and safe outcomes.
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Booking\Availability\PublicAvailabilityService;
use MahanClinic\Booking\Booking\BookingApplicationService;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Booking\Catalog\ExtraFieldMappingCheckerInterface;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentRepository;
use MahanClinic\Booking\Booking\Catalog\ServiceDoctorAssignmentService;
use MahanClinic\Booking\Booking\Catalog\ServiceDomainService;
use MahanClinic\Booking\Booking\Catalog\ServiceRepository;
use MahanClinic\Booking\Booking\Scheduling\SchedulingMaintenanceStore;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRepository;
use MahanClinic\Booking\Booking\Slots\BookingCommitService;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\HoldContextRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Booking\Slots\SlotHoldService;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Booking\Terms\BookingTermsRepository;
use MahanClinic\Booking\Booking\Terms\BookingTermsService;
use MahanClinic\Booking\Booking\Validation\PublicBookingDetailsValidator;
use MahanClinic\Booking\Captcha\ArithmeticCaptchaService;
use MahanClinic\Booking\Didar\Adapter\CreateDealResult;
use MahanClinic\Booking\Didar\Adapter\DidarOutcomeReason;
use MahanClinic\Booking\Didar\Adapter\FindPersonResult;
use MahanClinic\Booking\Didar\Adapter\MockDidarAdapter;
use MahanClinic\Booking\Didar\Deal\DealPayloadMapper;
use MahanClinic\Booking\Didar\FieldMap\ApprovedFixedFieldRegistry;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapRepository;
use MahanClinic\Booking\Didar\FieldMap\IntegrationReadinessEvaluator;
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
use MahanClinic\Booking\PublicApi\Controller\PublicBookingsController;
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
use RuntimeException;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies POST /bookings registration, CSRF/Origin/cookie/form-token/rate-limit gates, strict DTO schema allowlisting,
 * readiness gating, single-use CAPTCHA & one-in-flight commit behavior, safe outcomes, and zero CRM data leakage.
 */
final class PublicBookingSubmissionBoundaryTest extends TestCase {

	/**
	 * Deterministic secret for Didar cipher, HMAC tokens, and incident encryption.
	 *
	 * @var string
	 */
	private const TEST_SECRET = 'imp-049-public-booking-boundary-secret';

	/**
	 * Canonical HTTPS site URL for Origin checks.
	 *
	 * @var string
	 */
	private const SITE_URL = 'https://clinic.example';

	/**
	 * Verifies POST /bookings registration contract plus HTTPS, Origin, context/token, inactive-plugin,
	 * readiness/maintenance/timezone gating, and per-route rate limiting without calling Didar.
	 */
	public function test_route_contract_security_gates_and_rate_limiting(): void {
		$harness = $this->create_harness(
			'2030-05-01 06:00:00.000000',
			new RateLimitRule( 'public_booking', 2, 60, RateLimitRule::KEY_IP_AND_CONTEXT )
		);
		$seeded  = $this->seed_ready_environment( $harness['db'] );

		$routes = $harness['routes']->get_routes();
		$paths  = array_map(
			static function ( RouteDefinition $route ): string {
				$methods = (array) $route->methods();
				sort( $methods );

				return implode( ',', $methods ) . ' ' . RouteRegistry::REST_NAMESPACE . $route->route();
			},
			$routes
		);

		$this->assertContains( 'POST mahan-clinic/v1/bookings', $paths );
		$booking_route = $this->find_route( $harness['routes'], 'POST', '/bookings' );
		$this->assertFalse( $booking_route->is_admin() );

		$session = $this->bootstrap_session( $harness['routes'], '198.51.100.10' );
		$payload = $this->build_rest_booking_payload( $seeded, 'hold-dummy', 'challenge-dummy', '17' );

		// 1. Plain HTTP rejected.
		$http_err = $this->dispatch_json(
			$harness['routes'],
			'POST',
			'/bookings',
			false,
			[
				'Origin'                              => self::SITE_URL,
				FormContextManager::FORM_TOKEN_HEADER => $session['form_token'],
			],
			$session['cookie'],
			$payload,
			'198.51.100.10'
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $http_err );
		$this->assertSame( 'mc_https_required', $http_err->code() );
		$this->assertSame( 403, $http_err->status() );

		// 2. Cross-origin Origin rejected.
		$origin_err = $this->dispatch_json(
			$harness['routes'],
			'POST',
			'/bookings',
			true,
			[
				'Origin'                              => 'https://evil.example',
				FormContextManager::FORM_TOKEN_HEADER => $session['form_token'],
			],
			$session['cookie'],
			$payload,
			'198.51.100.10'
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $origin_err );
		$this->assertSame( 'mc_origin_forbidden', $origin_err->code() );
		$this->assertSame( 403, $origin_err->status() );

		// 3. Missing context cookie and invalid form token rejected.
		$no_cookie = $this->dispatch_json(
			$harness['routes'],
			'POST',
			'/bookings',
			true,
			[
				'Origin'                              => self::SITE_URL,
				FormContextManager::FORM_TOKEN_HEADER => $session['form_token'],
			],
			null,
			$payload,
			'198.51.100.10'
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $no_cookie );
		$this->assertSame( 'mc_context_invalid', $no_cookie->code() );
		$this->assertSame( 403, $no_cookie->status() );

		$bad_token = $this->dispatch_json(
			$harness['routes'],
			'POST',
			'/bookings',
			true,
			[
				'Origin'                              => self::SITE_URL,
				FormContextManager::FORM_TOKEN_HEADER => 'forged-form-token',
			],
			$session['cookie'],
			$payload,
			'198.51.100.10'
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $bad_token );
		$this->assertSame( 'mc_form_token_invalid', $bad_token->code() );
		$this->assertSame( 403, $bad_token->status() );

		// 4. Readiness, maintenance mode, and timezone mismatch gates return 503 (use distinct IPs to avoid consuming RL bucket).
		$harness['db']->didar_settings['is_enabled'] = 0;
		$disabled_err                                = $this->dispatch_json(
			$harness['routes'],
			'POST',
			'/bookings',
			true,
			[
				'Origin'                              => self::SITE_URL,
				FormContextManager::FORM_TOKEN_HEADER => $session['form_token'],
			],
			$session['cookie'],
			$payload,
			'198.51.100.11'
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $disabled_err );
		$this->assertSame( 'booking_unavailable', $disabled_err->code() );
		$this->assertSame( 503, $disabled_err->status() );
		$harness['db']->didar_settings['is_enabled'] = 1;

		$harness['set_maintenance']( true );
		$maint_err = $this->dispatch_json(
			$harness['routes'],
			'POST',
			'/bookings',
			true,
			[
				'Origin'                              => self::SITE_URL,
				FormContextManager::FORM_TOKEN_HEADER => $session['form_token'],
			],
			$session['cookie'],
			$payload,
			'198.51.100.12'
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $maint_err );
		$this->assertSame( 'scheduling_maintenance_mode', $maint_err->code() );
		$this->assertSame( 503, $maint_err->status() );
		$harness['set_maintenance']( false );

		$harness['set_wp_timezone']( 'Europe/London' );
		$tz_err = $this->dispatch_json(
			$harness['routes'],
			'POST',
			'/bookings',
			true,
			[
				'Origin'                              => self::SITE_URL,
				FormContextManager::FORM_TOKEN_HEADER => $session['form_token'],
			],
			$session['cookie'],
			$payload,
			'198.51.100.13'
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $tz_err );
		$this->assertSame( 'timezone_configuration_required', $tz_err->code() );
		$this->assertSame( 503, $tz_err->status() );
		$harness['set_wp_timezone']( 'Asia/Tehran' );

		// 5. Third authenticated booking request exceeds rate limit (2 per 60s) -> 429 rate_limited.
		$session_rl = $this->bootstrap_session( $harness['routes'], '198.51.100.25' );
		for ( $i = 0; $i < 2; $i++ ) {
			$attempt = $this->dispatch_json(
				$harness['routes'],
				'POST',
				'/bookings',
				true,
				[
					'Origin'                              => self::SITE_URL,
					FormContextManager::FORM_TOKEN_HEADER => $session_rl['form_token'],
				],
				$session_rl['cookie'],
				$payload,
				'198.51.100.25'
			);
			$this->assertInstanceOf( SafeErrorEnvelope::class, $attempt );
			$this->assertSame( 'captcha_invalid', $attempt->code() );
		}

		$rate_limited = $this->dispatch_json(
			$harness['routes'],
			'POST',
			'/bookings',
			true,
			[
				'Origin'                              => self::SITE_URL,
				FormContextManager::FORM_TOKEN_HEADER => $session_rl['form_token'],
			],
			$session_rl['cookie'],
			$payload,
			'198.51.100.25'
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $rate_limited );
		$this->assertSame( 'rate_limited', $rate_limited->code() );
		$this->assertSame( 429, $rate_limited->status() );

		// 6. Inactive plugin blocks booking requests with 503 mc_plugin_inactive.
		$harness['set_active']( false );
		$inactive = $this->dispatch_json(
			$harness['routes'],
			'POST',
			'/bookings',
			true,
			[
				'Origin'                              => self::SITE_URL,
				FormContextManager::FORM_TOKEN_HEADER => $session['form_token'],
			],
			$session['cookie'],
			$payload,
			'198.51.100.10'
		);
		$this->assertFalse( $inactive );
		$this->assertSame( [], $harness['adapter']->recorded_calls() );
	}

	/**
	 * Verifies strict request shape enforcement rejecting unexpected top-level or nested keys without touching CAPTCHA or Didar.
	 */
	public function test_post_bookings_rejects_undocumented_keys_and_malformed_nested_shapes(): void {
		$harness = $this->create_harness();
		$seeded  = $this->seed_ready_environment( $harness['db'] );
		$session = $this->bootstrap_session( $harness['routes'], '198.51.100.30' );
		$hold    = $this->acquire_hold( $harness['routes'], $session, $seeded['slot_1_id'], $seeded['doctor_id'], $seeded['service_id'], '198.51.100.30' );
		$captcha = $this->issue_captcha( $harness['routes'], $session, 'en', '198.51.100.30' );

		$bad_payloads = [
			array_merge(
				$this->build_rest_booking_payload( $seeded, $hold['holdId'], $captcha['challengeId'], '17' ),
				[ 'SourceId' => 'forbidden-source' ]
			),
			array_merge(
				$this->build_rest_booking_payload( $seeded, $hold['holdId'], $captcha['challengeId'], '17' ),
				[
					'customer' => [
						'firstName' => 'Sara',
						'lastName'  => 'Ahmadi',
						'mobile'    => '+989121234567',
						'age'       => 30,
						'gender'    => 'female',
						'owner_id'  => 'sneaky-crm-override',
					],
				]
			),
			array_merge(
				$this->build_rest_booking_payload( $seeded, $hold['holdId'], $captcha['challengeId'], '17' ),
				[
					'captcha' => [
						'challengeId'     => $captcha['challengeId'],
						'answer'          => '17',
						'expected_answer' => '17',
					],
				]
			),
		];

		foreach ( $bad_payloads as $bad_payload ) {
			$err = $this->dispatch_json(
				$harness['routes'],
				'POST',
				'/bookings',
				true,
				[
					'Origin'                              => self::SITE_URL,
					FormContextManager::FORM_TOKEN_HEADER => $session['form_token'],
				],
				$session['cookie'],
				$bad_payload,
				'198.51.100.30'
			);
			$this->assertInstanceOf( SafeErrorEnvelope::class, $err );
			$this->assertSame( 'validation_error', $err->code() );
			$this->assertSame( 400, $err->status() );
		}

		// CAPTCHA remained unconsumed because shape rejection happened first -> clean submission still succeeds!
		$harness['adapter']
			->queue_find_person_result( FindPersonResult::one( 'person-after-shape-check' ) )
			->queue_create_deal_result( CreateDealResult::created( 'deal-after-shape-check' ) );

		$valid_res = $this->dispatch_json(
			$harness['routes'],
			'POST',
			'/bookings',
			true,
			[
				'Origin'                              => self::SITE_URL,
				FormContextManager::FORM_TOKEN_HEADER => $session['form_token'],
			],
			$session['cookie'],
			$this->build_rest_booking_payload( $seeded, $hold['holdId'], $captcha['challengeId'], '17' ),
			'198.51.100.30'
		);
		$this->assertInstanceOf( PublicRestResponse::class, $valid_res );
		$this->assertSame( 200, $valid_res->status() );
		$this->assertSame( 'booked', $valid_res->data()['submission'] );
	}

	/**
	 * Verifies booked outcome envelope emits no raw CRM IDs/keys/errors or customer PII, including local DB outage resilience.
	 */
	public function test_booked_outcome_envelope_and_no_raw_crm_or_customer_leak(): void {
		$harness = $this->create_harness( '2030-05-01 06:00:00.000000', null, true );
		$seeded  = $this->seed_ready_environment( $harness['db'] );
		$session = $this->bootstrap_session( $harness['routes'], '198.51.100.40' );
		$hold    = $this->acquire_hold( $harness['routes'], $session, $seeded['slot_1_id'], $seeded['doctor_id'], $seeded['service_id'], '198.51.100.40' );
		$captcha = $this->issue_captcha( $harness['routes'], $session, 'en', '198.51.100.40' );

		$harness['adapter']
			->queue_find_person_result( FindPersonResult::one( 'secret-person-999' ) )
			->queue_create_deal_result( CreateDealResult::created( 'secret-deal-888' ) );

		$res = $this->dispatch_json(
			$harness['routes'],
			'POST',
			'/bookings',
			true,
			[
				'Origin'                              => self::SITE_URL,
				FormContextManager::FORM_TOKEN_HEADER => $session['form_token'],
			],
			$session['cookie'],
			$this->build_rest_booking_payload( $seeded, $hold['holdId'], $captcha['challengeId'], '17' ),
			'198.51.100.40'
		);

		$this->assertInstanceOf( PublicRestResponse::class, $res );
		$this->assertSame( 200, $res->status() );
		$this->assertSame( 'no-store, private', $res->headers()['Cache-Control'] );
		$data = $res->data();
		$this->assertSame( 'booked', $data['submission'] );
		$this->assertArrayHasKey( 'message', $data );
		$this->assertCount( 2, $data );

		$encoded = $this->encode_json( $data );
		$this->assertStringNotContainsString( 'secret-person-999', $encoded );
		$this->assertStringNotContainsString( 'secret-deal-888', $encoded );
		$this->assertStringNotContainsString( 'didar-api-secret-xyz', $encoded );
		$this->assertStringNotContainsString( '+989121234567', $encoded );
		$this->assertStringNotContainsString( 'Sara', $encoded );
		$this->assertStringNotContainsString( 'Ahmadi', $encoded );

		// Confirmed Deal during local finalization outage still emits 200 booked.
		$session_2 = $this->bootstrap_session( $harness['routes'], '198.51.100.41' );
		$hold_2    = $this->acquire_hold( $harness['routes'], $session_2, $seeded['slot_2_id'], $seeded['doctor_id'], $seeded['service_id'], '198.51.100.41' );
		$captcha_2 = $this->issue_captcha( $harness['routes'], $session_2, 'en', '198.51.100.41' );

		$harness['adapter']
			->queue_find_person_result( FindPersonResult::one( 'person-outage' ) )
			->queue_create_deal_result( CreateDealResult::created( 'deal-outage' ) );
		$harness['db']->fail_booked_update = true;

		$outage_payload           = $this->build_rest_booking_payload( $seeded, $hold_2['holdId'], $captcha_2['challengeId'], '17' );
		$outage_payload['slotId'] = $seeded['slot_2_id'];

		$outage_res = $this->dispatch_json(
			$harness['routes'],
			'POST',
			'/bookings',
			true,
			[
				'Origin'                              => self::SITE_URL,
				FormContextManager::FORM_TOKEN_HEADER => $session_2['form_token'],
			],
			$session_2['cookie'],
			$outage_payload,
			'198.51.100.41'
		);
		$this->assertInstanceOf( PublicRestResponse::class, $outage_res );
		$this->assertSame( 200, $outage_res->status() );
		$this->assertSame( 'booked', $outage_res->data()['submission'] );
	}

	/**
	 * Verifies single-use CAPTCHA replay protection, validation errors, hold_expired, and one-in-flight/slot_unavailable outcomes.
	 */
	public function test_captcha_replay_validation_hold_expiry_and_one_in_flight_commit_protection(): void {
		$harness = $this->create_harness( '2030-05-01 06:00:00.000000' );
		$seeded  = $this->seed_ready_environment( $harness['db'] );
		$session = $this->bootstrap_session( $harness['routes'], '198.51.100.50' );
		$hold    = $this->acquire_hold( $harness['routes'], $session, $seeded['slot_1_id'], $seeded['doctor_id'], $seeded['service_id'], '198.51.100.50' );

		// 1. Validation error emits 400 validation_error with safe field keys only (no CRM call).
		$captcha_1                    = $this->issue_captcha( $harness['routes'], $session, 'en', '198.51.100.50' );
		$bad_details                  = $this->build_rest_booking_payload( $seeded, $hold['holdId'], $captcha_1['challengeId'], '17' );
		$bad_details['customer']      = [
			'firstName' => 'Sara',
			'lastName'  => 'Ahmadi',
			'mobile'    => 'invalid-phone',
			'age'       => 12,
			'gender'    => 'female',
			'extras'    => [],
		];
		$bad_details['termsAccepted'] = false;

		$val_err = $this->dispatch_json(
			$harness['routes'],
			'POST',
			'/bookings',
			true,
			[
				'Origin'                              => self::SITE_URL,
				FormContextManager::FORM_TOKEN_HEADER => $session['form_token'],
			],
			$session['cookie'],
			$bad_details,
			'198.51.100.50'
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $val_err );
		$this->assertSame( 'validation_error', $val_err->code() );
		$this->assertSame( 400, $val_err->status() );
		$this->assertArrayHasKey( 'fields', $val_err->data() );
		$this->assertArrayHasKey( 'age', $val_err->data()['fields'] );
		$this->assertArrayHasKey( 'terms_accepted', $val_err->data()['fields'] );
		$this->assertArrayNotHasKey( 'mobile', $val_err->data()['fields'] );
		$this->assertStringNotContainsString( 'invalid-phone', $this->encode_json( $val_err->to_array() ) );

		// 2. Replaying consumed CAPTCHA fails with 400 captcha_invalid without calling Didar.
		$replay_err = $this->dispatch_json(
			$harness['routes'],
			'POST',
			'/bookings',
			true,
			[
				'Origin'                              => self::SITE_URL,
				FormContextManager::FORM_TOKEN_HEADER => $session['form_token'],
			],
			$session['cookie'],
			$this->build_rest_booking_payload( $seeded, $hold['holdId'], $captcha_1['challengeId'], '17' ),
			'198.51.100.50'
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $replay_err );
		$this->assertSame( 'captcha_invalid', $replay_err->code() );
		$this->assertSame( 400, $replay_err->status() );

		// 3. Mismatched / forged holdId returns 409 hold_expired without consuming Didar calls.
		$captcha_wrong_hold = $this->issue_captcha( $harness['routes'], $session, 'en', '198.51.100.50' );
		$wrong_hold         = $this->dispatch_json(
			$harness['routes'],
			'POST',
			'/bookings',
			true,
			[
				'Origin'                              => self::SITE_URL,
				FormContextManager::FORM_TOKEN_HEADER => $session['form_token'],
			],
			$session['cookie'],
			$this->build_rest_booking_payload( $seeded, 'wrong-hold-token', $captcha_wrong_hold['challengeId'], '17' ),
			'198.51.100.50'
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $wrong_hold );
		$this->assertSame( 'hold_expired', $wrong_hold->code() );
		$this->assertSame( 409, $wrong_hold->status() );

		// 4. Concurrent in-flight booking_in_progress on slot 1 rejects duplicate submission with 409 slot_unavailable.
		$captcha_2                                  = $this->issue_captcha( $harness['routes'], $session, 'en', '198.51.100.50' );
		$slot_bin                                   = Uuid::to_binary( $seeded['slot_1_id'] );
		$harness['db']->slots[ $slot_bin ]['state'] = SlotState::BOOKING_IN_PROGRESS;
		$harness['db']->slots[ $slot_bin ]['commit_token_hash'] = hash( 'sha256', 'active-in-flight-commit-token', true );
		$harness['db']->slots[ $slot_bin ]['commit_started_at'] = '2030-05-01 06:00:00.000000';
		$harness['db']->slots[ $slot_bin ]['commit_expires_at'] = '2030-05-01 06:02:00.000000';
		$in_flight_err = $this->dispatch_json(
			$harness['routes'],
			'POST',
			'/bookings',
			true,
			[
				'Origin'                              => self::SITE_URL,
				FormContextManager::FORM_TOKEN_HEADER => $session['form_token'],
			],
			$session['cookie'],
			$this->build_rest_booking_payload( $seeded, $hold['holdId'], $captcha_2['challengeId'], '17' ),
			'198.51.100.50'
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $in_flight_err );
		$this->assertSame( 'slot_unavailable', $in_flight_err->code() );
		$this->assertSame( 409, $in_flight_err->status() );
		$this->assertSame( [], $harness['adapter']->recorded_calls() );
	}

	/**
	 * Verifies Didar unavailability releases the commit lease safely, logs no unredacted secret, and emits didar_unavailable 503.
	 */
	public function test_didar_unavailable_and_internal_safe_outcomes(): void {
		$harness = $this->create_harness( '2030-05-01 06:00:00.000000', null, true );
		$seeded  = $this->seed_ready_environment( $harness['db'] );
		$session = $this->bootstrap_session( $harness['routes'], '198.51.100.60' );
		$hold    = $this->acquire_hold( $harness['routes'], $session, $seeded['slot_1_id'], $seeded['doctor_id'], $seeded['service_id'], '198.51.100.60' );
		$captcha = $this->issue_captcha( $harness['routes'], $session, 'en', '198.51.100.60' );

		$harness['adapter']->queue_find_person_result(
			FindPersonResult::failure( DidarOutcomeReason::REQUEST_FAILED )
		);

		$didar_err = $this->dispatch_json(
			$harness['routes'],
			'POST',
			'/bookings',
			true,
			[
				'Origin'                              => self::SITE_URL,
				FormContextManager::FORM_TOKEN_HEADER => $session['form_token'],
			],
			$session['cookie'],
			$this->build_rest_booking_payload( $seeded, $hold['holdId'], $captcha['challengeId'], '17' ),
			'198.51.100.60'
		);

		$this->assertInstanceOf( SafeErrorEnvelope::class, $didar_err );
		$this->assertSame( 'didar_unavailable', $didar_err->code() );
		$this->assertSame( 503, $didar_err->status() );

		$encoded_err = $this->encode_json( $didar_err->to_array() );
		$this->assertStringNotContainsString( 'leaked-api-key', $encoded_err );
		$this->assertStringNotContainsString( '+989121234567', $encoded_err );

		// Commit lease released slot 1 back to available while no stale hold remains, allowing fresh hold + retry with new CAPTCHA.
		$slot_bin = Uuid::to_binary( $seeded['slot_1_id'] );
		$this->assertSame( SlotState::AVAILABLE, $harness['db']->slots[ $slot_bin ]['state'] );
		$this->assertArrayNotHasKey( $slot_bin, $harness['db']->holds );

		// Re-acquire hold + fresh CAPTCHA and retry booking successfully.
		$hold_retry = $this->acquire_hold( $harness['routes'], $session, $seeded['slot_1_id'], $seeded['doctor_id'], $seeded['service_id'], '198.51.100.60' );
		$captcha_2  = $this->issue_captcha( $harness['routes'], $session, 'en', '198.51.100.60' );
		$harness['adapter']
			->queue_find_person_result( FindPersonResult::one( 'person-retry' ) )
			->queue_create_deal_result( CreateDealResult::created( 'deal-retry' ) );

		$retry_ok = $this->dispatch_json(
			$harness['routes'],
			'POST',
			'/bookings',
			true,
			[
				'Origin'                              => self::SITE_URL,
				FormContextManager::FORM_TOKEN_HEADER => $session['form_token'],
			],
			$session['cookie'],
			$this->build_rest_booking_payload( $seeded, $hold_retry['holdId'], $captcha_2['challengeId'], '17' ),
			'198.51.100.60'
		);
		$this->assertInstanceOf( PublicRestResponse::class, $retry_ok );
		$this->assertSame( 200, $retry_ok->status() );
		$this->assertSame( 'booked', $retry_ok->data()['submission'] );
		$this->assertSame( SlotState::BOOKED, $harness['db']->slots[ $slot_bin ]['state'] );

		// Verify controller wrap also emits safe 500 internal_error when underlying DB read throws unexpected exception with secrets.
		$session_3                              = $this->bootstrap_session( $harness['routes'], '198.51.100.61' );
		$harness['db']->throw_on_service_lookup = true;
		$internal_err                           = $this->dispatch_json(
			$harness['routes'],
			'POST',
			'/bookings',
			true,
			[
				'Origin'                              => self::SITE_URL,
				FormContextManager::FORM_TOKEN_HEADER => $session_3['form_token'],
			],
			$session_3['cookie'],
			$this->build_rest_booking_payload( $seeded, 'any-hold', 'any-challenge', '17' ),
			'198.51.100.61'
		);
		$this->assertInstanceOf( SafeErrorEnvelope::class, $internal_err );
		$this->assertSame( 'internal_error', $internal_err->code() );
		$this->assertSame( 500, $internal_err->status() );
		$this->assertStringNotContainsString( 'secret-db-dsn', $internal_err->message() );
	}

	/**
	 * Builds a complete rest-schema.md style POST /bookings payload.
	 *
	 * @param array<string, string> $seeded       Seeded UUIDs.
	 * @param string                $hold_id      Opaque hold token.
	 * @param string                $challenge_id CAPTCHA challenge ID.
	 * @param string                $answer       CAPTCHA answer.
	 * @return array<string, mixed>
	 */
	private function build_rest_booking_payload(
		array $seeded,
		string $hold_id,
		string $challenge_id,
		string $answer
	): array {
		return [
			'serviceId'                  => $seeded['service_id'],
			'doctorId'                   => $seeded['doctor_id'],
			'slotId'                     => $seeded['slot_1_id'],
			'holdId'                     => $hold_id,
			'expectedSchedulingRevision' => 1,
			'locale'                     => 'en',
			'customer'                   => [
				'firstName' => 'Sara',
				'lastName'  => 'Ahmadi',
				'mobile'    => '+989121234567',
				'age'       => 30,
				'gender'    => 'female',
				'extras'    => [],
			],
			'captcha'                    => [
				'challengeId' => $challenge_id,
				'answer'      => $answer,
			],
			'termsAccepted'              => true,
		];
	}

	/**
	 * Bootstraps an HTTPS cookie session + form token via GET /services.
	 *
	 * @param RouteRegistry $routes Route registry.
	 * @param string        $ip     Client IP.
	 * @return array{cookie:string,form_token:string}
	 */
	private function bootstrap_session( RouteRegistry $routes, string $ip ): array {
		$res = $this->dispatch_security_request(
			$routes,
			'GET',
			'/services',
			SecurityRequest::create( 'GET', true, [ 'Origin' => self::SITE_URL ], [], [], $ip )
		);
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
	 * Acquires a hold on a slot via POST /holds.
	 *
	 * @param RouteRegistry         $routes     Route registry.
	 * @param array<string, string> $session    Bootstrapped cookie & form token.
	 * @param string                $slot_id    Slot UUID.
	 * @param string                $doctor_id  Doctor UUID.
	 * @param string                $service_id Service UUID.
	 * @param string                $ip         Client IP.
	 * @return array<string, mixed>
	 */
	private function acquire_hold(
		RouteRegistry $routes,
		array $session,
		string $slot_id,
		string $doctor_id,
		string $service_id,
		string $ip
	): array {
		$res = $this->dispatch_security_request(
			$routes,
			'POST',
			'/holds',
			SecurityRequest::create(
				'POST',
				true,
				[
					'Origin'                              => self::SITE_URL,
					FormContextManager::FORM_TOKEN_HEADER => $session['form_token'],
				],
				[ FormContextManager::COOKIE_NAME => $session['cookie'] ],
				[
					'slotId'    => $slot_id,
					'doctorId'  => $doctor_id,
					'serviceId' => $service_id,
				],
				$ip
			)
		);
		$this->assertInstanceOf( PublicRestResponse::class, $res );

		return $res->data();
	}

	/**
	 * Issues a localized arithmetic CAPTCHA challenge via POST /captcha.
	 *
	 * @param RouteRegistry         $routes  Route registry.
	 * @param array<string, string> $session Bootstrapped cookie & form token.
	 * @param string                $locale  Locale code.
	 * @param string                $ip      Client IP.
	 * @return array<string, mixed>
	 */
	private function issue_captcha(
		RouteRegistry $routes,
		array $session,
		string $locale,
		string $ip
	): array {
		$res = $this->dispatch_security_request(
			$routes,
			'POST',
			'/captcha',
			SecurityRequest::create(
				'POST',
				true,
				[
					'Origin'                              => self::SITE_URL,
					FormContextManager::FORM_TOKEN_HEADER => $session['form_token'],
				],
				[ FormContextManager::COOKIE_NAME => $session['cookie'] ],
				[ 'locale' => $locale ],
				$ip
			)
		);
		$this->assertInstanceOf( PublicRestResponse::class, $res );

		return $res->data();
	}

	/**
	 * Dispatches a WP_REST_Request-style JSON request cleanly with temporary HTTPS/cookie normalization.
	 *
	 * @param RouteRegistry        $routes      Route registry.
	 * @param string               $method      HTTP method.
	 * @param string               $route       Route path.
	 * @param bool                 $is_https    HTTPS flag.
	 * @param array<string,string> $headers     Request headers.
	 * @param string|null          $cookie_val  Optional mc_booking_ctx cookie value.
	 * @param array<string,mixed>  $json_params Parsed JSON body parameters.
	 * @param string               $ip          Client IP.
	 * @return mixed
	 */
	private function dispatch_json(
		RouteRegistry $routes,
		string $method,
		string $route,
		bool $is_https,
		array $headers,
		?string $cookie_val,
		array $json_params,
		string $ip
	) {
		$prev_cookie = $_COOKIE;
		$prev_server = $_SERVER;

		try {
			$_COOKIE = [];
			if ( null !== $cookie_val ) {
				$_COOKIE[ FormContextManager::COOKIE_NAME ] = $cookie_val;
			}

			$_SERVER['REMOTE_ADDR'] = $ip;
			if ( $is_https ) {
				$_SERVER['HTTPS'] = 'on';
			} else {
				unset( $_SERVER['HTTPS'], $_SERVER['REQUEST_SCHEME'], $_SERVER['HTTP_X_FORWARDED_PROTO'] );
				$_SERVER['SERVER_PORT'] = 80;
			}

			$rest_req = new class( $method, $headers, $json_params ) {

				/**
				 * HTTP method.
				 *
				 * @var string
				 */
				private string $method;

				/**
				 * Headers.
				 *
				 * @var array<string, string>
				 */
				private array $headers;

				/**
				 * JSON payload.
				 *
				 * @var array<string, mixed>
				 */
				private array $json_params;

				/**
				 * Constructor.
				 *
				 * @param string               $method      HTTP method.
				 * @param array<string,string> $headers     HTTP headers.
				 * @param array<string,mixed>  $json_params Parsed JSON body.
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
				 * Returns headers.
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
				 * Returns URL params.
				 *
				 * @return array<string, mixed>
				 */
				public function get_url_params(): array {
					return [];
				}
			};

			$def  = $this->find_route( $routes, $method, $route );
			$perm = ( $def->permission_callback() )( $rest_req );
			if ( true !== $perm ) {
				return $perm;
			}

			return ( $def->callback() )( $rest_req );
		} finally {
			$_COOKIE = $prev_cookie;
			$_SERVER = $prev_server;
		}
	}

	/**
	 * Dispatches a SecurityRequest through permission_callback then callback.
	 *
	 * @param RouteRegistry   $routes  Route registry.
	 * @param string          $method  HTTP method.
	 * @param string          $route   Route pattern.
	 * @param SecurityRequest $request Request snapshot.
	 * @return mixed
	 */
	private function dispatch_security_request( RouteRegistry $routes, string $method, string $route, SecurityRequest $request ) {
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
	 * Creates the complete IMP-035 + IMP-049 + IMP-031/036/027 test wiring.
	 *
	 * @param string             $utc_now                   Initial simulated UTC clock.
	 * @param RateLimitRule|null $booking_rate_limit        Optional POST /bookings rate-limit override.
	 * @param bool               $allow_sequential_attempts Whether MockDidarAdapter allows sequential retry attempts.
	 * @return array<string, mixed>
	 */
	private function create_harness(
		string $utc_now = '2030-05-01 06:00:00.000000',
		?RateLimitRule $booking_rate_limit = null,
		bool $allow_sequential_attempts = false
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

		$db = $this->create_booking_db_fake( $utc_now );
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

		$extra_checker = new class() implements ExtraFieldMappingCheckerInterface {
			/**
			 * Release 1 has no approved service extras.
			 *
			 * @param string $local_key Extra field key.
			 * @return bool
			 */
			public function is_extra_key_mapped_and_compatible( string $local_key ): bool {
				unset( $local_key );

				return false;
			}
		};

		$services    = new ServiceDomainService( $service_repo, $tx, $cap_guard, $extra_checker );
		$assignments = new ServiceDoctorAssignmentService( $assignment_repo, $service_repo, $doctor_repo, $tx, $cap_guard );
		$terms       = new BookingTermsService( $terms_repo, $tx, $cap_guard );

		$utc_clock = static function () use ( $db ): DateTimeImmutable {
			return InstantCodec::parse_db_utc( $db->utc_now );
		};

		$unix_clock = static function () use ( $db ): int {
			return InstantCodec::parse_db_utc( $db->utc_now )->getTimestamp();
		};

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
			$utc_clock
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
			$utc_clock
		);

		$commit_service = new BookingCommitService(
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
			$utc_clock
		);

		$form_context_manager = new FormContextManager(
			self::TEST_SECRET,
			$unix_clock,
			FormContextManager::SAMESITE_LAX,
			true,
			3600,
			FormContextManager::COOKIE_NAME
		);

		$challenge_store = new InMemoryChallengeStore( $unix_clock );
		$captcha_binding = new SingleUseCaptchaBinding( $challenge_store, self::TEST_SECRET, $unix_clock );
		$captcha_service = new ArithmeticCaptchaService(
			$captcha_binding,
			static function (): array {
				return [
					'left'  => 12,
					'op'    => '+',
					'right' => 5,
				];
			},
			$unix_clock
		);

		$details_validator = new PublicBookingDetailsValidator( $captcha_service, $extra_checker, $terms );
		$adapter           = new MockDidarAdapter( $allow_sequential_attempts );
		$person_resolver   = new PersonResolutionService( $adapter );
		$deal_mapper       = new DealPayloadMapper( $readiness, $didar_settings, $tz_authority, $field_map_repo );
		$incident_logger   = new IncidentLogger(
			new InMemoryIncidentStore(),
			new DataRetentionPolicy( self::TEST_SECRET ),
			$utc_clock
		);

		$app_service = new BookingApplicationService(
			$readiness,
			$doctor_repo,
			$service_repo,
			$details_validator,
			$commit_service,
			$person_resolver,
			$deal_mapper,
			$adapter,
			$incident_logger
		);

		$security = new RequestSecurityMiddleware(
			$cap_guard,
			new HttpsGuard(),
			new OriginGuard( [ self::SITE_URL ] ),
			$form_context_manager,
			new RateLimiter( new InMemoryRateLimitStore( $unix_clock ), self::TEST_SECRET ),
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
			null,
			null,
			null,
			new PublicBookingsController(
				$security,
				$readiness_gate,
				$app_service
			),
			$booking_rate_limit
		);
		$registrar->register_routes( $routes );

		return [
			'db'              => $db,
			'routes'          => $routes,
			'adapter'         => $adapter,
			'incident_logger' => $incident_logger,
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
	 * Seeds a ready Didar environment, catalog, scheduling horizon, and two available slots.
	 *
	 * @param object $db In-memory DB fake.
	 * @return array<string, string>
	 */
	private function seed_ready_environment( object $db ): array {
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

		$service_id = '11111111-1111-4111-8111-111111111111';
		$doctor_id  = '22222222-2222-4222-8222-111111111111';
		$slot_1_id  = '33333333-3333-4333-8333-111111111111';
		$slot_2_id  = '33333333-3333-4333-8333-222222222222';

		$svc_bin                  = Uuid::to_binary( $service_id );
		$db->services[ $svc_bin ] = [
			'service_id'  => $svc_bin,
			'name_fa'     => 'ویزیت پوست',
			'name_ar'     => 'استشارة الجلدية',
			'name_en'     => 'Dermatology Visit',
			'is_active'   => 1,
			'gender_rule' => 'any',
			'min_age'     => 18,
			'max_age'     => 70,
			'fields_json' => '[]',
			'created_at'  => '2030-01-01 00:00:00.000000',
			'updated_at'  => '2030-01-01 00:00:00.000000',
		];

		$doc_bin                   = Uuid::to_binary( $doctor_id );
		$db->doctors[ $doc_bin ]   = [
			'doctor_id'  => $doc_bin,
			'name_fa'    => 'دکتر سارا',
			'name_ar'    => 'د. سارة',
			'name_en'    => 'Dr. Sara',
			'is_active'  => 1,
			'created_at' => '2030-01-01 00:00:00.000000',
			'updated_at' => '2030-01-01 00:00:00.000000',
		];
		$db->revisions[ $doc_bin ] = [
			'doctor_id'           => $doc_bin,
			'revision'            => 1,
			'scheduling_revision' => 1,
			'updated_at'          => '2030-01-01 00:00:00.000000',
		];

		$db->assignments = [
			[
				'service_id' => $svc_bin,
				'doctor_id'  => $doc_bin,
			],
		];

		$tehran = new DateTimeZone( 'Asia/Tehran' );
		$utc    = new DateTimeZone( 'UTC' );

		foreach ( [
			[ $slot_1_id, '2030-05-01', '10:00:00' ],
			[ $slot_2_id, '2030-05-01', '10:30:00' ],
		] as $spec ) {
			$start_local            = new DateTimeImmutable( $spec[1] . ' ' . $spec[2], $tehran );
			$end_local              = $start_local->modify( '+30 minutes' );
			$slot_bin               = Uuid::to_binary( $spec[0] );
			$db->slots[ $slot_bin ] = [
				'slot_id'             => $slot_bin,
				'doctor_id'           => $doc_bin,
				'local_date'          => $spec[1],
				'local_start_time'    => $spec[2],
				'starts_at_utc'       => InstantCodec::format_db_utc( $start_local->setTimezone( $utc ) ),
				'ends_at_utc'         => InstantCodec::format_db_utc( $end_local->setTimezone( $utc ) ),
				'enabled'             => 1,
				'state'               => SlotState::AVAILABLE,
				'scheduling_revision' => 1,
				'calendar_revision'   => 1,
				'commit_token_hash'   => null,
				'commit_started_at'   => null,
				'commit_expires_at'   => null,
				'created_at'          => '2030-01-01 00:00:00.000000',
				'updated_at'          => '2030-01-01 00:00:00.000000',
			];
		}

		return [
			'service_id' => $service_id,
			'doctor_id'  => $doctor_id,
			'slot_1_id'  => $slot_1_id,
			'slot_2_id'  => $slot_2_id,
		];
	}

	/**
	 * Creates an in-memory QueryableDatabaseConnectionInterface handling booking commit, hold, catalog, and readiness queries.
	 *
	 * @param string $utc_now Simulated DB UTC clock.
	 * @return QueryableDatabaseConnectionInterface
	 */
	private function create_booking_db_fake( string $utc_now ): QueryableDatabaseConnectionInterface {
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
			 * Inject final booked update failure.
			 *
			 * @var bool
			 */
			public bool $fail_booked_update = false;

			/**
			 * Inject unexpected exception during service lookup.
			 *
			 * @var bool
			 */
			public bool $throw_on_service_lookup = false;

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
			 * Scheduling settings row.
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
			 * Executes transaction and session timezone statements.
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
			 * Executes DML for hold contexts, slot holds, and atomic booking commit leases.
			 *
			 * @param string       $sql    SQL query.
			 * @param array<mixed> $params Positional params.
			 * @return int
			 * @throws DatabaseQueryException When simulated outage or constraint violation occurs.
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
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test constraint simulation.
						throw new DatabaseQueryException( 'Duplicate entry', DeadlockClassifier::MYSQL_ERR_DUP_ENTRY, '23000' );
					}

					$expires                 = InstantCodec::format_db_utc(
						InstantCodec::parse_db_utc( $base_time )->modify( "+{$minutes} minutes" )
					);
					$this->holds[ $slot_id ] = [
						'slot_id'         => $slot_id,
						'context_hash'    => $ctx_hash,
						'hold_token_hash' => $tok_hash,
						'issued_at'       => $issued,
						'expires_at'      => $expires,
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_slot_holds`' ) && false !== strpos( $sql, 'AND `hold_token_hash` = ?' ) ) {
					$slot_id  = (string) $params[0];
					$ctx_hash = (string) $params[1];
					$tok_hash = (string) $params[2];
					if ( isset( $this->holds[ $slot_id ] ) && $this->holds[ $slot_id ]['context_hash'] === $ctx_hash && hash_equals( $this->holds[ $slot_id ]['hold_token_hash'], $tok_hash ) ) {
						unset( $this->holds[ $slot_id ] );

						return 1;
					}

					return 0;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_doctor_slots` SET `state` = ?, `commit_token_hash` = ?' ) ) {
					$new_state   = (string) $params[0];
					$commit_hash = (string) $params[1];
					$lease_sec   = (int) $params[2];
					$slot_id     = (string) $params[3];
					$req_state   = (string) $params[4];
					if ( ! isset( $this->slots[ $slot_id ] ) || $this->slots[ $slot_id ]['state'] !== $req_state || 1 !== (int) $this->slots[ $slot_id ]['enabled'] ) {
						return 0;
					}

					$expires                                      = InstantCodec::format_db_utc(
						InstantCodec::parse_db_utc( $this->utc_now )->modify( "+{$lease_sec} seconds" )
					);
					$this->slots[ $slot_id ]['state']             = $new_state;
					$this->slots[ $slot_id ]['commit_token_hash'] = $commit_hash;
					$this->slots[ $slot_id ]['commit_started_at'] = $this->utc_now;
					$this->slots[ $slot_id ]['commit_expires_at'] = $expires;
					$this->slots[ $slot_id ]['updated_at']        = $this->utc_now;

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_doctor_slots` SET `state` = ?, `commit_token_hash` = NULL' ) ) {
					if ( $this->fail_booked_update ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Simulated outage during local finalization.
						throw new DatabaseQueryException( 'Simulated final DB outage', 2006, 'HY000' );
					}

					$new_state   = (string) $params[0];
					$slot_id     = (string) $params[1];
					$req_state   = (string) $params[2];
					$commit_hash = (string) $params[3];
					if (
						! isset( $this->slots[ $slot_id ] )
						|| $this->slots[ $slot_id ]['state'] !== $req_state
						|| ! hash_equals( (string) $this->slots[ $slot_id ]['commit_token_hash'], $commit_hash )
					) {
						return 0;
					}

					$this->slots[ $slot_id ]['state']             = $new_state;
					$this->slots[ $slot_id ]['commit_token_hash'] = null;
					$this->slots[ $slot_id ]['commit_started_at'] = null;
					$this->slots[ $slot_id ]['commit_expires_at'] = null;
					$this->slots[ $slot_id ]['updated_at']        = $this->utc_now;

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_doctor_slots` SET `state` = ?, `enabled` = 1, `commit_token_hash` = NULL' ) ) {
					$new_state   = (string) $params[0];
					$slot_id     = (string) $params[1];
					$req_state   = (string) $params[2];
					$commit_hash = (string) $params[3];
					if (
						! isset( $this->slots[ $slot_id ] )
						|| $this->slots[ $slot_id ]['state'] !== $req_state
						|| ! hash_equals( (string) $this->slots[ $slot_id ]['commit_token_hash'], $commit_hash )
					) {
						return 0;
					}

					$this->slots[ $slot_id ]['state']             = $new_state;
					$this->slots[ $slot_id ]['enabled']           = 1;
					$this->slots[ $slot_id ]['commit_token_hash'] = null;
					$this->slots[ $slot_id ]['commit_started_at'] = null;
					$this->slots[ $slot_id ]['commit_expires_at'] = null;
					$this->slots[ $slot_id ]['updated_at']        = $this->utc_now;

					return 1;
				}

				return 0;
			}

			/**
			 * Executes SELECT queries.
			 *
			 * @param string       $sql    SQL query.
			 * @param array<mixed> $params Positional params.
			 * @return array<int, array<string, mixed>>
			 * @throws RuntimeException When simulated service lookup failure occurs.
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
					if ( $this->throw_on_service_lookup ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test secret containment failure.
						throw new RuntimeException( 'Database crashed with secret-db-dsn=mysql://root:pass@host/db' );
					}

					$service_id = (string) $params[0];

					return isset( $this->services[ $service_id ] ) ? [ $this->services[ $service_id ] ] : [];
				}

				if ( false !== strpos( $sql, 'FROM `wp_mc_service_doctors` sd' ) ) {
					$service_id = (string) $params[0];
					$doctor_id  = (string) $params[1];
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

				if ( false !== strpos( $sql, 'FROM `wp_mc_doctor_slots` WHERE `slot_id` = ?' ) ) {
					$slot_id = (string) $params[0];

					return isset( $this->slots[ $slot_id ] ) ? [ $this->slots[ $slot_id ] ] : [];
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
	 * Encodes JSON cleanly in unit tests without WordPress runtime loaded.
	 *
	 * @param mixed $data Payload to encode.
	 * @return string
	 */
	private function encode_json( $data ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure unit test fallback when WP is unloaded.
		$encoded = function_exists( 'wp_json_encode' ) ? wp_json_encode( $data ) : json_encode( $data );

		return is_string( $encoded ) ? $encoded : '';
	}
}
