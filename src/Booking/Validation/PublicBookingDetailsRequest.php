<?php
/**
 * Validated ephemeral public booking details DTO (BR-015 / BR-016 / FR-008 / FR-009 / SEC-004 / IMP-036).
 *
 * @package MahanClinic\Booking\Booking\Validation
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Validation;

use MahanClinic\Booking\Didar\Deal\DealBookingInput;
use MahanClinic\Booking\Didar\Person\NormalizedMobile;
use MahanClinic\Booking\Support\Localization;

/**
 * Carries validated customer details in memory only and isolates terms acceptance from Didar Deal mapping.
 */
final class PublicBookingDetailsRequest {

	/**
	 * Validated booking UI locale ('fa', 'ar', or 'en').
	 *
	 * @var string
	 */
	private string $locale;

	/**
	 * Validated customer first name.
	 *
	 * @var string
	 */
	private string $first_name;

	/**
	 * Validated customer last name.
	 *
	 * @var string
	 */
	private string $last_name;

	/**
	 * Normalized E.164 mobile (+ optional Iranian 09xxxxxxxxx fallback).
	 *
	 * @var NormalizedMobile
	 */
	private NormalizedMobile $normalized_mobile;

	/**
	 * Validated whole-number age.
	 *
	 * @var int
	 */
	private int $age;

	/**
	 * Validated canonical gender ('male' or 'female').
	 *
	 * @var string
	 */
	private string $gender;

	/**
	 * Validated mapped published extra text values keyed by local extra key.
	 *
	 * @var array<string, string>
	 */
	private array $extras;

	/**
	 * Whether local booking terms were explicitly accepted (never sent to Didar).
	 *
	 * @var bool
	 */
	private bool $terms_accepted;

	/**
	 * Constructor.
	 *
	 * @param string                $locale            Supported locale ('fa', 'ar', or 'en').
	 * @param string                $first_name        Trimmed first name.
	 * @param string                $last_name         Trimmed last name.
	 * @param NormalizedMobile      $normalized_mobile Normalized E.164 mobile.
	 * @param int                   $age               Whole-year age.
	 * @param string                $gender            Canonical gender ('male' or 'female').
	 * @param array<string, string> $extras            Mapped published text extras.
	 * @param bool                  $terms_accepted    Explicit terms acceptance (always true on valid request).
	 */
	public function __construct(
		string $locale,
		string $first_name,
		string $last_name,
		NormalizedMobile $normalized_mobile,
		int $age,
		string $gender,
		array $extras,
		bool $terms_accepted
	) {
		$this->locale            = Localization::require_supported_locale( $locale );
		$this->first_name        = $first_name;
		$this->last_name         = $last_name;
		$this->normalized_mobile = $normalized_mobile;
		$this->age               = $age;
		$this->gender            = $gender;
		$this->extras            = $extras;
		$this->terms_accepted    = $terms_accepted;
	}

	/**
	 * Returns validated locale code.
	 *
	 * @return string
	 */
	public function locale(): string {
		return $this->locale;
	}

	/**
	 * Returns validated first name.
	 *
	 * @return string
	 */
	public function first_name(): string {
		return $this->first_name;
	}

	/**
	 * Returns validated last name.
	 *
	 * @return string
	 */
	public function last_name(): string {
		return $this->last_name;
	}

	/**
	 * Returns normalized mobile object (E.164 + optional Iranian fallback).
	 *
	 * @return NormalizedMobile
	 */
	public function normalized_mobile(): NormalizedMobile {
		return $this->normalized_mobile;
	}

	/**
	 * Returns normalized E.164 mobile string.
	 *
	 * @return string
	 */
	public function mobile_e164(): string {
		return $this->normalized_mobile->e164();
	}

	/**
	 * Returns whole-year age.
	 *
	 * @return int
	 */
	public function age(): int {
		return $this->age;
	}

	/**
	 * Returns canonical gender ('male' or 'female').
	 *
	 * @return string
	 */
	public function gender(): string {
		return $this->gender;
	}

	/**
	 * Returns validated mapped published extra text values.
	 *
	 * @return array<string, string>
	 */
	public function extras(): array {
		return $this->extras;
	}

	/**
	 * Returns whether booking terms were accepted locally.
	 *
	 * @return bool
	 */
	public function terms_accepted(): bool {
		return $this->terms_accepted;
	}

	/**
	 * Converts validated public details into ephemeral DealBookingInput, excluding terms and CAPTCHA.
	 *
	 * @return DealBookingInput
	 */
	public function to_deal_booking_input(): DealBookingInput {
		return new DealBookingInput(
			$this->first_name,
			$this->last_name,
			$this->normalized_mobile->e164(),
			$this->age,
			$this->gender,
			$this->extras
		);
	}
}
