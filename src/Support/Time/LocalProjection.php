<?php
/**
 * Immutable pairing of an authoritative UTC instant and its derived WordPress site-local Gregorian projection.
 *
 * @package MahanClinic\Booking\Support\Time
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Time;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Holds one UTC instant together with its derived local_date, local_start_time, and validated IANA site timezone.
 */
final class LocalProjection {

	/**
	 * Authoritative UTC DateTimeImmutable.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $utc_instant;

	/**
	 * Derived Gregorian local date (YYYY-MM-DD).
	 *
	 * @var string
	 */
	private string $local_date;

	/**
	 * Derived local start time (HH:mm:ss) for SQL TIME storage.
	 *
	 * @var string
	 */
	private string $local_start_time;

	/**
	 * Derived local start time (HH:mm) for API/grid fields.
	 *
	 * @var string
	 */
	private string $local_time_hm;

	/**
	 * Validated WordPress IANA timezone identifier.
	 *
	 * @var string
	 */
	private string $site_timezone;

	/**
	 * Constructor.
	 *
	 * @param DateTimeImmutable $utc_instant      UTC instant.
	 * @param string            $local_date       Gregorian YYYY-MM-DD in site timezone.
	 * @param string            $local_start_time HH:mm:ss in site timezone.
	 * @param string            $local_time_hm    HH:mm in site timezone.
	 * @param string            $site_timezone    Validated IANA timezone name.
	 */
	public function __construct(
		DateTimeImmutable $utc_instant,
		string $local_date,
		string $local_start_time,
		string $local_time_hm,
		string $site_timezone
	) {
		$this->utc_instant      = $utc_instant->setTimezone( new DateTimeZone( 'UTC' ) );
		$this->local_date       = $local_date;
		$this->local_start_time = $local_start_time;
		$this->local_time_hm    = $local_time_hm;
		$this->site_timezone    = $site_timezone;
	}

	/**
	 * Returns the authoritative UTC DateTimeImmutable.
	 *
	 * @return DateTimeImmutable
	 */
	public function utc_instant(): DateTimeImmutable {
		return $this->utc_instant;
	}

	/**
	 * Returns the UTC DATETIME(6) string for SQL persistence.
	 *
	 * @return string
	 */
	public function db_utc(): string {
		return InstantCodec::format_db_utc( $this->utc_instant );
	}

	/**
	 * Returns the explicit UTC RFC 3339 string with 'Z' for machine API output.
	 *
	 * @return string
	 */
	public function api_utc(): string {
		return InstantCodec::format_api_utc( $this->utc_instant );
	}

	/**
	 * Returns the derived Gregorian local date (YYYY-MM-DD).
	 *
	 * @return string
	 */
	public function local_date(): string {
		return $this->local_date;
	}

	/**
	 * Returns the derived local SQL TIME string (HH:mm:ss).
	 *
	 * @return string
	 */
	public function local_start_time(): string {
		return $this->local_start_time;
	}

	/**
	 * Returns the derived 24-hour local time (HH:mm).
	 *
	 * @return string
	 */
	public function local_time_hm(): string {
		return $this->local_time_hm;
	}

	/**
	 * Returns the validated IANA timezone identifier.
	 *
	 * @return string
	 */
	public function site_timezone(): string {
		return $this->site_timezone;
	}
}
