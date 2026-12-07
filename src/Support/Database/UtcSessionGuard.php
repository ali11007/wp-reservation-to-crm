<?php
/**
 * UTC database session timezone guard (TZ §1 / TZ-03).
 *
 * @package MahanClinic\Booking\Support\Database
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Database;

use Throwable;

/**
 * Sets and verifies @@session.time_zone = '+00:00' before any scheduling query or transaction runs.
 */
final class UtcSessionGuard {

	/**
	 * Required database session time_zone string.
	 *
	 * @var string
	 */
	public const EXPECTED_TIME_ZONE = '+00:00';

	/**
	 * Explicitly sets the connection session time_zone to '+00:00' and verifies @@session.time_zone.
	 *
	 * @param DatabaseConnectionInterface $connection Active database connection.
	 * @return void
	 * @throws UtcSessionException When setting or verifying '+00:00' fails.
	 */
	public function ensure_utc_session( DatabaseConnectionInterface $connection ): void {
		try {
			$connection->query( "SET time_zone = '+00:00'" );
		} catch ( Throwable $exception ) {
			throw new UtcSessionException(
				'Failed to set database session time_zone to +00:00.',
				0,
				$exception // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous exception chaining for internal handling.
			);
		}

		$this->verify_utc_session( $connection );
	}

	/**
	 * Verifies that @@session.time_zone is strictly '+00:00'.
	 *
	 * @param DatabaseConnectionInterface $connection Active database connection.
	 * @return void
	 * @throws UtcSessionException When @@session.time_zone cannot be read or is not '+00:00'.
	 */
	public function verify_utc_session( DatabaseConnectionInterface $connection ): void {
		try {
			$actual = $connection->get_var( 'SELECT @@session.time_zone' );
		} catch ( Throwable $exception ) {
			throw new UtcSessionException(
				'Failed to verify database session time_zone.',
				0,
				$exception // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous exception chaining for internal handling.
			);
		}

		if ( null === $actual || self::EXPECTED_TIME_ZONE !== trim( $actual ) ) {
			throw new UtcSessionException( 'Database session time_zone must equal +00:00.' );
		}
	}
}
