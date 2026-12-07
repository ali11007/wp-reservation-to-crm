<?php
/**
 * Exception thrown when an applied migration's stored checksum disagrees with the registered migration definition.
 *
 * @package MahanClinic\Booking\Support\Database\Schema
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Database\Schema;

/**
 * Indicates migration ledger tampering or modified historical migration definitions.
 */
final class ChecksumMismatchException extends SchemaMigrationException {
}
