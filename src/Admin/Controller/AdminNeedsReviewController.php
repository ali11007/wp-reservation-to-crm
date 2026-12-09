<?php
/**
 * Administrator HTTP boundary controller for listing, diagnosing, and finalizing needs_review_locked incidents (IMP-048 / FR-022).
 *
 * @package MahanClinic\Booking\Admin\Controller
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Controller;

use MahanClinic\Booking\Admin\Dto\FinalizeNeedsReviewSlotRequest;
use MahanClinic\Booking\Admin\Dto\NeedsReviewFilterRequest;
use MahanClinic\Booking\Admin\Http\AdminRequestInput;
use MahanClinic\Booking\Admin\Http\AdminRestResponse;
use MahanClinic\Booking\Booking\Slots\NeedsReviewIncidentService;
use MahanClinic\Booking\Booking\Slots\NeedsReviewSlotItem;
use MahanClinic\Booking\Http\RequestSecurityMiddleware;

/**
 * Exposes manage_options incident queues, redacted diagnostics, and one-way booked|unavailable finalization only.
 */
final class AdminNeedsReviewController extends AbstractAdminController {

	/**
	 * Needs-review incident finalization and diagnostic service.
	 *
	 * @var NeedsReviewIncidentService
	 */
	private NeedsReviewIncidentService $incidents;

	/**
	 * Constructor.
	 *
	 * @param RequestSecurityMiddleware  $security  HTTP request security middleware.
	 * @param NeedsReviewIncidentService $incidents Needs-review incident domain service.
	 */
	public function __construct( RequestSecurityMiddleware $security, NeedsReviewIncidentService $incidents ) {
		parent::__construct( $security );
		$this->incidents = $incidents;
	}

	/**
	 * Returns handler for listing unresolved needs_review_locked slots with zero customer/CRM payload exposure.
	 *
	 * @return callable
	 */
	public function list_slots_handler(): callable {
		return $this->read_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$filter = NeedsReviewFilterRequest::from_input( $input );
				$items  = $this->incidents->list_needs_review_slots(
					$filter->doctor_id(),
					$filter->include_past()
				);

				return AdminRestResponse::ok(
					[
						'total_count' => count( $items ),
						'slots'       => array_map(
							static fn ( NeedsReviewSlotItem $item ): array => $item->to_array(),
							$items
						),
					],
					[
						'Cache-Control' => 'no-store',
					]
				);
			}
		);
	}

	/**
	 * Returns handler for retrieving redacted needs-review incident diagnostics and recovery/finalization audit events.
	 *
	 * @return callable
	 */
	public function get_diagnostics_handler(): callable {
		return $this->read_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$filter = NeedsReviewFilterRequest::from_input( $input );
				$diag   = $this->incidents->get_diagnostics(
					$filter->doctor_id(),
					$filter->recent_incident_limit()
				);

				return AdminRestResponse::ok(
					[
						'diagnostics' => $diag->to_array(),
					],
					[
						'Cache-Control' => 'no-store',
					]
				);
			}
		);
	}

	/**
	 * Returns handler for strictly finalizing a needs_review_locked slot solely to booked or unavailable.
	 *
	 * @return callable
	 */
	public function finalize_slot_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$dto    = FinalizeNeedsReviewSlotRequest::from_input( $input );
				$result = $this->incidents->finalize_slot(
					$dto->slot_id(),
					$dto->target_state(),
					$dto->doctor_id()
				);

				return AdminRestResponse::ok(
					[
						'result' => $result->to_array(),
					],
					[
						'Cache-Control' => 'no-store',
					]
				);
			}
		);
	}
}
