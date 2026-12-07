<?php
/**
 * Administrator catalog impact preview, confirmation-gated mutation, and active tombstone query service (BR-005/020 / AC-007 / IMP-020).
 *
 * @package MahanClinic\Booking\Booking\Catalog
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Catalog;

use InvalidArgumentException;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRecord;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\InvalidationResult;
use MahanClinic\Booking\Booking\Slots\SlotHoldRepository;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Support\Uuid;

/**
 * Orchestrates non-sensitive impact warnings, confirmation gates, hold invalidation, tombstones, and revision updates.
 */
final class CatalogImpactService {

	/**
	 * Doctor domain service.
	 *
	 * @var DoctorService
	 */
	private DoctorService $doctor_service;

	/**
	 * Service domain service.
	 *
	 * @var ServiceDomainService
	 */
	private ServiceDomainService $service_domain;

	/**
	 * Service-doctor assignment service.
	 *
	 * @var ServiceDoctorAssignmentService
	 */
	private ServiceDoctorAssignmentService $assignment_service;

	/**
	 * Doctor repository.
	 *
	 * @var DoctorRepository
	 */
	private DoctorRepository $doctors;

	/**
	 * Service repository.
	 *
	 * @var ServiceRepository
	 */
	private ServiceRepository $services;

	/**
	 * Assignment repository.
	 *
	 * @var ServiceDoctorAssignmentRepository
	 */
	private ServiceDoctorAssignmentRepository $assignments;

	/**
	 * Slot repository.
	 *
	 * @var DoctorSlotRepository
	 */
	private DoctorSlotRepository $slots;

	/**
	 * Hold repository for active hold counting without exposing owner/context secrets.
	 *
	 * @var SlotHoldRepository
	 */
	private SlotHoldRepository $holds;

	/**
	 * Immutable tombstone repository.
	 *
	 * @var BookedTombstoneRepository
	 */
	private BookedTombstoneRepository $tombstones;

	/**
	 * Capability guard enforcing manage_options.
	 *
	 * @var CapabilityGuard
	 */
	private CapabilityGuard $capability_guard;

	/**
	 * Optional invalidation hook collector for exact mutation reporting.
	 *
	 * @var CatalogSlotInvalidationHook|null
	 */
	private ?CatalogSlotInvalidationHook $invalidation_hook;

	/**
	 * Constructor.
	 *
	 * @param DoctorService                     $doctor_service     Doctor domain service.
	 * @param ServiceDomainService              $service_domain     Service domain service.
	 * @param ServiceDoctorAssignmentService    $assignment_service Assignment domain service.
	 * @param DoctorRepository                  $doctors            Doctor repository.
	 * @param ServiceRepository                 $services           Service repository.
	 * @param ServiceDoctorAssignmentRepository $assignments        Assignment repository.
	 * @param DoctorSlotRepository              $slots              Slot repository.
	 * @param SlotHoldRepository                $holds              Hold repository.
	 * @param BookedTombstoneRepository         $tombstones         Tombstone repository.
	 * @param CapabilityGuard                   $capability_guard   Capability guard.
	 * @param CatalogSlotInvalidationHook|null  $invalidation_hook  Optional invalidation hook collector.
	 */
	public function __construct(
		DoctorService $doctor_service,
		ServiceDomainService $service_domain,
		ServiceDoctorAssignmentService $assignment_service,
		DoctorRepository $doctors,
		ServiceRepository $services,
		ServiceDoctorAssignmentRepository $assignments,
		DoctorSlotRepository $slots,
		SlotHoldRepository $holds,
		BookedTombstoneRepository $tombstones,
		CapabilityGuard $capability_guard,
		?CatalogSlotInvalidationHook $invalidation_hook = null
	) {
		$this->doctor_service     = $doctor_service;
		$this->service_domain     = $service_domain;
		$this->assignment_service = $assignment_service;
		$this->doctors            = $doctors;
		$this->services           = $services;
		$this->assignments        = $assignments;
		$this->slots              = $slots;
		$this->holds              = $holds;
		$this->tombstones         = $tombstones;
		$this->capability_guard   = $capability_guard;
		$this->invalidation_hook  = $invalidation_hook;
	}

