<?php
/**
 * Reusable HTTP security middleware orchestrating HTTPS, origin, capability, SameSite context, form token, rate limit, and CAPTCHA hooks.
 *
 * @package MahanClinic\Booking\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Http;

use MahanClinic\Booking\Support\Localization;
use MahanClinic\Booking\Support\SafeErrorEnvelope;
use RuntimeException;
use Throwable;

/**
 * Evaluates SecurityPolicy contracts fail-closed and guarantees secret-free error responses.
 */
final class RequestSecurityMiddleware {

	/**
	 * Capability guard for administrative endpoints.
	 *
	 * @var CapabilityGuard
	 */
	private CapabilityGuard $capability_guard;

	/**
	 * HTTPS transport guard.
	 *
	 * @var HttpsGuard
	 */
	private HttpsGuard $https_guard;

	/**
	 * Same-origin guard.
	 *
	 * @var OriginGuard
	 */
	private OriginGuard $origin_guard;

	/**
	 * Opaque SameSite context cookie and form-token manager.
	 *
	 * @var FormContextManager
	 */
	private FormContextManager $form_context_manager;

	/**
	 * Privacy-safe internal rate limiter.
	 *
	 * @var RateLimiter
	 */
	private RateLimiter $rate_limiter;

	/**
	 * Optional single-use CAPTCHA binding verifier.
	 *
	 * @var CaptchaBindingInterface|null
	 */
	private ?CaptchaBindingInterface $captcha_binding;

	/**
	 * Optional plugin active-state predicate.
	 *
	 * @var callable|null
	 */
	private $active_check;

	/**
	 * Optional callback invoked after authorization succeeds and before an endpoint handler runs.
	 *
	 * @var callable|null
	 */
	private $session_initializer;

	/**
	 * Constructor.
	 *
	 * @param CapabilityGuard              $capability_guard     Capability guard.
	 * @param HttpsGuard                   $https_guard          HTTPS guard.
	 * @param OriginGuard                  $origin_guard         Origin guard.
	 * @param FormContextManager           $form_context_manager Opaque SameSite context & form token manager.
	 * @param RateLimiter                  $rate_limiter         Rate limiter.
	 * @param CaptchaBindingInterface|null $captcha_binding      Single-use CAPTCHA verifier.
	 * @param callable|null                $active_check         Optional plugin active-state callback.
	 * @param callable|null                $session_initializer  Optional per-request session initializer run after authorization.
	 */
	public function __construct(
		CapabilityGuard $capability_guard,
		HttpsGuard $https_guard,
		OriginGuard $origin_guard,
		FormContextManager $form_context_manager,
		RateLimiter $rate_limiter,
		?CaptchaBindingInterface $captcha_binding = null,
		?callable $active_check = null,
		?callable $session_initializer = null
	) {
		$this->capability_guard     = $capability_guard;
		$this->https_guard          = $https_guard;
		$this->origin_guard         = $origin_guard;
		$this->form_context_manager = $form_context_manager;
		$this->rate_limiter         = $rate_limiter;
		$this->captcha_binding      = $captcha_binding;
		$this->active_check         = $active_check;
		$this->session_initializer  = $session_initializer;
	}

	/**
	 * Evaluates all security controls required by the given SecurityPolicy in fail-closed order.
	 *
	 * @param SecurityRequest $request Normalized incoming request snapshot.
	 * @param SecurityPolicy  $policy  Endpoint security policy.
	 * @return SecurityAuthorizationResult|SafeErrorEnvelope Verified context/rate-limit result or secret-free error envelope.
	 */
	public function authorize( SecurityRequest $request, SecurityPolicy $policy ) {
		if ( $policy->require_active_plugin() && null !== $this->active_check && ! (bool) ( $this->active_check )() ) {
			return SafeErrorEnvelope::make(
				'mc_plugin_inactive',
				Localization::translate( 'Booking service is inactive.' ),
				503
			);
		}

		if ( $policy->require_https() ) {
			$https_result = $this->https_guard->verify( $request );
			if ( true !== $https_result ) {
				return $https_result;
			}
		}

		if ( $policy->validate_origin() ) {
			$origin_result = $this->origin_guard->verify( $request, $policy->require_origin_header() );
			if ( true !== $origin_result ) {
				return $origin_result;
			}
		}

		if ( $policy->require_admin_capability() ) {
			$cap_result = $this->verify_admin_capability();
			if ( true !== $cap_result ) {
				return $cap_result;
			}
		}

		$form_context = null;
		if ( $policy->require_form_context() ) {
			$context_result = $this->form_context_manager->verify_context( $request, $policy->require_form_token() );
			if ( $context_result instanceof SafeErrorEnvelope ) {
				return $context_result;
			}
			$form_context = $context_result;
		}

		$rate_limit_result = null;
		$rule              = $policy->rate_limit_rule();
		if ( null !== $rule ) {
			$rate_limit_result = $this->rate_limiter->check( $rule, $request, $form_context );
			if ( ! $rate_limit_result->is_allowed() ) {
				return SafeErrorEnvelope::make(
					'rate_limited',
					Localization::translate( 'Too many requests. Please wait a moment and try again.' ),
					429,
					[
						'retry_after' => $rate_limit_result->retry_after_seconds(),
					]
				);
			}
		}

		if ( $policy->require_captcha() ) {
			if ( null === $this->captcha_binding || null === $form_context ) {
				return SafeErrorEnvelope::internal_error();
			}

			$captcha_result = $this->captcha_binding->verify_and_consume( $request, $form_context );
			if ( true !== $captcha_result ) {
				return $captcha_result;
			}
		}

		return new SecurityAuthorizationResult( $form_context, $rate_limit_result );
	}

