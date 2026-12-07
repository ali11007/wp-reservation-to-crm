<?php
/**
 * Database compatibility probe contract for activation preflight checks.
 *
 * @package MahanClinic\Booking\Support\Lifecycle
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Lifecycle;

/**
 * Abstracts database server version and storage engine inspection.
 */
interface DatabaseCompatibilityProbeInterface {

	/**
	 * Returns the database server version string (e.g. from SELECT VERSION()).
	 *
	 * @return string
	 */
	public function server_version(): string;

	/**
	 * Returns true if the InnoDB storage engine is supported (YES or DEFAULT).
	 *
	 * @return bool
	 */
	public function is_innodb_supported(): bool;
}
