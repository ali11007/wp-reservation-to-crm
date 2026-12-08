<?php
/**
 * Public-safe hold acquire/reuse/replace outcome DTO (HOLD / REST schema / TZ-25 / IMP-022).
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Support\Time\InstantCodec;

/**
 * Exposes only the opaque hold token, slot ID, explicit UTC expiry/issuance, and site-local display expiry.
 */
final class SlotHoldAcquireResult {

	/**
	 * Outcome when a fresh hold row was inserted.
	 *
	 * @var string
	 */
	public const OUTCOME_ACQUIRED = 'acquired';

	/**
	 * Outcome when an existing unexpired same-slot hold was reused without rotation or extension.
	 *
	 * @var string
	 */
	public const OUTCOME_REUSED = 'reused';

	/**
	 * Outcome when an existing unexpired hold on a different slot was atomically replaced in one UPDATE.
	 *
	 * @var string
	 */
	public const OUTCOME_REPLACED = 'replaced';

	/**
	 * Canonical held slot UUID string.
	 *
	 * @var string
	 */
	private string $slot_id;

	/**
	 * Opaque raw hold token (newly generated on acquire/replace, or existing token on reuse).
	 *
	 * @var string
	 */
	private string $hold_token;

	/**
	 * Explicit UTC issuance instant.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $issued_at;

	/**
	 * Explicit UTC expiration instant (max 10 minutes from issued_at).
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $expires_at;

	/**
	 * Validated WordPress site IANA timezone identifier.
	 *
	 * @var string
	 */
	private string $site_timezone;

	/**
	 * Outcome constant ('acquired', 'reused', or 'replaced').
	 *
	 * @var string
	 */
	private string $outcome;

	/**
	 * Constructor.
	 *
	 * @param string            $slot_id       Canonical slot UUID.
	 * @param string            $hold_token    Opaque hold token.
	 * @param DateTimeImmutable $issued_at     UTC issuance instant.
	 * @param DateTimeImmutable $expires_at    UTC expiration instant.
	 * @param string            $site_timezone Validated site IANA timezone identifier.
	 * @param string            $outcome       Acquisition outcome constant.
	 */
	private function __construct(
		string $slot_id,
		string $hold_token,
		DateTimeImmutable $issued_at,
		DateTimeImmutable $expires_at,
		string $site_timezone,
		string $outcome
	) {
		$utc                 = new DateTimeZone( 'UTC' );
		$this->slot_id       = $slot_id;
		$this->hold_token    = $hold_token;
		$this->issued_at     = $issued_at->setTimezone( $utc );
		$this->expires_at    = $expires_at->setTimezone( $utc );
		$this->site_timezone = $site_timezone;
		$this->outcome       = $outcome;
	}

	/**
	 * Builds result for a newly acquired hold.
	 *
	 * @param string            $slot_id       Canonical slot UUID.
	 * @param string            $hold_token    Newly generated opaque token.
	 * @param DateTimeImmutable $issued_at     UTC issuance instant.
	 * @param DateTimeImmutable $expires_at    UTC expiration instant.
	 * @param string            $site_timezone Validated IANA timezone name.
	 * @return self
	 */
	public static function acquired(
		string $slot_id,
		string $hold_token,
		DateTimeImmutable $issued_at,
		DateTimeImmutable $expires_at,
		string $site_timezone
	): self {
		return new self( $slot_id, $hold_token, $issued_at, $expires_at, $site_timezone, self::OUTCOME_ACQUIRED );
	}

	/**
	 * Builds result for a reused same-slot hold (original token and expiry preserved).
	 *
	 * @param string            $slot_id       Canonical slot UUID.
	 * @param string            $hold_token    Existing valid opaque token.
	 * @param DateTimeImmutable $issued_at     Original UTC issuance instant.
	 * @param DateTimeImmutable $expires_at    Original UTC expiration instant.
	 * @param string            $site_timezone Validated IANA timezone name.
	 * @return self
	 */
	public static function reused(
		string $slot_id,
		string $hold_token,
		DateTimeImmutable $issued_at,
		DateTimeImmutable $expires_at,
		string $site_timezone
	): self {
		return new self( $slot_id, $hold_token, $issued_at, $expires_at, $site_timezone, self::OUTCOME_REUSED );
	}

