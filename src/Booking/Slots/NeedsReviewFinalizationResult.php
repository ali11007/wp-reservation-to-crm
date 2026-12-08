<?php
/**
 * Immutable outcome of finalizing a needs_review_locked slot to booked or unavailable (IMP-026).
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Support\Time\InstantCodec;

/**
 * Reports the committed transition without exposing customer, CRM, or hold-secret data.
 */
final class NeedsReviewFinalizationResult {

	/**
	 * Canonical slot UUID string.
	 *
	 * @var string
	 */
	private string $slot_id;

	/**
	 * Canonical doctor UUID string.
	 *
	 * @var string
	 */
	private string $doctor_id;

	/**
	 * Previous persisted slot state (needs_review_locked).
	 *
	 * @var string
	 */
	private string $previous_state;

	/**
	 * Finalized persisted slot state (booked or unavailable).
	 *
	 * @var string
	 */
	private string $final_state;

	/**
	 * Resulting persisted enabled flag.
	 *
	 * @var bool
	 */
	private bool $enabled;

	/**
	 * Updated doctor calendar revision when a live calendar revision row exists, or null.
	 *
	 * @var int|null
	 */
	private ?int $doctor_revision;

	/**
	 * Slot UTC start instant.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $starts_at_utc;

	/**
	 * Slot UTC end instant.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $ends_at_utc;

	/**
	 * Explicit UTC finalization timestamp.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $finalized_at_utc;

	/**
	 * Constructor.
	 *
	 * @param string            $slot_id          Canonical slot UUID string.
	 * @param string            $doctor_id        Canonical doctor UUID string.
	 * @param string            $previous_state   Previous state.
	 * @param string            $final_state      Final state ('booked' or 'unavailable').
	 * @param bool              $enabled          Resulting enabled flag.
	 * @param int|null          $doctor_revision  Updated doctor calendar revision if present.
	 * @param DateTimeImmutable $starts_at_utc    Slot UTC start instant.
	 * @param DateTimeImmutable $ends_at_utc      Slot UTC end instant.
	 * @param DateTimeImmutable $finalized_at_utc Explicit UTC finalization instant.
	 */
	public function __construct(
		string $slot_id,
		string $doctor_id,
		string $previous_state,
		string $final_state,
		bool $enabled,
		?int $doctor_revision,
		DateTimeImmutable $starts_at_utc,
		DateTimeImmutable $ends_at_utc,
		DateTimeImmutable $finalized_at_utc
	) {
		$utc                    = new DateTimeZone( 'UTC' );
		$this->slot_id          = $slot_id;
		$this->doctor_id        = $doctor_id;
		$this->previous_state   = $previous_state;
		$this->final_state      = $final_state;
		$this->enabled          = $enabled;
		$this->doctor_revision  = $doctor_revision;
		$this->starts_at_utc    = $starts_at_utc->setTimezone( $utc );
		$this->ends_at_utc      = $ends_at_utc->setTimezone( $utc );
		$this->finalized_at_utc = $finalized_at_utc->setTimezone( $utc );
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
	 * Returns canonical doctor UUID string.
	 *
	 * @return string
	 */
	public function doctor_id(): string {
		return $this->doctor_id;
	}

	/**
	 * Returns previous persisted state.
	 *
	 * @return string
	 */
	public function previous_state(): string {
		return $this->previous_state;
	}

	/**
	 * Returns finalized persisted state ('booked' or 'unavailable').
	 *
	 * @return string
	 */
	public function final_state(): string {
		return $this->final_state;
	}

	/**
	 * Returns resulting enabled flag.
	 *
	 * @return bool
	 */
	public function enabled(): bool {
		return $this->enabled;
	}

	/**
	 * Returns updated doctor calendar revision or null.
	 *
	 * @return int|null
	 */
	public function doctor_revision(): ?int {
		return $this->doctor_revision;
	}

	/**
	 * Returns slot UTC start instant.
	 *
	 * @return DateTimeImmutable
	 */
	public function starts_at_utc(): DateTimeImmutable {
		return $this->starts_at_utc;
	}

	/**
	 * Returns slot UTC end instant.
	 *
	 * @return DateTimeImmutable
	 */
	public function ends_at_utc(): DateTimeImmutable {
		return $this->ends_at_utc;
	}

	/**
	 * Returns explicit UTC finalization timestamp.
	 *
	 * @return DateTimeImmutable
	 */
	public function finalized_at_utc(): DateTimeImmutable {
		return $this->finalized_at_utc;
	}

	/**
	 * Returns a safe, secret-free array representation with explicit Z UTC timestamps.
	 *
	 * @return array{
	 *     slot_id:string,
	 *     doctor_id:string,
	 *     previous_state:string,
	 *     final_state:string,
	 *     enabled:bool,
	 *     doctor_revision:?int,
	 *     starts_at_utc:string,
	 *     ends_at_utc:string,
	 *     finalized_at_utc:string
	 * }
	 */
	public function to_array(): array {
		return [
			'slot_id'          => $this->slot_id,
			'doctor_id'        => $this->doctor_id,
			'previous_state'   => $this->previous_state,
			'final_state'      => $this->final_state,
			'enabled'          => $this->enabled,
			'doctor_revision'  => $this->doctor_revision,
			'starts_at_utc'    => InstantCodec::format_api_utc( $this->starts_at_utc ),
			'ends_at_utc'      => InstantCodec::format_api_utc( $this->ends_at_utc ),
			'finalized_at_utc' => InstantCodec::format_api_utc( $this->finalized_at_utc ),
		];
	}
}
