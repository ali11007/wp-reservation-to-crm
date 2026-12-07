<?php
/**
 * Unit tests for the PSR-4 Autoloader.
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use MahanClinic\Booking\Support\Autoloader;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies PSR-4 class resolution, idempotent registration, and safety boundaries.
 */
final class AutoloaderTest extends TestCase {

	/**
	 * Verifies registering the same source directory twice returns the same loader callback.
	 */
	public function test_register_is_idempotent_for_same_directory(): void {
		$src_dir = dirname( __DIR__, 3 ) . '/src';

		$first  = Autoloader::register( $src_dir );
		$second = Autoloader::register( rtrim( $src_dir, '/' ) . '/' );

		$this->assertSame( $first, $second );
	}

	/**
	 * Verifies load_class resolves and loads a PSR-4 class matching MahanClinic\Booking\.
	 */
	public function test_load_class_resolves_psr4_file(): void {
		$temp_dir = sys_get_temp_dir() . '/mc-autoload-test-' . uniqid( '', true );
		$sub_dir  = $temp_dir . '/Support/Fixture';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
		mkdir( $sub_dir, 0777, true );

		$suffix     = bin2hex( random_bytes( 4 ) );
		$class_base = 'LoadedFixture_' . $suffix;
		$fqcn       = 'MahanClinic\\Booking\\Support\\Fixture\\' . $class_base;
		$file_path  = $sub_dir . '/' . $class_base . '.php';

		$php = sprintf(
			"<?php\nnamespace MahanClinic\\Booking\\Support\\Fixture;\nfinal class %s {}\n",
			$class_base
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $file_path, $php );

		try {
			$this->assertFalse( class_exists( $fqcn, false ) );
			$loaded = Autoloader::load_class( $fqcn, $temp_dir );
			$this->assertTrue( $loaded );
			$this->assertTrue( class_exists( $fqcn, false ) );
		} finally {
			if ( file_exists( $file_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				unlink( $file_path );
			}
			if ( is_dir( $sub_dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				rmdir( $sub_dir );
			}
			if ( is_dir( $temp_dir . '/Support' ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				rmdir( $temp_dir . '/Support' );
			}
			if ( is_dir( $temp_dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				rmdir( $temp_dir );
			}
		}
	}

	/**
	 * Verifies load_class ignores foreign namespaces, traversal sequences, and nonexistent files.
	 */
	public function test_load_class_ignores_foreign_and_missing_classes(): void {
		$src_dir = dirname( __DIR__, 3 ) . '/src';

		$this->assertFalse( Autoloader::load_class( 'OtherVendor\\Package\\ClassName', $src_dir ) );
		$this->assertFalse( Autoloader::load_class( 'MahanClinic\\Booking\\..\\Secret', $src_dir ) );
		$this->assertFalse( Autoloader::load_class( 'MahanClinic\\Booking\\NonExistent\\MissingClass', $src_dir ) );
	}
}
