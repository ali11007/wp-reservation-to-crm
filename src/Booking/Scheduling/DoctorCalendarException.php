<?php
/**
 * Exception raised on doctor calendar load/save authorization, missing target, validation, or 409 CAS conflicts (IMP-016).
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

use RuntimeException;

/**
 * Carries explicit error codes (including 409 calendar_conflict with current revisions and zero draft leaks).
 */
final class DoctorCalendarException extends RuntimeException {

	/**
	 * Machine error codes matching admin calendar contract.
	 */
	public const CODE_FORBIDDEN     = 'forbidden';
	public const CODE_NOT_FOUND     = 'doctor_not_found';
	public const CODE_CONFLICT      = 'calendar_conflict';
	public const CODE_INVALID_INPUT = 'invalid_calendar_selection';
	public const CODE_UNINITIALIZED = 'scheduling_uninitialized';
	public const CODE_MAINTENANCE   = 'scheduling_maintenance_mode';

	/**
	 * Machine error code.
	 *
	 * @var string
	 */
	private string $error_code;

	/**
	 * Current saved doctor calendar revision (when conflict occurred).
	 *
	 * @var int|null
	 */
	private ?int $current_revision;

	/**
	 * Current saved global scheduling revision (when conflict occurred).
	 *
	 * @var int|null
	 */
	private ?int $current_scheduling_revision;

	/**
	 * Constructor.
	 *
	 * @param string   $message                     Safe diagnostic message.
	 * @param int      $status_code                 HTTP status code.
	 * @param string   $error_code                  Machine error code.
	 * @param int|null $current_revision            Current doctor calendar revision if conflict.
	 * @param int|null $current_scheduling_revision Current global scheduling revision if conflict.
	 */
	public function __construct(
		string $message,
		int $status_code = 400,
		string $error_code = self::CODE_INVALID_INPUT,
		?int $current_revision = null,
		?int $current_scheduling_revision = null
	) {
		parent::__construct( $message, $status_code );
		$this->error_code                  = $error_code;
		$this->current_revision            = $current_revision;
		$this->current_scheduling_revision = $current_scheduling_revision;
	}

	/**
	 * Builds a 403 manage_options authorization failure.
	 *
	 * @return self
	 */
	public static function forbidden(): self {
		return new self(
			'Administrator capability manage_options is required.',
			403,
			self::CODE_FORBIDDEN
		);
	}

	/**
	 * Builds a 404 doctor or calendar-revision missing failure.
	 *
	 * @param string $message Diagnostic message.
	 * @return self
	 */
	public static function not_found( string $message = 'Doctor calendar was not found.' ): self {
		return new self( $message, 404, self::CODE_NOT_FOUND );
	}

	/**
	 * Builds a 409 calendar_conflict failure carrying current saved revisions and zero draft details.
	 *
	 * @param int $current_revision            Current persisted doctor calendar revision.
	 * @param int $current_scheduling_revision Current persisted global scheduling revision.
	 * @return self
	 */
	public static function conflict( int $current_revision, int $current_scheduling_revision ): self {
		return new self(
			'Doctor calendar changed concurrently. Reload the current saved calendar before saving again.',
			409,
			self::CODE_CONFLICT,
			$current_revision,
			$current_scheduling_revision
		);
	}

	/**
	 * Builds a 400 validation failure.
	 *
	 * @param string $message Diagnostic validation error.
	 * @return self
	 */
	public static function invalid_input( string $message ): self {
		return new self( $message, 400, self::CODE_INVALID_INPUT );
	}

	/**
	 * Builds a 409 uninitialized global scheduling failure.
	 *
	 * @return self
	 */
	public static function scheduling_uninitialized(): self {
		return new self(
			'Global scheduling settings must be configured before loading or saving doctor calendars.',
			409,
			self::CODE_UNINITIALIZED
		);
	}

	/**
	 * Builds a 503 maintenance-mode failure when timezone migration is in progress.
	 *
	 * @return self
	 */
	public static function maintenance_mode(): self {
		return new self(
			'Scheduling is temporarily in maintenance mode during timezone migration.',
			503,
			self::CODE_MAINTENANCE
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

	/**
	 * Returns HTTP status code.
	 *
	 * @return int
	 */
	public function status_code(): int {
		return $this->getCode() > 0 ? $this->getCode() : 400;
	}

	/**
	 * Returns current saved doctor calendar revision on 409 conflict, or null.
	 *
	 * @return int|null
	 */
	public function current_revision(): ?int {
		return $this->current_revision;
	}

	/**
	 * Returns current saved global scheduling revision on 409 conflict, or null.
	 *
	 * @return int|null
	 */
	public function current_scheduling_revision(): ?int {
		return $this->current_scheduling_revision;
	}

	/**
	 * Serializes a safe conflict payload without any customer or other-admin draft data.
	 *
	 * @return array<string, mixed>
	 */
	public function to_conflict_array(): array {
		return [
			'code'                        => $this->error_code,
			'message'                     => $this->getMessage(),
			'current_revision'            => $this->current_revision,
			'current_scheduling_revision' => $this->current_scheduling_revision,
		];
	}
}
