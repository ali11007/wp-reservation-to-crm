<?php
/**
 * Complete normalized 30-day doctor calendar grid view and save outcome DTOs (CAL / IMP-016).
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

/**
 * Exposes one doctor's saved grid, revisions, and omitted DST gaps/folds without drafts or hold-owner data.
 */
final class DoctorCalendarGridView {

	/**
	 * Canonical doctor UUID string.
	 *
	 * @var string
	 */
	private string $doctor_id;

	/**
	 * Persisted doctor calendar revision.
	 *
	 * @var int
	 */
	private int $revision;

	/**
	 * Persisted global scheduling revision.
	 *
	 * @var int
	 */
	private int $scheduling_revision;

	/**
	 * Validated site IANA timezone identifier.
	 *
	 * @var string
	 */
	private string $site_timezone;

	/**
	 * Configured slot duration in minutes.
	 *
	 * @var int
	 */
	private int $duration_minutes;

	/**
	 * Ordered list of 30 local dates [today, today + 29].
	 *
	 * @var string[]
	 */
	private array $horizon_dates;

	/**
	 * Normalized slot items across the 30-day horizon (including preserved terminal/locked rows).
	 *
	 * @var DoctorCalendarSlotItem[]
	 */
	private array $slots;

	/**
	 * Omitted DST gap/fold positions on the horizon.
	 *
	 * @var array<int, array{local_date:string,local_time:string,reason:string}>
	 */
	private array $omitted_dst_candidates;

	/**
	 * Constructor.
	 *
	 * @param string                                                               $doctor_id              Canonical doctor UUID.
	 * @param int                                                                  $revision               Saved doctor calendar revision.
	 * @param int                                                                  $scheduling_revision    Saved global scheduling revision.
	 * @param string                                                               $site_timezone          Validated IANA timezone name.
	 * @param int                                                                  $duration_minutes       Configured slot duration.
	 * @param string[]                                                             $horizon_dates          30 YYYY-MM-DD horizon dates.
	 * @param DoctorCalendarSlotItem[]                                             $slots                  Normalized calendar slot items.
	 * @param array<int, array{local_date:string,local_time:string,reason:string}> $omitted_dst_candidates Omitted DST positions.
	 */
	public function __construct(
		string $doctor_id,
		int $revision,
		int $scheduling_revision,
		string $site_timezone,
		int $duration_minutes,
		array $horizon_dates,
		array $slots,
		array $omitted_dst_candidates
	) {
		$this->doctor_id              = $doctor_id;
		$this->revision               = $revision;
		$this->scheduling_revision    = $scheduling_revision;
		$this->site_timezone          = $site_timezone;
		$this->duration_minutes       = $duration_minutes;
		$this->horizon_dates          = array_values( $horizon_dates );
		$this->slots                  = array_values( $slots );
		$this->omitted_dst_candidates = array_values( $omitted_dst_candidates );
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
	 * Returns persisted doctor calendar revision.
	 *
	 * @return int
	 */
	public function revision(): int {
		return $this->revision;
	}

	/**
	 * Returns persisted global scheduling revision.
	 *
	 * @return int
	 */
	public function scheduling_revision(): int {
		return $this->scheduling_revision;
	}

	/**
	 * Returns validated site IANA timezone name.
	 *
	 * @return string
	 */
	public function site_timezone(): string {
		return $this->site_timezone;
	}

	/**
	 * Returns global slot duration in minutes.
	 *
	 * @return int
	 */
	public function duration_minutes(): int {
		return $this->duration_minutes;
	}

	/**
	 * Returns 30 ordered YYYY-MM-DD local dates.
	 *
	 * @return string[]
	 */
	public function horizon_dates(): array {
		return $this->horizon_dates;
	}

	/**
	 * Returns normalized slot items.
	 *
	 * @return DoctorCalendarSlotItem[]
	 */
	public function slots(): array {
		return $this->slots;
	}

	/**
	 * Returns omitted DST gap/fold descriptors.
	 *
	 * @return array<int, array{local_date:string,local_time:string,reason:string}>
	 */
	public function omitted_dst_candidates(): array {
		return $this->omitted_dst_candidates;
	}

	/**
	 * Serializes complete grid view safely without drafts or hold ownership details.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return [
			'doctor_id'              => $this->doctor_id,
			'revision'               => $this->revision,
			'scheduling_revision'    => $this->scheduling_revision,
			'site_timezone'          => $this->site_timezone,
			'duration_minutes'       => $this->duration_minutes,
			'horizon_dates'          => $this->horizon_dates,
			'omitted_dst_candidates' => $this->omitted_dst_candidates,
			'slots'                  => array_map(
				static fn ( DoctorCalendarSlotItem $item ): array => $item->to_array(),
				$this->slots
			),
		];
	}
}
