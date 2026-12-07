<?php
/**
 * Preparation hook interface for downstream hold-invalidation and catalog-impact coordination (IMP-010 / IMP-019 / IMP-020).
 *
 * @package MahanClinic\Booking\Booking\Catalog
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Catalog;

use MahanClinic\Booking\Booking\Slots\DoctorSlotRecord;

/**
 * Allows DoctorService deactivation and deletion transactions to notify Phase 4/5 hold invalidation without tight coupling.
 */
interface DoctorImpactHookInterface {

	/**
	 * Invoked inside the doctor-deactivation transaction after locking future doctor slots.
	 *
	 * @param DoctorRecord       $doctor       Doctor being deactivated.
	 * @param DoctorSlotRecord[] $locked_slots Future doctor slots locked in ascending slot_id order.
	 * @return void
	 */
	public function on_doctor_deactivating( DoctorRecord $doctor, array $locked_slots ): void;

	/**
	 * Invoked inside the doctor-deletion transaction after locking future doctor slots and before deleting slots.
	 *
	 * @param DoctorRecord       $doctor       Doctor being deleted.
	 * @param DoctorSlotRecord[] $locked_slots Future doctor slots locked in ascending slot_id order.
	 * @return void
	 */
	public function on_doctor_deleting( DoctorRecord $doctor, array $locked_slots ): void;
}
