<?php
/**
 * Safe exception for Didar adapter contract violations, invalid IDs/requests, and mock call-order errors (IMP-027).
 *
 * @package MahanClinic\Booking\Didar\Adapter
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\Adapter;

use MahanClinic\Booking\Support\Localization;
use RuntimeException;
use Throwable;

/**
 * Normalizes adapter contract errors without leaking API keys, query strings, raw Didar responses, or customer payloads.
 */
final class DidarAdapterException extends RuntimeException {

	/**
	 * Empty or malformed Didar Person/Deal ID where a non-empty ID is required.
	 *
	 * @var string
	 */
	public const CODE_INVALID_ID = 'invalid_didar_id';

	/**
	 * Invalid or unsafe adapter request DTO input or disallowed payload key.
	 *
	 * @var string
	 */
	public const CODE_INVALID_REQUEST = 'invalid_didar_request';

	/**
	 * Unapproved or unrecognized normalized result reason token.
	 *
	 * @var string
	 */
	public const CODE_INVALID_REASON = 'invalid_didar_reason';

	/**
	 * Adapter operation invoked out of required Person-resolution/Deal-creation call order.
	 *
	 * @var string
	 */
	public const CODE_CALL_ORDER_VIOLATION = 'didar_call_order_violation';

	/**
	 * MockDidarAdapter invoked without a configured scripted result for the requested step.
	 *
	 * @var string
	 */
	public const CODE_MOCK_MISCONFIGURED = 'mock_didar_adapter_misconfigured';

	/**
	 * Safe machine error code.
	 *
	 * @var string
	 */
	private string $error_code;

	/**
	 * Constructor.
	 *
	 * @param string         $message     Safe error message without secrets or raw CRM payloads.
	 * @param string         $error_code  Safe machine error code.
	 * @param int            $status_code Numeric code (default 500).
	 * @param Throwable|null $previous    Optional internal cause.
	 */
	public function __construct(
		string $message,
		string $error_code = self::CODE_INVALID_REQUEST,
		int $status_code = 500,
		?Throwable $previous = null
	) {
		parent::__construct( $message, $status_code, $previous );
		$this->error_code = $error_code;
	}

	/**
	 * Builds an exception for an empty or missing required Didar ID.
	 *
	 * @param string $label Identifier label (e.g. 'person_id' or 'deal_id').
	 * @return self
	 */
	public static function invalid_id( string $label = 'id' ): self {
		$safe_label = preg_replace( '/[^a-zA-Z0-9_]/', '', $label );
		if ( ! is_string( $safe_label ) || '' === $safe_label ) {
			$safe_label = 'id';
		}

		return new self(
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed safe identifier label only.
			sprintf( 'Didar %s must be a non-empty string.', $safe_label ),
			self::CODE_INVALID_ID,
			500
		);
	}

	/**
	 * Builds an exception for invalid adapter request data.
	 *
	 * @param string $message Safe static validation message.
	 * @return self
	 */
	public static function invalid_request( string $message ): self {
		return new self(
			$message,
			self::CODE_INVALID_REQUEST,
			400
		);
	}

	/**
	 * Builds an exception for a non-allowlisted normalized result reason.
	 *
	 * @return self
	 */
	public static function invalid_reason(): self {
		return new self(
			'Didar result reason must be an approved normalized reason constant.',
			self::CODE_INVALID_REASON,
			500
		);
	}

	/**
	 * Builds an exception when MockDidarAdapter detects an invalid call order or disallowed replay.
	 *
	 * @param string $message Safe static contract violation explanation.
	 * @return self
	 */
	public static function call_order_violation( string $message ): self {
		return new self(
			$message,
			self::CODE_CALL_ORDER_VIOLATION,
			500
		);
	}

	/**
	 * Builds an exception when MockDidarAdapter has no scripted result queued for the current step.
	 *
	 * @param string $operation Operation name.
	 * @return self
	 */
	public static function mock_misconfigured( string $operation ): self {
		$safe_op = preg_replace( '/[^a-zA-Z0-9_]/', '', $operation );
		if ( ! is_string( $safe_op ) || '' === $safe_op ) {
			$safe_op = 'operation';
		}

		return new self(
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed safe operation token only.
			sprintf( 'MockDidarAdapter has no queued result for %s.', $safe_op ),
			self::CODE_MOCK_MISCONFIGURED,
			500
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
	 * Returns safe visitor-facing localized unavailable message without exposing internal details.
	 *
	 * @return string
	 */
	public function safe_visitor_message(): string {
		return Localization::translate( 'Online appointment booking is currently unavailable.' );
	}
}
