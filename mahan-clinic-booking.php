<?php
/**
 * Plugin Name:       Mahan Clinic Booking
 * Plugin URI:        https://mahanclinic.example/
 * Description:       WordPress reservation-to-Didar-CRM booking plugin for Mahan Clinic.
 * Version:           0.1.0
 * Requires PHP:      7.4
 * Text Domain:       mahan-clinic-booking
 * Domain Path:       /languages
 *
 * @package MahanClinic\Booking
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'MC_BOOKING_VERSION' ) ) {
	define( 'MC_BOOKING_VERSION', '0.1.0' );
}

if ( ! defined( 'MC_BOOKING_PLUGIN_FILE' ) ) {
	define( 'MC_BOOKING_PLUGIN_FILE', __FILE__ );
}

if ( ! defined( 'MC_BOOKING_PLUGIN_DIR' ) ) {
	define( 'MC_BOOKING_PLUGIN_DIR', __DIR__ );
}

if ( ! defined( 'MC_BOOKING_PLUGIN_URL' ) ) {
	define( 'MC_BOOKING_PLUGIN_URL', function_exists( 'plugin_dir_url' ) ? plugin_dir_url( __FILE__ ) : '' );
}

if ( ! defined( 'MC_BOOKING_TEXT_DOMAIN' ) ) {
	define( 'MC_BOOKING_TEXT_DOMAIN', 'mahan-clinic-booking' );
}

$mc_booking_vendor_autoload = __DIR__ . '/vendor/autoload.php';
if ( is_file( $mc_booking_vendor_autoload ) ) {
	require_once $mc_booking_vendor_autoload;
}

if ( ! class_exists( \MahanClinic\Booking\Support\Autoloader::class ) ) {
	require_once __DIR__ . '/src/Support/Autoloader.php';
}

\MahanClinic\Booking\Support\Autoloader::register( __DIR__ . '/src' );

if ( ! function_exists( 'mahan_clinic_booking_plugin' ) ) {
	/**
	 * Returns the singleton plugin kernel instance.
	 *
	 * @return \MahanClinic\Booking\Plugin
	 */
	function mahan_clinic_booking_plugin(): \MahanClinic\Booking\Plugin {
		static $plugin = null;

		if ( null === $plugin ) {
			$plugin = new \MahanClinic\Booking\Plugin(
				MC_BOOKING_PLUGIN_FILE,
				MC_BOOKING_PLUGIN_URL
			);
		}

		return $plugin;
	}
}

mahan_clinic_booking_plugin()->register();
