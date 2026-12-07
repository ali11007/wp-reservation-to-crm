<?php
/**
 * Immutable result of complete-grid doctor calendar save with CAS (IMP-016).
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

use MahanClinic\Booking\Booking\Slots\InvalidationResult;

/**
 * Reports whether calendar state mutated, before/after revisions, hold invalidations, and resulting grid view.
 */
final class DoctorCalendarSaveResult {

	/**
	 * Whether configuration changed (false on no-op save).
	 *
	 * @var bool
	 */
	private bool $changed;

	/**
	 * Doctor calendar revision prior to save.
	 *
	 * @var int
	 */
	private int $previous_revision;

	/**
	 * Resulting doctor calendar revision.
	 *
	 * @var int
	 */
	private int $current_revision;

	/**
	 * Global scheduling revision verified during save.
	 *
	 * @var int
	 */
	private int $scheduling_revision;

	/**
	 * Shared invalidation result for disabled slots and deleted holds, or null when none disabled.
	 *
	 * @var InvalidationResult|null
	 */
	private ?InvalidationResult $invalidation;

	/**
	 * Resulting normalized saved grid view.
	 *
	 * @var DoctorCalendarGridView
	 */
	private DoctorCalendarGridView $grid;

	/**
	 * Whether a matching owner+tab calendar draft was deleted in the same transaction.
	 *
	 * @var bool
	 */
	private bool $draft_deleted;

	/**
	 * Constructor.
	 *
	 * @param bool                    $changed             Whether mutations were persisted.
	 * @param int                     $previous_revision   Prior doctor revision.
	 * @param int                     $current_revision    Resulting doctor revision.
	 * @param int                     $scheduling_revision Verified global scheduling revision.
	 * @param InvalidationResult|null $invalidation        Invalidation outcome if disabled slots ran.
	 * @param DoctorCalendarGridView  $grid                Normalized calendar view after save.
	 * @param bool                    $draft_deleted       Whether a matching owner+tab draft was deleted.
	 */
	public function __construct(
		bool $changed,
		int $previous_revision,
		int $current_revision,
		int $scheduling_revision,
		?InvalidationResult $invalidation,
		DoctorCalendarGridView $grid,
		bool $draft_deleted = false
	) {
		$this->changed             = $changed;
		$this->previous_revision   = $previous_revision;
		$this->current_revision    = $current_revision;
		$this->scheduling_revision = $scheduling_revision;
		$this->invalidation        = $invalidation;
		$this->grid                = $grid;
		$this->draft_deleted       = $draft_deleted;
	}

	/**
	 * Returns whether any slots were created, enabled, or disabled.
	 *
	 * @return bool
	 */
	public function changed(): bool {
		return $this->changed;
	}

	/**
	 * Returns prior calendar revision.
	 *
	 * @return int
	 */
	public function previous_revision(): int {
		return $this->previous_revision;
	}

	/**
	 * Returns resulting calendar revision (equals previous_revision on no-op).
	 *
	 * @return int
	 */
	public function current_revision(): int {
		return $this->current_revision;
	}

	/**
	 * Returns verified global scheduling revision.
	 *
	 * @return int
	 */
	public function scheduling_revision(): int {
		return $this->scheduling_revision;
	}

	/**
	 * Returns shared invalidation outcome for disabled slots/holds, or null.
	 *
	 * @return InvalidationResult|null
	 */
	public function invalidation(): ?InvalidationResult {
		return $this->invalidation;
	}

	/**
	 * Returns normalized post-save grid view.
	 *
	 * @return DoctorCalendarGridView
	 */
	public function grid(): DoctorCalendarGridView {
		return $this->grid;
	}

	/**
	 * Returns whether a matching owner+tab calendar draft was deleted in this save transaction.
	 *
	 * @return bool
	 */
	public function draft_deleted(): bool {
		return $this->draft_deleted;
	}
}
