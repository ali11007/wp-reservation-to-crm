<?php
/**
 * Contract for versioned installation and compatibility checks.
 *
 * @package MahanClinic\Booking\Support\Lifecycle
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Lifecycle;

/**
 * Represents an individual versioned install or preflight check executed on activation.
 */
interface InstallCheckInterface {

	/**
	 * Returns a stable identifier for diagnostics and testing.
	 *
	 * @return string
	 */
	public function name(): string;

	/**
	 * Executes the check and throws if installation prerequisites are not satisfied.
	 *
	 * @return void
	 * @throws InstallationException When the check fails.
	 */
	public function check(): void;
}
