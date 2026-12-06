<?php
/**
 * WordPress test fixture smoke test.
 *
 * @package MahanClinic\Booking\Tests\WordPress
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\WordPress;

use WP_UnitTestCase;

/**
 * Verifies WordPress PHPUnit fixtures boot and use InnoDB storage with UTC DB session support.
 */
final class WordPressFixtureSmokeTest extends WP_UnitTestCase {

	/**
	 * Verifies WordPress test suite core globals and helper functions are loaded.
	 */
	public function test_wordpress_test_suite_is_loaded(): void {
		global $wpdb;

		$this->assertTrue( function_exists( 'add_action' ) );
		$this->assertTrue( function_exists( 'wp_timezone_string' ) );
		$this->assertInstanceOf( \wpdb::class, $wpdb );
	}

	/**
	 * Verifies WordPress database tables use InnoDB and the connection accepts UTC session time_zone.
	 */
	public function test_wordpress_tables_are_innodb_and_utc_session_works(): void {
		global $wpdb;

		$engine = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
				$wpdb->options
			)
		);

		$this->assertSame( 'InnoDB', $engine );

		$wpdb->query( "SET time_zone = '+00:00'" );
		$session_tz = $wpdb->get_var( 'SELECT @@session.time_zone' );

		$this->assertSame( '+00:00', $session_tz );
	}
}
