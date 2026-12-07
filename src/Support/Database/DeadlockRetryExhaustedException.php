<?php
/**
 * Exception thrown when a database deadlock persists after the single allowed retry.
 *
 * @package MahanClinic\Booking\Support\Database
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Database;

/**
 * Signals callers to return a safe retry response after the single deadlock retry fails.
 */
final class DeadlockRetryExhaustedException extends TransactionException {
}
