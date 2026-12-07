<?php
/**
 * Immutable outcome of executing AdministrativeSlotInvalidator within a transaction (IMP-019).
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

use MahanClinic\Booking\Support\Uuid;

/**
 * Reports exact hold/slot mutations, preserved terminal rows, and affected doctors without exposing context hashes or tokens.
 */
final class InvalidationResult {

	/**
	 * Sorted binary slot IDs whose active holds were deleted.
	 *
	 * @var string[]
	 */
	private array $deleted_hold_slot_ids;

	/**
	 * Sorted binary slot IDs durably disabled (transitioned to unavailable / enabled=0).
	 *
	 * @var string[]
	 */
	private array $disabled_slot_ids;

	/**
	 * Sorted binary slot IDs unconfigured (deleted from mc_doctor_slots).
	 *
	 * @var string[]
	 */
	private array $unconfigured_slot_ids;

	/**
	 * Sorted binary slot IDs preserved untouched because they are booked, needs_review_locked, or booking_in_progress.
	 *
	 * @var string[]
	 */
	private array $preserved_terminal_slot_ids;

	/**
	 * Deduplicated sorted binary doctor IDs that experienced at least one hold deletion or slot state/config mutation.
	 *
	 * @var string[]
	 */
	private array $affected_doctor_ids;

	/**
	 * Deduplicated sorted binary doctor IDs across all inspected/locked slots.
	 *
	 * @var string[]
	 */
	private array $inspected_doctor_ids;

	/**
	 * Constructor.
	 *
	 * @param string[] $deleted_hold_slot_ids       Slot IDs with deleted holds.
	 * @param string[] $disabled_slot_ids           Slot IDs disabled.
	 * @param string[] $unconfigured_slot_ids       Slot IDs deleted/unconfigured.
	 * @param string[] $preserved_terminal_slot_ids Terminal or commit-locked slot IDs left untouched.
	 * @param string[] $affected_doctor_ids         Mutated doctor IDs.
	 * @param string[] $inspected_doctor_ids        All locked doctor IDs.
	 */
	public function __construct(
		array $deleted_hold_slot_ids,
		array $disabled_slot_ids,
		array $unconfigured_slot_ids,
		array $preserved_terminal_slot_ids,
		array $affected_doctor_ids,
		array $inspected_doctor_ids
	) {
		$this->deleted_hold_slot_ids       = Uuid::sort_binary( $deleted_hold_slot_ids );
		$this->disabled_slot_ids           = Uuid::sort_binary( $disabled_slot_ids );
		$this->unconfigured_slot_ids       = Uuid::sort_binary( $unconfigured_slot_ids );
		$this->preserved_terminal_slot_ids = Uuid::sort_binary( $preserved_terminal_slot_ids );
		$this->affected_doctor_ids         = Uuid::sort_binary( $affected_doctor_ids );
		$this->inspected_doctor_ids        = Uuid::sort_binary( $inspected_doctor_ids );
	}

	/**
	 * Returns total number of active holds deleted during invalidation.
	 *
	 * @return int
	 */
	public function holds_deleted_count(): int {
		return count( $this->deleted_hold_slot_ids );
	}

	/**
	 * Returns sorted binary slot IDs whose holds were deleted.
	 *
	 * @return string[]
	 */
	public function deleted_hold_slot_ids(): array {
		return $this->deleted_hold_slot_ids;
	}

	/**
	 * Returns sorted binary slot IDs transitioned to unavailable.
	 *
	 * @return string[]
	 */
	public function disabled_slot_ids(): array {
		return $this->disabled_slot_ids;
	}

	/**
	 * Returns sorted binary slot IDs removed from configuration.
	 *
	 * @return string[]
	 */
	public function unconfigured_slot_ids(): array {
		return $this->unconfigured_slot_ids;
	}

	/**
	 * Returns sorted binary slot IDs preserved untouched due to booked, needs_review_locked, or booking_in_progress state.
	 *
	 * @return string[]
	 */
	public function preserved_terminal_slot_ids(): array {
		return $this->preserved_terminal_slot_ids;
	}

	/**
	 * Returns sorted binary doctor IDs with at least one hold deletion or slot change.
	 *
	 * @return string[]
	 */
	public function affected_doctor_ids(): array {
		return $this->affected_doctor_ids;
	}

	/**
	 * Returns sorted binary doctor IDs across all locked slots.
	 *
	 * @return string[]
	 */
	public function inspected_doctor_ids(): array {
		return $this->inspected_doctor_ids;
	}

	/**
	 * Returns whether any hold was deleted or any slot row was disabled or unconfigured.
	 *
	 * @return bool
	 */
	public function has_mutations(): bool {
		return [] !== $this->deleted_hold_slot_ids
			|| [] !== $this->disabled_slot_ids
			|| [] !== $this->unconfigured_slot_ids;
	}
}
