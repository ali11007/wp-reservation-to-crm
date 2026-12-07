<?php
/**
 * Immutable candidate slot position combining UTC boundaries and validated site-local projection.
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Support\Time\InstantCodec;

/**
 * Represents one valid grid candidate slot with exact UTC start/end instants and site-local date/time.
 */
final class GridSlotCandidate {

	/**
	 * Site-local Gregorian date (YYYY-MM-DD).
	 *
	 * @var string
	 */
	private string $local_date;

	/**
	 * Site-local SQL start time (HH:mm:ss).
	 *
	 * @var string
	 */
	private string $local_start_time;

	/**
	 * Site-local 24-hour grid time (HH:mm).
	 *
	 * @var string
	 */
	private string $local_time_hm;

	/**
	 * Authoritative UTC start instant.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $starts_at_utc;

	/**
	 * Authoritative UTC end instant (starts_at_utc + duration_minutes).
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $ends_at_utc;

	/**
	 * Validated WordPress site IANA timezone identifier.
	 *
	 * @var string
	 */
	private string $site_timezone;

	/**
	 * Constructor.
	 *
	 * @param string            $local_date       Site-local YYYY-MM-DD.
	 * @param string            $local_start_time Site-local HH:mm:ss.
	 * @param string            $local_time_hm    Site-local HH:mm.
	 * @param DateTimeImmutable $starts_at_utc    UTC start instant.
	 * @param DateTimeImmutable $ends_at_utc      UTC end instant.
	 * @param string            $site_timezone    Validated IANA timezone identifier.
	 */
	public function __construct(
		string $local_date,
		string $local_start_time,
		string $local_time_hm,
		DateTimeImmutable $starts_at_utc,
		DateTimeImmutable $ends_at_utc,
		string $site_timezone
	) {
		$utc                    = new DateTimeZone( 'UTC' );
		$this->local_date       = $local_date;
		$this->local_start_time = $local_start_time;
		$this->local_time_hm    = $local_time_hm;
		$this->starts_at_utc    = $starts_at_utc->setTimezone( $utc );
		$this->ends_at_utc      = $ends_at_utc->setTimezone( $utc );
		$this->site_timezone    = $site_timezone;
	}

	/**
	 * Returns canonical grid position key ('YYYY-MM-DD HH:mm').
	 *
	 * @return string
	 */
	public function position_key(): string {
		return $this->local_date . ' ' . $this->local_time_hm;
	}

	/**
	 * Returns site-local Gregorian date (YYYY-MM-DD).
	 *
	 * @return string
	 */
	public function local_date(): string {
		return $this->local_date;
	}

	/**
	 * Returns site-local SQL start time (HH:mm:ss).
	 *
	 * @return string
	 */
	public function local_start_time(): string {
		return $this->local_start_time;
	}

	/**
	 * Returns site-local 24-hour start time (HH:mm).
	 *
	 * @return string
	 */
	public function local_time_hm(): string {
		return $this->local_time_hm;
	}

	/**
	 * Returns UTC start instant.
	 *
	 * @return DateTimeImmutable
	 */
	public function starts_at_utc(): DateTimeImmutable {
		return $this->starts_at_utc;
	}

	/**
	 * Returns UTC end instant.
	 *
	 * @return DateTimeImmutable
	 */
	public function ends_at_utc(): DateTimeImmutable {
		return $this->ends_at_utc;
	}

	/**
	 * Returns validated site IANA timezone name.
	 *
	 * @return string
	 */
	public function site_timezone(): string {
		return $this->site_timezone;
	}

	/**
	 * Formats starts_at_utc as SQL UTC DATETIME(6).
	 *
	 * @return string
	 */
	public function db_starts_at_utc(): string {
		return InstantCodec::format_db_utc( $this->starts_at_utc );
	}

	/**
	 * Formats ends_at_utc as SQL UTC DATETIME(6).
	 *
	 * @return string
	 */
	public function db_ends_at_utc(): string {
		return InstantCodec::format_db_utc( $this->ends_at_utc );
	}

	/**
	 * Formats starts_at_utc as explicit UTC RFC 3339 string.
	 *
	 * @return string
	 */
	public function api_starts_at_utc(): string {
		return InstantCodec::format_api_utc( $this->starts_at_utc );
	}

	/**
	 * Formats ends_at_utc as explicit UTC RFC 3339 string.
	 *
	 * @return string
	 */
	public function api_ends_at_utc(): string {
		return InstantCodec::format_api_utc( $this->ends_at_utc );
	}
}
