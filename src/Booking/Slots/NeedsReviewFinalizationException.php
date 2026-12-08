<?php
/**
 * Domain exception for restricted needs_review_locked incident finalization and diagnostics (BR-028 / STATE / IMP-026).
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

use RuntimeException;
use Throwable;

/**
 * Signals capability denial, invalid target state (reopen/delete attempts), missing slot, or state conflict.
 */
final class NeedsReviewFinalizationException extends RuntimeException {

	/**
	 * Machine error codes for admin incident finalization boundaries.
	 */
	public const CODE_FORBIDDEN            = 'forbidden';
	public const CODE_NOT_FOUND            = 'slot_not_found';
	public const CODE_INVALID_INPUT        = 'invalid_input';
	public const CODE_INVALID_TARGET_STATE = 'invalid_target_state';
	public const CODE_SLOT_NOT_LOCKED      = 'slot_not_needs_review';
	public const CODE_INTERNAL_ERROR       = 'internal_error';

	/**
	 * Machine error code.
	 *
	 * @var string
	 */
	private string $error_code;

	/**
	 * Constructor.
	 *
	 * @param string         $message     Safe diagnostic message.
	 * @param int            $status_code HTTP status code.
	 * @param string         $error_code  Machine error code.
	 * @param Throwable|null $previous    Optional previous exception.
	 */
	public function __construct(
		string $message,
		int $status_code = 400,
		string $error_code = self::CODE_INVALID_INPUT,
		?Throwable $previous = null
	) {
		parent::__construct( $message, $status_code, $previous );
		$this->error_code = $error_code;
	}

	/**
	 * Returns 403 capability denial when caller lacks manage_options.
	 *
	 * @return self
	 */
	public static function forbidden(): self {
		return new self(
			'Administrator capability manage_options is required for needs-review incident actions.',
			403,
			self::CODE_FORBIDDEN
		);
	}

	/**
	 * Returns 404 when target slot does not exist or does not match expected doctor.
	 *
	 * @return self
	 */
	public static function not_found(): self {
		return new self(
			'Slot record was not found.',
			404,
			self::CODE_NOT_FOUND
		);
	}

	/**
	 * Returns 400 on malformed UUID or diagnostic input.
	 *
	 * @param string $message Safe validation error message.
	 * @return self
	 */
	public static function invalid_input( string $message ): self {
		return new self( $message, 400, self::CODE_INVALID_INPUT );
	}

	/**
	 * Returns 400 when target state attempts to reopen, release, enable, or delete instead of booked|unavailable.
	 *
	 * @return self
	 */
	public static function invalid_target_state(): self {
		return new self(
			'Needs-review incident finalization only accepts booked or unavailable; reopening or early deletion is prohibited.',
			400,
			self::CODE_INVALID_TARGET_STATE
		);
	}

	/**
	 * Returns 409 when target slot is not in needs_review_locked state.
	 *
	 * @param string $current_state Current persisted slot state.
	 * @return self
	 */
	public static function slot_not_needs_review( string $current_state ): self {
		return new self(
			sprintf(
				'Slot is in "%s" state and cannot be incident-finalized from needs_review_locked.',
				$current_state
			),
			409,
			self::CODE_SLOT_NOT_LOCKED
		);
	}

	/**
	 * Returns 500 safe internal error wrapping unexpected DB failures.
	 *
	 * @param Throwable|null $previous Optional cause.
	 * @return self
	 */
	public static function internal_error( ?Throwable $previous = null ): self {
		return new self(
			'Unable to complete needs-review incident operation.',
			500,
			self::CODE_INTERNAL_ERROR,
			$previous
		);
	}

	/**
	 * Returns machine error code.
	 *
	 * @return string
	 */
	public function error_code(): string {
		return $this->error_code;
	}
}
