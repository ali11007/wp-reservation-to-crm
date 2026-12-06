<?php
/**
 * WordPress integration test suite bootstrap.
 *
 * @package MahanClinic\Booking\Tests
 */

declare( strict_types=1 );

$root_dir = dirname( __DIR__, 2 );

require_once $root_dir . '/vendor/autoload.php';

if ( ! defined( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' ) ) {
	define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $root_dir . '/vendor/yoast/phpunit-polyfills' );
}

$wp_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( false === $wp_tests_dir || '' === $wp_tests_dir ) {
	$wp_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}

if ( ! file_exists( $wp_tests_dir . '/includes/functions.php' ) ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	fwrite(
		STDERR,
		sprintf(
			"Could not find WordPress test suite at %s/includes/functions.php. Run bin/install-wp-tests.sh first.\n",
			$wp_tests_dir
		)
	);
	exit( 1 );
}

require_once $wp_tests_dir . '/includes/functions.php';
require_once $wp_tests_dir . '/includes/bootstrap.php';
