<?php
/**
 * Unit tests for IMP-004 HTTP security middleware, origin/token/capability/rate-limit denials, and CAPTCHA binding.
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use InvalidArgumentException;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Http\FormContext;
use MahanClinic\Booking\Http\FormContextManager;
use MahanClinic\Booking\Http\HttpsGuard;
use MahanClinic\Booking\Http\InMemoryChallengeStore;
use MahanClinic\Booking\Http\InMemoryRateLimitStore;
use MahanClinic\Booking\Http\OriginGuard;
use MahanClinic\Booking\Http\RateLimiter;
use MahanClinic\Booking\Http\RateLimitRule;
use MahanClinic\Booking\Http\RequestSecurityMiddleware;
use MahanClinic\Booking\Http\SecurityAuthorizationResult;
use MahanClinic\Booking\Http\SecurityPolicy;
use MahanClinic\Booking\Http\SecurityRequest;
use MahanClinic\Booking\Http\SingleUseCaptchaBinding;
use MahanClinic\Booking\Plugin;
use MahanClinic\Booking\Support\Lifecycle\InstallCheckInterface;
use MahanClinic\Booking\Support\SafeErrorEnvelope;
use RuntimeException;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies IMP-004 HTTP security guards, opaque SameSite contexts, single-use CAPTCHA binding, and rate limiting.
 */
final class SecurityMiddlewareTest extends TestCase {

	/**
	 * Deterministic test HMAC secret.
	 *
	 * @var string
	 */
	private const TEST_HMAC_SECRET = 'test-hmac-secret-for-imp-004-unit-suite-only';

	/**
	 * Verifies HTTPS guard denies plain HTTP and ignores spoofable proxy headers.
	 */
	public function test_https_guard_denies_insecure_requests_and_ignores_forwarded_headers(): void {
		$guard = new HttpsGuard();

		$http_request = SecurityRequest::create( 'POST', false );
		$denied       = $guard->verify( $http_request );
		$this->assertInstanceOf( SafeErrorEnvelope::class, $denied );
		$this->assertSame( 'mc_https_required', $denied->code() );
		$this->assertSame( 403, $denied->status() );

		$https_request = SecurityRequest::create( 'POST', true );
		$this->assertTrue( $guard->verify( $https_request ) );

		// Spoofed X-Forwarded-Proto without HTTPS/443 must not mark request as HTTPS.
		$this->assertFalse(
			HttpsGuard::detect_https_from_server(
				[
					'HTTP_X_FORWARDED_PROTO' => 'https',
					'REQUEST_SCHEME'         => 'http',
					'SERVER_PORT'            => '80',
				]
			)
		);
		$this->assertTrue(
			HttpsGuard::detect_https_from_server(
				[
					'HTTPS' => 'on',
				]
			)
		);
		$this->assertTrue(
			HttpsGuard::detect_https_from_server(
				[
					'SERVER_PORT' => 443,
				]
			)
		);
	}

	/**
	 * Verifies OriginGuard allows normalized site origins and denies cross-origin, null, spoofed, or missing-origin mutations.
	 */
	public function test_origin_guard_enforces_strict_same_origin_and_hides_submitted_headers(): void {
		$guard = new OriginGuard( [ 'https://Clinic.Example:443/booking' ] );

		// Matching normalized origin succeeds.
		$valid = SecurityRequest::create(
			'POST',
			true,
			[ 'Origin' => 'https://clinic.example' ]
		);
		$this->assertTrue( $guard->verify( $valid, true ) );

		// Matching Referer fallback succeeds when Origin is absent.
		$valid_referer = SecurityRequest::create(
			'POST',
			true,
			[ 'Referer' => 'https://clinic.example/appointments/?step=2' ]
		);
		$this->assertTrue( $guard->verify( $valid_referer, true ) );

		// Safe GET without Origin or Referer is allowed when require_origin_header=false.
		$safe_get = SecurityRequest::create( 'GET', true );
		$this->assertTrue( $guard->verify( $safe_get, false ) );

		$rejected_cases = [
			'cross_origin'        => [ 'Origin' => 'https://evil.example' ],
			'subdomain_spoof'     => [ 'Origin' => 'https://clinic.example.evil.com' ],
			'scheme_downgrade'    => [ 'Origin' => 'http://clinic.example' ],
			'null_origin'         => [ 'Origin' => 'null' ],
			'userinfo_origin'     => [ 'Origin' => 'https://user:pass@clinic.example' ],
			'sec_fetch_cross'     => [
				'Origin'         => 'https://clinic.example',
				'Sec-Fetch-Site' => 'cross-site',
			],
			'bad_referer'         => [ 'Referer' => 'https://attacker.example/csrf' ],
			'missing_on_mutation' => [],
		];

		foreach ( $rejected_cases as $case_name => $headers ) {
			$req    = SecurityRequest::create( 'POST', true, $headers );
			$result = $guard->verify( $req, true );

			$this->assertInstanceOf( SafeErrorEnvelope::class, $result, "Expected denial for origin case: {$case_name}" );
			$this->assertSame( 'mc_origin_forbidden', $result->code() );
			$this->assertSame( 403, $result->status() );
			$this->assertStringNotContainsString( 'evil', $result->message() );
			$this->assertStringNotContainsString( 'attacker', $result->message() );
		}
	}

