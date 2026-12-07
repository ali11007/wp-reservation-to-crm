<?php
/**
 * Non-sensitive administrator warning DTO describing global grid change impact before confirmation (BR-018 / AC-006 / IMP-015).
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

/**
 * Summarizes held slots, booked-day disables, unconfigured future days, and preserved terminal rows without customer data.
 */
final class GlobalSchedulingImpactWarning {

	/**
	 * Whether explicit admin confirmation is required before publishing changes.
	 *
	 * @var bool
	 */
	private bool $requires_confirmation;

	/**
	 * Whether no mc_scheduling_settings row exists yet (first initialization).
	 *
	 * @var bool
	 */
	private bool $is_initial_setup;

	/**
	 * Whether submitted grid differs from currently saved settings.
	 *
	 * @var bool
	 */
	private bool $is_grid_changed;

	/**
	 * Current global scheduling revision (0 when uninitialized).
	 *
	 * @var int
	 */
	private int $current_revision;

	/**
	 * Number of active holds that will be invalidated.
	 *
	 * @var int
	 */
	private int $active_holds_to_invalidate_count;

	/**
	 * Number of future booked slots that will remain unchanged.
	 *
	 * @var int
	 */
	private int $booked_slots_preserved_count;

	/**
	 * Number of future locked/needs-review slots that will remain untouched.
	 *
	 * @var int
	 */
	private int $locked_slots_preserved_count;

	/**
	 * Distinct future booked/locked doctor-days whose remaining slots will become unavailable.
	 *
	 * @var int
	 */
	private int $affected_booked_days_count;

	/**
	 * Number of remaining unbooked slots on booked days that will transition to unavailable.
	 *
	 * @var int
	 */
	private int $slots_to_disable_count;

	/**
	 * Number of future slots on non-booked days that will be cleared for reconfiguration.
	 *
	 * @var int
	 */
	private int $slots_to_unconfigure_count;

	/**
	 * Number of distinct doctors with at least one slot or hold affected.
	 *
	 * @var int
	 */
	private int $affected_doctors_count;

	/**
	 * Constructor.
	 *
	 * @param bool $requires_confirmation            Confirmation required flag.
	 * @param bool $is_initial_setup                 Initial setup flag.
	 * @param bool $is_grid_changed                  Grid changed flag.
	 * @param int  $current_revision                 Current global revision (0 if uninitialized).
	 * @param int  $active_holds_to_invalidate_count Active holds to delete.
	 * @param int  $booked_slots_preserved_count     Booked slots retained.
	 * @param int  $locked_slots_preserved_count     Locked/in-progress slots retained.
	 * @param int  $affected_booked_days_count       Booked doctor-days count.
	 * @param int  $slots_to_disable_count           Unbooked booked-day slots to disable.
	 * @param int  $slots_to_unconfigure_count       Unbooked non-booked-day slots to clear.
	 * @param int  $affected_doctors_count           Affected doctors count.
	 */
	public function __construct(
		bool $requires_confirmation,
		bool $is_initial_setup,
		bool $is_grid_changed,
		int $current_revision,
		int $active_holds_to_invalidate_count,
		int $booked_slots_preserved_count,
		int $locked_slots_preserved_count,
		int $affected_booked_days_count,
		int $slots_to_disable_count,
		int $slots_to_unconfigure_count,
		int $affected_doctors_count
	) {
		$this->requires_confirmation            = $requires_confirmation;
		$this->is_initial_setup                 = $is_initial_setup;
		$this->is_grid_changed                  = $is_grid_changed;
		$this->current_revision                 = $current_revision;
		$this->active_holds_to_invalidate_count = $active_holds_to_invalidate_count;
		$this->booked_slots_preserved_count     = $booked_slots_preserved_count;
		$this->locked_slots_preserved_count     = $locked_slots_preserved_count;
		$this->affected_booked_days_count       = $affected_booked_days_count;
		$this->slots_to_disable_count           = $slots_to_disable_count;
		$this->slots_to_unconfigure_count       = $slots_to_unconfigure_count;
		$this->affected_doctors_count           = $affected_doctors_count;
	}