	/**
	 * Builds result for an atomically replaced cross-slot hold.
	 *
	 * @param string            $slot_id       Canonical new slot UUID.
	 * @param string            $hold_token    Newly generated opaque token.
	 * @param DateTimeImmutable $issued_at     Replacement UTC issuance instant.
	 * @param DateTimeImmutable $expires_at    Replacement UTC expiration instant.
	 * @param string            $site_timezone Validated IANA timezone name.
	 * @return self
	 */
	public static function replaced(
		string $slot_id,
		string $hold_token,
		DateTimeImmutable $issued_at,
		DateTimeImmutable $expires_at,
		string $site_timezone
	): self {
		return new self( $slot_id, $hold_token, $issued_at, $expires_at, $site_timezone, self::OUTCOME_REPLACED );
	}

	/**
	 * Returns canonical held slot UUID string.
	 *
	 * @return string
	 */
	public function slot_id(): string {
		return $this->slot_id;
	}

	/**
	 * Returns opaque hold token.
	 *
	 * @return string
	 */
	public function hold_token(): string {
		return $this->hold_token;
	}

	/**
	 * Returns UTC issuance DateTimeImmutable.
	 *
	 * @return DateTimeImmutable
	 */
	public function issued_at(): DateTimeImmutable {
		return $this->issued_at;
	}

	/**
	 * Returns UTC expiration DateTimeImmutable.
	 *
	 * @return DateTimeImmutable
	 */
	public function expires_at(): DateTimeImmutable {
		return $this->expires_at;
	}

	/**
	 * Returns explicit RFC 3339 UTC issuance string with trailing Z.
	 *
	 * @return string
	 */
	public function issued_at_utc(): string {
		return InstantCodec::format_api_utc( $this->issued_at );
	}

	/**
	 * Returns explicit RFC 3339 UTC expiration string with trailing Z.
	 *
	 * @return string
	 */
	public function expires_at_utc(): string {
		return InstantCodec::format_api_utc( $this->expires_at );
	}

	/**
	 * Returns validated WordPress site IANA timezone name.
	 *
	 * @return string
	 */
	public function site_timezone(): string {
		return $this->site_timezone;
	}

	/**
	 * Returns display expiry in site timezone (YYYY-MM-DD HH:mm).
	 *
	 * @return string
	 */
	public function display_expires_at_local(): string {
		return $this->expires_at->setTimezone( new DateTimeZone( $this->site_timezone ) )->format( 'Y-m-d H:i' );
	}

	/**
	 * Returns acquisition outcome ('acquired', 'reused', or 'replaced').
	 *
	 * @return string
	 */
	public function outcome(): string {
		return $this->outcome;
	}

	/**
	 * Returns whether an existing same-slot hold was reused.
	 *
	 * @return bool
	 */
	public function is_reused(): bool {
		return self::OUTCOME_REUSED === $this->outcome;
	}

	/**
	 * Returns whether an existing hold on another slot was atomically replaced.
	 *
	 * @return bool
	 */
	public function is_replaced(): bool {
		return self::OUTCOME_REPLACED === $this->outcome;
	}

	/**
	 * Serializes snake_case PHP DTO form without context_hash, token hash, or owner data.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return [
			'slot_id'                  => $this->slot_id,
			'hold_token'               => $this->hold_token,
			'issued_at'                => $this->issued_at_utc(),
			'expires_at'               => $this->expires_at_utc(),
			'display_expires_at_local' => $this->display_expires_at_local(),
			'site_timezone'            => $this->site_timezone,
			'outcome'                  => $this->outcome,
			'reused'                   => $this->is_reused(),
			'replaced'                 => $this->is_replaced(),
		];
	}

	/**
	 * Serializes camelCase REST output matching rest-schema.md without context_hash or owner metadata.
	 *
	 * @return array<string, mixed>
	 */
	public function to_rest_array(): array {
		return [
			'slotId'                => $this->slot_id,
			'holdId'                => $this->hold_token,
			'issuedAt'              => $this->issued_at_utc(),
			'expiresAt'             => $this->expires_at_utc(),
			'displayExpiresAtLocal' => $this->display_expires_at_local(),
			'siteTimezone'          => $this->site_timezone,
			'outcome'               => $this->outcome,
			'reused'                => $this->is_reused(),
			'replaced'              => $this->is_replaced(),
		];
	}
}
