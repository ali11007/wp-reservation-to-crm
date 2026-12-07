<?php
/**
 * 30-local-date slot grid generator and slot-projection validator (BR-006/007 / TZ §§2-5).
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Support\Time\DstTransitionException;
use MahanClinic\Booking\Support\Time\LocalDateTimeProjector;
use MahanClinic\Booking\Support\Time\LocalProjection;
use MahanClinic\Booking\Support\Time\TimeException;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;

/**
 * Generates candidate slots across today+29 local dates, omits invalid DST positions, and validates persisted projections.
 */
final class SlotGridGenerator {

	/**
	 * Generates the full 30-local-date candidate grid for a captured UTC instant and validated IANA site timezone.
	 *
	 * Each candidate is evaluated independently against DST transitions; gaps and folds are omitted (TZ §3).
	 *
	 * @param GridConfiguration $config           Validated global grid configuration.
	 * @param DateTimeImmutable $captured_utc_now Captured UTC now instant.
	 * @param DateTimeZone      $site_timezone    Validated WordPress IANA timezone.
	 * @return GeneratedGrid
	 */
	public static function generate_horizon_grid(
		GridConfiguration $config,
		DateTimeImmutable $captured_utc_now,
		DateTimeZone $site_timezone
	): GeneratedGrid {
		$validated_tz = TimezoneAuthority::validate_iana_identifier( $site_timezone->getName() );
		$horizon      = LocalHorizon::from_utc_now( $captured_utc_now, $validated_tz );
		$candidates   = [];
		$omitted_dst  = [];

		foreach ( $horizon->dates() as $local_date ) {
			$day_result = self::build_date_candidates( $config, $local_date, $validated_tz );
			foreach ( $day_result['candidates'] as $candidate ) {
				$candidates[] = $candidate;
			}
			foreach ( $day_result['omitted'] as $omitted ) {
				$omitted_dst[] = $omitted;
			}
		}

		return new GeneratedGrid( $horizon, $config, $candidates, $omitted_dst );
	}

	/**
	 * Generates valid candidate slots for one Gregorian site-local date, omitting DST gaps and folds.
	 *
	 * @param GridConfiguration $config        Validated global grid configuration.
	 * @param string            $local_date    Gregorian YYYY-MM-DD local date.
	 * @param DateTimeZone      $site_timezone Validated WordPress IANA timezone.
	 * @return GridSlotCandidate[]
	 */
	public static function generate_date_candidates(
		GridConfiguration $config,
		string $local_date,
		DateTimeZone $site_timezone
	): array {
		$validated_tz = TimezoneAuthority::validate_iana_identifier( $site_timezone->getName() );
		$result       = self::build_date_candidates( $config, $local_date, $validated_tz );

		return $result['candidates'];
	}

	/**
	 * Validates one requested (local_date, local_time) position against horizon, grid, and DST rules.
	 *
	 * @param GridConfiguration $config        Validated global grid configuration.
	 * @param LocalHorizon      $horizon       30-local-date scheduling horizon.
	 * @param string            $local_date    Requested Gregorian YYYY-MM-DD local date.
	 * @param string            $local_time    Requested 24-hour local time (HH:mm or HH:mm:00).
	 * @param DateTimeZone      $site_timezone Validated WordPress IANA timezone.
	 * @return GridSlotCandidate
	 * @throws GridValidationException When date is outside horizon or time is off-grid.
	 * @throws DstTransitionException  When requested local time falls in a DST gap or ambiguous fold.
	 */
	public static function validate_slot_position(
		GridConfiguration $config,
		LocalHorizon $horizon,
		string $local_date,
		string $local_time,
		DateTimeZone $site_timezone
	): GridSlotCandidate {
		$validated_tz    = TimezoneAuthority::validate_iana_identifier( $site_timezone->getName() );
		$normalized_date = $horizon->assert_in_horizon( $local_date );
		$normalized_hm   = $config->assert_contains_start_time( $local_time );

		$projection = LocalDateTimeProjector::resolve_local_to_utc(
			$normalized_date,
			$normalized_hm,
			$validated_tz,
			true
		);

		$ends_at_utc = $projection->utc_instant()->modify( '+' . $config->duration_minutes() . ' minutes' );

		return new GridSlotCandidate(
			$projection->local_date(),
			$projection->local_start_time(),
			$projection->local_time_hm(),
			$projection->utc_instant(),
			$ends_at_utc,
			$projection->site_timezone()
		);
	}

