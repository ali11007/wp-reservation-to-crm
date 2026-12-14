<?php
/**
 * Uninstall boundary for the Mahan Clinic Booking plugin.
 *
 * @package MahanClinic\Booking\Support\Lifecycle
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Lifecycle;

/**
 * Enforces the WP_UNINSTALL_PLUGIN boundary and performs safe non-destructive uninstall cleanup.
 */
final class Uninstaller {

	/**
	 * Checks whether execution is occurring inside a legitimate WordPress uninstall context.
	 *
	 * @return bool
	 */
	public static function can_uninstall(): bool {
		return defined( 'WP_UNINSTALL_PLUGIN' ) && (bool) constant( 'WP_UNINSTALL_PLUGIN' );
	}

	/**
	 * Executes the plugin uninstall boundary.
	 *
	 * @return void
	 * @throws InstallationException When invoked outside WordPress uninstall lifecycle.
	 */
	public static function uninstall(): void {
		if ( ! self::can_uninstall() ) {
			throw new InstallationException( 'Uninstall may only execute when WP_UNINSTALL_PLUGIN is defined.' );
		}

		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( 'mahan_clinic_booking_cleanup' );
			wp_clear_scheduled_hook( 'mahan_clinic_booking_recovery' );
			wp_clear_scheduled_hook( 'mahan_clinic_booking_incident_purge' );
		}

		if ( function_exists( 'do_action' ) ) {
			do_action( 'mahan_clinic_booking_uninstall' );
		}
	}
}
