<?php
/**
 * Plugin uninstall boundary executed only by WordPress during plugin deletion.
 *
 * @package MahanClinic\Booking
 */

declare( strict_types=1 );

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$mc_booking_vendor_autoload = __DIR__ . '/vendor/autoload.php';
if ( is_file( $mc_booking_vendor_autoload ) ) {
	require_once $mc_booking_vendor_autoload;
}

if ( ! class_exists( \MahanClinic\Booking\Support\Autoloader::class ) ) {
	require_once __DIR__ . '/src/Support/Autoloader.php';
}

\MahanClinic\Booking\Support\Autoloader::register( __DIR__ . '/src' );

\MahanClinic\Booking\Support\Lifecycle\Uninstaller::uninstall();
