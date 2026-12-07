<?php
/**
 * Mapping-publication gate contract checking whether a local service extra key has an approved compatible Didar Deal field map.
 *
 * @package MahanClinic\Booking\Booking\Catalog
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Catalog;

/**
 * Prevents unmapped service extras from being published (BR-023 / FR-018 / IMP-011).
 */
interface ExtraFieldMappingCheckerInterface {

	/**
	 * Returns true only when the stable extra key has an active compatible Deal TextBox mapping.
	 *
	 * @param string $local_key Canonical service extra field key.
	 * @return bool
	 */
	public function is_extra_key_mapped_and_compatible( string $local_key ): bool;
}
