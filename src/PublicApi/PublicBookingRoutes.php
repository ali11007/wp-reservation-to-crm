<?php
/**
 * Guarded public route registrar for services, doctors, slots, holds, and CAPTCHA boundaries (IMP-035).
 *
 * @package MahanClinic\Booking\PublicApi
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\PublicApi;

use MahanClinic\Booking\Http\RateLimitRule;
use MahanClinic\Booking\Http\RequestSecurityMiddleware;
use MahanClinic\Booking\Http\RouteRegistry;
use MahanClinic\Booking\Http\SecurityPolicy;
use MahanClinic\Booking\PublicApi\Controller\PublicBookingsController;
use MahanClinic\Booking\PublicApi\Controller\PublicCaptchaController;
use MahanClinic\Booking\PublicApi\Controller\PublicCatalogAndSlotsController;
use MahanClinic\Booking\PublicApi\Controller\PublicHoldsController;

/**
 * Registers public read, hold, CAPTCHA, and (when configured) booking submission routes under mahan-clinic/v1.
 */
final class PublicBookingRoutes {

	/**
	 * Regex matching 36-character UUID path parameters cleanly for route dispatch.
	 *
	 * @var string
	 */
	private const UUID_PATTERN = '[0-9a-fA-F-]{36}';

	/**
	 * Request security middleware.
	 *
	 * @var RequestSecurityMiddleware
	 */
	private RequestSecurityMiddleware $security;

	/**
	 * Catalog and slots controller.
	 *
	 * @var PublicCatalogAndSlotsController
	 */
	private PublicCatalogAndSlotsController $catalog_and_slots;

	/**
	 * Holds acquire/release controller.
	 *
	 * @var PublicHoldsController
	 */
	private PublicHoldsController $holds;

	/**
	 * CAPTCHA controller.
	 *
	 * @var PublicCaptchaController
	 */
	private PublicCaptchaController $captcha;

	/**
	 * Rate-limit rule for public catalog/availability reads.
	 *
	 * @var RateLimitRule
	 */
	private RateLimitRule $read_rate_limit;

	/**
	 * Rate-limit rule for slot hold acquisition/release mutations.
	 *
	 * @var RateLimitRule
	 */
	private RateLimitRule $hold_rate_limit;

	/**
	 * Rate-limit rule for localized CAPTCHA challenge issuance.
	 *
	 * @var RateLimitRule
	 */
	private RateLimitRule $captcha_rate_limit;

	/**
	 * Optional booking submission controller (IMP-049).
	 *
	 * @var PublicBookingsController|null
	 */
	private ?PublicBookingsController $bookings;

	/**
	 * Rate-limit rule for final booking submissions.
	 *
	 * @var RateLimitRule
	 */
	private RateLimitRule $booking_rate_limit;

	/**
	 * Constructor.
	 *
	 * @param RequestSecurityMiddleware       $security           HTTP security middleware.
	 * @param PublicCatalogAndSlotsController $catalog_and_slots  Catalog & availability controller.
	 * @param PublicHoldsController           $holds              Hold acquire/release controller.
	 * @param PublicCaptchaController         $captcha            CAPTCHA challenge controller.
	 * @param RateLimitRule|null              $read_rate_limit    Optional public read rate limit override.
	 * @param RateLimitRule|null              $hold_rate_limit    Optional public hold rate limit override.
	 * @param RateLimitRule|null              $captcha_rate_limit Optional public CAPTCHA rate limit override.
	 * @param PublicBookingsController|null   $bookings           Optional IMP-049 booking submission controller.
	 * @param RateLimitRule|null              $booking_rate_limit Optional booking submission rate limit override.
	 */
	public function __construct(
		RequestSecurityMiddleware $security,
		PublicCatalogAndSlotsController $catalog_and_slots,
		PublicHoldsController $holds,
		PublicCaptchaController $captcha,
		?RateLimitRule $read_rate_limit = null,
		?RateLimitRule $hold_rate_limit = null,
		?RateLimitRule $captcha_rate_limit = null,
		?PublicBookingsController $bookings = null,
		?RateLimitRule $booking_rate_limit = null
	) {
		$this->security           = $security;
		$this->catalog_and_slots  = $catalog_and_slots;
		$this->holds              = $holds;
		$this->captcha            = $captcha;
		$this->read_rate_limit    = $read_rate_limit ?? new RateLimitRule( 'public_read', 60, 60, RateLimitRule::KEY_IP );
		$this->hold_rate_limit    = $hold_rate_limit ?? new RateLimitRule( 'public_hold', 20, 60, RateLimitRule::KEY_IP_AND_CONTEXT );
		$this->captcha_rate_limit = $captcha_rate_limit ?? new RateLimitRule( 'public_captcha', 15, 60, RateLimitRule::KEY_IP_AND_CONTEXT );
		$this->bookings           = $bookings;
		$this->booking_rate_limit = $booking_rate_limit ?? new RateLimitRule( 'public_booking', 10, 60, RateLimitRule::KEY_IP_AND_CONTEXT );
	}