	/**
	 * Builds a reusable WordPress REST permission_callback enforcing the given SecurityPolicy.
	 *
	 * @param SecurityPolicy $policy Endpoint security policy.
	 * @return callable(mixed=): (bool|\WP_Error|SafeErrorEnvelope)
	 */
	public function create_rest_permission_callback( SecurityPolicy $policy ): callable {
		return function ( $request = null ) use ( $policy ) {
			try {
				$security_request = $this->normalize_rest_request( $request );
				$outcome          = $this->authorize( $security_request, $policy );
			} catch ( Throwable $exception ) {
				$outcome = SafeErrorEnvelope::from_throwable( $exception );
			}

			if ( $outcome instanceof SecurityAuthorizationResult ) {
				return true;
			}

			return $this->to_boundary_error( $outcome );
		};
	}

	/**
	 * Wraps an endpoint handler with policy enforcement and secret-free Throwable containment.
	 *
	 * @param SecurityPolicy $policy  Endpoint security policy.
	 * @param callable       $handler Controller callable receiving (SecurityRequest|object, SecurityAuthorizationResult).
	 * @return callable(mixed=): mixed
	 */
	public function wrap_handler( SecurityPolicy $policy, callable $handler ): callable {
		return function ( $request = null ) use ( $policy, $handler ) {
			try {
				$security_request = $this->normalize_rest_request( $request );
				$outcome          = $this->authorize( $security_request, $policy );

				if ( $outcome instanceof SafeErrorEnvelope ) {
					return $this->to_boundary_error( $outcome );
				}

				if ( null !== $this->session_initializer ) {
					( $this->session_initializer )();
				}

				return $handler( $security_request, $outcome, $request );
			} catch ( Throwable $exception ) {
				return $this->to_boundary_error( SafeErrorEnvelope::from_throwable( $exception ) );
			}
		};
	}

	/**
	 * Evaluates CapabilityGuard and normalizes denials into secret-free SafeErrorEnvelopes.
	 *
	 * @return bool|SafeErrorEnvelope
	 */
	private function verify_admin_capability() {
		try {
			$result = $this->capability_guard->authorize_admin_rest_request( $this->active_check );
		} catch ( RuntimeException $exception ) {
			$status = in_array( (int) $exception->getCode(), [ 401, 403, 503 ], true )
				? (int) $exception->getCode()
				: 403;

			if ( 401 === $status ) {
				return SafeErrorEnvelope::make(
					'rest_forbidden',
					Localization::translate( 'Authentication is required.' ),
					401
				);
			}

			if ( 503 === $status ) {
				return SafeErrorEnvelope::make(
					'mc_plugin_inactive',
					Localization::translate( 'Booking service is inactive.' ),
					503
				);
			}

			return SafeErrorEnvelope::make(
				'mc_forbidden',
				Localization::translate( 'You are not allowed to manage clinic bookings.' ),
				403
			);
		}

		if ( true === $result ) {
			return true;
		}

		if ( class_exists( '\\WP_Error' ) && $result instanceof \WP_Error ) {
			$data   = $result->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 403;

			return SafeErrorEnvelope::make(
				(string) $result->get_error_code(),
				(string) $result->get_error_message(),
				$status
			);
		}

		return SafeErrorEnvelope::make(
			'mc_forbidden',
			Localization::translate( 'You are not allowed to manage clinic bookings.' ),
			403
		);
	}

	/**
	 * Normalizes a WP_REST_Request, SecurityRequest, or null into a SecurityRequest.
	 *
	 * @param mixed $request Incoming request object or null.
	 * @return SecurityRequest
	 */
	private function normalize_rest_request( $request ): SecurityRequest {
		if ( $request instanceof SecurityRequest ) {
			return $request;
		}

		if ( is_object( $request ) ) {
			return SecurityRequest::from_wp_rest_request( $request );
		}

		return SecurityRequest::from_globals();
	}

	/**
	 * Converts a SafeErrorEnvelope to WP_Error in WordPress runtime or retains SafeErrorEnvelope in unit tests.
	 *
	 * @param SafeErrorEnvelope $envelope Secret-free error envelope.
	 * @return \WP_Error|SafeErrorEnvelope
	 */
	private function to_boundary_error( SafeErrorEnvelope $envelope ) {
		if ( class_exists( '\\WP_Error' ) ) {
			return $envelope->to_wp_error();
		}

		return $envelope;
	}
}
