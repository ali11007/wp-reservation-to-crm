<?php
/**
 * Shared administrative slot invalidation primitive enforcing lock order and terminal-slot protection (HOLD / STATE / CAL / IMP-019).
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

use InvalidArgumentException;
use MahanClinic\Booking\Booking\Catalog\DoctorRepository;
use MahanClinic\Booking\Support\Database\DatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\Uuid;

/**
 * Centralizes ordered slot locking, hold deletion without context locks, durable slot updates, and revision coordination.
 */
final class AdministrativeSlotInvalidator {

	/**
	 * DoctorSlot repository managing mc_doctor_slots locks and state/deletion transitions.
	 *
	 * @var DoctorSlotRepository
	 */
	private DoctorSlotRepository $slots;

	/**
	 * SlotHold repository managing ordered hold locks and exact deletions without touching mc_hold_contexts.
	 *
	 * @var SlotHoldRepository
	 */
	private SlotHoldRepository $holds;

	/**
	 * Explicit UTC transaction runner for standalone invalidation calls.
	 *
	 * @var TransactionRunner
	 */
	private TransactionRunner $transactions;

	/**
	 * Optional DoctorRepository used to lock mc_calendar_revisions before slot locks in standalone mode.
	 *
	 * @var DoctorRepository|null
	 */
	private ?DoctorRepository $doctors;

	/**
	 * Constructor.
	 *
	 * @param DoctorSlotRepository  $slots        DoctorSlot repository.
	 * @param SlotHoldRepository    $holds        SlotHold repository.
	 * @param TransactionRunner     $transactions Explicit UTC transaction runner.
	 * @param DoctorRepository|null $doctors      Optional DoctorRepository for pre-slot calendar revision locking.
	 */
	public function __construct(
		DoctorSlotRepository $slots,
		SlotHoldRepository $holds,
		TransactionRunner $transactions,
		?DoctorRepository $doctors = null
	) {
		$this->slots        = $slots;
		$this->holds        = $holds;
		$this->transactions = $transactions;
		$this->doctors      = $doctors;
	}

	/**
	 * Executes administrative invalidation in a dedicated UTC transaction with optional pre-slot revision locks.
	 *
	 * Canonical lock order: (1) doctor calendar revisions ascending (if requested), (2) DoctorSlot rows ascending,
	 * (3) SlotHold rows ascending. HoldContext rows are deliberately never locked or updated.
	 *
	 * @param InvalidationPlan                        $plan                 Validated invalidation plan.
	 * @param RevisionUpdateCoordinatorInterface|null $revision_coordinator Optional callback coordinating revisions inside tx.
	 * @return InvalidationResult
	 * @throws SlotStateException When pre-slot revision locks fail because DoctorRepository is absent or row is missing.
	 */
	public function invalidate(
		InvalidationPlan $plan,
		?RevisionUpdateCoordinatorInterface $revision_coordinator = null
	): InvalidationResult {
		return $this->transactions->run(
			function ( DatabaseConnectionInterface $conn ) use ( $plan, $revision_coordinator ): InvalidationResult {
				unset( $conn );

				$revision_doctor_ids = $plan->doctor_ids_for_revision_lock();
				if ( [] !== $revision_doctor_ids ) {
					if ( null === $this->doctors ) {
						throw new SlotStateException( 'DoctorRepository is required when locking doctor calendar revisions.' );
					}

					foreach ( $revision_doctor_ids as $doctor_id_binary ) {
						$locked_revision = $this->doctors->lock_calendar_revision( $doctor_id_binary );
						if ( null === $locked_revision ) {
							throw new SlotStateException( 'Doctor calendar revision record not found.' );
						}
					}
				}

				return $this->invalidate_in_active_transaction( $plan, $revision_coordinator );
			}
		);
	}

	/**
	 * Runs invalidation inside an active caller-owned transaction after any global/calendar revision locks have already been taken.
	 *
	 * @param InvalidationPlan                        $plan                 Validated invalidation plan.
	 * @param RevisionUpdateCoordinatorInterface|null $revision_coordinator Optional revision coordinator invoked inside same tx.
	 * @return InvalidationResult
	 */
	public function invalidate_in_active_transaction(
		InvalidationPlan $plan,
		?RevisionUpdateCoordinatorInterface $revision_coordinator = null
	): InvalidationResult {
		$locked_slots = $this->slots->lock_slots_by_ids( $plan->slot_ids_binary() );

		return $this->invalidate_prelocked_slots( $locked_slots, $plan, $revision_coordinator );
	}

