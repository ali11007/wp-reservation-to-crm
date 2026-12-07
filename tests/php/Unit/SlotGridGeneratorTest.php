<?php
/**
 * Unit tests for GridConfiguration, LocalHorizon, SlotGridGenerator, and TZ-07..13 (IMP-008).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Booking\Scheduling\GridConfiguration;
use MahanClinic\Booking\Booking\Scheduling\GridValidationException;
use MahanClinic\Booking\Booking\Scheduling\LocalHorizon;
use MahanClinic\Booking\Booking\Scheduling\SlotGridGenerator;
use MahanClinic\Booking\Support\Time\DstTransitionException;
use MahanClinic\Booking\Support\Time\InstantCodec;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies grid rules (BR-006/007), 30-local-date horizon, midnight, UTC/local mismatch, and DST gap/fold generation.
 */
final class SlotGridGeneratorTest extends TestCase {

	/**
	 * Verifies valid grid durations (30..90 by 15) and rejection of invalid durations, spans, ordering, and precision.
	 */
	public function test_grid_configuration_accepts_valid_grids_and_rejects_invalid_configurations(): void {
		foreach ( [ 30, 45, 60, 75, 90 ] as $duration ) {
			$end_hour = 9 + intdiv( $duration * 2, 60 );
			$end_min  = ( $duration * 2 ) % 60;
			$end_str  = sprintf( '%02d:%02d', $end_hour, $end_min );

			$config = new GridConfiguration( $duration, '09:00', $end_str );
			$this->assertSame( $duration, $config->duration_minutes() );
			$this->assertCount( 2, $config->slot_start_times_hm() );
		}

		$grid_30 = new GridConfiguration( 30, '09:00:00', '10:30:00' );
		$this->assertSame( [ '09:00', '09:30', '10:00' ], $grid_30->slot_start_times_hm() );
		$this->assertSame( '09:00:00', $grid_30->day_start_sql() );
		$this->assertSame( '10:30:00', $grid_30->day_end_sql() );
		$this->assertTrue( $grid_30->contains_start_time( '09:30' ) );
		$this->assertFalse( $grid_30->contains_start_time( '09:15' ) );
		$this->assertFalse( $grid_30->contains_start_time( '10:30' ) );

		$invalid_cases = [
			'too_short'       => [ 15, '09:00', '10:00' ],
			'too_long'        => [ 105, '09:00', '12:30' ],
			'non_15_step'     => [ 40, '09:00', '11:00' ],
			'equal_start_end' => [ 30, '09:00', '09:00' ],
			'end_before'      => [ 30, '11:00', '09:00' ],
			'not_divisible'   => [ 45, '09:00', '10:00' ],
			'partial_trail'   => [ 60, '09:00', '11:30' ],
			'nonzero_seconds' => [ 30, '09:00:30', '10:00:30' ],
			'invalid_2400'    => [ 30, '23:00', '24:00' ],
		];

		foreach ( $invalid_cases as $label => $args ) {
			try {
				new GridConfiguration( $args[0], $args[1], $args[2] );
				$this->fail( "Expected GridValidationException for invalid grid case: {$label}" );
			} catch ( GridValidationException $exception ) {
				$this->assertNotEmpty( $exception->getMessage() );
			}
		}
	}

	/**
	 * Verifies TZ-07 & TZ-08: site-local midnight rollover and exact 30 local dates across DST without 720-hour drift.
	 */
	public function test_tz07_and_tz08_midnight_boundary_and_exact_30_local_date_horizon(): void {
		$tehran = new DateTimeZone( 'Asia/Tehran' );

		// TZ-07: 1 microsecond before Tehran midnight (20:29:59.999999Z = 23:59:59.999999 +03:30).
		$before_midnight = InstantCodec::parse_api_rfc3339( '2030-01-15T20:29:59.999999Z' );
		$horizon_before  = LocalHorizon::from_utc_now( $before_midnight, $tehran );
		$this->assertSame( '2030-01-15', $horizon_before->start_date() );
		$this->assertSame( '2030-02-13', $horizon_before->end_date() );
		$this->assertCount( 30, $horizon_before->dates() );
		$this->assertTrue( $horizon_before->contains_date( '2030-01-15' ) );
		$this->assertTrue( $horizon_before->contains_date( '2030-02-13' ) );
		$this->assertFalse( $horizon_before->contains_date( '2030-02-14' ) );
		$this->assertFalse( $horizon_before->contains_date( '2030-01-14' ) );

		// TZ-07: Immediately at Tehran midnight (20:30:00.000000Z = 00:00:00.000000 +03:30 next day).
		$after_midnight = InstantCodec::parse_api_rfc3339( '2030-01-15T20:30:00.000000Z' );
		$horizon_after  = LocalHorizon::from_utc_now( $after_midnight, $tehran );
		$this->assertSame( '2030-01-16', $horizon_after->start_date() );
		$this->assertSame( '2030-02-14', $horizon_after->end_date() );

		// TZ-08 across spring DST (719 elapsed hours) and autumn DST (721 elapsed hours) in America/New_York: still 30 local dates.
		$ny = new DateTimeZone( 'America/New_York' );

		$spring_horizon = LocalHorizon::from_utc_now( InstantCodec::parse_api_rfc3339( '2030-03-01T15:00:00Z' ), $ny );
		$this->assertCount( 30, $spring_horizon->dates() );
		$this->assertSame( '2030-03-01', $spring_horizon->start_date() );
		$this->assertSame( '2030-03-30', $spring_horizon->end_date() );

		$autumn_horizon = LocalHorizon::from_utc_now( InstantCodec::parse_api_rfc3339( '2030-10-20T15:00:00Z' ), $ny );
		$this->assertCount( 30, $autumn_horizon->dates() );
		$this->assertSame( '2030-10-20', $autumn_horizon->start_date() );
		$this->assertSame( '2030-11-18', $autumn_horizon->end_date() );
	}

