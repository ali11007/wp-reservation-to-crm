<?php
/**
 * Exception raised when WordPress timezone configuration is missing, fixed-offset, invalid, or mismatched with mirror.
 *
 * @package MahanClinic\Booking\Support\Time
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Time;

/**
 * Triggers timezone_configuration_required gating without altering stored UTC instants (TZ §1).
 */
final class TimezoneConfigurationException extends TimeException {

	/**
	 * Canonical safe machine error code documented in TZ §1.
	 *
	 * @var string
	 */
	public const ERROR_CODE = 'timezone_configuration_required';

	/**
	 * Non-sensitive diagnostic gate state.
	 *
	 * @var TimezoneGateState
	 */
	private TimezoneGateState $gate_state;

	/**
	 * Constructor.
	 *
	 * @param TimezoneGateState $gate_state Non-sensitive gate evaluation state.
	 * @param string            $message    Safe diagnostic/admin message.
	 */
	public function __construct( TimezoneGateState $gate_state, string $message ) {
		parent::__construct( $message );
		$this->gate_state = $gate_state;
	}

	/**
	 * Returns the safe machine error code.
	 *
	 * @return string
	 */
	public function error_code(): string {
		return self::ERROR_CODE;
	}

	/**
	 * Returns the non-sensitive timezone gate state (never contains customer data).
	 *
	 * @return TimezoneGateState
	 */
	public function gate_state(): TimezoneGateState {
		return $this->gate_state;
	}
}
