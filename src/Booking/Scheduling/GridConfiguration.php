<?php
/**
 * Global scheduling grid configuration validator and candidate start-time generator (BR-006 / Booking rule 3).
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

use MahanClinic\Booking\Support\Time\LocalDateTimeProjector;
use MahanClinic\Booking\Support\Time\TimeException;

/**
 * Enforces 30-90 minute durations in 15-minute increments, start < end, and exact span divisibility.
 */
final class GridConfiguration {

	/**
	 * Minimum allowed slot duration in minutes.
	 *
	 * @var int
	 */
	public const MIN_DURATION_MINUTES = 30;

	/**
	 * Maximum allowed slot duration in minutes.
	 *
	 * @var int
	 */
	public const MAX_DURATION_MINUTES = 90;

	/**
	 * Required duration increment in minutes.
	 *
	 * @var int
	 */
	public const DURATION_INCREMENT_MINUTES = 15;

	/**
	 * Slot duration in minutes (30, 45, 60, 75, or 90).
	 *
	 * @var int
	 */
	private int $duration_minutes;

	/**
	 * Normalized 24-hour day start time (HH:mm).
	 *
	 * @var string
	 */
	private string $day_start_hm;

	/**
	 * Normalized 24-hour day end time (HH:mm).
	 *
	 * @var string
	 */
	private string $day_end_hm;

	/**
	 * Day start in minutes since 00:00.
	 *
	 * @var int
	 */
	private int $start_minutes;

	/**
	 * Day end in minutes since 00:00.
	 *
	 * @var int
	 */
	private int $end_minutes;

	/**
	 * Ordered list of 24-hour HH:mm candidate start times per local date.
	 *
	 * @var string[]
	 */
	private array $slot_start_times_hm;

	/**
	 * Constructor.
	 *
	 * @param int    $duration_minutes Slot length in minutes (30..90 in 15-min increments).
	 * @param string $day_start        24-hour HH:mm or HH:mm:00 start time.
	 * @param string $day_end          24-hour HH:mm or HH:mm:00 end time.
	 * @throws GridValidationException When duration, format, ordering, or span divisibility is invalid.
	 */
	public function __construct( int $duration_minutes, string $day_start, string $day_end ) {
		if (
			$duration_minutes < self::MIN_DURATION_MINUTES
			|| $duration_minutes > self::MAX_DURATION_MINUTES
			|| 0 !== ( $duration_minutes % self::DURATION_INCREMENT_MINUTES )
		) {
			throw new GridValidationException( 'Slot duration must be between 30 and 90 minutes in 15-minute increments.' );
		}

		try {
			$start_parts = LocalDateTimeProjector::parse_local_time( trim( $day_start ), true );
			$end_parts   = LocalDateTimeProjector::parse_local_time( trim( $day_end ), true );
		} catch ( TimeException $exception ) {
			throw new GridValidationException(
				'Global start and end times must be strict 24-hour HH:mm values with zero seconds.',
				0,
				$exception // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
			);
		}

		$start_total = ( $start_parts['hour'] * 60 ) + $start_parts['minute'];
		$end_total   = ( $end_parts['hour'] * 60 ) + $end_parts['minute'];

		if ( $start_total >= $end_total ) {
			throw new GridValidationException( 'Global day end time must be strictly later than start time.' );
		}

		$span = $end_total - $start_total;
		if ( 0 !== ( $span % $duration_minutes ) ) {
			throw new GridValidationException( 'Global scheduling span must be exactly divisible by slot duration.' );
		}

		$times = [];
		for ( $minute = $start_total; $minute < $end_total; $minute += $duration_minutes ) {
			$times[] = sprintf( '%02d:%02d', intdiv( $minute, 60 ), $minute % 60 );
		}

		$this->duration_minutes    = $duration_minutes;
		$this->day_start_hm        = $start_parts['formatted_hm'];
		$this->day_end_hm          = $end_parts['formatted_hm'];
		$this->start_minutes       = $start_total;
		$this->end_minutes         = $end_total;
		$this->slot_start_times_hm = $times;
	}

	/**
	 * Returns slot duration in minutes.
	 *
	 * @return int
	 */
	public function duration_minutes(): int {
		return $this->duration_minutes;
	}

	/**
	 * Returns normalized 24-hour day start (HH:mm).
	 *
	 * @return string
	 */
	public function day_start_hm(): string {
		return $this->day_start_hm;
	}

	/**
	 * Returns normalized 24-hour day start for SQL TIME storage (HH:mm:00).
	 *
	 * @return string
	 */
	public function day_start_sql(): string {
		return $this->day_start_hm . ':00';
	}

	/**
	 * Returns normalized 24-hour day end (HH:mm).
	 *
	 * @return string
	 */
	public function day_end_hm(): string {
		return $this->day_end_hm;
	}

	/**
	 * Returns normalized 24-hour day end for SQL TIME storage (HH:mm:00).
	 *
	 * @return string
	 */
	public function day_end_sql(): string {
		return $this->day_end_hm . ':00';
	}

	/**
	 * Returns start offset in minutes from 00:00.
	 *
	 * @return int
	 */
	public function start_minutes(): int {
		return $this->start_minutes;
	}

	/**
	 * Returns end offset in minutes from 00:00.
	 *
	 * @return int
	 */
	public function end_minutes(): int {
		return $this->end_minutes;
	}

	/**
	 * Returns all ordered candidate local start times in HH:mm format.
	 *
	 * @return string[]
	 */
	public function slot_start_times_hm(): array {
		return $this->slot_start_times_hm;
	}

	/**
	 * Returns whether a 24-hour HH:mm (or HH:mm:00) start time belongs to this configured grid.
	 *
	 * @param string $local_time Candidate local start time.
	 * @return bool
	 */
	public function contains_start_time( string $local_time ): bool {
		try {
			$parsed = LocalDateTimeProjector::parse_local_time( trim( $local_time ), true );
		} catch ( TimeException $exception ) {
			unset( $exception );

			return false;
		}

		return in_array( $parsed['formatted_hm'], $this->slot_start_times_hm, true );
	}

	/**
	 * Requires that a local start time matches one configured slot start position on this grid.
	 *
	 * @param string $local_time Candidate local start time.
	 * @return string Normalized HH:mm start time.
	 * @throws GridValidationException When the time is invalid or not on the configured grid.
	 */
	public function assert_contains_start_time( string $local_time ): string {
		try {
			$parsed = LocalDateTimeProjector::parse_local_time( trim( $local_time ), true );
		} catch ( TimeException $exception ) {
			throw new GridValidationException(
				'Slot start time is invalid.',
				0,
				$exception // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
			);
		}

		if ( ! in_array( $parsed['formatted_hm'], $this->slot_start_times_hm, true ) ) {
			throw new GridValidationException( 'Requested slot start time does not match the configured scheduling grid.' );
		}

		return $parsed['formatted_hm'];
	}
}
