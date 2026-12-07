<?php
/**
 * Presentation-only Jalali (Persian) <-> Gregorian calendar converter powered by ICU IntlCalendar in UTC (TZ §6).
 *
 * @package MahanClinic\Booking\Support\Time
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Time;

use IntlCalendar;
use RuntimeException;

/**
 * Converts validated Jalali and Gregorian calendar dates without combining numeral shaping or timezone arithmetic.
 */
final class JalaliCalendar {

	/**
	 * Parses and validates a Jalali date string (YYYY/MM/DD or YYYY-MM-DD), normalizing digits first.
	 *
	 * Rejects invalid months/days and non-leap-year Esfand 30.
	 *
	 * @param string $jalali_input Input Jalali date string (may use Persian, Arabic-Indic, or ASCII digits).
	 * @return array{year:int,month:int,day:int,formatted_ascii:string}
	 * @throws TimeException When input format or Jalali calendar date is invalid.
	 */
	public static function parse_jalali_date( string $jalali_input ): array {
		$normalized = NumeralShaper::normalize_digits_to_ascii( trim( $jalali_input ) );

		if ( 1 !== preg_match( '/^(\d{4})[\/-](\d{1,2})[\/-](\d{1,2})$/', $normalized, $matches ) ) {
			throw new TimeException( 'Jalali date must use YYYY/MM/DD or YYYY-MM-DD format.' );
		}

		$year  = (int) $matches[1];
		$month = (int) $matches[2];
		$day   = (int) $matches[3];

		self::assert_valid_jalali_components( $year, $month, $day );

		return [
			'year'            => $year,
			'month'           => $month,
			'day'             => $day,
			'formatted_ascii' => sprintf( '%04d/%02d/%02d', $year, $month, $day ),
		];
	}

	/**
	 * Converts validated Jalali (year, month, day) to Gregorian YYYY-MM-DD.
	 *
	 * @param int $year  Jalali year (e.g. 1403).
	 * @param int $month Jalali month (1..12).
	 * @param int $day   Jalali day (1..31).
	 * @return string Gregorian YYYY-MM-DD date string.
	 * @throws TimeException When Jalali calendar date is invalid (e.g. non-leap Esfand 30).
	 */
	public static function jalali_to_gregorian( int $year, int $month, int $day ): string {
		$timestamp_ms = self::assert_valid_jalali_components( $year, $month, $day );
		$gregorian    = self::create_utc_calendar( 'gregorian' );
		$gregorian->setTime( $timestamp_ms );

		$g_year  = $gregorian->get( IntlCalendar::FIELD_YEAR );
		$g_month = $gregorian->get( IntlCalendar::FIELD_MONTH ) + 1;
		$g_day   = $gregorian->get( IntlCalendar::FIELD_DAY_OF_MONTH );

		$formatted = sprintf( '%04d-%02d-%02d', $g_year, $g_month, $g_day );
		LocalDateTimeProjector::parse_local_date( $formatted );

		return $formatted;
	}

	/**
	 * Parses a Jalali input string and converts it to a Gregorian site-local YYYY-MM-DD date.
	 *
	 * @param string $jalali_input Jalali input string.
	 * @return string Gregorian YYYY-MM-DD date string.
	 * @throws TimeException When Jalali input is invalid.
	 */
	public static function jalali_input_to_gregorian( string $jalali_input ): string {
		$parsed = self::parse_jalali_date( $jalali_input );

		return self::jalali_to_gregorian( $parsed['year'], $parsed['month'], $parsed['day'] );
	}

	/**
	 * Converts a validated Gregorian YYYY-MM-DD date to Jalali components and ASCII YYYY/MM/DD.
	 *
	 * @param string $gregorian_date Strict Gregorian YYYY-MM-DD date.
	 * @return array{year:int,month:int,day:int,formatted_ascii:string}
	 * @throws TimeException When Gregorian date is invalid (e.g. non-leap Feb 29).
	 */
	public static function gregorian_to_jalali( string $gregorian_date ): array {
		$parts = LocalDateTimeProjector::parse_local_date( $gregorian_date );

		$gregorian = self::create_utc_calendar( 'gregorian' );
		$gregorian->clear();
		$gregorian->set( IntlCalendar::FIELD_YEAR, $parts['year'] );
		$gregorian->set( IntlCalendar::FIELD_MONTH, $parts['month'] - 1 );
		$gregorian->set( IntlCalendar::FIELD_DAY_OF_MONTH, $parts['day'] );
		$gregorian->set( IntlCalendar::FIELD_HOUR_OF_DAY, 12 );
		$gregorian->set( IntlCalendar::FIELD_MINUTE, 0 );
		$gregorian->set( IntlCalendar::FIELD_SECOND, 0 );
		$timestamp_ms = $gregorian->getTime();

		if ( false === $timestamp_ms ) {
			throw new TimeException( 'Failed to convert Gregorian calendar date.' );
		}

		$persian = self::create_utc_calendar( 'persian' );
		$persian->setTime( $timestamp_ms );

		$j_year  = $persian->get( IntlCalendar::FIELD_YEAR );
		$j_month = $persian->get( IntlCalendar::FIELD_MONTH ) + 1;
		$j_day   = $persian->get( IntlCalendar::FIELD_DAY_OF_MONTH );

		return [
			'year'            => $j_year,
			'month'           => $j_month,
			'day'             => $j_day,
			'formatted_ascii' => sprintf( '%04d/%02d/%02d', $j_year, $j_month, $j_day ),
		];
	}

