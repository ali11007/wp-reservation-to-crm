<?php
/**
 * Exception raised on invalid slot states, forbidden state transitions, terminal reopening, or customer-data persistence violations.
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

use RuntimeException;

/**
 * Signals slot state-machine or capacity-row persistence invariant violations.
 */
final class SlotStateException extends RuntimeException {
}
