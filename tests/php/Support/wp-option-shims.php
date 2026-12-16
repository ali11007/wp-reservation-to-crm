<?php
/**
 * Global WordPress option function shims for process-isolated unit tests only.
 *
 * @package MahanClinic\Booking\Tests\Support
 */

declare( strict_types=1 );

use MahanClinic\Booking\Tests\Support\WpOptionShimStore;

if ( ! function_exists( 'get_option' ) ) {
	/**
	 * Reads a simulated WordPress option from WpOptionShimStore.
	 *
	 * @param string $option        Option name.
	 * @param mixed  $default_value Default value if absent.
	 * @return mixed
	 */
	function get_option( string $option, $default_value = false ) {
		return array_key_exists( $option, WpOptionShimStore::$values )
			? WpOptionShimStore::$values[ $option ]
			: $default_value;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	/**
	 * Updates a simulated WordPress option in WpOptionShimStore.
	 *
	 * @param string    $option   Option name.
	 * @param mixed     $value    Option value.
	 * @param bool|null $autoload Optional autoload flag.
	 * @return bool
	 */
	function update_option( string $option, $value, ?bool $autoload = null ): bool {
		WpOptionShimStore::$values[ $option ] = $value;
		if ( null !== $autoload ) {
			WpOptionShimStore::$autoload[ $option ] = $autoload;
		}

		return true;
	}
}
