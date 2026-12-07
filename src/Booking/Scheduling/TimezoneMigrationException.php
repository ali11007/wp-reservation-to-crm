<?php
/**
 * Domain exception for controlled timezone preview, mismatch validation, blocking states, and migration failures (TZ §4 / IMP-018).
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

use RuntimeException;
use Throwable;

/**
 * Signals timezone migration authorization, confirmation, in-progress blocking, CAS conflict, or rollback failure.
 */
final class TimezoneMigrationException extends RuntimeException {

	/**
	 * Machine error codes matching safe admin/API error semantics.
	 */
	public const CODE_FORBIDDEN             = 'forbidden';
	public const CODE_UNINITIALIZED         = 'scheduling_uninitialized';
	public const CODE_NO_MISMATCH           = 'no_timezone_mismatch';
	public const CODE_CONFIRMATION_REQUIRED = 'timezone_migration_confirmation_required';
	public const CODE_BLOCKED_IN_PROGRESS   = 'migration_blocked_booking_in_progress';
	public const CODE_CONFLICT              = 'scheduling_conflict';
	public const CODE_MIGRATION_FAILED      = 'timezone_migration_failed';

	/**
	 * Machine error code.
	 *
	 * @var string
	 */
	private string $error_code;

	/**
	 * Optional non-sensitive preview attached when confirmation or blocking is reported.
	 *
	 * @var TimezoneMigrationPreview|null
	 */
	private ?TimezoneMigrationPreview $preview;

	/**
	 * Constructor.
	 *
	 * @param string                        $message     Safe diagnostic message.
	 * @param int                           $status_code HTTP status code.
	 * @param string                        $error_code  Machine error code.
	 * @param TimezoneMigrationPreview|null $preview     Optional non-sensitive migration preview.
	 * @param Throwable|null                $previous    Optional previous exception.
	 */
	public function __construct(
		string $message,
		int $status_code = 409,
		string $error_code = self::CODE_MIGRATION_FAILED,
		?TimezoneMigrationPreview $preview = null,
		?Throwable $previous = null
	) {
		parent::__construct( $message, $status_code, $previous );
		$this->error_code = $error_code;
		$this->preview    = $preview;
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
	 * Builds a 409 uninitialized scheduling settings failure.
	 *
	 * @return self
	 */
	public static function scheduling_uninitialized(): self {
		return new self(
			'Global scheduling settings must be initialized before previewing or migrating timezones.',
			409,
			self::CODE_UNINITIALIZED
		);
	}

	/**
	 * Builds a 409 failure when WordPress timezone already matches the stored mirror.
	 *
	 * @return self
	 */
	public static function no_mismatch(): self {
		return new self(
			'WordPress site timezone already matches the scheduling mirror; no migration is required.',
			409,
			self::CODE_NO_MISMATCH
		);
	}

	/**
	 * Builds a 409 failure when controlled timezone migration is invoked without explicit preview confirmation.
	 *
	 * @param TimezoneMigrationPreview $preview Non-sensitive migration preview requiring confirmation.
	 * @return self
	 */
	public static function confirmation_required( TimezoneMigrationPreview $preview ): self {
		return new self(
			$preview->warning_summary(),
			409,
			self::CODE_CONFIRMATION_REQUIRED,
			$preview
		);
	}

	/**
	 * Builds a 409 failure when active booking_in_progress leases block timezone migration (TZ-20).
	 *
	 * @param int                           $in_progress_count Number of active booking_in_progress slots.
	 * @param TimezoneMigrationPreview|null $preview           Optional non-sensitive migration preview.
	 * @return self
	 */
	public static function blocked_by_in_progress( int $in_progress_count, ?TimezoneMigrationPreview $preview = null ): self {
		return new self(
			sprintf(
				'Timezone migration is blocked while %d slot(s) are in booking_in_progress state. Wait for worker finalization or commit-lease recovery before retrying.',
				$in_progress_count
			),
			409,
			self::CODE_BLOCKED_IN_PROGRESS,
			$preview
		);
	}

	/**
	 * Builds a 409 global scheduling revision CAS conflict failure.
	 *
	 * @return self
	 */
	public static function conflict(): self {
		return new self(
			'Global scheduling settings changed concurrently. Reload the timezone migration preview before retrying.',
			409,
			self::CODE_CONFLICT
		);
	}

	/**
	 * Builds a 500 failure when migration validation or persistence fails and rolls back.
	 *
	 * @param string         $message  Safe diagnostic error message.
	 * @param Throwable|null $previous Optional underlying exception.
	 * @return self
	 */
	public static function migration_failed( string $message, ?Throwable $previous = null ): self {
		return new self(
			$message,
			500,
			self::CODE_MIGRATION_FAILED,
			null,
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

	/**
	 * Returns HTTP status code.
	 *
	 * @return int
	 */
	public function status_code(): int {
		return $this->getCode() > 0 ? $this->getCode() : 409;
	}

	/**
	 * Returns optional attached non-sensitive migration preview.
	 *
	 * @return TimezoneMigrationPreview|null
	 */
	public function preview(): ?TimezoneMigrationPreview {
		return $this->preview;
	}
}
