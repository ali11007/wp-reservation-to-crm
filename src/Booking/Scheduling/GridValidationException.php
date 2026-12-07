<?php
/**
 * Exception raised when global scheduling grid, horizon, or slot-position validation fails.
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

use MahanClinic\Booking\Support\Time\TimeException;

/**
 * Signals invalid duration, start/end span, out-of-horizon date, or off-grid slot position.
 */
final class GridValidationException extends TimeException {
}