	/**
	 * Verifies TZ-09: slots whose UTC date differs from site-local date use the derived local_date and validate projections.
	 */
	public function test_tz09_utc_and_local_date_mismatch_slot_projection(): void {
		$tehran = new DateTimeZone( 'Asia/Tehran' );
		$config = new GridConfiguration( 30, '01:00', '03:00' );
		$now    = InstantCodec::parse_api_rfc3339( '2030-01-15T12:00:00Z' );
		$grid   = SlotGridGenerator::generate_horizon_grid( $config, $now, $tehran );

		// 2030-01-16 01:30 Asia/Tehran (+03:30) is 2030-01-15T22:00:00Z in UTC!
		$candidate = $grid->find_candidate( '2030-01-16', '01:30' );
		$this->assertNotNull( $candidate );
		$this->assertSame( '2030-01-16', $candidate->local_date() );
		$this->assertSame( '01:30:00', $candidate->local_start_time() );
		$this->assertSame( '2030-01-15T22:00:00.000000Z', $candidate->api_starts_at_utc() );
		$this->assertSame( '2030-01-15T22:30:00.000000Z', $candidate->api_ends_at_utc() );

		$validated = SlotGridGenerator::validate_persisted_slot_projection(
			$candidate->starts_at_utc(),
			$candidate->ends_at_utc(),
			'2030-01-16',
			'01:30:00',
			$config,
			$tehran
		);
		$this->assertSame( '2030-01-16', $validated->local_date() );

		// Storing UTC date '2030-01-15' instead of site-local '2030-01-16' is rejected.
		$this->expectException( GridValidationException::class );
		SlotGridGenerator::validate_persisted_slot_projection(
			$candidate->starts_at_utc(),
			$candidate->ends_at_utc(),
			'2030-01-15',
			'01:30:00',
			$config,
			$tehran
		);
	}

	/**
	 * Verifies TZ-10 & TZ-12: spring-forward 23-hour transition date omits gap candidates and preserves surrounding offsets.
	 */
	public function test_tz10_and_tz12_spring_transition_date_omits_gap_and_keeps_offsets(): void {
		$ny     = new DateTimeZone( 'America/New_York' );
		$config = new GridConfiguration( 30, '00:00', '05:00' );
		$now    = InstantCodec::parse_api_rfc3339( '2030-03-09T12:00:00Z' );
		$grid   = SlotGridGenerator::generate_horizon_grid( $config, $now, $ny );

		$spring_candidates = SlotGridGenerator::generate_date_candidates( $config, '2030-03-10', $ny );
		$times             = array_map(
			static function ( $c ): string {
				return $c->local_time_hm();
			},
			$spring_candidates
		);

		// 10 normal slots minus 02:00 and 02:30 = 8 valid candidates.
		$this->assertSame(
			[ '00:00', '00:30', '01:00', '01:30', '03:00', '03:30', '04:00', '04:30' ],
			$times
		);
		$this->assertFalse( $grid->has_candidate( '2030-03-10', '02:00' ) );
		$this->assertFalse( $grid->has_candidate( '2030-03-10', '02:30' ) );

		$this->assertSame(
			[
				[
					'local_date' => '2030-03-10',
					'local_time' => '02:00',
					'reason'     => DstTransitionException::TYPE_GAP,
				],
				[
					'local_date' => '2030-03-10',
					'local_time' => '02:30',
					'reason'     => DstTransitionException::TYPE_GAP,
				],
			],
			$grid->omitted_dst_positions()
		);

		// Pre-gap 01:30 (-05:00) -> 06:30Z..07:00Z; Post-gap 03:00 (-04:00) -> 07:00Z..07:30Z.
		$this->assertSame( '2030-03-10T06:30:00.000000Z', $grid->find_candidate( '2030-03-10', '01:30' )->api_starts_at_utc() );
		$this->assertSame( '2030-03-10T07:00:00.000000Z', $grid->find_candidate( '2030-03-10', '03:00' )->api_starts_at_utc() );

		// Direct slot validation rejects gap candidate with DstTransitionException.
		$this->expectException( DstTransitionException::class );
		SlotGridGenerator::validate_slot_position( $config, $grid->horizon(), '2030-03-10', '02:30', $ny );
	}

