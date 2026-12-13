<?php
/**
 * Public REST controller generating context-bound localized arithmetic CAPTCHA challenges (IMP-035).
 *
 * @package MahanClinic\Booking\PublicApi\Controller
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\PublicApi\Controller;

use MahanClinic\Booking\Captcha\ArithmeticCaptchaService;
use MahanClinic\Booking\Http\FormContextManager;
use MahanClinic\Booking\Http\RequestSecurityMiddleware;
use MahanClinic\Booking\Http\SecurityAuthorizationResult;
use MahanClinic\Booking\Http\SecurityPolicy;
use MahanClinic\Booking\Http\SecurityRequest;
use MahanClinic\Booking\PublicApi\Http\PublicReadinessGate;
use MahanClinic\Booking\PublicApi\Http\PublicRequestInput;
use MahanClinic\Booking\PublicApi\Http\PublicRestResponse;

/**
 * Handles POST /captcha without ever exposing expected answers or context secrets.
 */
final class PublicCaptchaController extends AbstractPublicController {

	/**
	 * Allowed top-level payload parameters.
	 *
	 * @var string[]
	 */
	private const ALLOWED_PARAMS = [
		'locale',
		FormContextManager::FORM_TOKEN_PARAM,
	];

	/**
	 * Readiness, maintenance, and timezone gate.
	 *
	 * @var PublicReadinessGate
	 */
	private PublicReadinessGate $readiness_gate;

	/**
	 * Localized single-use arithmetic CAPTCHA service.
	 *
	 * @var ArithmeticCaptchaService
	 */
	private ArithmeticCaptchaService $captcha;

	/**
	 * Constructor.
	 *
	 * @param RequestSecurityMiddleware $security       Request security middleware.
	 * @param PublicReadinessGate       $readiness_gate Readiness/maintenance/timezone gate.
	 * @param ArithmeticCaptchaService  $captcha        CAPTCHA service.
	 */
	public function __construct(
		RequestSecurityMiddleware $security,
		PublicReadinessGate $readiness_gate,
		ArithmeticCaptchaService $captcha
	) {
		parent::__construct( $security );
		$this->readiness_gate = $readiness_gate;
		$this->captcha        = $captcha;
	}

	/**
	 * Returns handler for POST /captcha (context-bound challenge generation).
	 *
	 * @param SecurityPolicy $policy Context-mutation policy with rate limit.
	 * @return callable
	 */
	public function create_challenge_handler( SecurityPolicy $policy ): callable {
		return $this->wrap(
			$policy,
			function ( PublicRequestInput $input, SecurityRequest $request, SecurityAuthorizationResult $auth ): PublicRestResponse {
				unset( $request );
				$this->readiness_gate->require_ready_timezone();
				$context = $this->require_form_context( $auth );

				$input->assert_allowed_body_keys( self::ALLOWED_PARAMS );
				$locale = $input->require_locale( [ 'locale' ] );

				$challenge = $this->captcha->create_challenge( $context, $locale );
				$raw       = $challenge->to_array();

				return PublicRestResponse::created(
					[
						'challengeId' => $raw['challenge_id'],
						'locale'      => $raw['locale'],
						'direction'   => $raw['direction'],
						'prompt'      => $raw['prompt'],
						'expiresAt'   => $raw['expires_at'],
					]
				);
			}
		);
	}
}