	/**
	 * Registers all IMP-035 guarded public routes onto the RouteRegistry.
	 *
	 * Permission callbacks omit rate-limit enforcement so WordPress REST dispatch checks HTTPS/Origin/context
	 * cleanly without double-counting the per-request RateLimitRule evaluated inside each wrapped handler.
	 *
	 * @param RouteRegistry $routes Target route registry under mahan-clinic/v1.
	 * @return void
	 */
	public function register_routes( RouteRegistry $routes ): void {
		$read_permission     = $this->security->create_rest_permission_callback( SecurityPolicy::public_read( null ) );
		$mutation_permission = $this->security->create_rest_permission_callback( SecurityPolicy::public_context_mutation( null, false ) );

		$read_policy    = SecurityPolicy::public_read( $this->read_rate_limit );
		$hold_policy    = SecurityPolicy::public_context_mutation( $this->hold_rate_limit, false );
		$captcha_policy = SecurityPolicy::public_context_mutation( $this->captcha_rate_limit, false );

		$service_id_path = '(?P<service_id>' . self::UUID_PATTERN . ')';
		$doctor_id_path  = '(?P<doctor_id>' . self::UUID_PATTERN . ')';

		$routes->add_public_route(
			'/services',
			'GET',
			$this->catalog_and_slots->list_services_handler( $read_policy ),
			$read_permission
		);

		$routes->add_public_route(
			'/services/' . $service_id_path . '/doctors',
			'GET',
			$this->catalog_and_slots->list_service_doctors_handler( $read_policy ),
			$read_permission
		);

		$routes->add_public_route(
			'/doctors/' . $doctor_id_path . '/slots',
			'GET',
			$this->catalog_and_slots->list_doctor_slots_handler( $read_policy ),
			$read_permission
		);

		$routes->add_public_route(
			'/holds',
			'POST',
			$this->holds->acquire_hold_handler( $hold_policy ),
			$mutation_permission
		);

		$routes->add_public_route(
			'/holds',
			'DELETE',
			$this->holds->release_hold_handler( $hold_policy ),
			$mutation_permission
		);

		$routes->add_public_route(
			'/holds/release',
			'POST',
			$this->holds->release_hold_handler( $hold_policy ),
			$mutation_permission
		);

		$routes->add_public_route(
			'/captcha',
			'POST',
			$this->captcha->create_challenge_handler( $captcha_policy ),
			$mutation_permission
		);

		if ( null !== $this->bookings ) {
			// Single-use CAPTCHA is verified inside BookingApplicationService/PublicBookingDetailsValidator to avoid double-consumption.
			$booking_policy = SecurityPolicy::public_context_mutation( $this->booking_rate_limit, false );
			$routes->add_public_route(
				'/bookings',
				'POST',
				$this->bookings->submit_booking_handler( $booking_policy ),
				$mutation_permission
			);
		}
	}
}
