<?php
/**
 * Immutable timezone-configuration gate evaluation result (TZ §1).
 *
 * @package MahanClinic\Booking\Support\Time
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Support\Time;

use DateTimeZone;

/**
 * Captures WordPress IANA authority validation and mirror-comparison state without customer data.
 */
final class TimezoneGateState {

	/**
	 * Gate healthy and scheduling permitted.
	 *
	 * @var string
	 */
	public const REASON_OK = 'ok';

	/**
	 * WordPress wp_timezone_string() is empty.
	 *
	 * @var string
	 */
	public const REASON_MISSING = 'missing';

	/**
	 * WordPress is configured with a fixed numeric offset (e.g. +03:30) rather than an IANA zone.
	 *
	 * @var string
	 */
	public const REASON_FIXED_OFFSET = 'fixed_offset';

	/**
	 * WordPress timezone string is not a valid canonical IANA identifier.
	 *
	 * @var string
	 */
	public const REASON_INVALID_IANA = 'invalid_iana';

	/**
	 * Stored mc_scheduling_settings.site_timezone mirror is missing or empty.
	 *
	 * @var string
	 */
	public const REASON_MIRROR_MISSING = 'mirror_missing';

	/**
	 * WordPress IANA timezone changed relative to mc_scheduling_settings.site_timezone mirror.
	 *
	 * @var string
	 */
	public const REASON_MIRROR_MISMATCH = 'mirror_mismatch';

	/**
	 * Whether scheduling gate is healthy.
	 *
	 * @var bool
	 */
	private bool $healthy;

	/**
	 * Safe status code ('ok' or 'timezone_configuration_required').
	 *
	 * @var string
	 */
	private string $status_code;

	/**
	 * Gate reason constant.
	 *
	 * @var string
	 */
	private string $reason;

	/**
	 * Raw or canonical WordPress timezone string.
	 *
	 * @var string
	 */
	private string $wp_timezone;

	/**
	 * Stored mirror timezone string (empty if absent).
	 *
	 * @var string
	 */
	private string $mirror_timezone;

	/**
	 * Validated DateTimeZone when WordPress timezone is valid IANA, otherwise null.
	 *
	 * @var DateTimeZone|null
	 */
	private ?DateTimeZone $timezone;

	/**
	 * Constructor.
	 *
	 * @param bool              $healthy         Whether gate is healthy.
	 * @param string            $status_code     Status code.
	 * @param string            $reason          Reason constant.
	 * @param string            $wp_timezone     WordPress timezone string.
	 * @param string            $mirror_timezone Stored mirror string.
	 * @param DateTimeZone|null $timezone        Validated DateTimeZone when valid.
	 */
	public function __construct(
		bool $healthy,
		string $status_code,
		string $reason,
		string $wp_timezone,
		string $mirror_timezone,
		?DateTimeZone $timezone
	) {
		$this->healthy         = $healthy;
		$this->status_code     = $status_code;
		$this->reason          = $reason;
		$this->wp_timezone     = $wp_timezone;
		$this->mirror_timezone = $mirror_timezone;
		$this->timezone        = $timezone;
	}

	/**
	 * Returns whether scheduling operations may proceed.
	 *
	 * @return bool
	 */
	public function is_healthy(): bool {
		return $this->healthy;
	}

	/**
	 * Returns 'ok' or 'timezone_configuration_required'.
	 *
	 * @return string
	 */
	public function status_code(): string {
		return $this->status_code;
	}

	/**
	 * Returns the diagnostic reason code.
	 *
	 * @return string
	 */
	public function reason(): string {
		return $this->reason;
	}

	/**
	 * Returns the WordPress timezone string observed at the boundary.
	 *
	 * @return string
	 */
	public function wp_timezone(): string {
		return $this->wp_timezone;
	}

	/**
	 * Returns the stored mirror timezone string.
	 *
	 * @return string
	 */
	public function mirror_timezone(): string {
		return $this->mirror_timezone;
	}

	/**
	 * Returns the validated DateTimeZone if the WordPress setting itself is valid IANA (even during mismatch).
	 *
	 * @return DateTimeZone|null
	 */
	public function timezone(): ?DateTimeZone {
		return $this->timezone;
	}

	/**
	 * Returns non-sensitive diagnostic metadata safe for admin remediation and logging.
	 *
	 * @return array{status_code:string,reason:string,wp_timezone:string,mirror_timezone:string}
	 */
	public function to_diagnostic_array(): array {
		return [
			'status_code'     => $this->status_code,
			'reason'          => $this->reason,
			'wp_timezone'     => $this->wp_timezone,
			'mirror_timezone' => $this->mirror_timezone,
		];
	}
}
