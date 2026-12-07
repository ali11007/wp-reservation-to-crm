<?php
/**
 * Domain invalidation event interface invoked when a service-doctor assignment is removed (IMP-013 / BR-005 / CAL).
 *
 * @package MahanClinic\Booking\Booking\Catalog
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Catalog;

/**
 * Decouples Phase 3 assignment removal from Phase 4/5 hold invalidation implementation.
 */
interface AssignmentInvalidationHookInterface {

	/**
	 * Invoked inside the assignment-removal transaction after deleting the assignment and incrementing doctor revision.
	 *
	 * @param ServiceRecord                   $service        Affected service record.
	 * @param DoctorRecord                    $doctor         Affected doctor record.
	 * @param AssignmentRevisionImpactRequest $impact_request Revision-impact metadata.
	 * @return void
	 */
	public function on_assignment_removed(
		ServiceRecord $service,
		DoctorRecord $doctor,
		AssignmentRevisionImpactRequest $impact_request
	): void;
}
