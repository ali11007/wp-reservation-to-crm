<?php
/**
 * Unit tests for TimezoneAuthority, InstantCodec, LocalDateTimeProjector, JalaliCalendar, and NumeralShaper (IMP-007 / TZ-01..16).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Support\NonSecretConfig;
use MahanClinic\Booking\Support\Time\DstTransitionException;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Time\JalaliCalendar;
use MahanClinic\Booking\Support\Time\LocalDateTimeProjector;
use MahanClinic\Booking\Support\Time\NumeralShaper;
use MahanClinic\Booking\Support\Time\TimeException;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Time\TimezoneConfigurationException;
use MahanClinic\Booking\Support\Time\TimezoneGateState;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies authoritative IANA timezone validation, mirror gating, UTC instant round-trips, DST gaps/folds, and Jalali conversion.
 */
final class TimezoneAndInstantCodecTest extends TestCase {

	/**
	 * Verifies TZ-01: microsecond precision round-trip across DB DATETIME(6) and RFC 3339 API formats, and strict rejection of malformed instants.
	 */
	public function test_tz01_instant_codec_round_trips_microseconds_and_rejects_malformed_inputs(): void {
		$api_input = '2030-01-15T14:00:00.123456Z';
		$utc_dt    = InstantCodec::parse_api_rfc3339( $api_input );

		$this->assertSame( 'UTC', $utc_dt->getTimezone()->getName() );
		$this->assertSame( '2030-01-15 14:00:00.123456', InstantCodec::format_db_utc( $utc_dt ) );

		$re_parsed_db = InstantCodec::parse_db_utc( InstantCodec::format_db_utc( $utc_dt ) );
		$this->assertSame( $api_input, InstantCodec::format_api_utc( $re_parsed_db ) );

		// Explicit offset converts accurately to normalized UTC while preserving microseconds.
		$offset_parsed = InstantCodec::parse_api_rfc3339( '2030-01-15T17:30:00.654321+03:30' );
		$this->assertSame( '2030-01-15T14:00:00.654321Z', InstantCodec::format_api_utc( $offset_parsed ) );

		// Sub-6 fractional digits pad accurately without rounding.
		$short_frac = InstantCodec::parse_api_rfc3339( '2030-01-15T14:00:00.5Z' );
		$this->assertSame( '2030-01-15T14:00:00.500000Z', InstantCodec::format_api_utc( $short_frac ) );

		$invalid_api_inputs = [
			'timezone_free'      => '2030-01-15T14:00:00',
			'space_sep'          => '2030-01-15 14:00:00Z',
			'over_six_digits'    => '2030-01-15T14:00:00.1234567Z',
			'invalid_leap_day'   => '2029-02-29T14:00:00Z',
			'invalid_hour'       => '2030-01-15T24:00:00Z',
			'invalid_second'     => '2030-01-15T14:00:60Z',
			'invalid_offset_min' => '2030-01-15T14:00:00+03:60',
		];

		foreach ( $invalid_api_inputs as $label => $bad_value ) {
			try {
				InstantCodec::parse_api_rfc3339( $bad_value );
				$this->fail( "Expected TimeException for API instant case: {$label}" );
			} catch ( TimeException $exception ) {
				$this->assertNotEmpty( $exception->getMessage() );
			}
		}

		$invalid_db_inputs = [
			'iso_z'           => '2030-01-15T14:00:00.000000Z',
			'over_six_digits' => '2030-01-15 14:00:00.1234567',
			'invalid_date'    => '2030-02-29 14:00:00.000000',
			'invalid_clock'   => '2030-01-15 25:00:00.000000',
		];

		foreach ( $invalid_db_inputs as $label => $bad_value ) {
			try {
				InstantCodec::parse_db_utc( $bad_value );
				$this->fail( "Expected TimeException for DB instant case: {$label}" );
			} catch ( TimeException $exception ) {
				$this->assertNotEmpty( $exception->getMessage() );
			}
		}
	}

