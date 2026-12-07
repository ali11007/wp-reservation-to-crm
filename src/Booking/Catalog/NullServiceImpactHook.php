<?php
/**
 * Default no-op implementation of ServiceImpactHookInterface for standalone service unit tests.
 *
 * @package MahanClinic\Booking\Booking\Catalog
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Catalog;

/**
 * No-op service impact hook when hold invalidation wiring is omitted.
 */
final class NullServiceImpactHook implements ServiceImpactHookInterface {

	/**
	 * No-op on service deactivation.
	 *
	 * @param ServiceRecord $service Affected service record.
	 * @return void
	 */
	public function on_service_deactivating( ServiceRecord $service ): void {
		unset( $service );
	}

	/**
	 * No-op on service deletion.
	 *
	 * @param ServiceRecord $service Affected service record.
	 * @return void
	 */
	public function on_service_deleting( ServiceRecord $service ): void {
		unset( $service );
	}
}
