<?php
/**
 * Exception raised when an administrator HTTP payload fails strict DTO validation (IMP-047).
 *
 * @package MahanClinic\Booking\Admin\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Http;

use InvalidArgumentException;
use Throwable;

/**
 * Signals strict administrator DTO parsing/schema failure with safe HTTP status and error code.
 */
final class AdminInputValidationException extends InvalidArgumentException {

	/**
	 * Machine error code.
	 *
	 * @var string
	 */
	private string $error_code;

	/**
	 * HTTP status code (400 or 422).
	 *
	 * @var int
	 */
	private int $status_code;

	/**
	 * Optional field identifier causing validation failure.
	 *
	 * @var string|null
	 */
	private ?string $field;

	/**
	 * Constructor.
	 *
	 * @param string         $message     Safe diagnostic message without secrets.
	 * @param string         $error_code  Machine error code.
	 * @param int            $status_code HTTP status code.
	 * @param string|null    $field       Optional invalid field key.
	 * @param Throwable|null $previous    Optional previous exception.
	 */
	public function __construct(
		string $message,
		string $error_code = 'mc_admin_invalid_input',
		int $status_code = 400,
		?string $field = null,
		?Throwable $previous = null
	) {
		parent::__construct( $message, $status_code, $previous );
		$this->error_code  = $error_code;
		$this->status_code = $status_code;
		$this->field       = $field;
	}

	/**
	 * Returns machine error code.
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
		return $this->status_code;
	}

	/**
	 * Returns optional offending field name.
	 *
	 * @return string|null
	 */
	public function field(): ?string {
		return $this->field;
	}
}
