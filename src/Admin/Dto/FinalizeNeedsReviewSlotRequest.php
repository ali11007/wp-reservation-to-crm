<?php
/**
 * Strict administrator request DTO for one-way needs_review_locked incident finalization (IMP-048 / FR-022).
 *
 * @package MahanClinic\Booking\Admin\Dto
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Dto;

use MahanClinic\Booking\Admin\Http\AdminRequestInput;
use MahanClinic\Booking\Booking\Slots\NeedsReviewFinalizationException;
use MahanClinic\Booking\Booking\Slots\SlotState;

/**
 * Strictly restricts target_state to `booked` or `unavailable` and rejects reopen/release/delete values.
 */
final class FinalizeNeedsReviewSlotRequest {

	/**
	 * Target slot UUID string.
	 *
	 * @var string
	 */
	private string $slot_id;

	/**
	 * Strictly allowlisted target state (`booked` or `unavailable`).
	 *
	 * @var string
	 */
	private string $target_state;

	/**
	 * Optional doctor UUID guard.
	 *
	 * @var string|null
	 */
	private ?string $doctor_id;

	/**
	 * Constructor.
	 *
	 * @param string      $slot_id      Canonical slot UUID.
	 * @param string      $target_state Allowed target state (`booked` or `unavailable`).
	 * @param string|null $doctor_id    Optional doctor UUID guard.
	 */
	public function __construct( string $slot_id, string $target_state, ?string $doctor_id = null ) {
		$this->slot_id      = $slot_id;
		$this->target_state = $target_state;
		$this->doctor_id    = $doctor_id;
	}

	/**
	 * Parses and strictly validates incident finalization input.
	 *
	 * @param AdminRequestInput $input Request input reader.
	 * @return self
	 * @throws NeedsReviewFinalizationException When target_state is anything other than `booked` or `unavailable`.
	 */
	public static function from_input( AdminRequestInput $input ): self {
		$input->assert_allowed_body_keys( [ 'target_state', 'doctor_id' ] );

		$slot_id      = $input->require_uuid( 'slot_id' );
		$target_state = $input->require_non_empty_string( 'target_state' );

		if ( SlotState::BOOKED !== $target_state && SlotState::UNAVAILABLE !== $target_state ) {
			throw NeedsReviewFinalizationException::invalid_target_state();
		}

		$doctor_id = $input->optional_uuid( 'doctor_id' );

		return new self( $slot_id, $target_state, $doctor_id );
	}

	/**
	 * Returns canonical target slot UUID.
	 *
	 * @return string
	 */
	public function slot_id(): string {
		return $this->slot_id;
	}

	/**
	 * Returns strictly validated `booked` or `unavailable` target state.
	 *
	 * @return string
	 */
	public function target_state(): string {
		return $this->target_state;
	}

	/**
	 * Returns optional doctor UUID guard.
	 *
	 * @return string|null
	 */
	public function doctor_id(): ?string {
		return $this->doctor_id;
	}
}
