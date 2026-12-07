<?php
/**
 * Shared catalog-to-slot invalidation hook connecting doctor, service, and assignment mutations to AdministrativeSlotInvalidator (IMP-020).
 *
 * @package MahanClinic\Booking\Booking\Catalog
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Catalog;

use MahanClinic\Booking\Booking\Slots\AdministrativeSlotInvalidator;
use MahanClinic\Booking\Booking\Slots\DoctorRevisionIncrementCoordinator;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRecord;
use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\InvalidationPlan;
use MahanClinic\Booking\Booking\Slots\InvalidationResult;

/**
 * Coordinates exact hold deletion, unbooked slot cleanup, and doctor revision updates inside catalog transactions.
 */
final class CatalogSlotInvalidationHook implements DoctorImpactHookInterface, ServiceImpactHookInterface, AssignmentInvalidationHookInterface {

	/**
	 * Service-doctor assignment repository.
	 *
	 * @var ServiceDoctorAssignmentRepository
	 */
	private ServiceDoctorAssignmentRepository $assignments;

	/**
	 * Doctor repository managing mc_calendar_revisions.
	 *
	 * @var DoctorRepository
	 */
	private DoctorRepository $doctors;

	/**
	 * Doctor slot repository.
	 *
	 * @var DoctorSlotRepository
	 */
	private DoctorSlotRepository $slots;

	/**
	 * Shared administrative slot invalidation primitive (IMP-019).
	 *
	 * @var AdministrativeSlotInvalidator
	 */
	private AdministrativeSlotInvalidator $invalidator;

	/**
	 * Optional acting WordPress admin user ID resolver.
	 *
	 * @var callable|null
	 */
	private $current_user_id_provider;

	/**
	 * Latest InvalidationResult objects keyed by target binary UUID (prevents double-counting across deadlock retries).
	 *
	 * @var array<string, InvalidationResult>
	 */
	private array $recorded_results = [];

	/**
	 * Constructor.
	 *
	 * @param ServiceDoctorAssignmentRepository $assignments              Assignment repository.
	 * @param DoctorRepository                  $doctors                  Doctor repository.
	 * @param DoctorSlotRepository              $slots                    Slot repository.
	 * @param AdministrativeSlotInvalidator     $invalidator              Shared administrative invalidator.
	 * @param callable|null                     $current_user_id_provider Optional current admin user ID resolver.
	 */
	public function __construct(
		ServiceDoctorAssignmentRepository $assignments,
		DoctorRepository $doctors,
		DoctorSlotRepository $slots,
		AdministrativeSlotInvalidator $invalidator,
		?callable $current_user_id_provider = null
	) {
		$this->assignments              = $assignments;
		$this->doctors                  = $doctors;
		$this->slots                    = $slots;
		$this->invalidator              = $invalidator;
		$this->current_user_id_provider = $current_user_id_provider;
	}

	/**
	 * Clears recorded invalidation results prior to a new catalog operation.
	 *
	 * @return void
	 */
	public function reset_recorded_results(): void {
		$this->recorded_results = [];
	}

	/**
	 * Returns and clears recorded InvalidationResult instances from the last operation.
	 *
	 * @return InvalidationResult[]
	 */
	public function drain_recorded_results(): array {
		$results                = array_values( $this->recorded_results );
		$this->recorded_results = [];

		return $results;
	}

	/**
	 * Invalidates active holds on a deactivating doctor's future configurable slots while preserving slot rows.
	 *
	 * DoctorService already holds mc_calendar_revisions lock and increments the doctor's calendar revision once.
	 *
	 * @param DoctorRecord       $doctor       Doctor transitioning to inactive.
	 * @param DoctorSlotRecord[] $locked_slots Future doctor slots pre-locked in ascending slot_id order.
	 * @return void
	 */
	public function on_doctor_deactivating( DoctorRecord $doctor, array $locked_slots ): void {
		$slot_ids = $this->extract_slot_ids( $locked_slots );
		$result   = $this->invalidator->invalidate_prelocked_slots(
			$locked_slots,
			InvalidationPlan::delete_holds_only( $slot_ids )
		);

		$this->recorded_results[ $doctor->doctor_id_binary() ] = $result;
	}

