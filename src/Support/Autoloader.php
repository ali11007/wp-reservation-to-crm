<?php
/**
 * PSR-4 autoloader for the Mahan Clinic Booking plugin.
 *
 * @package MahanClinic\Booking\Support
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support;

/**
 * Resolves and loads classes under the MahanClinic\Booking\ PSR-4 namespace.
 */
final class Autoloader {

	/**
	 * Root PSR-4 namespace prefix.
	 *
	 * @var string
	 */
	public const NAMESPACE_PREFIX = 'MahanClinic\\Booking\\';

	/**
	 * Registered autoloader callbacks keyed by normalized base directory.
	 *
	 * @var array<string, callable>
	 */
	private static array $registered = [];

	/**
	 * Registers the PSR-4 autoloader for the given source directory.
	 *
	 * @param string $base_dir Absolute path to the `src` directory.
	 * @return callable Registered autoloader callback.
	 */
	public static function register( string $base_dir ): callable {
		$normalized_dir = rtrim( str_replace( '\\', '/', $base_dir ), '/' );

		if ( isset( self::$registered[ $normalized_dir ] ) ) {
			return self::$registered[ $normalized_dir ];
		}

		$loader = static function ( string $class_name ) use ( $normalized_dir ): void {
			self::load_class( $class_name, $normalized_dir );
		};

		spl_autoload_register( $loader );
		self::$registered[ $normalized_dir ] = $loader;

		return $loader;
	}

	/**
	 * Loads a class file matching the plugin PSR-4 namespace if it exists.
	 *
	 * @param string $class_name Fully-qualified class name.
	 * @param string $base_dir   Base source directory.
	 * @return bool True if the file existed and was required; false otherwise.
	 */
	public static function load_class( string $class_name, string $base_dir ): bool {
		$prefix_length = strlen( self::NAMESPACE_PREFIX );

		if ( 0 !== strncmp( $class_name, self::NAMESPACE_PREFIX, $prefix_length ) ) {
			return false;
		}

		$relative_class = substr( $class_name, $prefix_length );
		if ( '' === $relative_class || false !== strpos( $relative_class, '..' ) ) {
			return false;
		}

		$normalized_dir = rtrim( str_replace( '\\', '/', $base_dir ), '/' );
		$file           = $normalized_dir . '/' . str_replace( '\\', '/', $relative_class ) . '.php';

		if ( ! is_file( $file ) ) {
			return false;
		}

		require_once $file;

		return true;
	}
}
