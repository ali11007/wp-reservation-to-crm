<?php
/**
 * Shared base controller wrapping administrator handlers with IMP-004 security middleware and safe error mapping (IMP-047).
 *
 * @package MahanClinic\Booking\Admin\Controller
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Controller;

use MahanClinic\Booking\Admin\Http\AdminErrorMapper;
use MahanClinic\Booking\Admin\Http\AdminRequestInput;
use MahanClinic\Booking\Admin\Http\AdminRestResponse;
use MahanClinic\Booking\Http\RequestSecurityMiddleware;
use MahanClinic\Booking\Http\SecurityAuthorizationResult;
use MahanClinic\Booking\Http\SecurityPolicy;
use MahanClinic\Booking\Http\SecurityRequest;
use MahanClinic\Booking\Support\SafeErrorEnvelope;
use Throwable;

/**
 * Provides unified admin_read and admin_mutation REST handler wrappers and safe exception translation.
 */
abstract class AbstractAdminController {

	/**
	 * Request security middleware enforcing HTTPS, Origin/Referer, and manage_options capability.
	 *
	 * @var RequestSecurityMiddleware
	 */
	private RequestSecurityMiddleware $security;

	/**
	 * Constructor.
	 *
	 * @param RequestSecurityMiddleware $security HTTP request security middleware.
	 */
	public function __construct( RequestSecurityMiddleware $security ) {
		$this->security = $security;
	}

	/**
	 * Wraps an administrator GET endpoint handler with SecurityPolicy::admin_read().
	 *
	 * @param callable $action Action accepting AdminRequestInput and returning AdminRestResponse.
	 * @return callable
	 */
	protected function read_handler( callable $action ): callable {
		return $this->wrap( SecurityPolicy::admin_read(), $action );
	}

	/**
	 * Wraps an administrator state-changing endpoint handler with SecurityPolicy::admin_mutation().
	 *
	 * @param callable $action Action accepting AdminRequestInput and returning AdminRestResponse.
	 * @return callable
	 */
	protected function mutation_handler( callable $action ): callable {
		return $this->wrap( SecurityPolicy::admin_mutation(), $action );
	}

	/**
	 * Composes middleware authorization with exception-safe response serialization.
	 *
	 * @param SecurityPolicy $policy Endpoint security policy.
	 * @param callable       $action Action accepting AdminRequestInput and returning AdminRestResponse.
	 * @return callable
	 */
	private function wrap( SecurityPolicy $policy, callable $action ): callable {
		return $this->security->wrap_handler(
			$policy,
			function ( SecurityRequest $request, SecurityAuthorizationResult $auth, $raw_request = null ) use ( $action ) {
				unset( $auth );

				try {
					$input    = new AdminRequestInput( $request, $raw_request );
					$response = $action( $input );

					if ( $response instanceof AdminRestResponse ) {
						return $response->to_rest_response();
					}

					if ( $response instanceof SafeErrorEnvelope ) {
						return class_exists( \WP_Error::class ) ? $response->to_wp_error() : $response;
					}

					if ( class_exists( \WP_Error::class ) && $response instanceof \WP_Error ) {
						return $response;
					}

					return AdminRestResponse::ok( is_array( $response ) ? $response : [] )->to_rest_response();
				} catch ( Throwable $exception ) {
					return AdminErrorMapper::to_response( $exception );
				}
			}
		);
	}
}
