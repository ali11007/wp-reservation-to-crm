<?php
/**
 * Non-sensitive scheduling gate status combining timezone mirror validation and maintenance mode (TZ §§1, 4 / IMP-018).
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

use MahanClinic\Booking\Support\Time\TimezoneGateState;

/**
 * Evaluates whether scheduling reads/writes are open, gated by timezone configuration/mismatch, uninitialized, or in maintenance mode.
 */
final class SchedulingGateStatus {

	/**
	 * Gate is healthy and open for scheduling operations.
	 *
	 * @var string
	 */
	public const CODE_OK = 'ok';

	/**
	 * Global scheduling settings have not been initialized yet.
	 *
	 * @var string
	 */
	public const CODE_UNINITIALIZED = 'scheduling_uninitialized';

	/**
	 * Controlled timezone migration maintenance mode is active.
	 *
	 * @var string
	 */
	public const CODE_MAINTENANCE = 'scheduling_maintenance_mode';

	/**
	 * Whether scheduling operations may proceed normally.
	 *
	 * @var bool
	 */
	private bool $open;

	/**
	 * Machine gate code ('ok', 'timezone_configuration_required', 'scheduling_uninitialized', or 'scheduling_maintenance_mode').
	 *
	 * @var string
	 */
	private string $status_code;

	/**
	 * Whether maintenance mode option is enabled.
	 *
	 * @var bool
	 */
	private bool $maintenance_mode;

	/**
	 * Underlying timezone gate state.
	 *
	 * @var TimezoneGateState
	 */
	private TimezoneGateState $timezone_gate;

	/**
	 * Constructor.
	 *
	 * @param bool              $open             Whether scheduling is open.
	 * @param string            $status_code      Machine gate code.
	 * @param bool              $maintenance_mode Whether maintenance mode is active.
	 * @param TimezoneGateState $timezone_gate    Evaluated timezone gate state.
	 */
	public function __construct(
		bool $open,
		string $status_code,
		bool $maintenance_mode,
		TimezoneGateState $timezone_gate
	) {
		$this->open             = $open;
		$this->status_code      = $status_code;
		$this->maintenance_mode = $maintenance_mode;
		$this->timezone_gate    = $timezone_gate;
	}

	/**
	 * Returns whether scheduling operations may proceed.
	 *
	 * @return bool
	 */
	public function is_open(): bool {
		return $this->open;
	}

	/**
	 * Returns machine gate status code.
	 *
	 * @return string
	 */
	public function status_code(): string {
		return $this->status_code;
	}

	/**
	 * Returns whether maintenance mode is active.
	 *
	 * @return bool
	 */
	public function is_maintenance_mode(): bool {
		return $this->maintenance_mode;
	}

	/**
	 * Returns whether WordPress timezone differs from the stored mirror.
	 *
	 * @return bool
	 */
	public function is_mirror_mismatch(): bool {
		return TimezoneGateState::REASON_MIRROR_MISMATCH === $this->timezone_gate->reason();
	}

	/**
	 * Returns underlying timezone gate evaluation.
	 *
	 * @return TimezoneGateState
	 */
	public function timezone_gate(): TimezoneGateState {
		return $this->timezone_gate;
	}

	/**
	 * Serializes non-sensitive gate metadata.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return [
			'open'             => $this->open,
			'status_code'      => $this->status_code,
			'maintenance_mode' => $this->maintenance_mode,
			'timezone_gate'    => $this->timezone_gate->to_diagnostic_array(),
		];
	}
}
