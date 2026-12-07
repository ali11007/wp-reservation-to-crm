<?php
/**
 * Inclusive 30-local-date scheduling horizon (today through today + 29 calendar days) (BR-007 / TZ §5).
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\LocalDateTimeProjector;
use MahanClinic\Booking\Support\Time\TimeException;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;

/**
 * Computes and validates the exact 30 local-date window [today, today + 29] without 720-hour approximations.
 */
final class LocalHorizon {

	/**
	 * Inclusive horizon length in site-local calendar dates (today + 29).
	 *
	 * @var int
	 */
	public const HORIZON_DAYS = NonSecretConfig::HORIZON_LOCAL_DAYS;

	/**
	 * Captured authoritative UTC instant used to derive local today.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $captured_utc_now;

	/**
	 * Validated WordPress site IANA timezone identifier.
	 *
	 * @var string
	 */
	private string $site_timezone;

	/**
	 * First local date in horizon (local today, YYYY-MM-DD).
	 *
	 * @var string
	 */
	private string $start_date;

	/**
	 * Last inclusive local date in horizon (local today + 29, YYYY-MM-DD).
	 *
	 * @var string
	 */
	private string $end_date;

	/**
	 * Ordered list of all 30 local YYYY-MM-DD dates in the horizon.
	 *
	 * @var string[]
	 */
	private array $dates;

	/**
	 * Fast lookup map of valid dates.
	 *
	 * @var array<string, bool>
	 */
	private array $date_map;

	/**
	 * Constructor.
	 *
	 * @param DateTimeImmutable $captured_utc_now Captured UTC now instant.
	 * @param string            $site_timezone    Validated IANA timezone name.
	 * @param string[]          $dates            30 ordered YYYY-MM-DD local dates.
	 */
	private function __construct(
		DateTimeImmutable $captured_utc_now,
		string $site_timezone,
		array $dates
	) {
		$this->captured_utc_now = $captured_utc_now->setTimezone( new DateTimeZone( 'UTC' ) );
		$this->site_timezone    = $site_timezone;
		$this->dates            = $dates;
		$this->start_date       = $dates[0];
		$this->end_date         = $dates[ count( $dates ) - 1 ];
		$this->date_map         = array_fill_keys( $dates, true );
	}

	/**
	 * Builds the 30-local-date horizon from one captured UTC instant in the validated WordPress IANA zone (TZ §5).
	 *
	 * @param DateTimeImmutable $captured_utc_now Captured UTC instant (e.g. database UTC_TIMESTAMP(6)).
	 * @param DateTimeZone      $site_timezone    Validated IANA site timezone.
	 * @return self
	 */
	public static function from_utc_now( DateTimeImmutable $captured_utc_now, DateTimeZone $site_timezone ): self {
		$validated_tz = TimezoneAuthority::validate_iana_identifier( $site_timezone->getName() );
		$utc          = $captured_utc_now->setTimezone( new DateTimeZone( 'UTC' ) );
		$local_today  = $utc->setTimezone( $validated_tz )->format( 'Y-m-d' );

		return self::from_local_today( $local_today, $validated_tz, $utc );
	}

	/**
	 * Builds the 30-local-date horizon starting from a validated local today YYYY-MM-DD date.
	 *
	 * @param string                 $local_today      Gregorian YYYY-MM-DD local date.
	 * @param DateTimeZone           $site_timezone    Validated IANA site timezone.
	 * @param DateTimeImmutable|null $captured_utc_now Optional captured UTC instant.
	 * @return self
	 * @throws GridValidationException When local_today is invalid.
	 */
	public static function from_local_today(
		string $local_today,
		DateTimeZone $site_timezone,
		?DateTimeImmutable $captured_utc_now = null
	): self {
		$validated_tz = TimezoneAuthority::validate_iana_identifier( $site_timezone->getName() );

		try {
			$parsed = LocalDateTimeProjector::parse_local_date( trim( $local_today ) );
		} catch ( TimeException $exception ) {
			throw new GridValidationException(
				'Invalid local today date for horizon calculation.',
				0,
				$exception // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
			);
		}

		// Step pure Gregorian calendar dates in UTC so 23-hour/25-hour DST days never alter date count.
		$utc      = new DateTimeZone( 'UTC' );
		$base_day = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $parsed['formatted'] . ' 00:00:00', $utc );
		if ( ! $base_day instanceof DateTimeImmutable ) {
			throw new GridValidationException( 'Failed to initialize horizon start calendar date.' );
		}

		$dates = [];
		for ( $offset = 0; $offset < self::HORIZON_DAYS; $offset++ ) {
			$dates[] = $base_day->modify( '+' . $offset . ' days' )->format( 'Y-m-d' );
		}

		$reference_utc = null !== $captured_utc_now
			? $captured_utc_now->setTimezone( $utc )
			: $base_day;

		return new self( $reference_utc, $validated_tz->getName(), $dates );
	}

	/**
	 * Returns the captured UTC instant.
	 *
	 * @return DateTimeImmutable
	 */
	public function captured_utc_now(): DateTimeImmutable {
		return $this->captured_utc_now;
	}

	/**
	 * Returns the validated site IANA timezone name.
	 *
	 * @return string
	 */
	public function site_timezone(): string {
		return $this->site_timezone;
	}

	/**
	 * Returns the inclusive first local date (today, YYYY-MM-DD).
	 *
	 * @return string
	 */
	public function start_date(): string {
		return $this->start_date;
	}

	/**
	 * Returns the inclusive last local date (today + 29, YYYY-MM-DD).
	 *
	 * @return string
	 */
	public function end_date(): string {
		return $this->end_date;
	}

	/**
	 * Returns all 30 ordered YYYY-MM-DD local dates in the horizon.
	 *
	 * @return string[]
	 */
	public function dates(): array {
		return $this->dates;
	}

	/**
	 * Checks whether a Gregorian YYYY-MM-DD local date falls inside [today, today + 29].
	 *
	 * @param string $local_date Candidate Gregorian YYYY-MM-DD local date.
	 * @return bool
	 */
	public function contains_date( string $local_date ): bool {
		try {
			$parsed = LocalDateTimeProjector::parse_local_date( trim( $local_date ) );
		} catch ( TimeException $exception ) {
			unset( $exception );

			return false;
		}

		return isset( $this->date_map[ $parsed['formatted'] ] );
	}

	/**
	 * Requires that a local date falls inside the 30-date horizon [today, today + 29].
	 *
	 * @param string $local_date Candidate Gregorian YYYY-MM-DD local date.
	 * @return string Validated YYYY-MM-DD local date.
	 * @throws GridValidationException When date is malformed or outside [today, today + 29].
	 */
	public function assert_in_horizon( string $local_date ): string {
		try {
			$parsed = LocalDateTimeProjector::parse_local_date( trim( $local_date ) );
		} catch ( TimeException $exception ) {
			throw new GridValidationException(
				'Slot local date is invalid.',
				0,
				$exception // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
			);
		}

		if ( ! isset( $this->date_map[ $parsed['formatted'] ] ) ) {
			throw new GridValidationException( 'Requested local date is outside the 30-day scheduling horizon.' );
		}

		return $parsed['formatted'];
	}
}
