<?php
/**
 * Domain exception for catalog impact warnings, confirmation gates, missing records, and commit-lease blocks (IMP-020).
 *
 * @package MahanClinic\Booking\Booking\Catalog
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Catalog;

use RuntimeException;
use Throwable;

/**
 * Signals authorization, validation, missing-entity, commit-lease conflict, or unconfirmed catalog impact.
 */
final class CatalogImpactException extends RuntimeException {

	/**
	 * Machine error codes for admin boundaries.
	 */
	public const CODE_FORBIDDEN                   = 'forbidden';
	public const CODE_NOT_FOUND                   = 'not_found';
	public const CODE_INVALID_INPUT               = 'invalid_input';
	public const CODE_CONFIRMATION_REQUIRED       = 'catalog_impact_confirmation_required';
	public const CODE_BOOKING_IN_PROGRESS_BLOCKED = 'booking_in_progress_blocked';

	/**
	 * Machine error code.
	 *
	 * @var string
	 */
	private string $error_code;

	/**
	 * Optional non-sensitive impact warning attached when confirmation or blocking applies.
	 *
	 * @var CatalogImpactWarning|null
	 */
	private ?CatalogImpactWarning $warning;

	/**
	 * Constructor.
	 *
	 * @param string                    $message     Safe diagnostic message.
	 * @param int                       $status_code HTTP status code.
	 * @param string                    $error_code  Machine error code.
	 * @param CatalogImpactWarning|null $warning     Optional non-sensitive impact warning.
	 * @param Throwable|null            $previous    Optional previous exception.
	 */
	public function __construct(
		string $message,
		int $status_code = 400,
		string $error_code = self::CODE_INVALID_INPUT,
		?CatalogImpactWarning $warning = null,
		?Throwable $previous = null
	) {
		parent::__construct( $message, $status_code, $previous );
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
	 * Builds a 404 missing doctor/service failure.
	 *
	 * @param string $message Safe message.
	 * @return self
	 */
	public static function not_found( string $message ): self {
		return new self( $message, 404, self::CODE_NOT_FOUND );
	}

	/**
	 * Builds a 400 invalid input failure.
	 *
	 * @param string         $message  Safe message.
	 * @param Throwable|null $previous Optional previous exception.
	 * @return self
	 */
	public static function invalid_input( string $message, ?Throwable $previous = null ): self {
		return new self( $message, 400, self::CODE_INVALID_INPUT, null, $previous );
	}

	/**
	 * Builds a 409 confirmation-required failure carrying a non-sensitive CatalogImpactWarning.
	 *
	 * @param CatalogImpactWarning $warning Impact warning requiring administrator confirmation.
	 * @return self
	 */
	public static function confirmation_required( CatalogImpactWarning $warning ): self {
		return new self(
			$warning->warning_message(),
			409,
			self::CODE_CONFIRMATION_REQUIRED,
			$warning
		);
	}

	/**
	 * Builds a 409 blocked failure when an active booking_in_progress commit lease prevents doctor deletion.
	 *
	 * @param CatalogImpactWarning|null $warning Optional impact warning snapshot.
	 * @return self
	 */
	public static function booking_in_progress_blocked( ?CatalogImpactWarning $warning = null ): self {
		return new self(
			'Cannot delete doctor while a booking commit lease is in progress.',
			409,
			self::CODE_BOOKING_IN_PROGRESS_BLOCKED,
			$warning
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
	 * Returns attached non-sensitive impact warning when present.
	 *
	 * @return CatalogImpactWarning|null
	 */
	public function warning(): ?CatalogImpactWarning {
		return $this->warning;
	}
}
