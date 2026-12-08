<?php
/**
 * Complete normalized 30-local-date public availability grid DTO for one selected eligible doctor (IMP-021).
 *
 * @package MahanClinic\Booking\Booking\Availability
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Availability;

/**
 * Exposes one eligible doctor's full 30-date grid normalized strictly to selectable/disabled without sensitive leaks.
 */
final class PublicAvailabilityGrid {

	/**
	 * Canonical UUID of the single selected eligible doctor.
	 *
	 * @var string
	 */
	private string $doctor_id;

	/**
	 * Saved doctor calendar revision.
	 *
	 * @var int
	 */
	private int $revision;

	/**
	 * Saved global scheduling revision.
	 *
	 * @var int
	 */
	private int $scheduling_revision;

	/**
	 * Validated WordPress site IANA timezone identifier.
	 *
	 * @var string
	 */
	private string $site_timezone;

	/**
	 * Global configured slot duration in minutes.
	 *
	 * @var int
	 */
	private int $duration_minutes;

	/**
	 * Ordered list of 30 Gregorian YYYY-MM-DD local dates [today, ..., today + 29].
	 *
	 * @var string[]
	 */
	private array $horizon_dates;

	/**
	 * Normalized grid slot items across the 30-date horizon.
	 *
	 * @var PublicAvailabilitySlotItem[]
	 */
	private array $slots;

	/**
	 * Constructor.
	 *
	 * @param string                       $doctor_id           Canonical doctor UUID.
	 * @param int                          $revision            Saved doctor calendar revision.
	 * @param int                          $scheduling_revision Saved global scheduling revision.
	 * @param string                       $site_timezone       Validated IANA timezone name.
	 * @param int                          $duration_minutes    Slot duration in minutes.
	 * @param string[]                     $horizon_dates       Ordered 30 YYYY-MM-DD dates.
	 * @param PublicAvailabilitySlotItem[] $slots               Normalized public slot items.
	 */
	public function __construct(
		string $doctor_id,
		int $revision,
		int $scheduling_revision,
		string $site_timezone,
		int $duration_minutes,
		array $horizon_dates,
		array $slots
	) {
		$this->doctor_id           = $doctor_id;
		$this->revision            = $revision;
		$this->scheduling_revision = $scheduling_revision;
		$this->site_timezone       = $site_timezone;
		$this->duration_minutes    = $duration_minutes;
		$this->horizon_dates       = array_values( $horizon_dates );
		$this->slots               = array_values( $slots );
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
	 * Returns saved doctor calendar revision.
	 *
	 * @return int
	 */
	public function revision(): int {
		return $this->revision;
	}

	/**
	 * Returns saved global scheduling revision.
	 *
	 * @return int
	 */
	public function scheduling_revision(): int {
		return $this->scheduling_revision;
	}

	/**
	 * Returns validated site IANA timezone identifier.
	 *
	 * @return string
	 */
	public function site_timezone(): string {
		return $this->site_timezone;
	}

	/**
	 * Returns configured slot duration in minutes.
	 *
	 * @return int
	 */
	public function duration_minutes(): int {
		return $this->duration_minutes;
	}

	/**
	 * Returns all 30 ordered YYYY-MM-DD local dates in the horizon.
	 *
	 * @return string[]
	 */
	public function horizon_dates(): array {
		return $this->horizon_dates;
	}

	/**
	 * Returns normalized slot items.
	 *
	 * @return PublicAvailabilitySlotItem[]
	 */
	public function slots(): array {
		return $this->slots;
	}

	/**
	 * Finds a grid slot item by Gregorian local_date and 24-hour HH:mm local_start_time.
	 *
	 * @param string $local_date       Gregorian YYYY-MM-DD local date.
	 * @param string $local_start_time 24-hour HH:mm local time.
	 * @return PublicAvailabilitySlotItem|null
	 */
	public function find_slot( string $local_date, string $local_start_time ): ?PublicAvailabilitySlotItem {
		foreach ( $this->slots as $slot ) {
			if ( $slot->local_date() === $local_date && $slot->local_start_time() === $local_start_time ) {
				return $slot;
			}
		}

		return null;
	}

	/**
	 * Finds a selectable slot item by canonical slot UUID.
	 *
	 * @param string $slot_id Canonical slot UUID.
	 * @return PublicAvailabilitySlotItem|null
	 */
	public function find_selectable_slot_by_id( string $slot_id ): ?PublicAvailabilitySlotItem {
		$normalized = strtolower( trim( $slot_id ) );
		foreach ( $this->slots as $slot ) {
			if ( $slot->is_selectable() && $slot->slot_id() === $normalized ) {
				return $slot;
			}
		}

		return null;
	}

	/**
	 * Serializes the public grid in snake_case PHP DTO form with zero hold-owner/reason/draft/CRM fields.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return [
			'doctor_id'           => $this->doctor_id,
			'revision'            => $this->revision,
			'scheduling_revision' => $this->scheduling_revision,
			'site_timezone'       => $this->site_timezone,
			'duration_minutes'    => $this->duration_minutes,
			'horizon_dates'       => $this->horizon_dates,
			'slots'               => array_map(
				static fn ( PublicAvailabilitySlotItem $item ): array => $item->to_array(),
				$this->slots
			),
		];
	}

	/**
	 * Serializes the public grid matching the camelCase REST schema contract (rest-schema.md).
	 *
	 * @return array<string, mixed>
	 */
	public function to_rest_array(): array {
		return [
			'doctorId'           => $this->doctor_id,
			'revision'           => $this->revision,
			'schedulingRevision' => $this->scheduling_revision,
			'siteTimezone'       => $this->site_timezone,
			'durationMinutes'    => $this->duration_minutes,
			'horizonDates'       => $this->horizon_dates,
			'slots'              => array_map(
				static fn ( PublicAvailabilitySlotItem $item ): array => $item->to_rest_array(),
				$this->slots
			),
		];
	}
}