	/**
	 * Verifies TZ-11 & TZ-13: autumn fall-back 25-hour transition date omits repeated fold candidates and keeps offsets.
	 */
	public function test_tz11_and_tz13_autumn_transition_date_omits_fold_and_keeps_offsets(): void {
		$ny     = new DateTimeZone( 'America/New_York' );
		$config = new GridConfiguration( 30, '00:00', '04:00' );
		$now    = InstantCodec::parse_api_rfc3339( '2030-11-02T12:00:00Z' );
		$grid   = SlotGridGenerator::generate_horizon_grid( $config, $now, $ny );

		$autumn_candidates = SlotGridGenerator::generate_date_candidates( $config, '2030-11-03', $ny );
		$times             = array_map(
			static function ( $c ): string {
				return $c->local_time_hm();
			},
			$autumn_candidates
		);

		// 8 normal slots minus repeated 01:00 and 01:30 = 6 valid candidates.
		$this->assertSame(
			[ '00:00', '00:30', '02:00', '02:30', '03:00', '03:30' ],
			$times
		);
		$this->assertFalse( $grid->has_candidate( '2030-11-03', '01:00' ) );
		$this->assertFalse( $grid->has_candidate( '2030-11-03', '01:30' ) );

		$this->assertSame(
			[
				[
					'local_date' => '2030-11-03',
					'local_time' => '01:00',
					'reason'     => DstTransitionException::TYPE_FOLD,
				],
				[
					'local_date' => '2030-11-03',
					'local_time' => '01:30',
					'reason'     => DstTransitionException::TYPE_FOLD,
				],
			],
			$grid->omitted_dst_positions()
		);

		// Pre-fold 00:30 (-04:00) -> 04:30Z; Post-fold 02:00 (-05:00) -> 07:00Z.
		$this->assertSame( '2030-11-03T04:30:00.000000Z', $grid->find_candidate( '2030-11-03', '00:30' )->api_starts_at_utc() );
		$this->assertSame( '2030-11-03T07:00:00.000000Z', $grid->find_candidate( '2030-11-03', '02:00' )->api_starts_at_utc() );

		// Direct slot validation rejects fold candidate with DstTransitionException.
		$this->expectException( DstTransitionException::class );
		SlotGridGenerator::validate_slot_position( $config, $grid->horizon(), '2030-11-03', '01:30', $ny );
	}

	/**
	 * Verifies out-of-horizon dates, off-grid times, and wrong end timestamps are rejected by validation helpers.
	 */
	public function test_slot_validation_rejects_out_of_horizon_off_grid_and_wrong_duration_end(): void {
		$tehran  = new DateTimeZone( 'Asia/Tehran' );
		$config  = new GridConfiguration( 45, '09:00', '12:00' );
		$now     = InstantCodec::parse_api_rfc3339( '2030-01-15T12:00:00Z' );
		$horizon = LocalHorizon::from_utc_now( $now, $tehran );

		// Valid position inside horizon and grid.
		$valid = SlotGridGenerator::validate_slot_position( $config, $horizon, '2030-02-13', '11:15', $tehran );
		$this->assertSame( '2030-02-13', $valid->local_date() );
		$this->assertSame( '11:15:00', $valid->local_start_time() );

		// Beyond today+29 (Feb 14) is rejected.
		try {
			SlotGridGenerator::validate_slot_position( $config, $horizon, '2030-02-14', '09:00', $tehran );
			$this->fail( 'Expected GridValidationException for date beyond horizon.' );
		} catch ( GridValidationException $exception ) {
			$this->assertStringContainsString( 'horizon', $exception->getMessage() );
		}

		// Off-grid start time (09:30 on a 45-min 09:00 grid) is rejected.
		try {
			SlotGridGenerator::validate_slot_position( $config, $horizon, '2030-01-16', '09:30', $tehran );
			$this->fail( 'Expected GridValidationException for off-grid start time.' );
		} catch ( GridValidationException $exception ) {
			$this->assertStringContainsString( 'grid', $exception->getMessage() );
		}

		// Wrong ends_at_utc duration (30 min instead of 45 min) is rejected.
		$wrong_end = $valid->starts_at_utc()->modify( '+30 minutes' );
		$this->expectException( GridValidationException::class );
		SlotGridGenerator::validate_persisted_slot_projection(
			$valid->starts_at_utc(),
			$wrong_end,
			'2030-02-13',
			'11:15:00',
			$config,
			$tehran
		);
	}
}
