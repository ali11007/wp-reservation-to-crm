<?php
/**
 * Local commit-lease finalization or release outcome DTO (STATE / BR-012/028 / PERF-005 / IMP-024).
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

/**
 * Represents the local database outcome after Didar confirmation or worker-handled failure/ambiguity.
 */
final class BookingCommitOutcome {

	/**
	 * Slot transitioned atomically from booking_in_progress to terminal booked.
	 *
	 * @var string
	 */
	public const OUTCOME_BOOKED = 'booked';

	/**
	 * Deal was confirmed to the worker, but final booked DB update failed (booking_in_progress remains unavailable for recovery).
	 *
	 * @var string
	 */
	public const OUTCOME_BOOKED_PENDING_REVIEW = 'booked_pending_review';

	/**
	 * Worker-handled definite failure or ambiguity released matching commit lease back to available.
	 *
	 * @var string
	 */
	public const OUTCOME_RELEASED_TO_AVAILABLE = 'released_to_available';

	/**
	 * Public visitor-facing submission status ('booked').
	 *
	 * @var string
	 */
	public const VISITOR_BOOKED = 'booked';

	/**
	 * Public visitor-facing status when worker-handled Didar failure/ambiguity released the slot.
	 *
	 * @var string
	 */
	public const VISITOR_DIDAR_UNAVAILABLE = 'didar_unavailable';

	/**
	 * Canonical slot UUID string.
	 *
	 * @var string
	 */
	private string $slot_id;

	/**
	 * Internal local commit outcome constant.
	 *
	 * @var string
	 */
	private string $outcome;

	/**
	 * Resulting persisted DoctorSlot state.
	 *
	 * @var string
	 */
	private string $slot_state;

	/**
	 * Visitor-facing safe outcome ('booked' or 'didar_unavailable').
	 *
	 * @var string
	 */
	private string $visitor_outcome;

	/**
	 * Whether local database transition committed.
	 *
	 * @var bool
	 */
	private bool $local_persisted;

	/**
	 * Whether recovery must later transition booking_in_progress to needs_review_locked.
	 *
	 * @var bool
	 */
	private bool $requires_recovery;

	/**
	 * Constructor.
	 *
	 * @param string $slot_id           Canonical slot UUID string.
	 * @param string $outcome           Internal outcome constant.
	 * @param string $slot_state        Resulting persisted slot state.
	 * @param string $visitor_outcome   Visitor-safe submission outcome.
	 * @param bool   $local_persisted   Whether final DB transition succeeded.
	 * @param bool   $requires_recovery Whether slot remains booking_in_progress awaiting recovery.
	 */
	private function __construct(
		string $slot_id,
		string $outcome,
		string $slot_state,
		string $visitor_outcome,
		bool $local_persisted,
		bool $requires_recovery
	) {
		$this->slot_id           = $slot_id;
		$this->outcome           = $outcome;
		$this->slot_state        = $slot_state;
		$this->visitor_outcome   = $visitor_outcome;
		$this->local_persisted   = $local_persisted;
		$this->requires_recovery = $requires_recovery;
	}

	/**
	 * Creates outcome when matching commit lease finalized to booked.
	 *
	 * @param string $slot_id Canonical slot UUID string.
	 * @return self
	 */
	public static function booked( string $slot_id ): self {
		return new self(
			$slot_id,
			self::OUTCOME_BOOKED,
			SlotState::BOOKED,
			self::VISITOR_BOOKED,
			true,
			false
		);
	}

	/**
	 * Creates outcome when confirmed Deal could not persist locally (leaving booking_in_progress for recovery).
	 *
	 * @param string $slot_id Canonical slot UUID string.
	 * @return self
	 */
	public static function booked_pending_review( string $slot_id ): self {
		return new self(
			$slot_id,
			self::OUTCOME_BOOKED_PENDING_REVIEW,
			SlotState::BOOKING_IN_PROGRESS,
			self::VISITOR_BOOKED,
			false,
			true
		);
	}

	/**
	 * Creates outcome when worker-handled failure/ambiguity released matching commit lease to available.
	 *
	 * @param string $slot_id Canonical slot UUID string.
	 * @return self
	 */
	public static function released_to_available( string $slot_id ): self {
		return new self(
			$slot_id,
			self::OUTCOME_RELEASED_TO_AVAILABLE,
			SlotState::AVAILABLE,
			self::VISITOR_DIDAR_UNAVAILABLE,
			true,
			false
		);
	}

	/**
	 * Returns canonical slot UUID string.
	 *
	 * @return string
	 */
	public function slot_id(): string {
		return $this->slot_id;
	}

	/**
	 * Returns internal outcome constant.
	 *
	 * @return string
	 */
	public function outcome(): string {
		return $this->outcome;
	}

	/**
	 * Returns resulting persisted slot state.
	 *
	 * @return string
	 */
	public function slot_state(): string {
		return $this->slot_state;
	}

	/**
	 * Returns visitor-safe outcome ('booked' or 'didar_unavailable').
	 *
	 * @return string
	 */
	public function visitor_outcome(): string {
		return $this->visitor_outcome;
	}

	/**
	 * Returns whether the local database update succeeded.
	 *
	 * @return bool
	 */
	public function is_local_persisted(): bool {
		return $this->local_persisted;
	}

	/**
	 * Returns whether booking_in_progress awaits recovery to needs_review_locked.
	 *
	 * @return bool
	 */
	public function requires_recovery(): bool {
		return $this->requires_recovery;
	}

	/**
	 * Serializes non-sensitive outcome fields without commit tokens or customer/CRM data.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return [
			'slot_id'           => $this->slot_id,
			'outcome'           => $this->outcome,
			'slot_state'        => $this->slot_state,
			'visitor_outcome'   => $this->visitor_outcome,
			'local_persisted'   => $this->local_persisted,
			'requires_recovery' => $this->requires_recovery,
		];
	}
}
