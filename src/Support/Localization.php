<?php
/**
 * Localization allowlist, direction/calendar metadata, and text-domain translation helpers.
 *
 * @package MahanClinic\Booking\Support
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support;

use InvalidArgumentException;

/**
 * Enforces supported locales (fa, ar, en), explicit multi-locale lookup without fallback, and WP translation wrappers.
 */
final class Localization {

	/**
	 * Plugin text domain matching Plugin::TEXT_DOMAIN.
	 *
	 * @var string
	 */
	public const TEXT_DOMAIN = 'mahan-clinic-booking';

	/**
	 * Supported Persian locale code.
	 *
	 * @var string
	 */
	public const LOCALE_FA = 'fa';

	/**
	 * Supported Arabic locale code.
	 *
	 * @var string
	 */
	public const LOCALE_AR = 'ar';

	/**
	 * Supported English locale code.
	 *
	 * @var string
	 */
	public const LOCALE_EN = 'en';

	/**
	 * Allowlisted Release 1 locales (FR-024).
	 *
	 * @var string[]
	 */
	public const SUPPORTED_LOCALES = [
		self::LOCALE_FA,
		self::LOCALE_AR,
		self::LOCALE_EN,
	];

	/**
	 * Checks whether a locale code is one of the exact supported Release 1 codes ('fa', 'ar', 'en').
	 *
	 * @param string $locale Candidate locale code.
	 * @return bool
	 */
	public static function is_supported_locale( string $locale ): bool {
		return in_array( $locale, self::SUPPORTED_LOCALES, true );
	}

	/**
	 * Normalizes a WordPress or BCP-47 locale tag (e.g. 'fa_IR', 'ar-SA', 'en_US') to 'fa', 'ar', or 'en'.
	 *
	 * @param string $locale Input locale or language tag.
	 * @return string|null Normalized supported locale code, or null when unsupported.
	 */
	public static function normalize_locale( string $locale ): ?string {
		$trimmed = strtolower( trim( $locale ) );
		if ( '' === $trimmed ) {
			return null;
		}

		$primary = preg_split( '/[_-]/', $trimmed, 2 );
		$code    = is_array( $primary ) && isset( $primary[0] ) ? $primary[0] : '';

		if ( self::is_supported_locale( $code ) ) {
			return $code;
		}

		return null;
	}

	/**
	 * Validates and returns a supported locale code or throws InvalidArgumentException.
	 *
	 * @param string $locale Candidate locale code.
	 * @return string Exact supported code ('fa', 'ar', or 'en').
	 * @throws InvalidArgumentException When locale is unsupported.
	 */
	public static function require_supported_locale( string $locale ): string {
		if ( ! self::is_supported_locale( $locale ) ) {
			throw new InvalidArgumentException( 'Unsupported booking locale.' );
		}

		return $locale;
	}

	/**
	 * Returns whether the given supported locale uses right-to-left text direction.
	 *
	 * @param string $locale Supported locale code ('fa', 'ar', or 'en').
	 * @return bool
	 * @throws InvalidArgumentException When locale is unsupported.
	 */
	public static function is_rtl( string $locale ): bool {
		$validated = self::require_supported_locale( $locale );

		return in_array( $validated, [ self::LOCALE_FA, self::LOCALE_AR ], true );
	}

	/**
	 * Returns text direction ('rtl' or 'ltr') for a supported locale.
	 *
	 * @param string $locale Supported locale code.
	 * @return string
	 * @throws InvalidArgumentException When locale is unsupported.
	 */
	public static function direction( string $locale ): string {
		return self::is_rtl( $locale ) ? 'rtl' : 'ltr';
	}

	/**
	 * Returns the presentation calendar system ('jalali' for Persian, 'gregorian' for Arabic/English).
	 *
	 * @param string $locale Supported locale code.
	 * @return string
	 * @throws InvalidArgumentException When locale is unsupported.
	 */
	public static function calendar_system( string $locale ): string {
		$validated = self::require_supported_locale( $locale );

		return self::LOCALE_FA === $validated ? 'jalali' : 'gregorian';
	}

	/**
	 * Returns the calendar week start day ('saturday' for Persian, 'monday' for Arabic/English).
	 *
	 * @param string $locale Supported locale code.
	 * @return string
	 * @throws InvalidArgumentException When locale is unsupported.
	 */
	public static function week_start_day( string $locale ): string {
		$validated = self::require_supported_locale( $locale );

		return self::LOCALE_FA === $validated ? 'saturday' : 'monday';
	}

	/**
	 * Translates a plugin text string via WordPress __() when available.
	 *
	 * @param string $text Source string in English.
	 * @return string Translated string.
	 */
	public static function translate( string $text ): string {
		if ( function_exists( '__' ) ) {
			// phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- Shared wrapper delegates literal message strings from callers.
			return (string) __( $text, 'mahan-clinic-booking' );
		}

		return $text;
	}

	/**
	 * Translates and HTML-escapes a plugin string.
	 *
	 * @param string $text Source string in English.
	 * @return string Escaped translated HTML text.
	 */
	public static function translate_escaped_html( string $text ): string {
		return Escaping::html( self::translate( $text ) );
	}

	/**
	 * Translates and HTML-attribute-escapes a plugin string.
	 *
	 * @param string $text Source string in English.
	 * @return string Escaped translated HTML attribute text.
	 */
	public static function translate_escaped_attr( string $text ): string {
		return Escaping::attr( self::translate( $text ) );
	}

	/**
	 * Selects an explicit localized value from a fa/ar/en map without automatic cross-locale fallback (BR-003/BR-004).
	 *
	 * @param array<string, mixed> $translations Map keyed by 'fa', 'ar', and 'en'.
	 * @param string               $locale       Supported locale code.
	 * @return string Non-empty localized string for the exact requested locale.
	 * @throws InvalidArgumentException When locale is unsupported or the explicit translation is missing/empty.
	 */
	public static function select_explicit_localized_value( array $translations, string $locale ): string {
		$validated = self::require_supported_locale( $locale );

		if ( ! isset( $translations[ $validated ] ) || ! is_string( $translations[ $validated ] ) ) {
			throw new InvalidArgumentException( 'Missing explicit localized value for requested locale.' );
		}

		$value = trim( $translations[ $validated ] );
		if ( '' === $value ) {
			throw new InvalidArgumentException( 'Localized value cannot be empty for requested locale.' );
		}

		return $value;
	}
}
