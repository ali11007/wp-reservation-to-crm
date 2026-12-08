<?php
/**
 * Exception raised when public availability cannot be queried due to gating, invalid IDs, or ineligibility (IMP-021).
 *
 * @package MahanClinic\Booking\Booking\Availability
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Availability;

use MahanClinic\Booking\Support\Localization;
use MahanClinic\Booking\Support\SafeErrorEnvelope;
use RuntimeException;

/**
 * Normalizes public availability failures into safe, secret-free error codes and localized envelopes.
 */
final class PublicAvailabilityException extends RuntimeException {

	/**
	 * Integration disabled, incomplete, or missing required compatible Didar mappings.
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
	 * Selected doctor is missing, inactive, or not assigned to the selected active service.
	 *
	 * @var string
	 */
	public const CODE_DOCTOR_NOT_ELIGIBLE = 'doctor_not_eligible';

	/**
	 * Unexpected database clock or internal query error.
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
	 * @param string $message     Safe localized diagnostic message.
	 * @param int    $status_code HTTP status code.
	 * @param string $error_code  Machine error code.
	 */
	public function __construct( string $message, int $status_code = 400, string $error_code = self::CODE_BOOKING_UNAVAILABLE ) {
		parent::__construct( $message, $status_code );
		$this->error_code = $error_code;
	}

	/**
	 * Builds a 503 failure when Didar integration readiness is disabled or incomplete.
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
	 * Builds a 503 failure when scheduling maintenance mode is active.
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
	 * Builds a 503 failure when global scheduling settings have not been initialized.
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
	 * Builds a 400 failure for a malformed doctor UUID.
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
	 * Builds a 400 failure for a malformed service UUID.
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
	 * Builds a 404 failure when doctor is missing, inactive, or ineligible for the selected service.
	 *
	 * @return self
	 */
	public static function doctor_not_eligible(): self {
		return new self(
			Localization::translate( 'The selected doctor is not available for booking.' ),
			404,
			self::CODE_DOCTOR_NOT_ELIGIBLE
		);
	}

	/**
	 * Builds a 500 failure for unexpected internal clock errors without leaking internals.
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
	 * Converts this exception into a safe, secret-free REST error envelope.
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