	/**
	 * Previews non-sensitive impact of deactivating a doctor.
	 *
	 * @param string $doctor_uuid Canonical doctor UUID string.
	 * @return CatalogImpactWarning
	 * @throws CatalogImpactException When unauthorized, UUID is invalid, or doctor is missing.
	 */
	public function preview_doctor_deactivation( string $doctor_uuid ): CatalogImpactWarning {
		$this->assert_admin_authorized();
		$doctor_binary = $this->parse_uuid( $doctor_uuid, 'doctor' );
		$doctor        = $this->doctors->find_by_id( $doctor_binary );
		if ( null === $doctor ) {
			throw CatalogImpactException::not_found( 'Doctor record not found.' );
		}

		return $this->build_doctor_warning(
			CatalogImpactWarning::OP_DOCTOR_DEACTIVATE,
			$doctor,
			$doctor->is_active()
		);
	}

	/**
	 * Previews non-sensitive impact of deleting a doctor (including future terminal tombstones and commit-lease block).
	 *
	 * @param string $doctor_uuid Canonical doctor UUID string.
	 * @return CatalogImpactWarning
	 * @throws CatalogImpactException When unauthorized, UUID is invalid, or doctor is missing.
	 */
	public function preview_doctor_deletion( string $doctor_uuid ): CatalogImpactWarning {
		$this->assert_admin_authorized();
		$doctor_binary = $this->parse_uuid( $doctor_uuid, 'doctor' );
		$doctor        = $this->doctors->find_by_id( $doctor_binary );
		if ( null === $doctor ) {
			throw CatalogImpactException::not_found( 'Doctor record not found.' );
		}

		return $this->build_doctor_warning(
			CatalogImpactWarning::OP_DOCTOR_DELETE,
			$doctor,
			true
		);
	}

	/**
	 * Previews non-sensitive impact of deactivating a service.
	 *
	 * @param string $service_uuid Canonical service UUID string.
	 * @return CatalogImpactWarning
	 * @throws CatalogImpactException When unauthorized, UUID is invalid, or service is missing.
	 */
	public function preview_service_deactivation( string $service_uuid ): CatalogImpactWarning {
		$this->assert_admin_authorized();
		$service_binary = $this->parse_uuid( $service_uuid, 'service' );
		$service        = $this->services->find_by_id( $service_binary );
		if ( null === $service ) {
			throw CatalogImpactException::not_found( 'Service record not found.' );
		}

		return $this->build_service_warning(
			CatalogImpactWarning::OP_SERVICE_DEACTIVATE,
			$service,
			$service->is_active()
		);
	}

	/**
	 * Previews non-sensitive impact of deleting a service.
	 *
	 * @param string $service_uuid Canonical service UUID string.
	 * @return CatalogImpactWarning
	 * @throws CatalogImpactException When unauthorized, UUID is invalid, or service is missing.
	 */
	public function preview_service_deletion( string $service_uuid ): CatalogImpactWarning {
		$this->assert_admin_authorized();
		$service_binary = $this->parse_uuid( $service_uuid, 'service' );
		$service        = $this->services->find_by_id( $service_binary );
		if ( null === $service ) {
			throw CatalogImpactException::not_found( 'Service record not found.' );
		}

		return $this->build_service_warning(
			CatalogImpactWarning::OP_SERVICE_DELETE,
			$service,
			true
		);
	}

