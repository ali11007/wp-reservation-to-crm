<?php
/**
 * Safe exception for atomic hold acquisition, reuse, replacement, and gating failures (HOLD / IMP-022).
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

use MahanClinic\Booking\Support\Localization;
use MahanClinic\Booking\Support\SafeErrorEnvelope;
use RuntimeException;

/**
 * Normalizes hold-acquisition failures into safe, secret-free machine codes and localized envelopes.
 */
final class SlotHoldException extends RuntimeException {

	/**
	 * Requested slot is unavailable, past, off-grid, inactive, or validly held by another context.
	 *
	 * @var string
	 */
	public const CODE_SLOT_UNAVAILABLE = 'slot_unavailable';

	/**
	 * Context owns an unexpired hold, but claimed hold token is missing or mismatches.
	 *
	 * @var string
	 */
	public const CODE_HOLD_INVALID = 'hold_invalid';

	/**
	 * Context hold expired before replacement could complete.
	 *
	 * @var string
	 */
	public const CODE_HOLD_EXPIRED = 'hold_expired';

	/**
	 * Deadlock retry exhausted or lock wait timeout requiring a safe client retry.
	 *
	 * @var string
	 */
	public const CODE_RETRY = 'retry';

	/**
	 * Didar integration disabled, incomplete, or missing required field maps.
	 *
	 * @var string
	 */
	public const CODE_BOOKING_UNAVAILABLE = 'booking_unavailable';

	/**
	 * Controlled timezone migration maintenance mode is active.
	 *
	 * @var string
	 */
	public const CODE_MAINTENANCE = 'scheduling_maintenance_mode';

	/**
	 * Global scheduling settings have not been initialized.
	 *
	 * @var string
	 */
	public const CODE_UNINITIALIZED = 'scheduling_uninitialized';

	/**
	 * Malformed slot UUID input.
	 *
	 * @var string
	 */
	public const CODE_INVALID_SLOT_ID = 'invalid_slot_id';

	/**
	 * Malformed doctor UUID input.
	 *
	 * @var string
	 */
	public const CODE_INVALID_DOCTOR_ID = 'invalid_doctor_id';

	/**
	 * Malformed service UUID input.
	 *
	 * @var string
	 */
	public const CODE_INVALID_SERVICE_ID = 'invalid_service_id';

	/**
	 * Unexpected internal or database clock failure.
	 *
	 * @var string
	 */
	public const CODE_INTERNAL_ERROR = 'internal_error';

	/**
	 * Safe machine error code.
	 *
	 * @var string
	 */
	private string $error_code;

	/**
	 * Constructor.
	 *
	 * @param string $message     Safe localized message.
	 * @param int    $status_code HTTP status code.
	 * @param string $error_code  Machine error code.
	 */
	public function __construct( string $message, int $status_code = 409, string $error_code = self::CODE_SLOT_UNAVAILABLE ) {
		parent::__construct( $message, $status_code );
		$this->error_code = $error_code;
	}

	/**
	 * Builds a 409 slot_unavailable failure.
	 *
	 * @return self
	 */
	public static function slot_unavailable(): self {
		return new self(
			Localization::translate( 'This appointment slot is no longer available. Please choose another time.' ),
			409,
			self::CODE_SLOT_UNAVAILABLE
		);
	}

	/**
	 * Builds a 409 hold_invalid failure when an unexpired context hold lacks a matching claimed token.
	 *
	 * @return self
	 */
	public static function hold_invalid(): self {
		return new self(
			Localization::translate( 'Your selected time reservation is no longer valid. Please select a slot again.' ),
			409,
			self::CODE_HOLD_INVALID
		);
	}

	/**
	 * Builds a 409 hold_expired failure when a hold expires before replacement completes.
	 *
	 * @return self
	 */
	public static function hold_expired(): self {
		return new self(
			Localization::translate( 'Your time reservation has expired. Please select a slot again.' ),
			409,
			self::CODE_HOLD_EXPIRED
		);
	}

	/**
	 * Builds a 503 retry failure when single deadlock retry is exhausted.
	 *
	 * @return self
	 */
	public static function retry(): self {
		return new self(
			Localization::translate( 'Please try selecting the appointment slot again.' ),
			503,
			self::CODE_RETRY
		);
	}

	/**
	 * Builds a 503 booking_unavailable failure when integration readiness fails.
	 *
	 * @return self
	 */
	public static function booking_unavailable(): self {
		return new self(
			Localization::translate( 'Online appointment booking is currently unavailable.' ),
			503,
			self::CODE_BOOKING_UNAVAILABLE
		);
	}

	/**
	 * Builds a 503 maintenance-mode failure.
	 *
	 * @return self
	 */
	public static function maintenance_mode(): self {
		return new self(
			Localization::translate( 'Appointment scheduling is temporarily unavailable.' ),
			503,
			self::CODE_MAINTENANCE
		);
	}

	/**
	 * Builds a 503 uninitialized-scheduling failure.
	 *
	 * @return self
	 */
	public static function scheduling_uninitialized(): self {
		return new self(
			Localization::translate( 'Online appointment booking is currently unavailable.' ),
			503,
			self::CODE_UNINITIALIZED
		);
	}

	/**
	 * Builds a 400 invalid_slot_id failure.
	 *
	 * @return self
	 */
	public static function invalid_slot_id(): self {
		return new self(
			Localization::translate( 'Invalid appointment slot selection.' ),
			400,
			self::CODE_INVALID_SLOT_ID
		);
	}

	/**
	 * Builds a 400 invalid_doctor_id failure.
	 *
	 * @return self
	 */
	public static function invalid_doctor_id(): self {
		return new self(
			Localization::translate( 'Invalid doctor selection.' ),
			400,
			self::CODE_INVALID_DOCTOR_ID
		);
	}

	/**
	 * Builds a 400 invalid_service_id failure.
	 *
	 * @return self
	 */
	public static function invalid_service_id(): self {
		return new self(
			Localization::translate( 'Invalid service selection.' ),
			400,
			self::CODE_INVALID_SERVICE_ID
		);
	}

	/**
	 * Builds a 500 internal_error failure without exposing raw SQL or internals.
	 *
	 * @return self
	 */
	public static function internal_error(): self {
		return new self(
			Localization::translate( 'An internal error occurred. Please try again.' ),
			500,
			self::CODE_INTERNAL_ERROR
		);
	}

	/**
	 * Returns safe machine error code.
	 *
	 * @return string
	 */
	public function error_code(): string {
		return $this->error_code;
	}

	/**
	 * Returns HTTP status code.
	 *
	 * @return int
	 */
	public function status_code(): int {
		$code = $this->getCode();

		return $code >= 400 && $code <= 599 ? $code : 500;
	}

	/**
	 * Converts this exception into a secret-free REST error envelope.
	 *
	 * @return SafeErrorEnvelope
	 */
	public function to_safe_envelope(): SafeErrorEnvelope {
		return SafeErrorEnvelope::make(
			$this->error_code,
			$this->getMessage(),
			$this->status_code()
		);
	}
}
