<?php
/**
 * Non-sensitive per-slot projection comparison item for timezone migration preview (TZ §4 / IMP-018).
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

/**
 * Represents old vs. new local projections and grid/horizon/terminal status for one future slot without customer or token data.
 */
final class TimezoneMigrationSlotPreviewItem {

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
	 * Persisted slot state.
	 *
	 * @var string
	 */
	private string $state;

	/**
	 * Enabled flag.
	 *
	 * @var bool
	 */
	private bool $enabled;

	/**
	 * Whether an unexpired hold exists on this slot.
	 *
	 * @var bool
	 */
	private bool $has_active_hold;

	/**
	 * Whether an expired hold row still exists on this slot.
	 *
	 * @var bool
	 */
	private bool $has_expired_hold;

	/**
	 * Explicit UTC RFC 3339 start instant.
	 *
	 * @var string
	 */
	private string $starts_at_utc;

	/**
	 * Explicit UTC RFC 3339 end instant.
	 *
	 * @var string
	 */
	private string $ends_at_utc;

	/**
	 * Stored/old local Gregorian date (YYYY-MM-DD).
	 *
	 * @var string
	 */
	private string $old_local_date;

	/**
	 * Stored/old local 24-hour time (HH:mm).
	 *
	 * @var string
	 */
	private string $old_local_time;

	/**
	 * Reprojected local Gregorian date (YYYY-MM-DD) in the target WordPress timezone.
	 *
	 * @var string
	 */
	private string $new_local_date;

	/**
	 * Reprojected local 24-hour time (HH:mm) in the target WordPress timezone.
	 *
	 * @var string
	 */
	private string $new_local_time;

	/**
	 * Whether local_date or local_time changes under the target timezone.
	 *
	 * @var bool
	 */
	private bool $projection_changed;

	/**
	 * Whether the new local time is no longer on the configured global grid.
	 *
	 * @var bool
	 */
	private bool $outside_new_grid;

	/**
	 * Whether the new local date is outside the target timezone's [today, today + 29] horizon.
	 *
	 * @var bool
	 */
	private bool $outside_new_horizon;

	/**
	 * Optional DST transition type ('gap' or 'fold') if the new local projection falls on a DST transition.
	 *
	 * @var string|null
	 */
	private ?string $dst_transition;

	/**
	 * Whether the slot is a preserved terminal row (booked or needs_review_locked).
	 *
	 * @var bool
	 */
	private bool $is_terminal;

