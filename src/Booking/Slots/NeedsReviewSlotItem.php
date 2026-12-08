<?php
/**
 * Safe administrator diagnostic view item for one needs_review_locked slot (IMP-026).
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

use DateTimeImmutable;
use MahanClinic\Booking\Support\Time\InstantCodec;

/**
 * Exposes slot timing/state metadata for needs-review resolution without any customer, CRM, or hold-secret fields.
 */
final class NeedsReviewSlotItem {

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
	 * Gregorian clinic-local date (YYYY-MM-DD).
	 *
	 * @var string
	 */
	private string $local_date;

	/**
	 * 24-hour clinic-local start time (HH:mm).
	 *
	 * @var string
	 */
	private string $local_start_time;

	/**
	 * Explicit UTC start instant.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $starts_at_utc;

	/**
	 * Explicit UTC end instant.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $ends_at_utc;

	/**
	 * Persisted slot state (needs_review_locked).
	 *
	 * @var string
	 */
	private string $state;

	/**
	 * Persisted enabled flag.
	 *
	 * @var bool
	 */
	private bool $enabled;

	/**
	 * Explicit UTC last update instant.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $updated_at_utc;

	/**
	 * Whether ends_at_utc <= captured UTC now.
	 *
	 * @var bool
	 */
	private bool $is_past;

	/**
	 * Constructor.
	 *
	 * @param string            $slot_id          Canonical slot UUID string.
	 * @param string            $doctor_id        Canonical doctor UUID string.
	 * @param string            $local_date       Gregorian YYYY-MM-DD local date.
	 * @param string            $local_start_time 24-hour HH:mm local start time.
	 * @param DateTimeImmutable $starts_at_utc    UTC start instant.
	 * @param DateTimeImmutable $ends_at_utc      UTC end instant.
	 * @param string            $state            Persisted state.
	 * @param bool              $enabled          Enabled flag.
	 * @param DateTimeImmutable $updated_at_utc   UTC updated instant.
	 * @param bool              $is_past          Whether ends_at_utc <= UTC now.
	 */
	public function __construct(
		string $slot_id,
		string $doctor_id,
		string $local_date,
		string $local_start_time,
		DateTimeImmutable $starts_at_utc,
		DateTimeImmutable $ends_at_utc,
		string $state,
		bool $enabled,
		DateTimeImmutable $updated_at_utc,
		bool $is_past
	) {
		$this->slot_id          = $slot_id;
		$this->doctor_id        = $doctor_id;
		$this->local_date       = $local_date;
		$this->local_start_time = $local_start_time;
		$this->starts_at_utc    = $starts_at_utc;
		$this->ends_at_utc      = $ends_at_utc;
		$this->state            = $state;
		$this->enabled          = $enabled;
		$this->updated_at_utc   = $updated_at_utc;
		$this->is_past          = $is_past;
	}

	/**
	 * Builds a NeedsReviewSlotItem from a persisted DoctorSlotRecord.
	 *
	 * @param DoctorSlotRecord  $record  Persisted slot record.
	 * @param DateTimeImmutable $utc_now Captured UTC reference instant.
	 * @return self
	 */
	public static function from_slot_record( DoctorSlotRecord $record, DateTimeImmutable $utc_now ): self {
		return new self(
			$record->slot_id(),
			$record->doctor_id(),
			$record->local_date(),
			substr( $record->local_start_time(), 0, 5 ),
			$record->starts_at_utc(),
			$record->ends_at_utc(),
			$record->state(),
			$record->enabled(),
			$record->updated_at(),
			$record->ends_at_utc() <= $utc_now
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
	 * Returns canonical doctor UUID string.
	 *
	 * @return string
	 */
	public function doctor_id(): string {
		return $this->doctor_id;
	}

	/**
	 * Returns Gregorian local date (YYYY-MM-DD).
	 *
	 * @return string
	 */
	public function local_date(): string {
		return $this->local_date;
	}

	/**
	 * Returns 24-hour local start time (HH:mm).
	 *
	 * @return string
	 */
	public function local_start_time(): string {
		return $this->local_start_time;
	}

	/**
	 * Returns UTC start instant.
	 *
	 * @return DateTimeImmutable
	 */
	public function starts_at_utc(): DateTimeImmutable {
		return $this->starts_at_utc;
	}

	/**
	 * Returns UTC end instant.
	 *
	 * @return DateTimeImmutable
	 */
	public function ends_at_utc(): DateTimeImmutable {
		return $this->ends_at_utc;
	}

	/**
	 * Returns persisted slot state.
	 *
	 * @return string
	 */
	public function state(): string {
		return $this->state;
	}

	/**
	 * Returns enabled flag.
	 *
	 * @return bool
	 */
	public function enabled(): bool {
		return $this->enabled;
	}

	/**
	 * Returns UTC last update instant.
	 *
	 * @return DateTimeImmutable
	 */
	public function updated_at_utc(): DateTimeImmutable {
		return $this->updated_at_utc;
	}

	/**
	 * Returns whether ends_at_utc <= captured UTC now.
	 *
	 * @return bool
	 */
	public function is_past(): bool {
		return $this->is_past;
	}

	/**
	 * Returns safe diagnostic array with explicit Z UTC timestamps and allowed actions.
	 *
	 * @return array{
	 *     slot_id:string,
	 *     doctor_id:string,
	 *     local_date:string,
	 *     local_start_time:string,
	 *     starts_at_utc:string,
	 *     ends_at_utc:string,
	 *     state:string,
	 *     enabled:bool,
	 *     updated_at_utc:string,
	 *     is_past:bool,
	 *     allowed_final_states:string[]
	 * }
	 */
	public function to_array(): array {
		return [
			'slot_id'              => $this->slot_id,
			'doctor_id'            => $this->doctor_id,
			'local_date'           => $this->local_date,
			'local_start_time'     => $this->local_start_time,
			'starts_at_utc'        => InstantCodec::format_api_utc( $this->starts_at_utc ),
			'ends_at_utc'          => InstantCodec::format_api_utc( $this->ends_at_utc ),
			'state'                => $this->state,
			'enabled'              => $this->enabled,
			'updated_at_utc'       => InstantCodec::format_api_utc( $this->updated_at_utc ),
			'is_past'              => $this->is_past,
			'allowed_final_states' => [ SlotState::BOOKED, SlotState::UNAVAILABLE ],
		];
	}
}