	/**
	 * Validates a persisted slot's UTC bounds and stored local projection against grid and DST rules (TZ §2).
	 *
	 * @param DateTimeImmutable $starts_at_utc           Persisted UTC start instant.
	 * @param DateTimeImmutable $ends_at_utc             Persisted UTC end instant.
	 * @param string            $stored_local_date       Persisted SQL local_date (YYYY-MM-DD).
	 * @param string            $stored_local_start_time Persisted SQL local_start_time (HH:mm:ss).
	 * @param GridConfiguration $config                  Global grid configuration.
	 * @param DateTimeZone      $site_timezone           Validated WordPress IANA timezone.
	 * @return LocalProjection
	 * @throws GridValidationException When projection, duration span, or grid membership is invalid.
	 */
	public static function validate_persisted_slot_projection(
		DateTimeImmutable $starts_at_utc,
		DateTimeImmutable $ends_at_utc,
		string $stored_local_date,
		string $stored_local_start_time,
		GridConfiguration $config,
		DateTimeZone $site_timezone
	): LocalProjection {
		$validated_tz = TimezoneAuthority::validate_iana_identifier( $site_timezone->getName() );

		try {
			$projection = LocalDateTimeProjector::assert_stored_projection_matches(
				$starts_at_utc,
				$stored_local_date,
				$stored_local_start_time,
				$validated_tz
			);
		} catch ( TimeException $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
			throw new GridValidationException(
				$exception->getMessage(),
				0,
				$exception
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$expected_end = $projection->utc_instant()->modify( '+' . $config->duration_minutes() . ' minutes' );
		if ( $ends_at_utc->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s.u' ) !== $expected_end->format( 'Y-m-d H:i:s.u' ) ) {
			throw new GridValidationException( 'Slot ends_at_utc does not match starts_at_utc plus configured duration.' );
		}

		$config->assert_contains_start_time( $projection->local_time_hm() );

		// Re-resolve local position to ensure it is unambiguous (not a DST fold).
		LocalDateTimeProjector::resolve_local_to_utc(
			$projection->local_date(),
			$projection->local_time_hm(),
			$validated_tz,
			true
		);

		return $projection;
	}

	/**
	 * Builds valid candidates and collects omitted DST transitions for a single local date.
	 *
	 * @param GridConfiguration $config        Global grid configuration.
	 * @param string            $local_date    Gregorian YYYY-MM-DD local date.
	 * @param DateTimeZone      $site_timezone Validated WordPress IANA timezone.
	 * @return array{
	 *     candidates:GridSlotCandidate[],
	 *     omitted:array<int, array{local_date:string,local_time:string,reason:string}>
	 * }
	 * @throws GridValidationException When local_date is invalid.
	 */
	private static function build_date_candidates(
		GridConfiguration $config,
		string $local_date,
		DateTimeZone $site_timezone
	): array {
		try {
			$normalized_date = LocalDateTimeProjector::parse_local_date( trim( $local_date ) )['formatted'];
		} catch ( TimeException $exception ) {
			throw new GridValidationException(
				'Invalid local date for grid generation.',
				0,
				$exception // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
			);
		}

		$candidates = [];
		$omitted    = [];
		$duration   = $config->duration_minutes();

		foreach ( $config->slot_start_times_hm() as $time_hm ) {
			try {
				$projection   = LocalDateTimeProjector::resolve_local_to_utc( $normalized_date, $time_hm, $site_timezone, true );
				$ends_at_utc  = $projection->utc_instant()->modify( '+' . $duration . ' minutes' );
				$candidates[] = new GridSlotCandidate(
					$projection->local_date(),
					$projection->local_start_time(),
					$projection->local_time_hm(),
					$projection->utc_instant(),
					$ends_at_utc,
					$projection->site_timezone()
				);
			} catch ( DstTransitionException $exception ) {
				$omitted[] = [
					'local_date' => $normalized_date,
					'local_time' => $time_hm,
					'reason'     => $exception->transition_type(),
				];
			}
		}

		return [
			'candidates' => $candidates,
			'omitted'    => $omitted,
		];
	}
}