	/**
	 * Invalidates active holds and removes unbooked configurable slots before doctor deletion tombstones.
	 *
	 * Preserves booked and needs_review_locked rows so DoctorService can persist immutable tombstones before deletion.
	 *
	 * @param DoctorRecord       $doctor       Doctor being deleted.
	 * @param DoctorSlotRecord[] $locked_slots Future doctor slots pre-locked in ascending slot_id order.
	 * @return void
	 */
	public function on_doctor_deleting( DoctorRecord $doctor, array $locked_slots ): void {
		$slot_ids = $this->extract_slot_ids( $locked_slots );
		$result   = $this->invalidator->invalidate_prelocked_slots(
			$locked_slots,
			InvalidationPlan::unconfigure_slots( $slot_ids )
		);

		$this->recorded_results[ $doctor->doctor_id_binary() ] = $result;
	}

	/**
	 * Invalidates active holds on a doctor's future configurable slots when a service-doctor assignment is removed.
	 *
	 * ServiceDoctorAssignmentService already holds mc_calendar_revisions lock and increments revision once.
	 * Preserves all durable slot rows so the doctor's other-service availability and booked slots remain intact.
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
		unset( $service, $impact_request );

		$doctor_binary = $doctor->doctor_id_binary();
		$locked_slots  = $this->slots->lock_future_doctor_slots( $doctor_binary );
		$slot_ids      = $this->extract_slot_ids( $locked_slots );

		$result = $this->invalidator->invalidate_prelocked_slots(
			$locked_slots,
			InvalidationPlan::delete_holds_only( $slot_ids )
		);

		$this->recorded_results[ $doctor_binary ] = $result;
	}

	/**
	 * Invalidates active holds and increments calendar revisions for all doctors assigned to a deactivating service.
	 *
	 * @param ServiceRecord $service Locked service transitioning to inactive.
	 * @return void
	 */
	public function on_service_deactivating( ServiceRecord $service ): void {
		$this->invalidate_for_service_doctors( $service );
	}

	/**
	 * Invalidates active holds and increments calendar revisions for all doctors assigned to a service being deleted.
	 *
	 * @param ServiceRecord $service Locked service being deleted.
	 * @return void
	 */
	public function on_service_deleting( ServiceRecord $service ): void {
		$this->invalidate_for_service_doctors( $service );
	}

	/**
	 * Locks assigned doctors' calendar revisions and future slots in canonical order, deletes holds, and bumps revisions.
	 *
	 * Lock order inside active ServiceDomainService transaction: mc_services -> mc_service_doctors (asc doctor_id) ->
	 * mc_calendar_revisions (asc doctor_id) -> mc_doctor_slots (asc slot_id) -> mc_slot_holds (asc slot_id).
	 *
	 * @param ServiceRecord $service Locked service record.
	 * @return void
	 */
	private function invalidate_for_service_doctors( ServiceRecord $service ): void {
		$service_binary      = $service->service_id_binary();
		$assigned_doctor_ids = $this->assignments->list_assigned_doctor_ids( $service_binary, true );

		if ( [] === $assigned_doctor_ids ) {
			$this->recorded_results[ $service_binary ] = new InvalidationResult( [], [], [], [], [], [] );

			return;
		}

		foreach ( $assigned_doctor_ids as $doctor_id_binary ) {
			$this->doctors->lock_calendar_revision( $doctor_id_binary );
		}

		$locked_slots = $this->slots->lock_future_slots_for_doctors( $assigned_doctor_ids );
		$slot_ids     = $this->extract_slot_ids( $locked_slots );
		$coordinator  = new DoctorRevisionIncrementCoordinator(
			$this->doctors,
			$this->resolve_current_user_id(),
			false,
			$assigned_doctor_ids
		);

		$result = $this->invalidator->invalidate_prelocked_slots(
			$locked_slots,
			InvalidationPlan::delete_holds_only( $slot_ids ),
			$coordinator
		);

		$this->recorded_results[ $service_binary ] = $result;
	}

	/**
	 * Extracts 16-byte binary slot IDs from DoctorSlotRecord items.
	 *
	 * @param DoctorSlotRecord[] $slots Slot records.
	 * @return string[]
	 */
	private function extract_slot_ids( array $slots ): array {
		$ids = [];
		foreach ( $slots as $slot ) {
			$ids[] = $slot->slot_id_binary();
		}

		return $ids;
	}

	/**
	 * Resolves optional acting WordPress admin user ID.
	 *
	 * @return int|null
	 */
	private function resolve_current_user_id(): ?int {
		if ( null !== $this->current_user_id_provider ) {
			$id = ( $this->current_user_id_provider )();

			return is_int( $id ) && $id > 0 ? $id : null;
		}

		if ( function_exists( 'get_current_user_id' ) ) {
			$id = (int) get_current_user_id();

			return $id > 0 ? $id : null;
		}

		return null;
	}
}
