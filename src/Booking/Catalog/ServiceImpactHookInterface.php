<?php
/**
 * Domain invalidation hook interface for service deactivation and deletion (BR-020 / FR-006 / CAL / IMP-020).
 *
 * @package MahanClinic\Booking\Booking\Catalog
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Catalog;

/**
 * Allows ServiceDomainService deactivation and deletion transactions to trigger hold invalidation and revision bumps.
 */
interface ServiceImpactHookInterface {

	/**
	 * Invoked inside the service-deactivation transaction after locking the service row and before updating is_active=0.
	 *
	 * @param ServiceRecord $service Locked active service transitioning to inactive.
	 * @return void
	 */
	public function on_service_deactivating( ServiceRecord $service ): void;

	/**
	 * Invoked inside the service-deletion transaction after locking the service row and before deleting assignments and service.
	 *
	 * @param ServiceRecord $service Locked service being deleted.
	 * @return void
	 */
	public function on_service_deleting( ServiceRecord $service ): void;
}