	/**
	 * Verifies TZ-02: PHP default timezone differences never alter WordPress-site conversions or UTC projections.
	 */
	public function test_tz02_php_default_timezone_does_not_affect_conversions(): void {
		$previous_php_tz = date_default_timezone_get();
		// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Deliberately tests TZ-02 isolation from PHP default timezone.
		date_default_timezone_set( 'Pacific/Auckland' );

		try {
			$config    = new NonSecretConfig(
				null,
				static function (): string {
					return 'America/New_York';
				}
			);
			$authority = new TimezoneAuthority( $config );
			$site_tz   = $authority->require_matching_mirror( 'America/New_York' );

			$resolved = LocalDateTimeProjector::resolve_local_to_utc( '2030-01-15', '09:00', $site_tz );
			$this->assertSame( '2030-01-15T14:00:00.000000Z', $resolved->api_utc() );
			$this->assertSame( '2030-01-15 14:00:00.000000', $resolved->db_utc() );
			$this->assertSame( '2030-01-15', $resolved->local_date() );
			$this->assertSame( '09:00:00', $resolved->local_start_time() );
			$this->assertSame( 'America/New_York', $resolved->site_timezone() );
		} finally {
			// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Restores previous PHP default timezone after test.
			date_default_timezone_set( $previous_php_tz );
		}
	}

	/**
	 * Verifies TZ-04, TZ-05, TZ-06: valid IANA zones pass, while missing, malformed, fixed-offset, and mismatched mirrors fail safely.
	 */
	public function test_tz04_to_tz06_iana_validation_and_mirror_gating(): void {
		// TZ-04: Valid IANA timezone and matching mirror.
		$valid_authority = new TimezoneAuthority(
			new NonSecretConfig(
				null,
				static function (): string {
					return 'Asia/Tehran';
				}
			)
		);
		$tz              = $valid_authority->require_matching_mirror( 'Asia/Tehran' );
		$this->assertSame( 'Asia/Tehran', $tz->getName() );
		$this->assertTrue( $valid_authority->evaluate_gate( 'Asia/Tehran' )->is_healthy() );

		// Mirror mismatch blocks scheduling with REASON_MIRROR_MISMATCH.
		$mismatch_state = $valid_authority->evaluate_gate( 'America/New_York' );
		$this->assertFalse( $mismatch_state->is_healthy() );
		$this->assertSame( TimezoneConfigurationException::ERROR_CODE, $mismatch_state->status_code() );
		$this->assertSame( TimezoneGateState::REASON_MIRROR_MISMATCH, $mismatch_state->reason() );

		try {
			$valid_authority->require_matching_mirror( 'America/New_York' );
			$this->fail( 'Expected TimezoneConfigurationException on mirror mismatch.' );
		} catch ( TimezoneConfigurationException $exception ) {
			$this->assertSame( TimezoneConfigurationException::ERROR_CODE, $exception->error_code() );
			$this->assertSame( TimezoneGateState::REASON_MIRROR_MISMATCH, $exception->gate_state()->reason() );
		}

		// Missing mirror blocks scheduling.
		$missing_mirror = $valid_authority->evaluate_gate( null );
		$this->assertFalse( $missing_mirror->is_healthy() );
		$this->assertSame( TimezoneGateState::REASON_MIRROR_MISSING, $missing_mirror->reason() );

		// TZ-05 & TZ-06: Missing, fixed offsets, abbreviations, and invalid identifiers are rejected.
		$bad_configs = [
			[ '', TimezoneGateState::REASON_MISSING ],
			[ '+03:30', TimezoneGateState::REASON_FIXED_OFFSET ],
			[ '-05:00', TimezoneGateState::REASON_FIXED_OFFSET ],
			[ 'UTC+3', TimezoneGateState::REASON_FIXED_OFFSET ],
			[ 'Etc/GMT+3', TimezoneGateState::REASON_FIXED_OFFSET ],
			[ 'EST', TimezoneGateState::REASON_INVALID_IANA ],
			[ 'america/new_york', TimezoneGateState::REASON_INVALID_IANA ],
			[ 'Invalid/Zone', TimezoneGateState::REASON_INVALID_IANA ],
		];

		foreach ( $bad_configs as [ $wp_tz, $expected_reason ] ) {
			$auth = new TimezoneAuthority(
				new NonSecretConfig(
					null,
					static function () use ( $wp_tz ): string {
						return $wp_tz;
					}
				)
			);

			$state = $auth->evaluate_gate( $wp_tz );
			$this->assertFalse( $state->is_healthy(), "Expected timezone '{$wp_tz}' to fail gate." );
			$this->assertSame( $expected_reason, $state->reason(), "Unexpected reason for '{$wp_tz}'." );

			try {
				$auth->require_matching_mirror( $wp_tz );
				$this->fail( "Expected TimezoneConfigurationException for '{$wp_tz}'." );
			} catch ( TimezoneConfigurationException $exception ) {
				$this->assertSame( TimezoneConfigurationException::ERROR_CODE, $exception->error_code() );
				$this->assertSame( $expected_reason, $exception->gate_state()->reason() );
			}
		}
	}