	/**
	 * Verifies FormContextManager mints secure SameSite contexts and enforces bound form tokens without leaking secrets.
	 */
	public function test_opaque_samesite_context_and_bound_form_token_verification(): void {
		$now   = 1765000000;
		$clock = static function () use ( &$now ): int {
			return $now;
		};

		$manager = new FormContextManager(
			self::TEST_HMAC_SECRET,
			$clock,
			FormContextManager::SAMESITE_STRICT,
			true,
			600
		);

		$issued = $manager->issue_context();
		$this->assertInstanceOf( FormContext::class, $issued['context'] );
		$this->assertSame( 32, strlen( $issued['context']->context_hash() ) );
		$this->assertSame( 64, strlen( $issued['context']->context_hash_hex() ) );
		$this->assertTrue( $issued['context']->is_newly_issued() );

		$attrs = $issued['cookie_attributes'];
		$this->assertTrue( $attrs['secure'] );
		$this->assertTrue( $attrs['httponly'] );
		$this->assertSame( 'Strict', $attrs['samesite'] );
		$this->assertSame( '/', $attrs['path'] );

		// Valid cookie + header form token passes.
		$valid_req = SecurityRequest::create(
			'POST',
			true,
			[
				'Origin'                              => 'https://clinic.example',
				FormContextManager::FORM_TOKEN_HEADER => $issued['form_token'],
			],
			[
				FormContextManager::COOKIE_NAME => $issued['raw_cookie_value'],
			]
		);
		$verified  = $manager->verify_context( $valid_req, true );
		$this->assertInstanceOf( FormContext::class, $verified );
		$this->assertSame( $issued['context']->context_hash_hex(), $verified->context_hash_hex() );
		$this->assertFalse( $verified->is_newly_issued() );

		// Missing cookie fails without echoing secrets.
		$no_cookie = SecurityRequest::create(
			'POST',
			true,
			[ FormContextManager::FORM_TOKEN_HEADER => $issued['form_token'] ]
		);
		$err       = $manager->verify_context( $no_cookie, true );
		$this->assertInstanceOf( SafeErrorEnvelope::class, $err );
		$this->assertSame( 'mc_context_invalid', $err->code() );
		$this->assertSame( 403, $err->status() );
		$this->assertStringNotContainsString( $issued['form_token'], $err->message() );

		// Cross-context token reuse (second context cookie presenting first context's form token) fails.
		$second_issued = $manager->issue_context();
		$cross_ctx_req = SecurityRequest::create(
			'POST',
			true,
			[ FormContextManager::FORM_TOKEN_HEADER => $issued['form_token'] ],
			[ FormContextManager::COOKIE_NAME => $second_issued['raw_cookie_value'] ]
		);
		$cross_err     = $manager->verify_context( $cross_ctx_req, true );
		$this->assertInstanceOf( SafeErrorEnvelope::class, $cross_err );
		$this->assertSame( 'mc_form_token_invalid', $cross_err->code() );
		$this->assertStringNotContainsString( $issued['form_token'], $cross_err->message() );
		$this->assertStringNotContainsString( $second_issued['raw_cookie_value'], $cross_err->message() );

		// Expired form token fails.
		$now        += 601;
		$expired_err = $manager->verify_context( $valid_req, true );
		$this->assertInstanceOf( SafeErrorEnvelope::class, $expired_err );
		$this->assertSame( 'mc_form_token_invalid', $expired_err->code() );

		// SameSite=None is forbidden.
		$this->expectException( InvalidArgumentException::class );
		new FormContextManager( self::TEST_HMAC_SECRET, $clock, 'None' );
	}

