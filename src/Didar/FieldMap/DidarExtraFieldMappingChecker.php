<?php
/**
 * Service-extra mapping checker gating extra-field publication against approved compatible Deal maps (BR-023 / FR-018 / IMP-014).
 *
 * @package MahanClinic\Booking\Didar\FieldMap
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\FieldMap;

use MahanClinic\Booking\Booking\Catalog\ExtraFieldMappingCheckerInterface;

/**
 * Ensures Release 1 publishes no service extras absent an approved, seeded, compatible optional Deal TextBox map.
 */
final class DidarExtraFieldMappingChecker implements ExtraFieldMappingCheckerInterface {

	/**
	 * Field-map repository.
	 *
	 * @var DidarFieldMapRepository
	 */
	private DidarFieldMapRepository $repository;

	/**
	 * Developer-approved registry (contains zero extras in Release 1).
	 *
	 * @var ApprovedFixedFieldRegistry
	 */
	private ApprovedFixedFieldRegistry $registry;

	/**
	 * Constructor.
	 *
	 * @param DidarFieldMapRepository         $repository Field-map repository.
	 * @param ApprovedFixedFieldRegistry|null $registry   Optional approved registry override.
	 */
	public function __construct(
		DidarFieldMapRepository $repository,
		?ApprovedFixedFieldRegistry $registry = null
	) {
		$this->repository = $repository;
		$this->registry   = $registry ?? new ApprovedFixedFieldRegistry();
	}

	/**
	 * Returns true only when the extra key is explicitly approved post-Release-1 and has a compatible persisted TextBox map.
	 *
	 * @param string $local_key Canonical service extra field key.
	 * @return bool
	 */
	public function is_extra_key_mapped_and_compatible( string $local_key ): bool {
		$trimmed_key = trim( $local_key );
		if ( ! $this->registry->is_approved_extra_key( $trimmed_key ) ) {
			return false;
		}

		$definition = $this->registry->find( $trimmed_key );
		if ( null === $definition || $definition->is_fixed() ) {
			return false;
		}

		$records = $this->repository->list_all();
		$record  = $records[ $definition->local_key() ] ?? null;
		$counts  = DidarFieldMapService::count_didar_keys( $records );

		return AdminFieldMapReviewItem::STATUS_COMPATIBLE === DidarFieldMapService::classify_compatibility(
			$definition,
			$record,
			$counts
		);
	}
}
