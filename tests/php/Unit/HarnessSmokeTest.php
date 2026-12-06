<?php
/**
 * Unit test harness smoke checks.
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use MahanClinic\Booking\Tests\Support\DatabaseTestConnectionFactory;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies the PHP unit test harness, required extensions, and PSR-4 test autoloading.
 */
final class HarnessSmokeTest extends TestCase {

	/**
	 * Verifies PSR-4 autoloading and documented source directory layout exist.
	 */
	public function test_autoloading_and_directory_structure_exist(): void {
		$root = dirname( __DIR__, 3 );

		$this->assertTrue( class_exists( DatabaseTestConnectionFactory::class ) );

		$expected_dirs = [
			'src/Admin',
			'src/Booking',
			'src/Captcha',
			'src/Didar',
			'src/Http',
			'src/Logging',
			'src/Support',
			'assets/src',
		];

		foreach ( $expected_dirs as $relative_dir ) {
			$this->assertDirectoryExists( $root . '/' . $relative_dir );
		}
	}

	/**
	 * Verifies required PHP extensions for the baseline test and plugin runtime are loaded.
	 */
	public function test_required_php_extensions_are_loaded(): void {
		$required = [ 'mysqli', 'pdo_mysql', 'json', 'mbstring', 'openssl', 'intl' ];

		foreach ( $required as $extension ) {
			$this->assertTrue(
				extension_loaded( $extension ),
				sprintf( 'Expected PHP extension "%s" to be loaded.', $extension )
			);
		}
	}

	/**
	 * Verifies the MySQL 5.7+ / MariaDB 10.3+ server version parser.
	 */
	public function test_server_version_baseline_evaluator(): void {
		$this->assertTrue( DatabaseTestConnectionFactory::is_supported_server_version( '5.7.44-log' ) );
		$this->assertTrue( DatabaseTestConnectionFactory::is_supported_server_version( '8.0.36' ) );
		$this->assertTrue( DatabaseTestConnectionFactory::is_supported_server_version( '10.3.39-MariaDB' ) );
		$this->assertTrue( DatabaseTestConnectionFactory::is_supported_server_version( '10.6.18-MariaDB-1:10.6.18+maria~ubu2204' ) );

		$this->assertFalse( DatabaseTestConnectionFactory::is_supported_server_version( '5.6.51' ) );
		$this->assertFalse( DatabaseTestConnectionFactory::is_supported_server_version( '10.2.44-MariaDB' ) );
		$this->assertFalse( DatabaseTestConnectionFactory::is_supported_server_version( 'invalid-version' ) );
	}
}