	/**
	 * Previews non-sensitive impact of removing one service-doctor assignment.
	 *
	 * @param string $service_uuid Canonical service UUID string.
	 * @param string $doctor_uuid  Canonical doctor UUID string.
	 * @return CatalogImpactWarning
	 * @throws CatalogImpactException When unauthorized, UUIDs are invalid, or service/doctor is missing.
	 */
	public function preview_assignment_removal( string $service_uuid, string $doctor_uuid ): CatalogImpactWarning {
		$this->assert_admin_authorized();
		$service_binary = $this->parse_uuid( $service_uuid, 'service' );
		$doctor_binary  = $this->parse_uuid( $doctor_uuid, 'doctor' );

		$service = $this->services->find_by_id( $service_binary );
		if ( null === $service ) {
			throw CatalogImpactException::not_found( 'Service record not found.' );
		}

		$doctor = $this->doctors->find_by_id( $doctor_binary );
		if ( null === $doctor ) {
			throw CatalogImpactException::not_found( 'Doctor record not found.' );
		}

		if ( ! $this->assignments->is_assigned( $service_binary, $doctor_binary, false ) ) {
			return new CatalogImpactWarning(
				CatalogImpactWarning::OP_ASSIGNMENT_REMOVE,
				false,
				true,
				null,
				$service->service_id(),
				[],
				0,
				0,
				0,
				0,
				0,
				0,
				0,
				false
			);
		}

		return $this->build_doctors_impact_warning(
			CatalogImpactWarning::OP_ASSIGNMENT_REMOVE,
			$service->service_id(),
			[ $doctor_binary ],
			true,
			false
		);
	}

	/**
	 * Previews non-sensitive impact of syncing a service's assigned doctors (requiring confirmation if any assignments are removed).
	 *
	 * @param string   $service_uuid         Canonical service UUID string.
	 * @param string[] $desired_doctor_uuids Desired assigned doctor UUID strings.
	 * @return CatalogImpactWarning
	 * @throws CatalogImpactException When unauthorized, UUIDs are invalid/duplicated, or service/doctor is missing.
	 */
	public function preview_service_assignments_sync( string $service_uuid, array $desired_doctor_uuids ): CatalogImpactWarning {
		$this->assert_admin_authorized();
		$service_binary = $this->parse_uuid( $service_uuid, 'service' );
		$desired_map    = $this->parse_desired_doctor_map( $desired_doctor_uuids );

		$service = $this->services->find_by_id( $service_binary );
		if ( null === $service ) {
			throw CatalogImpactException::not_found( 'Service record not found.' );
		}

		foreach ( array_keys( $desired_map ) as $doctor_binary ) {
			if ( null === $this->doctors->find_by_id( $doctor_binary ) ) {
				throw CatalogImpactException::not_found( 'Assigned doctor record not found.' );
			}
		}

		$current_ids        = $this->assignments->list_assigned_doctor_ids( $service_binary, false );
		$removed_doctor_ids = [];
		foreach ( $current_ids as $doctor_binary ) {
			if ( ! isset( $desired_map[ $doctor_binary ] ) ) {
				$removed_doctor_ids[] = $doctor_binary;
			}
		}

		if ( [] === $removed_doctor_ids ) {
			return new CatalogImpactWarning(
				CatalogImpactWarning::OP_SERVICE_ASSIGNMENTS_SYNC,
				false,
				true,
				null,
				$service->service_id(),
				[],
				0,
				0,
				0,
				0,
				0,
				0,
				0,
				false
			);
		}

		return $this->build_doctors_impact_warning(
			CatalogImpactWarning::OP_SERVICE_ASSIGNMENTS_SYNC,
			$service->service_id(),
			$removed_doctor_ids,
			true,
			false
		);
	}

