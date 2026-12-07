<?php
/**
 * Immutable result returned by RequestSecurityMiddleware on successful authorization.
 *
 * @package MahanClinic\Booking\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Http;

/**
 * Carries verified opaque FormContext and RateLimitResult for downstream controllers.
 */
final class SecurityAuthorizationResult {

	/**
	 * Verified opaque browser/form context when policy requires it.
	 *
	 * @var FormContext|null
	 */
	private ?FormContext $form_context;

	/**
	 * Rate-limit check outcome when policy applies a rate limit.
	 *
	 * @var RateLimitResult|null
	 */
	private ?RateLimitResult $rate_limit_result;

	/**
	 * Constructor.
	 *
	 * @param FormContext|null     $form_context      Verified form context.
	 * @param RateLimitResult|null $rate_limit_result Rate-limit evaluation result.
	 */
	public function __construct( ?FormContext $form_context = null, ?RateLimitResult $rate_limit_result = null ) {
		$this->form_context      = $form_context;
		$this->rate_limit_result = $rate_limit_result;
	}

	/**
	 * Returns the verified FormContext, if applicable.
	 *
	 * @return FormContext|null
	 */
	public function form_context(): ?FormContext {
		return $this->form_context;
	}

	/**
	 * Returns the RateLimitResult, if applicable.
	 *
	 * @return RateLimitResult|null
	 */
	public function rate_limit_result(): ?RateLimitResult {
		return $this->rate_limit_result;
	}
}