	/**
	 * Formats an already site-local Gregorian projection into presentation-only Jalali strings with Persian numerals applied last.
	 *
	 * @param LocalProjection $projection Already-projected local date/time in validated WordPress site timezone.
	 * @return array{jalali_date_ascii:string,jalali_date_persian:string,time_ascii:string,time_persian:string}
	 */
	public static function format_persian_presentation( LocalProjection $projection ): array {
		$jalali            = self::gregorian_to_jalali( $projection->local_date() );
		$jalali_date_ascii = $jalali['formatted_ascii'];
		$time_ascii        = $projection->local_time_hm();

		return [
			'jalali_date_ascii'   => $jalali_date_ascii,
			'jalali_date_persian' => NumeralShaper::to_persian_digits( $jalali_date_ascii ),
			'time_ascii'          => $time_ascii,
			'time_persian'        => NumeralShaper::to_persian_digits( $time_ascii ),
		];
	}

	/**
	 * Validates Jalali components using non-lenient ICU Persian calendar and returns UTC noon epoch milliseconds.
	 *
	 * @param int $year  Jalali year.
	 * @param int $month Jalali month (1..12).
	 * @param int $day   Jalali day (1..31).
	 * @return float UTC epoch milliseconds.
	 * @throws TimeException When Jalali date does not exist (including non-leap Esfand 30).
	 */
	private static function assert_valid_jalali_components( int $year, int $month, int $day ): float {
		if ( $year < 1 || $year > 3000 || $month < 1 || $month > 12 || $day < 1 || $day > 31 ) {
			throw new TimeException( 'Jalali calendar date is out of valid range.' );
		}

		$persian = self::create_utc_calendar( 'persian' );
		$persian->clear();
		$persian->set( IntlCalendar::FIELD_YEAR, $year );
		$persian->set( IntlCalendar::FIELD_MONTH, $month - 1 );
		$persian->set( IntlCalendar::FIELD_DAY_OF_MONTH, $day );
		$persian->set( IntlCalendar::FIELD_HOUR_OF_DAY, 12 );
		$persian->set( IntlCalendar::FIELD_MINUTE, 0 );
		$persian->set( IntlCalendar::FIELD_SECOND, 0 );

		$timestamp_ms = $persian->getTime();
		if ( false === $timestamp_ms ) {
			throw new TimeException( 'Invalid Jalali calendar date.' );
		}

		// Verify exact round-trip fields without leniency.
		$check = self::create_utc_calendar( 'persian' );
		$check->setTime( $timestamp_ms );

		if (
			$check->get( IntlCalendar::FIELD_YEAR ) !== $year
			|| ( $check->get( IntlCalendar::FIELD_MONTH ) + 1 ) !== $month
			|| $check->get( IntlCalendar::FIELD_DAY_OF_MONTH ) !== $day
		) {
			throw new TimeException( 'Invalid Jalali calendar date.' );
		}

		return (float) $timestamp_ms;
	}

	/**
	 * Creates a non-lenient UTC IntlCalendar for the requested calendar type ('persian' or 'gregorian').
	 *
	 * @param string $calendar Calendar identifier ('persian' or 'gregorian').
	 * @return IntlCalendar
	 * @throws RuntimeException When PHP intl extension or calendar instance is unavailable.
	 */
	private static function create_utc_calendar( string $calendar ): IntlCalendar {
		if ( ! class_exists( IntlCalendar::class ) ) {
			throw new RuntimeException( 'PHP intl extension is required for Jalali calendar conversions.' );
		}

		$instance = IntlCalendar::createInstance( 'UTC', 'en_US@calendar=' . $calendar );
		if ( ! $instance instanceof IntlCalendar ) {
			throw new RuntimeException( 'Unable to initialize ICU calendar instance.' );
		}

		$instance->setLenient( false );

		return $instance;
	}
}
