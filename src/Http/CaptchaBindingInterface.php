<?php
/**
 * Middleware hook interface for single-use context-bound CAPTCHA verification.
 *
 * @package MahanClinic\Booking\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Http;

use MahanClinic\Booking\Support\SafeErrorEnvelope;

/**
 * Verifies and consumes a single-use CAPTCHA challenge bound to a verified FormContext.
 */
interface CaptchaBindingInterface {

	/**
	 * Verifies and consumes the presented CAPTCHA challenge for the verified form context.
	 *
	 * @param SecurityRequest $request Normalized incoming request.
	 * @param FormContext     $context Verified opaque form context.
	 * @return bool|SafeErrorEnvelope True when verified and consumed, or secret-free SafeErrorEnvelope on denial.
	 */
	public function verify_and_consume( SecurityRequest $request, FormContext $context );
}