	/**
	 * Verifies TZ-10 and TZ-11: DST spring-forward gaps and fall-back folds are rejected without silent adjustment.
	 */
	public function test_tz10_and_tz11_reject_dst_gaps_and_ambiguous_folds(): void {
		$ny = new DateTimeZone( 'America/New_York' );

		// TZ-10: Spring-forward gap 2030-03-10 02:30 in America/New_York.
		try {
			LocalDateTimeProjector::resolve_local_to_utc( '2030-03-10', '02:30', $ny );
			$this->fail( 'Expected DstTransitionException for spring-forward gap.' );
		} catch ( DstTransitionException $exception ) {
			$this->assertSame( DstTransitionException::TYPE_GAP, $exception->transition_type() );
			$this->assertSame( '2030-03-10', $exception->local_date() );
			$this->assertSame( '02:30', $exception->local_time() );
			$this->assertSame( 'America/New_York', $exception->site_timezone() );
		}

		// TZ-11: Fall-back repeated fold 2030-11-03 01:30 in America/New_York.
		try {
			LocalDateTimeProjector::resolve_local_to_utc( '2030-11-03', '01:30', $ny );
			$this->fail( 'Expected DstTransitionException for fall-back fold.' );
		} catch ( DstTransitionException $exception ) {
			$this->assertSame( DstTransitionException::TYPE_FOLD, $exception->transition_type() );
			$this->assertSame( '2030-11-03', $exception->local_date() );
			$this->assertSame( '01:30', $exception->local_time() );
		}

		// Non-hour (30-minute) DST zone (Australia/Lord_Howe) gap & fold detection.
		$lord_howe = new DateTimeZone( 'Australia/Lord_Howe' );

		try {
			LocalDateTimeProjector::resolve_local_to_utc( '2030-10-06', '02:15', $lord_howe );
			$this->fail( 'Expected DstTransitionException for 30-min spring gap.' );
		} catch ( DstTransitionException $exception ) {
			$this->assertSame( DstTransitionException::TYPE_GAP, $exception->transition_type() );
		}

		try {
			LocalDateTimeProjector::resolve_local_to_utc( '2030-04-07', '01:45', $lord_howe );
			$this->fail( 'Expected DstTransitionException for 30-min fall-back fold.' );
		} catch ( DstTransitionException $exception ) {
			$this->assertSame( DstTransitionException::TYPE_FOLD, $exception->transition_type() );
		}

		// Valid times flanking transitions resolve with exact pre/post-DST UTC offsets.
		$pre_gap  = LocalDateTimeProjector::resolve_local_to_utc( '2030-03-10', '01:30', $ny );
		$post_gap = LocalDateTimeProjector::resolve_local_to_utc( '2030-03-10', '03:30', $ny );
		$this->assertSame( '2030-03-10T06:30:00.000000Z', $pre_gap->api_utc() );
		$this->assertSame( '2030-03-10T07:30:00.000000Z', $post_gap->api_utc() );
	}

