<?php
/**
 * Safe exception for public booking details validation, eligibility, terms, and CAPTCHA failures (IMP-036).
 *
 * @package MahanClinic\Booking\Booking\Validation
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Validation;

use MahanClinic\Booking\Support\Localization;
use MahanClinic\Booking\Support\SafeErrorEnvelope;
use RuntimeException;
use Throwable;

/**
 * Normalizes public form validation and CAPTCHA errors into secret-free SafeErrorEnvelopes without customer PII.
 */
final class PublicBookingValidationException extends RuntimeException {

	/**
	 * Field/eligibility/terms validation error code (HTTP 400).
	 *
	 * @var string
	 */
	public const CODE_VALIDATION_ERROR = 'validation_error';

	/**
	 * Invalid, expired, or replayed CAPTCHA code (HTTP 400).
	 *
	 * @var string
	 */
	public const CODE_CAPTCHA_INVALID = 'captcha_invalid';

	/**
	 * Selected service is inactive or unconfigured for booking (HTTP 409).
	 *
	 * @var string
	 */
	public const CODE_SERVICE_UNAVAILABLE = 'slot_unavailable';

	/**
	 * Safe machine error code.
	 *
	 * @var string
	 */
	private string $error_code;

	/**
	 * Safe localized field-level error messages keyed by canonical field identifier (never values).
	 *
	 * @var array<string, string>
	 */
	private array $field_errors;

	/**
	 * Constructor.
	 *
	 * @param string                $message      Safe localized summary message.
	 * @param string                $error_code   One of CODE_*.
	 * @param int                   $status_code  HTTP status code (400 or 409).
	 * @param array<string, string> $field_errors Field-keyed safe error messages.
	 * @param Throwable|null        $previous     Optional cause.
	 */
	public function __construct(
		string $message,
		string $error_code = self::CODE_VALIDATION_ERROR,
		int $status_code = 400,
		array $field_errors = [],
		?Throwable $previous = null
	) {
		parent::__construct( $message, $status_code, $previous );
		$this->error_code   = $error_code;
		$this->field_errors = $field_errors;
	}

	/**
	 * Builds a 400 validation_error exception carrying safe field-level messages.
	 *
	 * @param array<string, string> $field_errors Map of field key => localized message.
	 * @param string|null           $message      Optional summary override.
	 * @return self
	 */
	public static function validation_error( array $field_errors, ?string $message = null ): self {
		$summary = null !== $message && '' !== trim( $message )
			? $message
			: Localization::translate( 'Please correct the highlighted booking details.' );

		return new self(
			$summary,
			self::CODE_VALIDATION_ERROR,
			400,
			$field_errors
		);
	}

	/**
	 * Builds a 400 captcha_invalid exception from a CAPTCHA verification failure.
	 *
	 * @param string|null $message Optional safe localized override.
	 * @return self
	 */
	public static function captcha_invalid( ?string $message = null ): self {
		$summary = null !== $message && '' !== trim( $message )
			? $message
			: Localization::translate( 'Security verification code is invalid or expired.' );

		return new self(
			$summary,
			self::CODE_CAPTCHA_INVALID,
			400,
			[
				'captcha' => $summary,
			]
		);
	}

	/**
	 * Builds a 409 error when the selected service is inactive or ineligible for booking.
	 *
	 * @return self
	 */
	public static function service_unavailable(): self {
		return new self(
			Localization::translate( 'The selected service is currently unavailable.' ),
			self::CODE_SERVICE_UNAVAILABLE,
			409,
			[
				'service_id' => Localization::translate( 'The selected service is currently unavailable.' ),
			]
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
	 * Returns safe field-level error messages keyed by field name.
	 *
	 * @return array<string, string>
	 */
	public function field_errors(): array {
		return $this->field_errors;
	}

	/**
	 * Returns HTTP status code (400-599).
	 *
	 * @return int
	 */
	public function status_code(): int {
		$code = $this->getCode();

		return $code >= 400 && $code <= 599 ? $code : 400;
	}

	/**
	 * Converts this exception into a secret-free SafeErrorEnvelope.
	 *
	 * @return SafeErrorEnvelope
	 */
	public function to_safe_envelope(): SafeErrorEnvelope {
		return SafeErrorEnvelope::make(
			$this->error_code,
			$this->getMessage(),
			$this->status_code(),
			[] === $this->field_errors ? [] : [ 'fields' => $this->field_errors ]
		);
	}
}