	/**
	 * Returns whether explicit confirmation is required before committing.
	 *
	 * @return bool
	 */
	public function requires_confirmation(): bool {
		return $this->requires_confirmation;
	}

	/**
	 * Returns whether this represents initial settings creation.
	 *
	 * @return bool
	 */
	public function is_initial_setup(): bool {
		return $this->is_initial_setup;
	}

	/**
	 * Returns whether requested grid differs from current settings.
	 *
	 * @return bool
	 */
	public function is_grid_changed(): bool {
		return $this->is_grid_changed;
	}

	/**
	 * Returns current global scheduling revision (0 if uninitialized).
	 *
	 * @return int
	 */
	public function current_revision(): int {
		return $this->current_revision;
	}

	/**
	 * Returns active hold count to be invalidated.
	 *
	 * @return int
	 */
	public function active_holds_to_invalidate_count(): int {
		return $this->active_holds_to_invalidate_count;
	}

	/**
	 * Returns future booked slot count preserved untouched.
	 *
	 * @return int
	 */
	public function booked_slots_preserved_count(): int {
		return $this->booked_slots_preserved_count;
	}

	/**
	 * Returns future needs_review_locked and booking_in_progress slot count preserved untouched.
	 *
	 * @return int
	 */
	public function locked_slots_preserved_count(): int {
		return $this->locked_slots_preserved_count;
	}

	/**
	 * Returns distinct doctor-local_date booked/locked days whose remaining slots become unavailable.
	 *
	 * @return int
	 */
	public function affected_booked_days_count(): int {
		return $this->affected_booked_days_count;
	}

	/**
	 * Returns number of unbooked booked-day slots marked unavailable.
	 *
	 * @return int
	 */
	public function slots_to_disable_count(): int {
		return $this->slots_to_disable_count;
	}

	/**
	 * Returns number of unbooked non-booked-day slots cleared for reconfiguration.
	 *
	 * @return int
	 */
	public function slots_to_unconfigure_count(): int {
		return $this->slots_to_unconfigure_count;
	}

	/**
	 * Returns number of doctors with affected holds or slots.
	 *
	 * @return int
	 */
	public function affected_doctors_count(): int {
		return $this->affected_doctors_count;
	}

	/**
	 * Returns a prominent, non-sensitive warning summary for the administrator confirmation gate.
	 *
	 * @return string
	 */
	public function warning_message(): string {
		if ( ! $this->requires_confirmation ) {
			return 'No global scheduling grid impact requires confirmation.';
		}

		return sprintf(
			'Changing global scheduling settings will preserve %d booked and %d locked future slots, disable %d remaining slots on %d booked days, clear %d future non-booked-day slots, and invalidate %d active holds across %d doctors. Explicit confirmation is required.',
			$this->booked_slots_preserved_count,
			$this->locked_slots_preserved_count,
			$this->slots_to_disable_count,
			$this->affected_booked_days_count,
			$this->slots_to_unconfigure_count,
			$this->active_holds_to_invalidate_count,
			$this->affected_doctors_count
		);
	}

	/**
	 * Serializes non-sensitive impact counts for admin UI/controller consumption.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return [
			'requires_confirmation'            => $this->requires_confirmation,
			'is_initial_setup'                 => $this->is_initial_setup,
			'is_grid_changed'                  => $this->is_grid_changed,
			'current_revision'                 => $this->current_revision,
			'active_holds_to_invalidate_count' => $this->active_holds_to_invalidate_count,
			'booked_slots_preserved_count'     => $this->booked_slots_preserved_count,
			'locked_slots_preserved_count'     => $this->locked_slots_preserved_count,
			'affected_booked_days_count'       => $this->affected_booked_days_count,
			'slots_to_disable_count'           => $this->slots_to_disable_count,
			'slots_to_unconfigure_count'       => $this->slots_to_unconfigure_count,
			'affected_doctors_count'           => $this->affected_doctors_count,
			'warning_message'                  => $this->warning_message(),
		];
	}
}
