<?php
/**
 * Strict local Gregorian date/time parser, DST gap/fold rejector, and UTC/local projector (TZ §§2-3).
 *
 * @package MahanClinic\Booking\Support\Time
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Time;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Resolves unambiguous local wall-clock inputs to UTC instants and derives local Gregorian projections from UTC.
 */
final class LocalDateTimeProjector {

	/**
	 * Transition search window half-width in seconds (24 hours) around wall-clock candidate.
	 *
	 * @var int
	 */
	private const TRANSITION_WINDOW_SECONDS = 86400;

	/**
	 * Parses a strict Gregorian YYYY-MM-DD date, rejecting invalid month/day or non-leap Feb 29.
	 *
	 * @param string $local_date Gregorian YYYY-MM-DD date string.
	 * @return array{year:int,month:int,day:int,formatted:string}
	 * @throws TimeException When date syntax or Gregorian calendar validity fails.
	 */
	public static function parse_local_date( string $local_date ): array {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $local_date, $matches ) ) {
			throw new TimeException( 'Local date must use strict YYYY-MM-DD format.' );
		}

		$year  = (int) $matches[1];
		$month = (int) $matches[2];
		$day   = (int) $matches[3];

		if ( $year < 1 || ! checkdate( $month, $day, $year ) ) {
			throw new TimeException( 'Invalid Gregorian calendar date.' );
		}

		return [
			'year'      => $year,
			'month'     => $month,
			'day'       => $day,
			'formatted' => sprintf( '%04d-%02d-%02d', $year, $month, $day ),
		];
	}

	/**
	 * Parses a strict 24-hour local time (HH:mm or HH:mm:ss[.uuuuuu]), enforcing optional minute precision.
	 *
	 * @param string $local_time               Local time string.
	 * @param bool   $require_minute_precision Whether seconds and microseconds must be zero (true for grid values).
	 * @return array{hour:int,minute:int,second:int,microsecond:string,formatted_hms:string,formatted_hm:string}
	 * @throws TimeException When syntax, clock bounds, or precision requirements fail.
	 */
	public static function parse_local_time( string $local_time, bool $require_minute_precision = true ): array {
		if ( 1 !== preg_match( '/^(\d{2}):(\d{2})(?::(\d{2})(?:\.(\d{1,6}))?)?$/', $local_time, $matches ) ) {
			throw new TimeException( 'Local time must use strict 24-hour HH:mm[:ss[.uuuuuu]] format.' );
		}

		$hour   = (int) $matches[1];
		$minute = (int) $matches[2];
		$second = isset( $matches[3] ) && '' !== $matches[3] ? (int) $matches[3] : 0;
		$micro  = isset( $matches[4] ) && '' !== $matches[4]
			? str_pad( $matches[4], 6, '0', STR_PAD_RIGHT )
			: '000000';

		if ( $hour > 23 || $minute > 59 || $second > 59 ) {
			throw new TimeException( 'Invalid 24-hour local time value.' );
		}

		if ( $require_minute_precision && ( 0 !== $second || '000000' !== $micro ) ) {
			throw new TimeException( 'Grid local time must have zero seconds and microseconds.' );
		}

		return [
			'hour'          => $hour,
			'minute'        => $minute,
			'second'        => $second,
			'microsecond'   => $micro,
			'formatted_hms' => sprintf( '%02d:%02d:%02d', $hour, $minute, $second ),
			'formatted_hm'  => sprintf( '%02d:%02d', $hour, $minute ),
		];
	}

	/**
	 * Resolves a Gregorian local date + time in a validated IANA zone to one unique UTC instant, rejecting DST gaps and folds.
	 *
	 * @param string       $local_date               Gregorian YYYY-MM-DD local date.
	 * @param string       $local_time               24-hour local time string.
	 * @param DateTimeZone $site_timezone            Validated IANA site timezone.
	 * @param bool         $require_minute_precision Require zero seconds/microseconds (true for grid positions).
	 * @return LocalProjection
	 * @throws TimeException          When date/time input is invalid.
	 * @throws DstTransitionException When local wall-clock time falls in a DST gap or ambiguous fold.
	 */
	public static function resolve_local_to_utc(
		string $local_date,
		string $local_time,
		DateTimeZone $site_timezone,
		bool $require_minute_precision = true
	): LocalProjection {
		$validated_tz = TimezoneAuthority::validate_iana_identifier( $site_timezone->getName() );
		$date_parts   = self::parse_local_date( $local_date );
		$time_parts   = self::parse_local_time( $local_time, $require_minute_precision );

		$wall_hmsu = sprintf(
			'%s %s.%s',
			$date_parts['formatted'],
			$time_parts['formatted_hms'],
			$time_parts['microsecond']
		);

		$utc         = new DateTimeZone( 'UTC' );
		$wall_as_utc = DateTimeImmutable::createFromFormat( InstantCodec::DB_DATETIME6_FORMAT, $wall_hmsu, $utc );
		if ( ! $wall_as_utc instanceof DateTimeImmutable ) {
			throw new TimeException( 'Failed to construct wall-clock reference value.' );
		}

		$wall_ts     = (int) $wall_as_utc->format( 'U' );
		$transitions = $validated_tz->getTransitions(
			$wall_ts - self::TRANSITION_WINDOW_SECONDS,
			$wall_ts + self::TRANSITION_WINDOW_SECONDS
		);

		$candidate_offsets = [];
		if ( is_array( $transitions ) ) {
			foreach ( $transitions as $transition ) {
				if ( isset( $transition['offset'] ) ) {
					$candidate_offsets[ (int) $transition['offset'] ] = true;
				}
			}
		}

		if ( [] === $candidate_offsets ) {
			$probe = DateTimeImmutable::createFromFormat( InstantCodec::DB_DATETIME6_FORMAT, $wall_hmsu, $validated_tz );
			if ( $probe instanceof DateTimeImmutable ) {
				$candidate_offsets[ $probe->getOffset() ] = true;
			}
		}

		$matching_utc_instants = [];
		foreach ( array_keys( $candidate_offsets ) as $offset_seconds ) {
			$shift_seconds = -$offset_seconds;
			$candidate_utc = $wall_as_utc->modify( sprintf( '%+d seconds', $shift_seconds ) );
			if ( ! $candidate_utc instanceof DateTimeImmutable ) {
				continue;
			}

			$round_tripped = $candidate_utc->setTimezone( $validated_tz )->format( InstantCodec::DB_DATETIME6_FORMAT );
			if ( $round_tripped === $wall_hmsu ) {
				$matching_utc_instants[ $candidate_utc->format( InstantCodec::DB_DATETIME6_FORMAT ) ] = $candidate_utc;
			}
		}

		$match_count = count( $matching_utc_instants );

		if ( 0 === $match_count ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validated date/time/timezone metadata in internal exception.
			throw new DstTransitionException(
				DstTransitionException::TYPE_GAP,
				$date_parts['formatted'],
				$time_parts['formatted_hm'],
				$validated_tz->getName(),
				sprintf(
					'Local time %s %s does not exist in timezone %s due to a daylight saving spring-forward gap.',
					$date_parts['formatted'],
					$time_parts['formatted_hm'],
					$validated_tz->getName()
				)
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		if ( $match_count > 1 ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validated date/time/timezone metadata in internal exception.
			throw new DstTransitionException(
				DstTransitionException::TYPE_FOLD,
				$date_parts['formatted'],
				$time_parts['formatted_hm'],
				$validated_tz->getName(),
				sprintf(
					'Local time %s %s occurs twice in timezone %s due to a daylight saving fall-back fold and is not permitted.',
					$date_parts['formatted'],
					$time_parts['formatted_hm'],
					$validated_tz->getName()
				)
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$utc_instant = reset( $matching_utc_instants );

		return new LocalProjection(
			$utc_instant,
			$date_parts['formatted'],
			$time_parts['formatted_hms'],
			$time_parts['formatted_hm'],
			$validated_tz->getName()
		);
	}

	/**
	 * Derives the local Gregorian projection of a UTC instant in the validated WordPress IANA timezone.
	 *
	 * @param DateTimeImmutable $utc_instant   UTC instant.
	 * @param DateTimeZone      $site_timezone Validated IANA site timezone.
	 * @return LocalProjection
	 */
	public static function project_utc_to_local(
		DateTimeImmutable $utc_instant,
		DateTimeZone $site_timezone
	): LocalProjection {
		$validated_tz = TimezoneAuthority::validate_iana_identifier( $site_timezone->getName() );
		$utc          = $utc_instant->setTimezone( new DateTimeZone( 'UTC' ) );
		$local        = $utc->setTimezone( $validated_tz );

		return new LocalProjection(
			$utc,
			$local->format( 'Y-m-d' ),
			$local->format( 'H:i:s' ),
			$local->format( 'H:i' ),
			$validated_tz->getName()
		);
	}

	/**
	 * Verifies that stored SQL local_date and local_start_time match the UTC instant's projection in site time (TZ §2).
	 *
	 * @param DateTimeImmutable $utc_instant             Persisted UTC instant.
	 * @param string            $stored_local_date       Persisted SQL DATE (YYYY-MM-DD).
	 * @param string            $stored_local_start_time Persisted SQL TIME (HH:mm:ss).
	 * @param DateTimeZone      $site_timezone           Validated IANA site timezone.
	 * @return LocalProjection
	 * @throws TimeException When stored projection disagrees with the derived site-local projection.
	 */
	public static function assert_stored_projection_matches(
		DateTimeImmutable $utc_instant,
		string $stored_local_date,
		string $stored_local_start_time,
		DateTimeZone $site_timezone
	): LocalProjection {
		$projection = self::project_utc_to_local( $utc_instant, $site_timezone );
		$norm_date  = self::parse_local_date( trim( $stored_local_date ) )['formatted'];
		$norm_time  = self::parse_local_time( trim( $stored_local_start_time ), false )['formatted_hms'];

		if ( $projection->local_date() !== $norm_date || $projection->local_start_time() !== $norm_time ) {
			throw new TimeException( 'Stored slot local projection does not match its UTC instant in the configured site timezone.' );
		}

		return $projection;
	}
}
