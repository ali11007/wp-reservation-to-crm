<?php
/**
 * Administrator HTTP boundary controller for reading and saving per-locale plain-text booking terms (IMP-047).
 *
 * @package MahanClinic\Booking\Admin\Controller
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Controller;

use MahanClinic\Booking\Admin\Dto\AdminCatalogSerializer;
use MahanClinic\Booking\Admin\Dto\SaveBookingTermsRequest;
use MahanClinic\Booking\Admin\Http\AdminRequestInput;
use MahanClinic\Booking\Admin\Http\AdminRestResponse;
use MahanClinic\Booking\Booking\Terms\BookingTermsService;
use MahanClinic\Booking\Http\RequestSecurityMiddleware;

/**
 * Exposes manage_options endpoints for reading and persisting three-locale plain-text booking terms.
 */
final class AdminTermsController extends AbstractAdminController {

	/**
	 * Booking terms domain service.
	 *
	 * @var BookingTermsService
	 */
	private BookingTermsService $terms;

	/**
	 * Constructor.
	 *
	 * @param RequestSecurityMiddleware $security HTTP request security middleware.
	 * @param BookingTermsService       $terms    Booking terms domain service.
	 */
	public function __construct( RequestSecurityMiddleware $security, BookingTermsService $terms ) {
		parent::__construct( $security );
		$this->terms = $terms;
	}

	/**
	 * Returns handler for fetching localized booking terms for the admin editor.
	 *
	 * @return callable
	 */
	public function get_terms_handler(): callable {
		return $this->read_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				unset( $input );

				return AdminRestResponse::ok(
					AdminCatalogSerializer::booking_terms( $this->terms->get_terms_for_admin() )
				);
			}
		);
	}

	/**
	 * Returns handler for validating and saving three-locale plain-text booking terms.
	 *
	 * @return callable
	 */
	public function save_terms_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$dto   = SaveBookingTermsRequest::from_input( $input );
				$saved = $this->terms->save_terms( $dto->terms() );

				return AdminRestResponse::ok( AdminCatalogSerializer::booking_terms( $saved ) );
			}
		);
	}
}