	/**
	 * Deactivates a doctor after warning/confirmation, invalidating holds and bumping calendar revision while preserving slots.
	 *
	 * @param string $doctor_uuid    Canonical doctor UUID string.
	 * @param bool   $confirm_impact Explicit administrator confirmation.
	 * @return CatalogImpactResult
	 * @throws CatalogImpactException When unauthorized, missing, or unconfirmed.
	 */
	public function deactivate_doctor( string $doctor_uuid, bool $confirm_impact = false ): CatalogImpactResult {
		$warning = $this->preview_doctor_deactivation( $doctor_uuid );

		if ( ! $warning->requires_confirmation() ) {
			$existing = $this->doctors->find_by_id( $this->parse_uuid( $doctor_uuid, 'doctor' ) );

			return new CatalogImpactResult(
				CatalogImpactWarning::OP_DOCTOR_DEACTIVATE,
				false,
				$warning,
				0,
				0,
				0,
				[],
				$existing
			);
		}

		if ( ! $confirm_impact ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Non-sensitive impact warning summary.
			throw CatalogImpactException::confirmation_required( $warning );
		}

		$this->reset_hook_results();

		try {
			$updated = $this->doctor_service->deactivate( $doctor_uuid );
		} catch ( CatalogValidationException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Safe translated domain exception.
			throw $this->translate_catalog_exception( $exception );
		}

		$summary = $this->summarize_hook_results();

		return new CatalogImpactResult(
			CatalogImpactWarning::OP_DOCTOR_DEACTIVATE,
			true,
			$warning,
			$summary['holds_invalidated_count'],
			$summary['unbooked_slots_removed_count'],
			0,
			$summary['affected_doctor_ids'],
			$updated
		);
	}

