<?php
/**
 * Context-aware output escaping helpers with WordPress parity and unit-test fallbacks.
 *
 * @package MahanClinic\Booking\Support
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support;

/**
 * Escapes untrusted strings for HTML, HTML attributes, URLs, JS strings, and textareas.
 */
final class Escaping {

	/**
	 * Escapes plain text for safe HTML body output.
	 *
	 * @param string $text Raw text.
	 * @return string Escaped HTML text.
	 */
	public static function html( string $text ): string {
		if ( function_exists( 'esc_html' ) ) {
			return (string) esc_html( $text );
		}

		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/**
	 * Escapes plain text for safe HTML attribute output.
	 *
	 * @param string $text Raw attribute text.
	 * @return string Escaped HTML attribute text.
	 */
	public static function attr( string $text ): string {
		if ( function_exists( 'esc_attr' ) ) {
			return (string) esc_attr( $text );
		}

		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/**
	 * Sanitizes and escapes a URL for safe attribute output, permitting only http(s) or relative paths.
	 *
	 * @param string $url Raw URL.
	 * @return string Safe escaped URL or empty string when scheme is unsafe.
	 */
	public static function url( string $url ): string {
		if ( function_exists( 'esc_url' ) ) {
			return (string) esc_url( $url );
		}

		$trimmed = trim( $url );
		if ( '' === $trimmed ) {
			return '';
		}

		// Strip ASCII control characters before scheme inspection.
		$cleaned = preg_replace( '/[\x00-\x20\x7f]/', '', $trimmed );
		if ( ! is_string( $cleaned ) || '' === $cleaned ) {
			return '';
		}

		if ( 0 === strpos( $cleaned, '/' ) && 0 !== strpos( $cleaned, '//' ) ) {
			return htmlspecialchars( $cleaned, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
		}

		$scheme = parse_url( $cleaned, PHP_URL_SCHEME ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Fallback when WordPress esc_url() is unavailable.
		if ( ! is_string( $scheme ) || ! in_array( strtolower( $scheme ), [ 'http', 'https' ], true ) ) {
			return '';
		}

		return htmlspecialchars( $cleaned, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/**
	 * Escapes a string for inline single-quoted JavaScript contexts.
	 *
	 * @param string $text Raw text.
	 * @return string Escaped JS string.
	 */
	public static function js( string $text ): string {
		if ( function_exists( 'esc_js' ) ) {
			return (string) esc_js( $text );
		}

		$escaped = htmlspecialchars( $text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' );
		$escaped = str_replace(
			[ '\\', "'", '"', "\r", "\n", '</' ],
			[ '\\\\', "\\'", '\\"', '\\r', '\\n', '<\/' ],
			$escaped
		);

		return $escaped;
	}

	/**
	 * Escapes text for textarea element content.
	 *
	 * @param string $text Raw text.
	 * @return string Escaped textarea text.
	 */
	public static function textarea( string $text ): string {
		if ( function_exists( 'esc_textarea' ) ) {
			return (string) esc_textarea( $text );
		}

		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}
