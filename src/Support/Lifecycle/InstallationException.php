<?php
/**
 * Exception thrown when plugin installation or lifecycle boundary checks fail.
 *
 * @package MahanClinic\Booking\Support\Lifecycle
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Lifecycle;

use RuntimeException;

/**
 * Indicates an installation, compatibility, or lifecycle refusal.
 */
final class InstallationException extends RuntimeException {
}