	/**
	 * Deletes a doctor after warning/confirmation, invalidating holds, cleaning unbooked slots, and creating immutable tombstones.
	 *
	 * @param string $doctor_uuid    Canonical doctor UUID string.
	 * @param bool   $confirm_impact Explicit administrator confirmation.
	 * @return CatalogImpactResult
	 * @throws CatalogImpactException When unauthorized, missing, unconfirmed, or blocked by booking_in_progress.
	 */
	public function delete_doctor( string $doctor_uuid, bool $confirm_impact = false ): CatalogImpactResult {
		$warning = $this->preview_doctor_deletion( $doctor_uuid );

		if ( ! $confirm_impact ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Non-sensitive impact warning summary.
			throw CatalogImpactException::confirmation_required( $warning );
		}

		if ( ! $warning->can_proceed() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Non-sensitive impact warning summary.
			throw CatalogImpactException::booking_in_progress_blocked( $warning );
		}

		$this->reset_hook_results();

		try {
			$result = $this->doctor_service->delete( $doctor_uuid );
		} catch ( CatalogValidationException $exception ) {
			if ( false !== stripos( $exception->getMessage(), 'booking commit lease' ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Non-sensitive impact warning summary.
				throw CatalogImpactException::booking_in_progress_blocked( $warning );
			}

			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Safe translated domain exception.
			throw $this->translate_catalog_exception( $exception );
		}

		$summary = $this->summarize_hook_results();

		return new CatalogImpactResult(
			CatalogImpactWarning::OP_DOCTOR_DELETE,
			$result['deleted'],
			$warning,
			$summary['holds_invalidated_count'],
			$summary['unbooked_slots_removed_count'],
			$result['tombstones_created'],
			$summary['affected_doctor_ids']
		);
	}

	/**
	 * Deactivates a service after warning/confirmation, removing eligibility and invalidating assigned doctors' holds.
	 *
	 * @param string $service_uuid   Canonical service UUID string.
	 * @param bool   $confirm_impact Explicit administrator confirmation.
	 * @return CatalogImpactResult
	 * @throws CatalogImpactException When unauthorized, missing, or unconfirmed.
	 */
	public function deactivate_service( string $service_uuid, bool $confirm_impact = false ): CatalogImpactResult {
		$warning = $this->preview_service_deactivation( $service_uuid );

		if ( ! $warning->requires_confirmation() ) {
			$existing = $this->services->find_by_id( $this->parse_uuid( $service_uuid, 'service' ) );

			return new CatalogImpactResult(
				CatalogImpactWarning::OP_SERVICE_DEACTIVATE,
				false,
				$warning,
				0,
				0,
				0,
				[],
				null,
				$existing
			);
		}

		if ( ! $confirm_impact ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Non-sensitive impact warning summary.
			throw CatalogImpactException::confirmation_required( $warning );
		}

		$this->reset_hook_results();

		try {
			$updated = $this->service_domain->deactivate( $service_uuid );
		} catch ( CatalogValidationException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Safe translated domain exception.
			throw $this->translate_catalog_exception( $exception );
		}

		$summary  = $this->summarize_hook_results();
		$affected = [] !== $summary['affected_doctor_ids']
			? $summary['affected_doctor_ids']
			: $warning->affected_doctor_ids();

		return new CatalogImpactResult(
			CatalogImpactWarning::OP_SERVICE_DEACTIVATE,
			true,
			$warning,
			$summary['holds_invalidated_count'],
			0,
			0,
			$affected,
			null,
			$updated
		);
	}

	/**
	 * Deletes a service after warning/confirmation, removing assignments and invalidating assigned doctors' holds.
	 *
	 * @param string $service_uuid   Canonical service UUID string.
	 * @param bool   $confirm_impact Explicit administrator confirmation.
	 * @return CatalogImpactResult
	 * @throws CatalogImpactException When unauthorized, missing, or unconfirmed.
	 */
	public function delete_service( string $service_uuid, bool $confirm_impact = false ): CatalogImpactResult {
		$warning = $this->preview_service_deletion( $service_uuid );

		if ( ! $confirm_impact ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Non-sensitive impact warning summary.
			throw CatalogImpactException::confirmation_required( $warning );
		}

		$this->reset_hook_results();

		try {
			$deleted = $this->service_domain->delete( $service_uuid );
		} catch ( CatalogValidationException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Safe translated domain exception.
			throw $this->translate_catalog_exception( $exception );
		}

		$summary  = $this->summarize_hook_results();
		$affected = [] !== $summary['affected_doctor_ids']
			? $summary['affected_doctor_ids']
			: $warning->affected_doctor_ids();

		return new CatalogImpactResult(
			CatalogImpactWarning::OP_SERVICE_DELETE,
			$deleted,
			$warning,
			$summary['holds_invalidated_count'],
			0,
			0,
			$affected
		);
	}

	/**
	 * Removes a service-doctor assignment after warning/confirmation, invalidating holds while preserving other-service slots.
	 *
	 * @param string $service_uuid   Canonical service UUID string.
	 * @param string $doctor_uuid    Canonical doctor UUID string.
	 * @param bool   $confirm_impact Explicit administrator confirmation.
	 * @return CatalogImpactResult
	 * @throws CatalogImpactException When unauthorized, missing, or unconfirmed.
	 */
	public function remove_assignment(
		string $service_uuid,
		string $doctor_uuid,
		bool $confirm_impact = false
	): CatalogImpactResult {
		$warning = $this->preview_assignment_removal( $service_uuid, $doctor_uuid );

		if ( ! $warning->requires_confirmation() ) {
			return new CatalogImpactResult(
				CatalogImpactWarning::OP_ASSIGNMENT_REMOVE,
				false,
				$warning,
				0,
				0,
				0,
				[]
			);
		}

		if ( ! $confirm_impact ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Non-sensitive impact warning summary.
			throw CatalogImpactException::confirmation_required( $warning );
		}

		$this->reset_hook_results();

		try {
			$removed = $this->assignment_service->unassign( $service_uuid, $doctor_uuid );
		} catch ( CatalogValidationException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Safe translated domain exception.
			throw $this->translate_catalog_exception( $exception );
		}

		$summary       = $this->summarize_hook_results();
		$canonical_doc = Uuid::from_binary( $this->parse_uuid( $doctor_uuid, 'doctor' ) );

		return new CatalogImpactResult(
			CatalogImpactWarning::OP_ASSIGNMENT_REMOVE,
			$removed,
			$warning,
			$summary['holds_invalidated_count'],
			0,
			0,
			$removed ? [ $canonical_doc ] : [],
			null,
			null,
			[],
			$removed ? [ $canonical_doc ] : []
		);
	}

	/**
	 * Syncs a service's assigned doctors, requiring explicit confirmation whenever one or more assignments are removed.
	 *
	 * @param string   $service_uuid         Canonical service UUID string.
	 * @param string[] $desired_doctor_uuids Desired assigned doctor UUID strings.
	 * @param bool     $confirm_impact       Explicit administrator confirmation when removals occur.
	 * @return CatalogImpactResult
	 * @throws CatalogImpactException When unauthorized, invalid/missing, or unconfirmed removal occurs.
	 */
	public function sync_service_doctors(
		string $service_uuid,
		array $desired_doctor_uuids,
		bool $confirm_impact = false
	): CatalogImpactResult {
		$warning = $this->preview_service_assignments_sync( $service_uuid, $desired_doctor_uuids );

		if ( $warning->requires_confirmation() && ! $confirm_impact ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Non-sensitive impact warning summary.
			throw CatalogImpactException::confirmation_required( $warning );
		}

		$this->reset_hook_results();

		try {
			$sync = $this->assignment_service->sync_service_doctors( $service_uuid, $desired_doctor_uuids );
		} catch ( CatalogValidationException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Safe translated domain exception.
			throw $this->translate_catalog_exception( $exception );
		}

		$summary  = $this->summarize_hook_results();
		$affected = array_values( array_unique( array_merge( $sync['added'], $sync['removed'] ) ) );

		return new CatalogImpactResult(
			CatalogImpactWarning::OP_SERVICE_ASSIGNMENTS_SYNC,
			[] !== $sync['added'] || [] !== $sync['removed'],
			$warning,
			$summary['holds_invalidated_count'],
			0,
			0,
			$affected,
			null,
			null,
			$sync['added'],
			$sync['removed']
		);
	}

	/**
	 * Lists active unended terminal tombstones (ends_at_utc > UTC_TIMESTAMP(6)) for authorized administrators.
	 *
	 * @return BookedTombstoneRecord[]
	 * @throws CatalogImpactException When caller lacks manage_options.
	 */
	public function list_active_tombstones_for_admin(): array {
		$this->assert_admin_authorized();

		return $this->tombstones->list_active_for_admin();
	}

	/**
	 * Builds non-sensitive warning summary for doctor deactivation or deletion.
	 *
	 * @param string       $operation             Operation constant.
	 * @param DoctorRecord $doctor                Target doctor record.
	 * @param bool         $requires_confirmation Confirmation required flag.
	 * @return CatalogImpactWarning
	 */
	private function build_doctor_warning(
		string $operation,
		DoctorRecord $doctor,
		bool $requires_confirmation
	): CatalogImpactWarning {
		if ( ! $requires_confirmation ) {
			return new CatalogImpactWarning(
				$operation,
				false,
				true,
				null,
				$doctor->doctor_id(),
				[],
				0,
				0,
				0,
				0,
				0,
				0,
				0,
				false
			);
		}

		$doctor_binary     = $doctor->doctor_id_binary();
		$assigned_services = $this->assignments->list_services_for_doctor_admin( $doctor_binary );
		$is_delete         = CatalogImpactWarning::OP_DOCTOR_DELETE === $operation;

		return $this->build_doctors_impact_warning(
			$operation,
			$doctor->doctor_id(),
			[ $doctor_binary ],
			true,
			$is_delete,
			count( $assigned_services )
		);
	}

	/**
	 * Builds non-sensitive warning summary for service deactivation or deletion.
	 *
	 * @param string        $operation             Operation constant.
	 * @param ServiceRecord $service               Target service record.
	 * @param bool          $requires_confirmation Confirmation required flag.
	 * @return CatalogImpactWarning
	 */
	private function build_service_warning(
		string $operation,
		ServiceRecord $service,
		bool $requires_confirmation
	): CatalogImpactWarning {
		if ( ! $requires_confirmation ) {
			return new CatalogImpactWarning(
				$operation,
				false,
				true,
				null,
				$service->service_id(),
				[],
				0,
				0,
				0,
				0,
				0,
				0,
				0,
				false
			);
		}

		$assigned_doctor_ids = $this->assignments->list_assigned_doctor_ids( $service->service_id_binary(), false );

		return $this->build_doctors_impact_warning(
			$operation,
			$service->service_id(),
			$assigned_doctor_ids,
			true,
			false,
			count( $assigned_doctor_ids )
		);
	}

	/**
	 * Inspects future slots and active holds across target doctor UUIDs without mutating data or leaking customer info.
	 *
	 * @param string   $operation              Operation constant.
	 * @param string   $target_id              Canonical target UUID string.
	 * @param string[] $doctor_ids_binary      16-byte binary doctor UUIDs.
	 * @param bool     $requires_confirmation  Confirmation required flag.
	 * @param bool     $is_doctor_deletion     Whether operation deletes doctor slots and creates tombstones.
	 * @param int|null $assigned_related_count Optional override for related assignment/doctor count.
	 * @return CatalogImpactWarning
	 */
	private function build_doctors_impact_warning(
		string $operation,
		string $target_id,
		array $doctor_ids_binary,
		bool $requires_confirmation,
		bool $is_doctor_deletion,
		?int $assigned_related_count = null
	): CatalogImpactWarning {
		$future_slots          = $this->slots->find_future_slots_for_doctors( $doctor_ids_binary );
		$configurable_slot_ids = [];
		$booked_count          = 0;
		$needs_review_count    = 0;
		$in_progress_count     = 0;
		$unbooked_count        = 0;

		foreach ( $future_slots as $slot ) {
			if ( SlotState::BOOKED === $slot->state() ) {
				++$booked_count;
			} elseif ( SlotState::NEEDS_REVIEW_LOCKED === $slot->state() ) {
				++$needs_review_count;
			} elseif ( SlotState::BOOKING_IN_PROGRESS === $slot->state() ) {
				++$in_progress_count;
			} else {
				++$unbooked_count;
				$configurable_slot_ids[] = $slot->slot_id_binary();
			}
		}

		$active_held_set  = $this->holds->find_active_held_slot_id_set( $configurable_slot_ids );
		$can_proceed      = ! $is_doctor_deletion || 0 === $in_progress_count;
		$blocking_reason  = $can_proceed ? null : CatalogImpactWarning::BLOCK_BOOKING_IN_PROGRESS;
		$tombstone_count  = $is_doctor_deletion ? ( $booked_count + $needs_review_count ) : 0;
		$affected_doctors = array_map(
			static fn ( string $binary ): string => Uuid::from_binary( $binary ),
			Uuid::sort_binary( $doctor_ids_binary )
		);

		return new CatalogImpactWarning(
			$operation,
			$requires_confirmation,
			$can_proceed,
			$blocking_reason,
			$target_id,
			$affected_doctors,
			count( $active_held_set ),
			$booked_count,
			$needs_review_count,
			$in_progress_count,
			$unbooked_count,
			$tombstone_count,
			$assigned_related_count ?? count( $doctor_ids_binary ),
			( $booked_count + $needs_review_count ) > 0
		);
	}

	/**
	 * Resets invalidation hook result accumulator prior to a confirmed mutation.
	 *
	 * @return void
	 */
	private function reset_hook_results(): void {
		if ( null !== $this->invalidation_hook ) {
			$this->invalidation_hook->reset_recorded_results();
		}
	}

	/**
	 * Aggregates recorded InvalidationResult counts across all affected doctors.
	 *
	 * @return array{holds_invalidated_count:int,unbooked_slots_removed_count:int,affected_doctor_ids:string[]}
	 */
	private function summarize_hook_results(): array {
		if ( null === $this->invalidation_hook ) {
			return [
				'holds_invalidated_count'      => 0,
				'unbooked_slots_removed_count' => 0,
				'affected_doctor_ids'          => [],
			];
		}

		$holds_deleted    = 0;
		$slots_removed    = 0;
		$affected_doctors = [];

		foreach ( $this->invalidation_hook->drain_recorded_results() as $result ) {
			if ( ! $result instanceof InvalidationResult ) {
				continue;
			}

			$holds_deleted += $result->holds_deleted_count();
			$slots_removed += count( $result->unconfigured_slot_ids() );

			foreach ( $result->affected_doctor_ids() as $doc_binary ) {
				$affected_doctors[ $doc_binary ] = Uuid::from_binary( $doc_binary );
			}
		}

		return [
			'holds_invalidated_count'      => $holds_deleted,
			'unbooked_slots_removed_count' => $slots_removed,
			'affected_doctor_ids'          => array_values( $affected_doctors ),
		];
	}

	/**
	 * Parses and deduplicates a list of desired canonical doctor UUID strings.
	 *
	 * @param array<int, mixed> $doctor_uuids Candidate UUID strings.
	 * @return array<string, string> Map of 16-byte binary UUID => canonical string.
	 * @throws CatalogImpactException When any entry is invalid or duplicated.
	 */
	private function parse_desired_doctor_map( array $doctor_uuids ): array {
		$map = [];
		foreach ( $doctor_uuids as $raw_uuid ) {
			if ( ! is_string( $raw_uuid ) ) {
				throw CatalogImpactException::invalid_input( 'Every assigned doctor ID must be a canonical UUID string.' );
			}

			$binary = $this->parse_uuid( $raw_uuid, 'doctor' );
			if ( isset( $map[ $binary ] ) ) {
				throw CatalogImpactException::invalid_input( 'Duplicate doctor UUID supplied in service assignment list.' );
			}

			$map[ $binary ] = Uuid::from_binary( $binary );
		}

		return $map;
	}

	/**
	 * Translates CatalogValidationException into CatalogImpactException.
	 *
	 * @param CatalogValidationException $exception Domain validation exception.
	 * @return CatalogImpactException
	 */
	private function translate_catalog_exception( CatalogValidationException $exception ): CatalogImpactException {
		if ( 403 === $exception->getCode() ) {
			return CatalogImpactException::forbidden();
		}

		if ( false !== stripos( $exception->getMessage(), 'not found' ) ) {
			return CatalogImpactException::not_found( $exception->getMessage() );
		}

		return CatalogImpactException::invalid_input( $exception->getMessage(), $exception );
	}

	/**
	 * Enforces manage_options capability.
	 *
	 * @return void
	 * @throws CatalogImpactException When caller lacks manage_options.
	 */
	private function assert_admin_authorized(): void {
		if ( ! $this->capability_guard->can_manage() ) {
			throw CatalogImpactException::forbidden();
		}
	}

	/**
	 * Validates and converts a canonical UUID string to 16-byte binary.
	 *
	 * @param string $uuid  Canonical UUID string.
	 * @param string $label Entity label for error clarity.
	 * @return string 16-byte binary UUID.
	 * @throws CatalogImpactException When UUID format is invalid.
	 */
	private function parse_uuid( string $uuid, string $label ): string {
		try {
			return Uuid::to_binary( trim( $uuid ) );
		} catch ( InvalidArgumentException $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed entity label.
			throw CatalogImpactException::invalid_input( sprintf( 'Invalid %s UUID.', $label ), $exception );
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}
}