	/**
	 * Verifies SingleUseCaptchaBinding enforces context binding, single-use consumption, and expiry without secret leakage.
	 */
	public function test_single_use_captcha_binding_prevents_replay_and_cross_context_use(): void {
		$now   = 1765000000;
		$clock = static function () use ( &$now ): int {
			return $now;
		};

		$manager = new FormContextManager( self::TEST_HMAC_SECRET, $clock );
		$store   = new InMemoryChallengeStore( $clock );
		$binding = new SingleUseCaptchaBinding( $store, self::TEST_HMAC_SECRET, $clock );

		$ctx_a_data = $manager->issue_context();
		$ctx_b_data = $manager->issue_context();
		$ctx_a      = $ctx_a_data['context'];
		$ctx_b      = $ctx_b_data['context'];

		$challenge_id = $binding->issue_challenge( $ctx_a, '14', 120 );

		// Context B cannot redeem Context A's challenge, and cannot even burn it.
		$cross_req = SecurityRequest::create(
			'POST',
			true,
			[],
			[],
			[
				SingleUseCaptchaBinding::PARAM_CHALLENGE_ID => $challenge_id,
				SingleUseCaptchaBinding::PARAM_ANSWER => '14',
			]
		);
		$cross_res = $binding->verify_and_consume( $cross_req, $ctx_b );
		$this->assertInstanceOf( SafeErrorEnvelope::class, $cross_res );
		$this->assertSame( 'captcha_invalid', $cross_res->code() );
		$this->assertStringNotContainsString( $challenge_id, $cross_res->message() );

		// Context A succeeds once.
		$valid_req = SecurityRequest::create(
			'POST',
			true,
			[],
			[],
			[
				SingleUseCaptchaBinding::PARAM_CHALLENGE_ID => $challenge_id,
				SingleUseCaptchaBinding::PARAM_ANSWER => '14',
			]
		);
		$this->assertTrue( $binding->verify_and_consume( $valid_req, $ctx_a ) );

		// Replay by Context A fails immediately.
		$replay_res = $binding->verify_and_consume( $valid_req, $ctx_a );
		$this->assertInstanceOf( SafeErrorEnvelope::class, $replay_res );
		$this->assertSame( 'captcha_invalid', $replay_res->code() );

		// Wrong answer burns the challenge so a subsequent right answer fails.
		$challenge_2 = $binding->issue_challenge( $ctx_a, '9', 120 );
		$wrong_req   = SecurityRequest::create(
			'POST',
			true,
			[],
			[],
			[
				SingleUseCaptchaBinding::PARAM_CHALLENGE_ID => $challenge_2,
				SingleUseCaptchaBinding::PARAM_ANSWER => '8',
			]
		);
		$wrong_res   = $binding->verify_and_consume( $wrong_req, $ctx_a );
		$this->assertInstanceOf( SafeErrorEnvelope::class, $wrong_res );
		$this->assertSame( 'captcha_invalid', $wrong_res->code() );

		$retry_right_req = SecurityRequest::create(
			'POST',
			true,
			[],
			[],
			[
				SingleUseCaptchaBinding::PARAM_CHALLENGE_ID => $challenge_2,
				SingleUseCaptchaBinding::PARAM_ANSWER => '9',
			]
		);
		$retry_res       = $binding->verify_and_consume( $retry_right_req, $ctx_a );
		$this->assertInstanceOf( SafeErrorEnvelope::class, $retry_res );
		$this->assertSame( 'captcha_invalid', $retry_res->code() );

		// Expired challenge fails.
		$challenge_3 = $binding->issue_challenge( $ctx_a, '7', 60 );
		$now        += 61;
		$expired_req = SecurityRequest::create(
			'POST',
			true,
			[],
			[],
			[
				SingleUseCaptchaBinding::PARAM_CHALLENGE_ID => $challenge_3,
				SingleUseCaptchaBinding::PARAM_ANSWER => '7',
			]
		);
		$expired_res = $binding->verify_and_consume( $expired_req, $ctx_a );
		$this->assertInstanceOf( SafeErrorEnvelope::class, $expired_res );
		$this->assertSame( 'captcha_invalid', $expired_res->code() );
	}

