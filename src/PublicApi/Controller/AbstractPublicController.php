<?php
/**
 * Shared base controller wrapping public REST boundaries with middleware policy and safe error mapping (IMP-035).
 *
 * @package MahanClinic\Booking\PublicApi\Controller
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\PublicApi\Controller;

use MahanClinic\Booking\Http\FormContext;
use MahanClinic\Booking\Http\RequestSecurityMiddleware;
use MahanClinic\Booking\Http\SecurityAuthorizationResult;
use MahanClinic\Booking\Http\SecurityPolicy;
use MahanClinic\Booking\Http\SecurityRequest;
use MahanClinic\Booking\PublicApi\Http\PublicErrorMapper;
use MahanClinic\Booking\PublicApi\Http\PublicInputValidationException;
use MahanClinic\Booking\PublicApi\Http\PublicRequestInput;
use MahanClinic\Booking\PublicApi\Http\PublicRestResponse;
use MahanClinic\Booking\Support\Localization;
use MahanClinic\Booking\Support\SafeErrorEnvelope;
use Throwable;

/**
 * Provides exception containment, form-context verification helpers, and response serialization for public controllers.
 */
abstract class AbstractPublicController {

	/**
	 * Shared request security middleware.
	 *
	 * @var RequestSecurityMiddleware
	 */
	protected RequestSecurityMiddleware $security;

	/**
	 * Constructor.
	 *
	 * @param RequestSecurityMiddleware $security Request security middleware.
	 */
	public function __construct( RequestSecurityMiddleware $security ) {
		$this->security = $security;
	}

	/**
	 * Wraps an endpoint action under the given SecurityPolicy with secret-free exception containment.
	 *
	 * @param SecurityPolicy $policy Endpoint policy (with optional rate-limit rule).
	 * @param callable       $action Action accepting (PublicRequestInput, SecurityRequest, SecurityAuthorizationResult).
	 * @return callable
	 */
	protected function wrap( SecurityPolicy $policy, callable $action ): callable {
		return $this->security->wrap_handler(
			$policy,
			function ( SecurityRequest $request, SecurityAuthorizationResult $auth, $raw_request = null ) use ( $action ) {
				try {
					$input    = new PublicRequestInput( $request, $raw_request );
					$response = $action( $input, $request, $auth );

					if ( $response instanceof PublicRestResponse ) {
						return $response->to_rest_response();
					}

					if ( $response instanceof SafeErrorEnvelope ) {
						return PublicErrorMapper::envelope_to_boundary( $response );
					}

					if ( class_exists( \WP_Error::class ) && $response instanceof \WP_Error ) {
						return $response;
					}

					return PublicRestResponse::ok( is_array( $response ) ? $response : [] )->to_rest_response();
				} catch ( Throwable $exception ) {
					return PublicErrorMapper::to_response( $exception );
				}
			}
		);
	}

	/**
	 * Requires a verified FormContext from the middleware authorization result.
	 *
	 * @param SecurityAuthorizationResult $auth Verified security authorization result.
	 * @return FormContext
	 * @throws PublicInputValidationException When context is unexpectedly absent.
	 */
	protected function require_form_context( SecurityAuthorizationResult $auth ): FormContext {
		$context = $auth->form_context();
		if ( null === $context ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Safe static localized message only.
			throw PublicInputValidationException::create(
				Localization::translate( 'Booking session context is invalid or expired.' ),
				'invalid_form_context',
				403,
				'context'
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return $context;
	}
}
