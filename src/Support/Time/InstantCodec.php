<?php
/**
 * Strict UTC DATETIME(6) and RFC 3339 / ISO 8601 instant codec (TZ §2).
 *
 * @package MahanClinic\Booking\Support\Time
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Time;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Parses and formats explicit UTC instants at exact microsecond precision without timezone-free API ambiguity.
 */
final class InstantCodec {

	/**
	 * SQL DATETIME(6) format string.
	 *
	 * @var string
	 */
	public const DB_DATETIME6_FORMAT = 'Y-m-d H:i:s.u';

	/**
	 * Machine API RFC 3339 UTC format with explicit 'Z' and six fractional digits.
	 *
	 * @var string
	 */
	public const API_RFC3339_UTC_FORMAT = 'Y-m-d\TH:i:s.u\Z';

	/**
	 * Parses a database DATETIME(0..6) string explicitly as UTC, rejecting malformed dates/times or >6 fractional digits.
	 *
	 * @param string $db_datetime Database UTC DATETIME(6) string (e.g. '2030-01-15 14:00:00.123456').
	 * @return DateTimeImmutable UTC DateTimeImmutable preserving exact microseconds.
	 * @throws TimeException When format, calendar date, time, or precision is invalid.
	 */
	public static function parse_db_utc( string $db_datetime ): DateTimeImmutable {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,6}))?$/', $db_datetime, $matches ) ) {
			throw new TimeException( 'Invalid UTC DATETIME(6) format.' );
		}

		$year   = (int) $matches[1];
		$month  = (int) $matches[2];
		$day    = (int) $matches[3];
		$hour   = (int) $matches[4];
		$minute = (int) $matches[5];
		$second = (int) $matches[6];
		$micro  = isset( $matches[7] ) ? str_pad( $matches[7], 6, '0', STR_PAD_RIGHT ) : '000000';

		self::assert_valid_calendar_and_clock( $year, $month, $day, $hour, $minute, $second );

		$normalized = sprintf(
			'%04d-%02d-%02d %02d:%02d:%02d.%s',
			$year,
			$month,
			$day,
			$hour,
			$minute,
			$second,
			$micro
		);

		$utc    = new DateTimeZone( 'UTC' );
		$parsed = DateTimeImmutable::createFromFormat( self::DB_DATETIME6_FORMAT, $normalized, $utc );

		if ( ! $parsed instanceof DateTimeImmutable || $parsed->format( self::DB_DATETIME6_FORMAT ) !== $normalized ) {
			throw new TimeException( 'Failed to parse UTC DATETIME(6) instant cleanly.' );
		}

		return $parsed;
	}

	/**
	 * Formats any instant as UTC DATETIME(6) SQL string (Y-m-d H:i:s.u).
	 *
	 * @param DateTimeImmutable $instant Instant to format.
	 * @return string
	 */
	public static function format_db_utc( DateTimeImmutable $instant ): string {
		return $instant->setTimezone( new DateTimeZone( 'UTC' ) )->format( self::DB_DATETIME6_FORMAT );
	}

	/**
	 * Parses an explicit RFC 3339 / ISO 8601 instant with 'Z' or explicit ±HH:MM offset and <=6 fractional digits.
	 *
	 * Rejects timezone-free date-times and >6 fractional second digits (never rounds).
	 *
	 * @param string $iso_instant RFC 3339 instant string.
	 * @return DateTimeImmutable Normalized UTC DateTimeImmutable.
	 * @throws TimeException When timezone offset is missing, precision exceeds 6 digits, or date/time is invalid.
	 */
	public static function parse_api_rfc3339( string $iso_instant ): DateTimeImmutable {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})[Tt](\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,6}))?([Zz]|([+-])(\d{2}):(\d{2}))$/', $iso_instant, $matches ) ) {
			throw new TimeException( 'Invalid RFC 3339 UTC instant: explicit Z/offset and at most 6 fractional digits are required.' );
		}

		$year   = (int) $matches[1];
		$month  = (int) $matches[2];
		$day    = (int) $matches[3];
		$hour   = (int) $matches[4];
		$minute = (int) $matches[5];
		$second = (int) $matches[6];
		$micro  = ( isset( $matches[7] ) && '' !== $matches[7] )
			? str_pad( $matches[7], 6, '0', STR_PAD_RIGHT )
			: '000000';

		self::assert_valid_calendar_and_clock( $year, $month, $day, $hour, $minute, $second );

		$offset_token = $matches[8];
		if ( 'Z' === $offset_token || 'z' === $offset_token ) {
			$tz = new DateTimeZone( 'UTC' );
		} else {
			$off_sign = $matches[9];
			$off_hour = (int) $matches[10];
			$off_min  = (int) $matches[11];

			if ( $off_hour > 23 || $off_min > 59 ) {
				throw new TimeException( 'Invalid timezone offset in RFC 3339 instant.' );
			}

			$tz = new DateTimeZone( sprintf( '%s%02d:%02d', $off_sign, $off_hour, $off_min ) );
		}

		$normalized_local = sprintf(
			'%04d-%02d-%02d %02d:%02d:%02d.%s',
			$year,
			$month,
			$day,
			$hour,
			$minute,
			$second,
			$micro
		);

		$parsed = DateTimeImmutable::createFromFormat( self::DB_DATETIME6_FORMAT, $normalized_local, $tz );
		if ( ! $parsed instanceof DateTimeImmutable || $parsed->format( self::DB_DATETIME6_FORMAT ) !== $normalized_local ) {
			throw new TimeException( 'Failed to parse RFC 3339 instant cleanly.' );
		}

		return $parsed->setTimezone( new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Formats any instant as explicit UTC RFC 3339 string with 'Z' and six microsecond digits.
	 *
	 * @param DateTimeImmutable $instant Instant to format.
	 * @return string
	 */
	public static function format_api_utc( DateTimeImmutable $instant ): string {
		return $instant->setTimezone( new DateTimeZone( 'UTC' ) )->format( self::API_RFC3339_UTC_FORMAT );
	}

	/**
	 * Validates strict Gregorian calendar date and 24-hour clock component bounds.
	 *
	 * @param int $year   4-digit year.
	 * @param int $month  Month 1-12.
	 * @param int $day    Day 1-31.
	 * @param int $hour   Hour 0-23.
	 * @param int $minute Minute 0-59.
	 * @param int $second Second 0-59.
	 * @return void
	 * @throws TimeException When any component is out of valid range.
	 */
	private static function assert_valid_calendar_and_clock(
		int $year,
		int $month,
		int $day,
		int $hour,
		int $minute,
		int $second
	): void {
		if ( $year < 1 || ! checkdate( $month, $day, $year ) ) {
			throw new TimeException( 'Invalid Gregorian calendar date.' );
		}

		if ( $hour < 0 || $hour > 23 || $minute < 0 || $minute > 59 || $second < 0 || $second > 59 ) {
			throw new TimeException( 'Invalid 24-hour clock time.' );
		}
	}
}