	/**
	 * Verifies RateLimiter enforces quotas per hashed subject and recovers after window expiry.
	 */
	public function test_rate_limiter_enforces_quota_hashes_subject_and_resets_after_window(): void {
		$now   = 1765000000;
		$clock = static function () use ( &$now ): int {
			return $now;
		};

		$store   = new InMemoryRateLimitStore();
		$limiter = new RateLimiter( $store, self::TEST_HMAC_SECRET, $clock );
		$rule    = new RateLimitRule( 'booking_submit', 2, 60, RateLimitRule::KEY_IP_AND_CONTEXT );

		$ctx_a = new FormContext( str_repeat( "\x01", 32 ) );
		$ctx_b = new FormContext( str_repeat( "\x02", 32 ) );

		$req_a = SecurityRequest::create( 'POST', true, [], [], [], '203.0.113.10' );
		$req_b = SecurityRequest::create( 'POST', true, [], [], [], '203.0.113.10' );

		$this->assertTrue( $limiter->enforce( $rule, $req_a, $ctx_a ) );
		$this->assertTrue( $limiter->enforce( $rule, $req_a, $ctx_a ) );

		// Third request in same window is denied with 429 rate_limited without exposing IP or context hash.
		$denied = $limiter->enforce( $rule, $req_a, $ctx_a );
		$this->assertInstanceOf( SafeErrorEnvelope::class, $denied );
		$this->assertSame( 'rate_limited', $denied->code() );
		$this->assertSame( 429, $denied->status() );
		$this->assertSame( 60, $denied->data()['retry_after'] );
		$this->assertStringNotContainsString( '203.0.113.10', $denied->message() );

		// Different context on same IP is isolated.
		$this->assertTrue( $limiter->enforce( $rule, $req_b, $ctx_b ) );

		// Window reset restores quota.
		$now += 61;
		$this->assertTrue( $limiter->enforce( $rule, $req_a, $ctx_a ) );
	}

