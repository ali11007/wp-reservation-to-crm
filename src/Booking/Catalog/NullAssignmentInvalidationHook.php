<?php
/**
 * Default Phase 3 no-op assignment invalidation hook (hold invalidation deferred to Phase 5).
 *
 * @package MahanClinic\Booking\Booking\Catalog
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Catalog;

/**
 * Safe default hook before Phase 5 hold invalidation is wired.
 */
final class NullAssignmentInvalidationHook implements AssignmentInvalidationHookInterface {

	/**
	 * No-op until Phase 5 invalidation is wired.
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
	): void {
		unset( $service, $doctor, $impact_request );
	}
}
