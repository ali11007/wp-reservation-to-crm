<?php
/**
 * Base exception for timezone, instant codec, local projection, and Jalali calendar errors.
 *
 * @package MahanClinic\Booking\Support\Time
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Time;

use RuntimeException;

/**
 * Marks domain-level time parsing, projection, or timezone configuration failures.
 */
class TimeException extends RuntimeException {
}
