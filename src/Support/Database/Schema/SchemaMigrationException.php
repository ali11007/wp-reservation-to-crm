<?php
/**
 * Exception thrown when schema preflight, migration execution, or version validation fails.
 *
 * @package MahanClinic\Booking\Support\Database\Schema
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Database\Schema;

use RuntimeException;

/**
 * Safe exception signaling a schema installation or upgrade failure.
 */
class SchemaMigrationException extends RuntimeException {
}
