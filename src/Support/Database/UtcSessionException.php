<?php
/**
 * Exception thrown when the database session timezone cannot be set or verified as +00:00.
 *
 * @package MahanClinic\Booking\Support\Database
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Database;

use RuntimeException;

/**
 * Prevents scheduling reads/writes when @@session.time_zone is not verified to be '+00:00'.
 */
final class UtcSessionException extends RuntimeException {
}
