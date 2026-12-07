<?php
/**
 * Domain exception for global scheduling settings save, authorization, CAS conflict, and warning confirmation (IMP-015).
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

use RuntimeException;

/**
 * Signals scheduling-settings validation, authorization, conflict, or unconfirmed global-change rejection.
 */
final class SchedulingSettingsException extends RuntimeException {

	/**
	 * Machine error codes matching safe admin/API error semantics.
	 */
	public const CODE_FORBIDDEN             = 'forbidden';
	public const CODE_CONFLICT              = 'scheduling_conflict';
	public const CODE_CONFIRMATION_REQUIRED = 'global_change_confirmation_required';
	public const CODE_UNAVAILABLE           = 'scheduling_unavailable';
	public const CODE_MAINTENANCE           = 'scheduling_maintenance_mode';

	/**
	 * Machine error code.
	 *
	 * @var string
	 */
	private string $error_code;

	/**
	 * Optional impact warning attached when confirmation is required.
	 *
	 * @var GlobalSchedulingImpactWarning|null
	 */
	private ?GlobalSchedulingImpactWarning $warning;

	/**
	 * Constructor.
	 *
	 * @param string                             $message     Safe diagnostic message.
	 * @param int                                $status_code HTTP status code.
	 * @param string                             $error_code  Machine error code.
	 * @param GlobalSchedulingImpactWarning|null $warning     Optional non-sensitive impact warning.
	 */
	public function __construct(
		string $message,
		int $status_code = 400,
		string $error_code = self::CODE_UNAVAILABLE,
		?GlobalSchedulingImpactWarning $warning = null
	) {
		parent::__construct( $message, $status_code );
		$this->error_code = $error_code;
		$this->warning    = $warning;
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
	 * Builds a 409 stale-revision CAS conflict failure.
	 *
	 * @param string $message Diagnostic conflict message.
	 * @return self
	 */
	public static function conflict( string $message ): self {
		return new self( $message, 409, self::CODE_CONFLICT );
	}

	/**
	 * Builds a 409 confirmation-required failure carrying the prominent impact warning.
	 *
	 * @param GlobalSchedulingImpactWarning $warning Impact summary requiring explicit admin confirmation.
	 * @return self
	 */
	public static function confirmation_required( GlobalSchedulingImpactWarning $warning ): self {
		return new self(
			$warning->warning_message(),
			409,
			self::CODE_CONFIRMATION_REQUIRED,
			$warning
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
	 * Returns HTTP status code mapped to this error.
	 *
	 * @return int
	 */
	public function status_code(): int {
		return $this->getCode() > 0 ? $this->getCode() : 400;
	}

	/**
	 * Returns optional attached warning when global confirmation is required.
	 *
	 * @return GlobalSchedulingImpactWarning|null
	 */
	public function warning(): ?GlobalSchedulingImpactWarning {
		return $this->warning;
	}
}
