<?php
/**
 * Safe validation exception for public REST boundary input parsing (IMP-035).
 *
 * @package MahanClinic\Booking\PublicApi\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\PublicApi\Http;

use MahanClinic\Booking\Support\SafeErrorEnvelope;
use RuntimeException;
use Throwable;

/**
 * Carries an explicit HTTP status code, safe error code, and optional non-sensitive field name.
 */
final class PublicInputValidationException extends RuntimeException {

	/**
	 * Safe machine error code.
	 *
	 * @var string
	 */
	private string $error_code;

	/**
	 * Optional failing input parameter name.
	 *
	 * @var string|null
	 */
	private ?string $field;

	/**
	 * Constructor.
	 *
	 * @param string         $message    Localized safe message.
	 * @param string         $error_code Safe machine error code.
	 * @param int            $status     HTTP status code (default 400).
	 * @param string|null    $field      Optional non-sensitive field identifier.
	 * @param Throwable|null $previous   Optional chained cause.
	 */
	public function __construct(
		string $message,
		string $error_code = 'invalid_request',
		int $status = 400,
		?string $field = null,
		?Throwable $previous = null
	) {
		parent::__construct( $message, $status, $previous );
		$this->error_code = $error_code;
		$this->field      = $field;
	}

	/**
	 * Static factory for constructing a localized safe input validation exception.
	 *
	 * @param string         $message    Localized safe message.
	 * @param string         $error_code Safe machine error code.
	 * @param int            $status     HTTP status code (default 400).
	 * @param string|null    $field      Optional non-sensitive field identifier.
	 * @param Throwable|null $previous   Optional chained cause.
	 * @return self
	 */
	public static function create(
		string $message,
		string $error_code = 'invalid_request',
		int $status = 400,
		?string $field = null,
		?Throwable $previous = null
	): self {
		return new self( $message, $error_code, $status, $field, $previous );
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
	 * Returns HTTP status code constrained to 400-599.
	 *
	 * @return int
	 */
	public function status_code(): int {
		$code = (int) $this->getCode();

		return $code >= 400 && $code <= 599 ? $code : 400;
	}

	/**
	 * Returns optional failing parameter identifier.
	 *
	 * @return string|null
	 */
	public function field(): ?string {
		return $this->field;
	}

	/**
	 * Converts this exception into a redacted SafeErrorEnvelope.
	 *
	 * @return SafeErrorEnvelope
	 */
	public function to_safe_envelope(): SafeErrorEnvelope {
		$data = null !== $this->field ? [ 'field' => $this->field ] : [];

		return SafeErrorEnvelope::make(
			$this->error_code,
			$this->getMessage(),
			$this->status_code(),
			$data
		);
	}
}
