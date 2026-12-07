<?php
/**
 * WordPress non-autoloaded option store for mc_scheduling_maintenance_mode (TZ §4 / IMP-018).
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

use MahanClinic\Booking\Support\NonSecretConfig;

/**
 * Reads and persists scheduling maintenance mode (autoload=false) with unit-testable callbacks.
 */
final class SchedulingMaintenanceStore {

	/**
	 * Optional option reader callable: (string $name, mixed $default): mixed.
	 *
	 * @var callable|null
	 */
	private $reader;

	/**
	 * Optional option writer callable: (string $name, bool $value, bool $autoload): bool.
	 *
	 * @var callable|null
	 */
	private $writer;

	/**
	 * Constructor.
	 *
	 * @param callable|null $reader Optional option reader override.
	 * @param callable|null $writer Optional option writer override.
	 */
	public function __construct( ?callable $reader = null, ?callable $writer = null ) {
		$this->reader = $reader;
		$this->writer = $writer;
	}

	/**
	 * Returns whether scheduling maintenance mode is currently enabled.
	 *
	 * @return bool
	 */
	public function is_maintenance_mode(): bool {
		if ( null !== $this->reader ) {
			return (bool) ( $this->reader )( NonSecretConfig::OPTION_MAINTENANCE_MODE, false );
		}

		if ( function_exists( 'get_option' ) ) {
			return (bool) get_option( NonSecretConfig::OPTION_MAINTENANCE_MODE, false );
		}

		return false;
	}

	/**
	 * Sets scheduling maintenance mode with autoload explicitly disabled.
	 *
	 * @param bool $enabled Whether maintenance mode is active.
	 * @return void
	 * @throws TimezoneMigrationException When option persistence fails or is unavailable.
	 */
	public function set_maintenance_mode( bool $enabled ): void {
		if ( null !== $this->writer ) {
			$ok = (bool) ( $this->writer )( NonSecretConfig::OPTION_MAINTENANCE_MODE, $enabled, false );
			if ( ! $ok ) {
				throw TimezoneMigrationException::migration_failed( 'Failed to persist scheduling maintenance mode option.' );
			}

			return;
		}

		if ( function_exists( 'update_option' ) ) {
			if ( $this->is_maintenance_mode() === $enabled ) {
				return;
			}

			$ok = update_option( NonSecretConfig::OPTION_MAINTENANCE_MODE, $enabled, false );
			if ( ! $ok && $this->is_maintenance_mode() !== $enabled ) {
				throw TimezoneMigrationException::migration_failed( 'Failed to persist scheduling maintenance mode option.' );
			}

			return;
		}

		throw TimezoneMigrationException::migration_failed( 'WordPress option storage is unavailable for scheduling maintenance mode.' );
	}
}
