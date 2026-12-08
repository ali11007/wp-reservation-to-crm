<?php
/**
 * Normalized public availability slot cell normalized strictly to selectable or disabled (API / REST schema / IMP-021).
 *
 * @package MahanClinic\Booking\Booking\Availability
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Availability;

use InvalidArgumentException;
use MahanClinic\Booking\Booking\Scheduling\GridSlotCandidate;
use MahanClinic\Booking\Support\Uuid;

/**
 * Represents one public grid slot without hold owner, disabled reason, persisted state, draft, or CRM data.
 */
final class PublicAvailabilitySlotItem {

	/**
	 * Normalized selectable status.
	 *
	 * @var string
	 */
	public const STATUS_SELECTABLE = 'selectable';

	/**
	 * Normalized disabled status covering unconfigured, unavailable, held, in-progress, booked, locked, and past-today.
	 *
	 * @var string
	 */
	public const STATUS_DISABLED = 'disabled';

	/**
	 * Canonical slot UUID when selectable; always null when disabled so disabled reasons are indistinguishable.
	 *
	 * @var string|null
	 */
	private ?string $slot_id;

	/**
	 * Gregorian site-local date (YYYY-MM-DD).
	 *
	 * @var string
	 */
	private string $local_date;

	/**
	 * 24-hour site-local start time (HH:mm).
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
	 * Explicit RFC 3339 UTC start instant with trailing Z.
	 *
	 * @var string
	 */
	private string $starts_at_utc;

	/**
	 * Explicit RFC 3339 UTC end instant with trailing Z.
	 *
	 * @var string
	 */
	private string $ends_at_utc;

	/**
	 * Normalized public status ('selectable' or 'disabled').
	 *
	 * @var string
	 */
	private string $status;

	/**
	 * Boolean selectability flag matching status.
	 *
	 * @var bool
	 */
	private bool $selectable;

	/**
	 * Constructor.
	 *
	 * @param string|null $slot_id          Canonical slot UUID when selectable, otherwise null.
	 * @param string      $local_date       Gregorian YYYY-MM-DD local date.
	 * @param string      $local_start_time 24-hour HH:mm local start time.
	 * @param string      $site_timezone    Validated IANA timezone identifier.
	 * @param string      $starts_at_utc    Explicit RFC 3339 UTC start instant.
	 * @param string      $ends_at_utc      Explicit RFC 3339 UTC end instant.
	 * @param string      $status           Normalized status ('selectable' or 'disabled').
	 * @param bool        $selectable       Whether slot is selectable.
	 */
	private function __construct(
		?string $slot_id,
		string $local_date,
		string $local_start_time,
		string $site_timezone,
		string $starts_at_utc,
		string $ends_at_utc,
		string $status,
		bool $selectable
	) {
		$this->slot_id          = $slot_id;
		$this->local_date       = $local_date;
		$this->local_start_time = $local_start_time;
		$this->site_timezone    = $site_timezone;
		$this->starts_at_utc    = $starts_at_utc;
		$this->ends_at_utc      = $ends_at_utc;
		$this->status           = $status;
		$this->selectable       = $selectable;
	}

	/**
	 * Creates a selectable public slot item for an available, future, unheld persisted slot.
	 *
	 * @param string            $slot_id   Canonical slot UUID string.
	 * @param GridSlotCandidate $candidate Validated grid candidate.
	 * @return self
	 * @throws InvalidArgumentException When slot_id is not a canonical UUID string.
	 */
	public static function selectable( string $slot_id, GridSlotCandidate $candidate ): self {
		$normalized_uuid = Uuid::normalize( $slot_id );

		return new self(
			$normalized_uuid,
			$candidate->local_date(),
			$candidate->local_time_hm(),
			$candidate->site_timezone(),
			$candidate->api_starts_at_utc(),
			$candidate->api_ends_at_utc(),
			self::STATUS_SELECTABLE,
			true
		);
	}

	/**
	 * Creates a normalized disabled slot item with null slot_id and zero reason/state leakage.
	 *
	 * @param GridSlotCandidate $candidate Validated grid candidate.
	 * @return self
	 */
	public static function disabled( GridSlotCandidate $candidate ): self {
		return new self(
			null,
			$candidate->local_date(),
			$candidate->local_time_hm(),
			$candidate->site_timezone(),
			$candidate->api_starts_at_utc(),
			$candidate->api_ends_at_utc(),
			self::STATUS_DISABLED,
			false
		);
	}

	/**
	 * Returns canonical slot UUID when selectable, or null when disabled.
	 *
	 * @return string|null
	 */
	public function slot_id(): ?string {
		return $this->slot_id;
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
	 * Returns 24-hour site-local start time (HH:mm).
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
	 * Returns explicit RFC 3339 UTC start instant with trailing Z.
	 *
	 * @return string
	 */
	public function starts_at_utc(): string {
		return $this->starts_at_utc;
	}

	/**
	 * Returns explicit RFC 3339 UTC end instant with trailing Z.
	 *
	 * @return string
	 */
	public function ends_at_utc(): string {
		return $this->ends_at_utc;
	}

	/**
	 * Returns normalized status ('selectable' or 'disabled').
	 *
	 * @return string
	 */
	public function status(): string {
		return $this->status;
	}

	/**
	 * Returns whether the slot is selectable.
	 *
	 * @return bool
	 */
	public function is_selectable(): bool {
		return $this->selectable;
	}

	/**
	 * Serializes slot item in snake_case PHP DTO form with zero hold/reason/draft/CRM metadata.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return [
			'slot_id'          => $this->slot_id,
			'local_date'       => $this->local_date,
			'local_start_time' => $this->local_start_time,
			'site_timezone'    => $this->site_timezone,
			'starts_at'        => $this->starts_at_utc,
			'ends_at'          => $this->ends_at_utc,
			'status'           => $this->status,
			'selectable'       => $this->selectable,
		];
	}

	/**
	 * Serializes slot item matching the camelCase REST schema contract (rest-schema.md).
	 *
	 * @return array<string, mixed>
	 */
	public function to_rest_array(): array {
		return [
			'slotId'         => $this->slot_id,
			'localDate'      => $this->local_date,
			'localStartTime' => $this->local_start_time,
			'siteTimezone'   => $this->site_timezone,
			'startsAt'       => $this->starts_at_utc,
			'endsAt'         => $this->ends_at_utc,
			'status'         => $this->status,
			'selectable'     => $this->selectable,
		];
	}
}