	/**
	 * Verifies TZ-14: Jalali leap-year Esfand 30 and Gregorian Feb 29 validation.
	 */
	public function test_tz14_jalali_and_gregorian_leap_day_validation(): void {
		// 1403 is a Jalali leap year -> 1403/12/30 = 2025-03-20.
		$this->assertSame( '2025-03-20', JalaliCalendar::jalali_input_to_gregorian( '۱۴۰۳/۱۲/۳۰' ) );

		// 1404 is NOT a Jalali leap year -> Esfand 30 must reject.
		try {
			JalaliCalendar::jalali_input_to_gregorian( '1404/12/30' );
			$this->fail( 'Expected TimeException for non-leap Jalali 1404/12/30.' );
		} catch ( TimeException $exception ) {
			$this->assertNotEmpty( $exception->getMessage() );
		}

		// Mehr (month 7) has 30 days -> 1405/07/31 must reject.
		try {
			JalaliCalendar::jalali_input_to_gregorian( '1405/07/31' );
			$this->fail( 'Expected TimeException for invalid Jalali 1405/07/31.' );
		} catch ( TimeException $exception ) {
			$this->assertNotEmpty( $exception->getMessage() );
		}

		// Gregorian leap year 2028-02-29 valid vs non-leap 2029-02-29 invalid.
		$valid_leap = LocalDateTimeProjector::parse_local_date( '2028-02-29' );
		$this->assertSame( '2028-02-29', $valid_leap['formatted'] );

		$this->expectException( TimeException::class );
		LocalDateTimeProjector::parse_local_date( '2029-02-29' );
	}

	/**
	 * Verifies TZ-15 and TZ-16: Jalali presentation round-trip, independent numeral shaping, and stored projection checks.
	 */
	public function test_tz15_and_tz16_jalali_round_trip_and_stored_projection_integrity(): void {
		$previous_php_tz = date_default_timezone_get();
		// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Deliberately tests TZ-15 isolation from PHP default timezone.
		date_default_timezone_set( 'Europe/Berlin' );

		try {
			$ny = new DateTimeZone( 'America/New_York' );

			// TZ-15: Jalali Persian-numeral input -> Gregorian site-local -> UTC -> local projection -> Jalali Persian presentation.
			$gregorian_date = JalaliCalendar::jalali_input_to_gregorian( '۱۴۰۸/۱۰/۲۶' );
			$this->assertSame( '2030-01-15', $gregorian_date );

			$projection = LocalDateTimeProjector::resolve_local_to_utc( $gregorian_date, '09:00', $ny );
			$this->assertSame( '2030-01-15T14:00:00.000000Z', $projection->api_utc() );

			$reprojected  = LocalDateTimeProjector::project_utc_to_local( $projection->utc_instant(), $ny );
			$presentation = JalaliCalendar::format_persian_presentation( $reprojected );

			$this->assertSame( '1408/10/26', $presentation['jalali_date_ascii'] );
			$this->assertSame( '۱۴۰۸/۱۰/۲۶', $presentation['jalali_date_persian'] );
			$this->assertSame( '09:00', $presentation['time_ascii'] );
			$this->assertSame( '۰۹:۰۰', $presentation['time_persian'] );

			// NumeralShaper handles Arabic-Indic and Persian digits purely as character replacement.
			$this->assertSame( '1408/10/26', NumeralShaper::normalize_digits_to_ascii( '١٤٠٨/١٠/٢٦' ) );

			// TZ-16: UTC date differs from site-local date in Asia/Tehran (+03:30).
			$tehran      = new DateTimeZone( 'Asia/Tehran' );
			$utc_instant = InstantCodec::parse_db_utc( '2030-01-15 22:30:00.000000' );
			$checked     = LocalDateTimeProjector::assert_stored_projection_matches(
				$utc_instant,
				'2030-01-16',
				'02:00:00',
				$tehran
			);
			$this->assertSame( '2030-01-16', $checked->local_date() );
			$this->assertSame( '02:00:00', $checked->local_start_time() );
			$this->assertSame( '2030-01-15T22:30:00.000000Z', $checked->api_utc() );

			// Mismatched stored local projection is rejected.
			$this->expectException( TimeException::class );
			LocalDateTimeProjector::assert_stored_projection_matches(
				$utc_instant,
				'2030-01-15',
				'02:00:00',
				$tehran
			);
		} finally {
			// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Restores previous PHP default timezone after test.
			date_default_timezone_set( $previous_php_tz );
		}
	}
}
