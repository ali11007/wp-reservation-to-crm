<?php
/**
 * Safe exception for booking commit lease acquisition, finalization, and failure release (HOLD / STATE / IMP-024).
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

use MahanClinic\Booking\Support\Localization;
use MahanClinic\Booking\Support\SafeErrorEnvelope;
use RuntimeException;
use Throwable;

/**
 * Normalizes commit-lease and local-outcome errors into safe public/internal error codes without secret or CRM leaks.
 */
final class BookingCommitException extends RuntimeException {

	/**
	 * Slot is unavailable, locked, booked, past, off-grid, or held by another visitor.
	 *
	 * @var string
	 */
	public const CODE_SLOT_UNAVAILABLE = 'slot_unavailable';

	/**
	 * Caller's hold expired, was invalidated, or token/context did not match.
	 *
	 * @var string
	 */
	public const CODE_HOLD_EXPIRED = 'hold_expired';

	/**
	 * Malformed UUID or missing/empty input identifier.
	 *
	 * @var string
	 */
	public const CODE_VALIDATION_ERROR = 'validation_error';

	/**
	 * Didar integration disabled, incomplete, or missing required fixed field mappings.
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
	 * Global scheduling settings are uninitialized.
	 *
	 * @var string
	 */
	public const CODE_UNINITIALIZED = 'scheduling_uninitialized';

	/**
	 * Supplied commit lease token does not match or slot is no longer booking_in_progress (e.g. needs_review_locked).
	 *
	 * @var string
	 */
	public const CODE_COMMIT_MISMATCH = 'commit_lease_mismatch';

	/**
	 * Database persistence failed while finalizing or releasing a committed lease (leaving booking_in_progress unavailable).
	 *
	 * @var string
	 */
	public const CODE_FINAL_PERSISTENCE_FAILED = 'final_persistence_failed';

	/**
	 * Unexpected internal error without exposing SQL or stack details.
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
	 * @param string         $message     Safe localized message.
	 * @param int            $status_code HTTP status code.
	 * @param string         $error_code  Safe machine error code.
	 * @param Throwable|null $previous    Optional internal exception cause.
	 */
	public function __construct(
		string $message,
		int $status_code = 409,
		string $error_code = self::CODE_SLOT_UNAVAILABLE,
		?Throwable $previous = null
	) {
		parent::__construct( $message, $status_code, $previous );
		$this->error_code = $error_code;
	}

	/**
	 * Builds a 409 slot_unavailable exception.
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
	 * Builds a 409 hold_expired exception.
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
	 * Builds a 400 validation_error exception.
	 *
	 * @param string|null $message Optional localized override.
	 * @return self
	 */
	public static function validation_error( ?string $message = null ): self {
		return new self(
			null !== $message && '' !== trim( $message )
				? $message
				: Localization::translate( 'Invalid booking selection.' ),
			400,
			self::CODE_VALIDATION_ERROR
		);
	}

	/**
	 * Builds a 503 booking_unavailable exception when integration readiness is unhealthy.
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
	 * Builds a 503 scheduling_maintenance_mode exception.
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
	 * Builds a 503 scheduling_uninitialized exception.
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
	 * Builds a 409 commit_lease_mismatch exception when token/state does not match an active commit lease.
	 *
	 * @return self
	 */
	public static function commit_mismatch(): self {
		return new self(
			Localization::translate( 'The booking commit lease is missing, expired, or mismatched.' ),
			409,
			self::CODE_COMMIT_MISMATCH
		);
	}

	/**
	 * Builds a 500 final_persistence_failed exception when final local update fails (leaving booking_in_progress unavailable).
	 *
	 * @param Throwable|null $previous Optional internal cause.
	 * @return self
	 */
	public static function final_persistence_failed( ?Throwable $previous = null ): self {
		return new self(
			Localization::translate( 'Unable to persist final booking state locally.' ),
			500,
			self::CODE_FINAL_PERSISTENCE_FAILED,
			$previous
		);
	}

	/**
	 * Builds a 500 internal_error exception without exposing internal diagnostics.
	 *
	 * @param Throwable|null $previous Optional internal cause.
	 * @return self
	 */
	public static function internal_error( ?Throwable $previous = null ): self {
		return new self(
			Localization::translate( 'An internal error occurred. Please try again.' ),
			500,
			self::CODE_INTERNAL_ERROR,
			$previous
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