	/**
	 * Applies hold deletion, durable slot updates, and revision coordination to already-locked slot rows.
	 *
	 * Callers must already hold matching FOR UPDATE locks on any higher-order revision rows and on $locked_slots
	 * in ascending binary slot_id order. Never queries, locks, or modifies mc_hold_contexts.
	 *
	 * @param DoctorSlotRecord[]                      $locked_slots         Locked slot records.
	 * @param InvalidationPlan                        $plan                 Validated invalidation plan.
	 * @param RevisionUpdateCoordinatorInterface|null $revision_coordinator Optional revision coordinator invoked inside same tx.
	 * @return InvalidationResult
	 * @throws SlotStateException When slot entries are invalid or an expected hold/slot mutation fails.
	 */
	public function invalidate_prelocked_slots(
		array $locked_slots,
		InvalidationPlan $plan,
		?RevisionUpdateCoordinatorInterface $revision_coordinator = null
	): InvalidationResult {
		$indexed_slots = $this->index_prelocked_slots( $locked_slots );
		$target_ids    = [];

		foreach ( $plan->slot_ids_binary() as $slot_id_binary ) {
			if ( isset( $indexed_slots[ $slot_id_binary ] ) ) {
				$target_ids[] = $slot_id_binary;
			}
		}

		$locked_holds = [] === $target_ids
			? []
			: $this->holds->lock_holds_by_slot_ids( $target_ids );

		$deleted_hold_slot_ids       = [];
		$disabled_slot_ids           = [];
		$unconfigured_slot_ids       = [];
		$preserved_terminal_slot_ids = [];
		$affected_doctor_ids         = [];
		$inspected_doctor_ids        = [];

		foreach ( $target_ids as $slot_id_binary ) {
			$slot                               = $indexed_slots[ $slot_id_binary ];
			$doctor_id                          = $slot->doctor_id_binary();
			$inspected_doctor_ids[ $doctor_id ] = true;

			// Never delete or alter booked, needs_review_locked, or booking_in_progress rows.
			if ( $slot->is_terminal_or_locked() ) {
				$preserved_terminal_slot_ids[] = $slot_id_binary;
				continue;
			}

			if ( isset( $locked_holds[ $slot_id_binary ] ) ) {
				$deleted = $this->holds->delete_exact_locked_hold( $locked_holds[ $slot_id_binary ] );
				if ( ! $deleted ) {
					throw new SlotStateException( 'Failed to delete locked slot hold during administrative invalidation.' );
				}

				$deleted_hold_slot_ids[]           = $slot_id_binary;
				$affected_doctor_ids[ $doctor_id ] = true;
			}

			$action = $plan->action_for( $slot_id_binary );
			if ( InvalidationPlan::ACTION_DISABLE === $action ) {
				if ( SlotState::AVAILABLE === $slot->state() || $slot->enabled() ) {
					$updated = $this->slots->set_admin_availability( $slot, SlotState::UNAVAILABLE );
					if ( ! $updated ) {
						throw new SlotStateException( 'Failed to mark slot unavailable during administrative invalidation.' );
					}

					$disabled_slot_ids[]               = $slot_id_binary;
					$affected_doctor_ids[ $doctor_id ] = true;
				}
			} elseif ( InvalidationPlan::ACTION_UNCONFIGURE === $action ) {
				$removed = $this->slots->delete_unconfigured_slot( $slot );
				if ( ! $removed ) {
					throw new SlotStateException( 'Failed to unconfigure slot during administrative invalidation.' );
				}

				$unconfigured_slot_ids[]           = $slot_id_binary;
				$affected_doctor_ids[ $doctor_id ] = true;
			}
		}

		$result = new InvalidationResult(
			$deleted_hold_slot_ids,
			$disabled_slot_ids,
			$unconfigured_slot_ids,
			$preserved_terminal_slot_ids,
			array_keys( $affected_doctor_ids ),
			array_keys( $inspected_doctor_ids )
		);

		if ( null !== $revision_coordinator ) {
			$revision_coordinator->coordinate_revisions( $result );
		}

		return $result;
	}

	/**
	 * Normalizes and validates prelocked slot records in ascending binary slot_id order.
	 *
	 * @param DoctorSlotRecord[] $locked_slots Candidate locked slot records.
	 * @return array<string, DoctorSlotRecord>
	 * @throws SlotStateException When any item is not a DoctorSlotRecord.
	 */
	private function index_prelocked_slots( array $locked_slots ): array {
		$map = [];
		foreach ( $locked_slots as $slot ) {
			if ( ! $slot instanceof DoctorSlotRecord ) {
				throw new SlotStateException( 'Prelocked slots must be DoctorSlotRecord instances.' );
			}

			$map[ $slot->slot_id_binary() ] = $slot;
		}

		try {
			$sorted_ids = Uuid::sort_binary( array_keys( $map ) );
		} catch ( InvalidArgumentException $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
			throw new SlotStateException( $exception->getMessage(), 0, $exception );
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$ordered = [];
		foreach ( $sorted_ids as $slot_id_binary ) {
			$ordered[ $slot_id_binary ] = $map[ $slot_id_binary ];
		}

		return $ordered;
	}
}