	/**
	 * Constructor.
	 *
	 * @param string      $slot_id             Canonical slot UUID.
	 * @param string      $doctor_id           Canonical doctor UUID.
	 * @param string      $state               Persisted slot state.
	 * @param bool        $enabled             Enabled flag.
	 * @param bool        $has_active_hold     Whether an active unexpired hold exists.
	 * @param bool        $has_expired_hold    Whether an expired hold exists.
	 * @param string      $starts_at_utc       Explicit UTC RFC 3339 start instant.
	 * @param string      $ends_at_utc         Explicit UTC RFC 3339 end instant.
	 * @param string      $old_local_date      Previous local YYYY-MM-DD date.
	 * @param string      $old_local_time      Previous local HH:mm time.
	 * @param string      $new_local_date      Target local YYYY-MM-DD date.
	 * @param string      $new_local_time      Target local HH:mm time.
	 * @param bool        $projection_changed  Whether local date/time changes.
	 * @param bool        $outside_new_grid    Whether target time is off-grid.
	 * @param bool        $outside_new_horizon Whether target date is outside 30-day horizon.
	 * @param string|null $dst_transition      Optional DST transition type ('gap'|'fold').
	 * @param bool        $is_terminal         Whether row is booked or needs_review_locked.
	 */
	public function __construct(
		string $slot_id,
		string $doctor_id,
		string $state,
		bool $enabled,
		bool $has_active_hold,
		bool $has_expired_hold,
		string $starts_at_utc,
		string $ends_at_utc,
		string $old_local_date,
		string $old_local_time,
		string $new_local_date,
		string $new_local_time,
		bool $projection_changed,
		bool $outside_new_grid,
		bool $outside_new_horizon,
		?string $dst_transition,
		bool $is_terminal
	) {
		$this->slot_id             = $slot_id;
		$this->doctor_id           = $doctor_id;
		$this->state               = $state;
		$this->enabled             = $enabled;
		$this->has_active_hold     = $has_active_hold;
		$this->has_expired_hold    = $has_expired_hold;
		$this->starts_at_utc       = $starts_at_utc;
		$this->ends_at_utc         = $ends_at_utc;
		$this->old_local_date      = $old_local_date;
		$this->old_local_time      = $old_local_time;
		$this->new_local_date      = $new_local_date;
		$this->new_local_time      = $new_local_time;
		$this->projection_changed  = $projection_changed;
		$this->outside_new_grid    = $outside_new_grid;
		$this->outside_new_horizon = $outside_new_horizon;
		$this->dst_transition      = $dst_transition;
		$this->is_terminal         = $is_terminal;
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
	 * Returns persisted slot state.
	 *
	 * @return string
	 */
	public function state(): string {
		return $this->state;
	}

	/**
	 * Returns enabled configuration flag.
	 *
	 * @return bool
	 */
	public function enabled(): bool {
		return $this->enabled;
	}

	/**
	 * Returns whether an active hold exists on this slot.
	 *
	 * @return bool
	 */
	public function has_active_hold(): bool {
		return $this->has_active_hold;
	}

	/**
	 * Returns whether an expired hold row exists on this slot.
	 *
	 * @return bool
	 */
	public function has_expired_hold(): bool {
		return $this->has_expired_hold;
	}

	/**
	 * Returns explicit UTC RFC 3339 start instant.
	 *
	 * @return string
	 */
	public function starts_at_utc(): string {
		return $this->starts_at_utc;
	}

	/**
	 * Returns explicit UTC RFC 3339 end instant.
	 *
	 * @return string
	 */
	public function ends_at_utc(): string {
		return $this->ends_at_utc;
	}

	/**
	 * Returns old local Gregorian YYYY-MM-DD date.
	 *
	 * @return string
	 */
	public function old_local_date(): string {
		return $this->old_local_date;
	}

	/**
	 * Returns old local 24-hour HH:mm time.
	 *
	 * @return string
	 */
	public function old_local_time(): string {
		return $this->old_local_time;
	}

	/**
	 * Returns new local Gregorian YYYY-MM-DD date.
	 *
	 * @return string
	 */
	public function new_local_date(): string {
		return $this->new_local_date;
	}

	/**
	 * Returns new local 24-hour HH:mm time.
	 *
	 * @return string
	 */
	public function new_local_time(): string {
		return $this->new_local_time;
	}

	/**
	 * Returns whether local date or time changes.
	 *
	 * @return bool
	 */
	public function projection_changed(): bool {
		return $this->projection_changed;
	}

	/**
	 * Returns whether the new projection is no longer on the configured grid.
	 *
	 * @return bool
	 */
	public function outside_new_grid(): bool {
		return $this->outside_new_grid;
	}

	/**
	 * Returns whether the new projection is outside the target 30-day horizon.
	 *
	 * @return bool
	 */
	public function outside_new_horizon(): bool {
		return $this->outside_new_horizon;
	}

	/**
	 * Returns optional DST transition type ('gap' or 'fold'), or null.
	 *
	 * @return string|null
	 */
	public function dst_transition(): ?string {
		return $this->dst_transition;
	}

	/**
	 * Returns whether the row is booked or needs_review_locked.
	 *
	 * @return bool
	 */
	public function is_terminal(): bool {
		return $this->is_terminal;
	}

	/**
	 * Serializes a safe preview item without any customer, CRM, or hold-secret fields.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return [
			'slot_id'             => $this->slot_id,
			'doctor_id'           => $this->doctor_id,
			'state'               => $this->state,
			'enabled'             => $this->enabled,
			'has_active_hold'     => $this->has_active_hold,
			'has_expired_hold'    => $this->has_expired_hold,
			'starts_at_utc'       => $this->starts_at_utc,
			'ends_at_utc'         => $this->ends_at_utc,
			'old_local_date'      => $this->old_local_date,
			'old_local_time'      => $this->old_local_time,
			'new_local_date'      => $this->new_local_date,
			'new_local_time'      => $this->new_local_time,
			'projection_changed'  => $this->projection_changed,
			'outside_new_grid'    => $this->outside_new_grid,
			'outside_new_horizon' => $this->outside_new_horizon,
			'dst_transition'      => $this->dst_transition,
			'is_terminal'         => $this->is_terminal,
		];
	}
}
