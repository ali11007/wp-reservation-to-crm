<?php
/**
 * Global WordPress runtime function shims for process-isolated Plugin integration unit tests.
 *
 * @package MahanClinic\Booking\Tests\Support
 */

declare( strict_types=1 );

use MahanClinic\Booking\Tests\Support\WpRuntimeShimStore;

require_once __DIR__ . '/wp-option-shims.php';

if ( ! function_exists( 'is_user_logged_in' ) ) {
	/**
	 * Returns simulated WordPress login status.
	 *
	 * @return bool
	 */
	function is_user_logged_in(): bool {
		return WpRuntimeShimStore::$logged_in;
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	/**
	 * Returns simulated current WordPress user ID.
	 *
	 * @return int
	 */
	function get_current_user_id(): int {
		return WpRuntimeShimStore::$current_user_id;
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	/**
	 * Evaluates simulated capability check.
	 *
	 * @param string $capability Capability slug.
	 * @return bool
	 */
	function current_user_can( string $capability ): bool {
		return 'manage_options' === $capability && WpRuntimeShimStore::$can_manage_options;
	}
}

if ( ! function_exists( 'home_url' ) ) {
	/**
	 * Returns simulated WordPress home_url().
	 *
	 * @param string $path Optional appended path.
	 * @return string
	 */
	function home_url( string $path = '' ): string {
		return rtrim( WpRuntimeShimStore::$home_url, '/' ) . ( '' !== $path ? '/' . ltrim( $path, '/' ) : '' );
	}
}

if ( ! function_exists( 'site_url' ) ) {
	/**
	 * Returns simulated WordPress site_url().
	 *
	 * @param string $path Optional appended path.
	 * @return string
	 */
	function site_url( string $path = '' ): string {
		return rtrim( WpRuntimeShimStore::$site_url, '/' ) . ( '' !== $path ? '/' . ltrim( $path, '/' ) : '' );
	}
}

if ( ! function_exists( 'wp_timezone_string' ) ) {
	/**
	 * Returns simulated WordPress wp_timezone_string().
	 *
	 * @return string
	 */
	function wp_timezone_string(): string {
		return WpRuntimeShimStore::$timezone_string;
	}
}

if ( ! function_exists( 'wp_salt' ) ) {
	/**
	 * Returns deterministic site HMAC salt for isolated unit tests.
	 *
	 * @param string $scheme Salt scheme.
	 * @return string
	 */
	function wp_salt( string $scheme = 'auth' ): string {
		return 'isolated-unit-test-wp-salt-' . $scheme . '-key';
	}
}

if ( ! function_exists( 'get_transient' ) ) {
	/**
	 * Reads an in-memory WordPress transient.
	 *
	 * @param string $transient Transient key.
	 * @return mixed
	 */
	function get_transient( string $transient ) {
		return array_key_exists( $transient, WpRuntimeShimStore::$transients )
			? WpRuntimeShimStore::$transients[ $transient ]
			: false;
	}
}

if ( ! function_exists( 'set_transient' ) ) {
	/**
	 * Stores an in-memory WordPress transient.
	 *
	 * @param string $transient  Transient key.
	 * @param mixed  $value      Transient value.
	 * @param int    $expiration Expiration seconds.
	 * @return bool
	 */
	function set_transient( string $transient, $value, int $expiration = 0 ): bool {
		unset( $expiration );
		WpRuntimeShimStore::$transients[ $transient ] = $value;

		return true;
	}
}

if ( ! function_exists( 'delete_transient' ) ) {
	/**
	 * Deletes an in-memory WordPress transient.
	 *
	 * @param string $transient Transient key.
	 * @return bool
	 */
	function delete_transient( string $transient ): bool {
		unset( WpRuntimeShimStore::$transients[ $transient ] );

		return true;
	}
}
