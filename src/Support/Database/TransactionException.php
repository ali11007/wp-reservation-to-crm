<?php
/**
 * Base exception for transaction lifecycle failures.
 *
 * @package MahanClinic\Booking\Support\Database
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Database;

use RuntimeException;

/**
 * Thrown when starting, nesting, or committing an explicit database transaction fails.
 */
class TransactionException extends RuntimeException {
}
