<?php
/**
 * Normalized single cell item returned in administrator calendar grid views (BR-025 / FR-021 / IMP-016).
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

/**
 * Represents one normalized grid cell without exposing hold owner/context or other-admin draft details.
 */
final class DoctorCalendarSlotItem {

	/**
	 * Persisted canonical slot UUID string, or null when unconfigured.
	 *
	 * @var string|null
	 */
	private ?string $slot_id;

	/**
	 * Gregorian local date (YYYY-MM-DD).
	 *
	 * @var string
	 */
	private string $local_date;

	/**
	 * 24-hour local start time (HH:mm).
	 *
	 * @var string
	 */
	private string $local_time_hm;

	/**
	 * Explicit UTC ISO 8601 start instant.
	 *
	 * @var string
	 */
	private string $starts_at_utc;

	/**
	 * Explicit UTC ISO 8601 end instant.
	 *
	 * @var string
	 */
	private string $ends_at_utc;

	/**
	 * Effective admin-calendar state ('unconfigured', 'available', 'held', 'unavailable', 'booking_in_progress', 'booked', 'needs_review_locked').
	 *
	 * @var string
	 */
	private string $effective_state;

	/**
	 * Persisted configuration state (or 'unconfigured').
	 *
	 * @var string
	 */
	private string $persisted_state;

	/**
	 * Whether slot row is currently enabled for booking configuration.
	 *
	 * @var bool
	 */
	private bool $enabled;

	/**
	 * Whether an unexpired SlotHold currently locks this slot (boolean indicator only; zero customer/context data).
	 *
	 * @var bool
	 */
	private bool $is_held;

	/**
	 * Whether row is in a locked/terminal state that calendar saves cannot delete or reopen.
	 *
	 * @var bool
	 */
	private bool $is_terminal_or_locked;

	/**
	 * Constructor.
	 *
	 * @param string|null $slot_id               Persisted slot UUID or null.
	 * @param string      $local_date            Gregorian YYYY-MM-DD date.
	 * @param string      $local_time_hm         24-hour HH:mm time.
	 * @param string      $starts_at_utc         Explicit UTC ISO start instant.
	 * @param string      $ends_at_utc           Explicit UTC ISO end instant.
	 * @param string      $effective_state       Admin display state (distinguishes held without hold-owner info).
	 * @param string      $persisted_state       Persisted DB state or 'unconfigured'.
	 * @param bool        $enabled               Enabled configuration flag.
	 * @param bool        $is_held               Active hold presence flag.
	 * @param bool        $is_terminal_or_locked Protected terminal/in-progress flag.
	 */
	public function __construct(
		?string $slot_id,
		string $local_date,
		string $local_time_hm,
		string $starts_at_utc,
		string $ends_at_utc,
		string $effective_state,
		string $persisted_state,
		bool $enabled,
		bool $is_held,
		bool $is_terminal_or_locked
	) {
		$this->slot_id               = $slot_id;
		$this->local_date            = $local_date;
		$this->local_time_hm         = $local_time_hm;
		$this->starts_at_utc         = $starts_at_utc;
		$this->ends_at_utc           = $ends_at_utc;
		$this->effective_state       = $effective_state;
		$this->persisted_state       = $persisted_state;
		$this->enabled               = $enabled;
		$this->is_held               = $is_held;
		$this->is_terminal_or_locked = $is_terminal_or_locked;
	}

	/**
	 * Returns canonical slot UUID string or null.
	 *
	 * @return string|null
	 */
	public function slot_id(): ?string {
		return $this->slot_id;
	}

	/**
	 * Returns Gregorian YYYY-MM-DD local date.
	 *
	 * @return string
	 */
	public function local_date(): string {
		return $this->local_date;
	}

	/**
	 * Returns 24-hour HH:mm local start time.
	 *
	 * @return string
	 */
	public function local_time_hm(): string {
		return $this->local_time_hm;
	}

	/**
	 * Returns explicit UTC ISO 8601 start instant.
	 *
	 * @return string
	 */
	public function starts_at_utc(): string {
		return $this->starts_at_utc;
	}

	/**
	 * Returns explicit UTC ISO 8601 end instant.
	 *
	 * @return string
	 */
	public function ends_at_utc(): string {
		return $this->ends_at_utc;
	}

	/**
	 * Returns effective admin display state.
	 *
	 * @return string
	 */
	public function effective_state(): string {
		return $this->effective_state;
	}

	/**
	 * Returns persisted DB state (or 'unconfigured').
	 *
	 * @return string
	 */
	public function persisted_state(): string {
		return $this->persisted_state;
	}

	/**
	 * Returns whether slot is configured as enabled.
	 *
	 * @return bool
	 */
	public function enabled(): bool {
		return $this->enabled;
	}

	/**
	 * Returns whether an active unexpired hold exists (no owner/token exposed).
	 *
	 * @return bool
	 */
	public function is_held(): bool {
		return $this->is_held;
	}

	/**
	 * Returns whether row is booked, needs_review_locked, or booking_in_progress.
	 *
	 * @return bool
	 */
	public function is_terminal_or_locked(): bool {
		return $this->is_terminal_or_locked;
	}

	/**
	 * Serializes cell safely without hold owner or draft details.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return [
			'slot_id'               => $this->slot_id,
			'local_date'            => $this->local_date,
			'local_time'            => $this->local_time_hm,
			'starts_at_utc'         => $this->starts_at_utc,
			'ends_at_utc'           => $this->ends_at_utc,
			'effective_state'       => $this->effective_state,
			'persisted_state'       => $this->persisted_state,
			'enabled'               => $this->enabled,
			'is_held'               => $this->is_held,
			'is_terminal_or_locked' => $this->is_terminal_or_locked,
		];
	}
}
