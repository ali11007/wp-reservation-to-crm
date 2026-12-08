<?php
/**
 * Server-only 120-second booking_in_progress commit lease value object (HOLD / PERF-004 / IMP-024).
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Uuid;

/**
 * Carries the committed database-backed lease authorizing a worker to perform Didar calls exactly once.
 */
final class BookingCommitLease {

	/**
	 * 16-byte binary slot UUID.
	 *
	 * @var string
	 */
	private string $slot_id_binary;

	/**
	 * Canonical hyphenated slot UUID.
	 *
	 * @var string
	 */
	private string $slot_id;

	/**
	 * Canonical hyphenated doctor UUID.
	 *
	 * @var string
	 */
	private string $doctor_id;

	/**
	 * Canonical hyphenated service UUID.
	 *
	 * @var string
	 */
	private string $service_id;

	/**
	 * Site-local Gregorian slot date (YYYY-MM-DD).
	 *
	 * @var string
	 */
	private string $local_date;

	/**
	 * Site-local 24-hour slot start time (HH:mm:ss).
	 *
	 * @var string
	 */
	private string $local_start_time;

	/**
	 * Validated WordPress site IANA timezone identifier.
	 *
	 * @var string
	 */
	private string $site_timezone;

	/**
	 * Authoritative UTC slot start instant.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $starts_at_utc;

	/**
	 * Authoritative UTC slot end instant.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $ends_at_utc;

	/**
	 * Raw opaque server-only commit token (never persisted or exposed to browsers/logs).
	 *
	 * @var string
	 */
	private string $commit_token;

	/**
	 * UTC commit lease start timestamp.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $commit_started_at;

	/**
	 * UTC commit lease expiry timestamp (120 seconds after start).
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $commit_expires_at;

	/**
	 * Constructor.
	 *
	 * @param string            $slot_id_binary    16-byte binary slot UUID.
	 * @param string            $doctor_id         Canonical doctor UUID.
	 * @param string            $service_id        Canonical service UUID.
	 * @param string            $local_date        Gregorian YYYY-MM-DD local date.
	 * @param string            $local_start_time  24-hour HH:mm:ss local start time.
	 * @param string            $site_timezone     Validated IANA timezone identifier.
	 * @param DateTimeImmutable $starts_at_utc     UTC slot start instant.
	 * @param DateTimeImmutable $ends_at_utc       UTC slot end instant.
	 * @param string            $commit_token      Opaque raw commit token.
	 * @param DateTimeImmutable $commit_started_at UTC commit lease start.
	 * @param DateTimeImmutable $commit_expires_at UTC commit lease expiry.
	 * @throws SlotStateException When slot UUID or commit token is invalid.
	 */
	public function __construct(
		string $slot_id_binary,
		string $doctor_id,
		string $service_id,
		string $local_date,
		string $local_start_time,
		string $site_timezone,
		DateTimeImmutable $starts_at_utc,
		DateTimeImmutable $ends_at_utc,
		string $commit_token,
		DateTimeImmutable $commit_started_at,
		DateTimeImmutable $commit_expires_at
	) {
		if ( ! Uuid::is_valid_binary( $slot_id_binary ) ) {
			throw new SlotStateException( 'Commit lease slot_id must be a 16-byte binary UUID.' );
		}

		if ( '' === $commit_token ) {
			throw new SlotStateException( 'Commit lease token cannot be empty.' );
		}

		$utc                     = new DateTimeZone( 'UTC' );
		$this->slot_id_binary    = $slot_id_binary;
		$this->slot_id           = Uuid::from_binary( $slot_id_binary );
		$this->doctor_id         = Uuid::normalize( $doctor_id );
		$this->service_id        = Uuid::normalize( $service_id );
		$this->local_date        = $local_date;
		$this->local_start_time  = $local_start_time;
		$this->site_timezone     = $site_timezone;
		$this->starts_at_utc     = $starts_at_utc->setTimezone( $utc );
		$this->ends_at_utc       = $ends_at_utc->setTimezone( $utc );
		$this->commit_token      = $commit_token;
		$this->commit_started_at = $commit_started_at->setTimezone( $utc );
		$this->commit_expires_at = $commit_expires_at->setTimezone( $utc );
	}

	/**
	 * Returns 16-byte binary slot UUID.
	 *
	 * @return string
	 */
	public function slot_id_binary(): string {
		return $this->slot_id_binary;
	}

	/**
	 * Returns canonical hyphenated slot UUID.
	 *
	 * @return string
	 */
	public function slot_id(): string {
		return $this->slot_id;
	}

	/**
	 * Returns canonical hyphenated doctor UUID.
	 *
	 * @return string
	 */
	public function doctor_id(): string {
		return $this->doctor_id;
	}

	/**
	 * Returns canonical hyphenated service UUID.
	 *
	 * @return string
	 */
	public function service_id(): string {
		return $this->service_id;
	}

	/**
	 * Returns Gregorian site-local date (YYYY-MM-DD).
	 *
	 * @return string
	 */
	public function local_date(): string {
		return $this->local_date;
	}

	/**
	 * Returns 24-hour site-local start time (HH:mm:ss).
	 *
	 * @return string
	 */
	public function local_start_time(): string {
		return $this->local_start_time;
	}

	/**
	 * Returns validated WordPress site IANA timezone identifier.
	 *
	 * @return string
	 */
	public function site_timezone(): string {
		return $this->site_timezone;
	}

	/**
	 * Returns UTC slot start instant.
	 *
	 * @return DateTimeImmutable
	 */
	public function starts_at_utc(): DateTimeImmutable {
		return $this->starts_at_utc;
	}

	/**
	 * Returns UTC slot end instant.
	 *
	 * @return DateTimeImmutable
	 */
	public function ends_at_utc(): DateTimeImmutable {
		return $this->ends_at_utc;
	}

	/**
	 * Returns server-only opaque commit token (never expose to browsers or logs).
	 *
	 * @return string
	 */
	public function commit_token(): string {
		return $this->commit_token;
	}

	/**
	 * Returns UTC commit lease start instant.
	 *
	 * @return DateTimeImmutable
	 */
	public function commit_started_at(): DateTimeImmutable {
		return $this->commit_started_at;
	}

	/**
	 * Returns UTC commit lease expiry instant.
	 *
	 * @return DateTimeImmutable
	 */
	public function commit_expires_at(): DateTimeImmutable {
		return $this->commit_expires_at;
	}

	/**
	 * Returns non-sensitive summary metadata omitting commit_token and customer/CRM fields.
	 *
	 * @return array<string, string>
	 */
	public function to_safe_summary_array(): array {
		return [
			'slot_id'           => $this->slot_id,
			'doctor_id'         => $this->doctor_id,
			'service_id'        => $this->service_id,
			'local_date'        => $this->local_date,
			'local_start_time'  => substr( $this->local_start_time, 0, 5 ),
			'site_timezone'     => $this->site_timezone,
			'starts_at_utc'     => InstantCodec::format_api_utc( $this->starts_at_utc ),
			'ends_at_utc'       => InstantCodec::format_api_utc( $this->ends_at_utc ),
			'commit_started_at' => InstantCodec::format_api_utc( $this->commit_started_at ),
			'commit_expires_at' => InstantCodec::format_api_utc( $this->commit_expires_at ),
		];
	}
}
