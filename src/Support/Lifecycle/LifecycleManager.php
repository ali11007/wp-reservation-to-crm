<?php
/**
 * Activation and deactivation lifecycle coordinator.
 *
 * @package MahanClinic\Booking\Support\Lifecycle
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Lifecycle;

use MahanClinic\Booking\Support\HookRegistry;
use MahanClinic\Booking\Support\Maintenance\MaintenanceJobRegistry;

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
	 * Optional recovery/expiry handler executed on activation/reactivation before availability publication.
	 *
	 * @var callable|null
	 */
	private $reactivation_handler;

	/**
	 * Optional maintenance registry for post-activation cron scheduling and deactivation cleanup.
	 *
	 * @var MaintenanceJobRegistry|null
	 */
	private ?MaintenanceJobRegistry $maintenance_registry;

	/**
	 * Whether plugin routes and runtime hooks are currently active.
	 *
	 * @var bool
	 */
	private bool $active = true;

	/**
	 * Constructor.
	 *
	 * @param InstallCheckInterface       $install_checker      Versioned install check runner.
	 * @param HookRegistry                $hooks                Plugin hook registry.
	 * @param callable|null               $reactivation_handler Optional recovery callback executed before publishing availability.
	 * @param MaintenanceJobRegistry|null $maintenance_registry Optional maintenance job registry for cron lifecycle.
	 */
	public function __construct(
		InstallCheckInterface $install_checker,
		HookRegistry $hooks,
		?callable $reactivation_handler = null,
		?MaintenanceJobRegistry $maintenance_registry = null
	) {
		$this->install_checker      = $install_checker;
		$this->hooks                = $hooks;
		$this->reactivation_handler = $reactivation_handler;
		$this->maintenance_registry = $maintenance_registry;
	}

	/**
	 * Executes plugin activation by running install checks and reactivation recovery strictly before publishing availability.
	 *
	 * @return void
	 * @throws InstallationException When versioned install checks or reactivation recovery fail.
	 */
	public function activate(): void {
		$this->active = false;
		$this->install_checker->check();

		if ( null !== $this->reactivation_handler ) {
			( $this->reactivation_handler )();
		}

		$this->active = true;
		$this->hooks->register();

		if ( null !== $this->maintenance_registry ) {
			$this->maintenance_registry->ensure_scheduled();
		}
	}

	/**
	 * Deactivates plugin runtime hooks and routes while preserving all scheduling data.
	 *
	 * @return void
	 */
	public function deactivate(): void {
		$this->active = false;
		$this->hooks->unregister();

		if ( null !== $this->maintenance_registry ) {
			$this->maintenance_registry->clear_scheduled();
		}

		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( MaintenanceJobRegistry::HOOK_CLEANUP );
			wp_clear_scheduled_hook( MaintenanceJobRegistry::HOOK_RECOVERY );
			wp_clear_scheduled_hook( MaintenanceJobRegistry::HOOK_INCIDENT_PURGE );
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