	/**
	 * Verifies RequestSecurityMiddleware enforces capability/public policies and contains throwables without secret leaks.
	 */
	public function test_middleware_orchestrates_admin_and_public_policies_and_contains_throwables(): void {
		$now       = 1765000000;
		$clock     = static function () use ( &$now ): int {
			return $now;
		};
		$is_active = true;
		$logged_in = false;
		$has_cap   = false;

		$cap_guard = new CapabilityGuard(
			static function ( string $cap ) use ( &$has_cap ): bool {
				return CapabilityGuard::ADMIN_CAPABILITY === $cap && $has_cap;
			},
			static function () use ( &$logged_in ): bool {
				return $logged_in;
			}
		);

		$context_manager = new FormContextManager( self::TEST_HMAC_SECRET, $clock );
		$captcha_binding = new SingleUseCaptchaBinding( new InMemoryChallengeStore( $clock ), self::TEST_HMAC_SECRET, $clock );
		$rate_limiter    = new RateLimiter( new InMemoryRateLimitStore(), self::TEST_HMAC_SECRET, $clock );

		$middleware = new RequestSecurityMiddleware(
			$cap_guard,
			new HttpsGuard(),
			new OriginGuard( [ 'https://clinic.example' ] ),
			$context_manager,
			$rate_limiter,
			$captcha_binding,
			static function () use ( &$is_active ): bool {
				return $is_active;
			}
		);

		// 1. Admin mutation denies unauthenticated (401), subscriber (403), and allows manage_options.
		$admin_req    = SecurityRequest::create( 'POST', true, [ 'Origin' => 'https://clinic.example' ] );
		$admin_policy = SecurityPolicy::admin_mutation();

		$anon_res = $middleware->authorize( $admin_req, $admin_policy );
		$this->assertInstanceOf( SafeErrorEnvelope::class, $anon_res );
		$this->assertSame( 401, $anon_res->status() );

		$logged_in = true;
		$sub_res   = $middleware->authorize( $admin_req, $admin_policy );
		$this->assertInstanceOf( SafeErrorEnvelope::class, $sub_res );
		$this->assertSame( 403, $sub_res->status() );

		$has_cap = true;
		$ok_res  = $middleware->authorize( $admin_req, $admin_policy );
		$this->assertInstanceOf( SecurityAuthorizationResult::class, $ok_res );

		// 2. Public context mutation with single-use CAPTCHA + rate limit.
		$issued       = $context_manager->issue_context();
		$challenge_id = $captcha_binding->issue_challenge( $issued['context'], '21', 300 );
		$rule         = new RateLimitRule( 'book', 5, 60 );
		$pub_policy   = SecurityPolicy::public_context_mutation( $rule, true );

		$pub_req = SecurityRequest::create(
			'POST',
			true,
			[
				'Origin'                              => 'https://clinic.example',
				FormContextManager::FORM_TOKEN_HEADER => $issued['form_token'],
			],
			[
				FormContextManager::COOKIE_NAME => $issued['raw_cookie_value'],
			],
			[
				SingleUseCaptchaBinding::PARAM_CHALLENGE_ID => $challenge_id,
				SingleUseCaptchaBinding::PARAM_ANSWER => '21',
			],
			'198.51.100.77'
		);

		$pub_auth = $middleware->authorize( $pub_req, $pub_policy );
		$this->assertInstanceOf( SecurityAuthorizationResult::class, $pub_auth );
		$this->assertNotNull( $pub_auth->form_context() );
		$this->assertSame( $issued['context']->context_hash_hex(), $pub_auth->form_context()->context_hash_hex() );
		$this->assertNotNull( $pub_auth->rate_limit_result() );
		$this->assertTrue( $pub_auth->rate_limit_result()->is_allowed() );

		// 3. Handler wrapper catches exceptions containing secrets and returns secret-free internal_error.
		$fresh_challenge = $captcha_binding->issue_challenge( $issued['context'], '15', 300 );
		$throwing_req    = SecurityRequest::create(
			'POST',
			true,
			[
				'Origin'                              => 'https://clinic.example',
				FormContextManager::FORM_TOKEN_HEADER => $issued['form_token'],
			],
			[
				FormContextManager::COOKIE_NAME => $issued['raw_cookie_value'],
			],
			[
				SingleUseCaptchaBinding::PARAM_CHALLENGE_ID => $fresh_challenge,
				SingleUseCaptchaBinding::PARAM_ANSWER => '15',
			],
			'198.51.100.77'
		);

		$wrapped = $middleware->wrap_handler(
			$pub_policy,
			static function (): void {
				throw new RuntimeException( 'Didar failed at https://app.didar.me/api/deal/save_v2?apikey=secret999 mobile=+989121234567' );
			}
		);

		$wrapped_err = $wrapped( $throwing_req );
		$this->assertInstanceOf( SafeErrorEnvelope::class, $wrapped_err );
		$this->assertSame( 'internal_error', $wrapped_err->code() );
		$this->assertSame( 500, $wrapped_err->status() );
		$this->assertStringNotContainsString( 'secret999', $wrapped_err->message() );
		$this->assertStringNotContainsString( '+989121234567', $wrapped_err->message() );

		// 4. Deactivated plugin rejects requests with 503.
		$is_active    = false;
		$inactive_res = $middleware->authorize( $admin_req, $admin_policy );
		$this->assertInstanceOf( SafeErrorEnvelope::class, $inactive_res );
		$this->assertSame( 'mc_plugin_inactive', $inactive_res->code() );
		$this->assertSame( 503, $inactive_res->status() );
	}

	/**
	 * Verifies IMP-004 introduces no feature routes on the Plugin kernel.
	 */
	public function test_plugin_retains_zero_feature_routes_after_security_middleware_setup(): void {
		$noop_check = new class() implements InstallCheckInterface {
			/**
			 * Returns check name.
			 *
			 * @return string
			 */
			public function name(): string {
				return 'noop';
			}

			/**
			 * Passes.
			 *
			 * @return void
			 */
			public function check(): void {
			}
		};

		$plugin = new Plugin(
			dirname( __DIR__, 3 ) . '/mahan-clinic-booking.php',
			'https://clinic.example/wp-content/plugins/mahan-clinic-booking',
			$noop_check
		);
		$plugin->register();

		$this->assertSame( [], $plugin->routes()->get_routes() );
	}
}
