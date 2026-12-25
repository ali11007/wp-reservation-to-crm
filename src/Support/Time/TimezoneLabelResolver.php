<?php
/**
 * Dynamic localized timezone city-label resolver using WordPress's continents-cities catalog.
 *
 * @package MahanClinic\Booking\Support\Time
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Time;

/**
 * Resolves an IANA timezone identifier to its localized display label dynamically, matching WordPress General Settings.
 */
final class TimezoneLabelResolver {

	/**
	 * Resolves an IANA timezone identifier (e.g. "Asia/Tehran") to its localized city label.
	 *
	 * Uses WordPress's built-in "continents-cities" translation catalog (the same source used by
	 * wp_timezone_choice() in General Settings) without hardcoding any timezone names.
	 *
	 * @param string $timezone IANA timezone identifier.
	 * @param string $locale   Target display locale ("fa", "ar", or "en").
	 * @return string Localized city label, or empty string when $timezone is empty.
	 */
	public static function resolve( string $timezone, string $locale ): string {
		$normalized = trim( $timezone );
		if ( '' === $normalized ) {
			return '';
		}

		$city = self::extract_city_label( $normalized );
		if ( '' === $city || 'en' === $locale || ! function_exists( 'translate' ) ) {
			return $city;
		}

		$target_wp_locale = self::find_installed_wp_locale( $locale );
		$current_locale   = function_exists( 'get_locale' ) ? (string) get_locale() : '';
		$switched         = false;

		if (
			null !== $target_wp_locale &&
			$current_locale !== $target_wp_locale &&
			function_exists( 'switch_to_locale' )
		) {
			$switched = (bool) switch_to_locale( $target_wp_locale );
		}

		try {
			$active_locale = $target_wp_locale ?? $current_locale;
			self::ensure_continents_cities_loaded( $active_locale );

			// phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText,WordPress.WP.I18n.TextDomainMismatch,WordPress.WP.I18n.LowLevelTranslationFunction -- Reuses WordPress core's continents-cities timezone catalog dynamically.
			$translated = (string) translate( $city, 'continents-cities' );

			return '' !== trim( $translated ) ? $translated : $city;
		} finally {
			if ( $switched && function_exists( 'restore_previous_locale' ) ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * Extracts the readable city segment from an IANA timezone string (e.g. "America/New_York" => "New York").
	 *
	 * @param string $timezone Trimmed timezone identifier.
	 * @return string
	 */
	private static function extract_city_label( string $timezone ): string {
		$parts = explode( '/', $timezone );
		$last  = end( $parts );

		return is_string( $last ) ? str_replace( '_', ' ', trim( $last ) ) : '';
	}

	/**
	 * Finds the installed WordPress locale matching a short language prefix (e.g. "fa" => "fa_IR").
	 *
	 * @param string $locale Short locale code ("fa" or "ar").
	 * @return string|null Installed WordPress locale tag, or null when unavailable.
	 */
	private static function find_installed_wp_locale( string $locale ): ?string {
		$prefix = strtolower( trim( $locale ) );

		if ( function_exists( 'get_locale' ) ) {
			$active = (string) get_locale();
			if ( self::locale_matches_prefix( $active, $prefix ) ) {
				return $active;
			}
		}

		if ( function_exists( 'get_available_languages' ) ) {
			$available = get_available_languages();
			if ( is_array( $available ) ) {
				foreach ( $available as $candidate ) {
					if ( is_string( $candidate ) && self::locale_matches_prefix( $candidate, $prefix ) ) {
						return $candidate;
					}
				}
			}
		}

		return null;
	}

	/**
	 * Checks whether a WordPress locale tag matches a two-letter language prefix.
	 *
	 * @param string $wp_locale WordPress locale tag.
	 * @param string $prefix    Two-letter lowercase prefix.
	 * @return bool
	 */
	private static function locale_matches_prefix( string $wp_locale, string $prefix ): bool {
		$lower = strtolower( trim( $wp_locale ) );

		return $lower === $prefix || 0 === strpos( $lower, $prefix . '_' );
	}

	/**
	 * Loads WordPress's continents-cities translation file for the active locale when readable.
	 *
	 * @param string $wp_locale WordPress locale tag.
	 * @return void
	 */
	private static function ensure_continents_cities_loaded( string $wp_locale ): void {
		if (
			'' === $wp_locale ||
			! defined( 'WP_LANG_DIR' ) ||
			! function_exists( 'load_textdomain' )
		) {
			return;
		}

		$mofile = WP_LANG_DIR . '/continents-cities-' . $wp_locale . '.mo';
		if ( is_readable( $mofile ) ) {
			load_textdomain( 'continents-cities', $mofile, $wp_locale );
		}
	}
}
