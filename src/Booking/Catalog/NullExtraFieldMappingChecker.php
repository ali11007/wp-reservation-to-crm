<?php
/**
 * Default Release 1 mapping checker returning false for all service extras (didar-deal-field-mapping.md).
 *
 * @package MahanClinic\Booking\Booking\Catalog
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Catalog;

/**
 * Ensures no local service extra can be marked public until an approved mapping registry is wired.
 */
final class NullExtraFieldMappingChecker implements ExtraFieldMappingCheckerInterface {

	/**
	 * Always returns false (Release 1 has no approved service-specific extra mappings).
	 *
	 * @param string $local_key Canonical service extra field key.
	 * @return bool
	 */
	public function is_extra_key_mapped_and_compatible( string $local_key ): bool {
		unset( $local_key );

		return false;
	}
}
