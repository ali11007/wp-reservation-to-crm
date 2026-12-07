<?php
/**
 * Activation and deactivation lifecycle coordinator.
 *
 * @package MahanClinic\Booking\Support\Lifecycle
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Lifecycle;

use MahanClinic\Booking\Support\HookRegistry;

/**
 * Manages plugin activation (versioned install checks only) and deactivation (stops routes without deleting data).
 */
final class LifecycleManager {

	/**
	 * Versioned install checker invoked on activation.
	 *
	 * @var InstallCheckInterface
	 */
	private InstallCheckInterface $install_checker;

	/**
	 * Hook registry detached on deactivation.
	 *
	 * @var HookRegistry
	 */
	private HookRegistry $hooks;

	/**
	 * Whether plugin routes and runtime hooks are currently active.
	 *
	 * @var bool
	 */
	private bool $active = true;

	/**
	 * Constructor.
	 *
	 * @param InstallCheckInterface $install_checker Versioned install check runner.
	 * @param HookRegistry          $hooks           Plugin hook registry.
	 */
	public function __construct( InstallCheckInterface $install_checker, HookRegistry $hooks ) {
		$this->install_checker = $install_checker;
		$this->hooks           = $hooks;
	}

	/**
	 * Executes plugin activation by delegating strictly to versioned install checks.
	 *
	 * @return void
	 * @throws InstallationException When versioned install checks fail.
	 */
	public function activate(): void {
		$this->install_checker->check();

		$this->active = true;
		$this->hooks->register();
	}

	/**
	 * Deactivates plugin runtime hooks and routes while preserving all scheduling data.
	 *
	 * @return void
	 */
	public function deactivate(): void {
		$this->active = false;
		$this->hooks->unregister();

		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( 'mahan_clinic_booking_cleanup' );
			wp_clear_scheduled_hook( 'mahan_clinic_booking_recovery' );
		}
	}

	/**
	 * Returns whether the plugin lifecycle is active and permitted to serve hooks/routes.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return $this->active;
	}
}
