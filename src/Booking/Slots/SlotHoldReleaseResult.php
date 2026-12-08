<?php
/**
 * Safe outcome DTO for exact slot-hold release (cancel / selection change / stale-token safety) (HOLD / IMP-023).
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

/**
 * Exposes safe release status without leaking context hashes, hold tokens, or owner details.
 */
final class SlotHoldReleaseResult {

	/**
	 * Explicit in-flow booking cancellation.
	 *
	 * @var string
	 */
	public const REASON_CANCEL = 'cancel';

	/**
	 * Visitor changed selected service before submitting.
	 *
	 * @var string
	 */
	public const REASON_CHANGE_SERVICE = 'change_service';

	/**
	 * Visitor changed selected doctor before submitting.
	 *
	 * @var string
	 */
	public const REASON_CHANGE_DOCTOR = 'change_doctor';

	/**
	 * Visitor changed selected date before submitting.
	 *
	 * @var string
	 */
	public const REASON_CHANGE_DATE = 'change_date';

	/**
	 * Visitor cleared or changed slot selection before submitting.
	 *
	 * @var string
	 */
	public const REASON_CHANGE_SELECTION = 'change_selection';

	/**
	 * Allowlisted release trigger reasons.
	 *
	 * @var string[]
	 */
	public const ALLOWED_REASONS = [
		self::REASON_CANCEL,
		self::REASON_CHANGE_SERVICE,
		self::REASON_CHANGE_DOCTOR,
		self::REASON_CHANGE_DATE,
		self::REASON_CHANGE_SELECTION,
	];

	/**
	 * Whether a matching hold row was deleted.
	 *
	 * @var bool
	 */
	private bool $released;

	/**
	 * Canonical slot UUID string targeted by the release request.
	 *
	 * @var string
	 */
	private string $slot_id;

	/**
	 * Allowlisted release reason ('cancel' or 'change_*').
	 *
	 * @var string
	 */
	private string $reason;

	/**
	 * Constructor.
	 *
	 * @param bool   $released Whether a matching hold row was deleted.
	 * @param string $slot_id  Canonical slot UUID string.
	 * @param string $reason   Release trigger reason.
	 */
	private function __construct( bool $released, string $slot_id, string $reason ) {
		$this->released = $released;
		$this->slot_id  = $slot_id;
		$this->reason   = $reason;
	}

	/**
	 * Builds a released result when the exact slot+context+token row was deleted.
	 *
	 * @param string $slot_id Canonical slot UUID string.
	 * @param string $reason  Allowlisted release trigger reason.
	 * @return self
	 */
	public static function released( string $slot_id, string $reason = self::REASON_CANCEL ): self {
		return new self( true, $slot_id, $reason );
	}

	/**
	 * Builds a no-op result when no matching slot+context+token row existed (including stale release tokens).
	 *
	 * @param string $slot_id Canonical slot UUID string.
	 * @param string $reason  Allowlisted release trigger reason.
	 * @return self
	 */
	public static function not_released( string $slot_id, string $reason = self::REASON_CANCEL ): self {
		return new self( false, $slot_id, $reason );
	}

	/**
	 * Returns whether an exact matching hold row was deleted.
	 *
	 * @return bool
	 */
	public function is_released(): bool {
		return $this->released;
	}

	/**
	 * Returns canonical slot UUID string.
	 *
	 * @return string
	 */
	public function slot_id(): string {
		return $this->slot_id;
	}

	/**
	 * Returns release trigger reason.
	 *
	 * @return string
	 */
	public function reason(): string {
		return $this->reason;
	}

	/**
	 * Serializes snake_case PHP DTO form without context/token secrets.
	 *
	 * @return array{released:bool,slot_id:string,reason:string}
	 */
	public function to_array(): array {
		return [
			'released' => $this->released,
			'slot_id'  => $this->slot_id,
			'reason'   => $this->reason,
		];
	}

	/**
	 * Serializes camelCase REST output without context/token secrets.
	 *
	 * @return array{released:bool,slotId:string,reason:string}
	 */
	public function to_rest_array(): array {
		return [
			'released' => $this->released,
			'slotId'   => $this->slot_id,
			'reason'   => $this->reason,
		];
	}
}
