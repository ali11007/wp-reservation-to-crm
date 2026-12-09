<?php
/**
 * Public booking details, eligibility, mapped extras, terms, and single-use CAPTCHA validator (IMP-036).
 *
 * @package MahanClinic\Booking\Booking\Validation
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Validation;

use MahanClinic\Booking\Booking\Catalog\ExtraFieldMappingCheckerInterface;
use MahanClinic\Booking\Booking\Catalog\LocalizedNameSet;
use MahanClinic\Booking\Booking\Catalog\ServiceRecord;
use MahanClinic\Booking\Booking\Terms\BookingTermsService;
use MahanClinic\Booking\Captcha\ArithmeticCaptchaService;
use MahanClinic\Booking\Didar\Adapter\DidarAdapterException;
use MahanClinic\Booking\Didar\Person\NormalizedMobile;
use MahanClinic\Booking\Http\FormContext;
use MahanClinic\Booking\Http\SingleUseCaptchaBinding;
use MahanClinic\Booking\Support\Localization;
use MahanClinic\Booking\Support\SafeErrorEnvelope;
use MahanClinic\Booking\Support\Time\NumeralShaper;

/**
 * Validates customer booking details, service eligibility, mapped published extras, terms acceptance, and single-use CAPTCHA without persistence.
 */
final class PublicBookingDetailsValidator {

	/**
	 * Disallowed extra field keys that may never pass as service extras.
	 *
	 * @var string[]
	 */
	private const FORBIDDEN_EXTRA_KEYS = [
		'terms',
		'terms_accepted',
		'captcha',
		'captcha_challenge_id',
		'captcha_answer',
		'source_id',
		'sourceid',
		'description',
		'deal_items',
		'dealitems',
	];

	/**
	 * Local single-use arithmetic CAPTCHA service.
	 *
	 * @var ArithmeticCaptchaService
	 */
	private ArithmeticCaptchaService $captcha;

	/**
	 * Didar extra-field mapping checker gating published extras.
	 *
	 * @var ExtraFieldMappingCheckerInterface
	 */
	private ExtraFieldMappingCheckerInterface $extra_mapping_checker;

	/**
	 * Optional booking terms service verifying localized terms are configured.
	 *
	 * @var BookingTermsService|null
	 */
	private ?BookingTermsService $terms_service;

	/**
	 * Constructor.
	 *
	 * @param ArithmeticCaptchaService          $captcha               Single-use localized CAPTCHA service.
	 * @param ExtraFieldMappingCheckerInterface $extra_mapping_checker Extra mapping publication gate.
	 * @param BookingTermsService|null          $terms_service         Optional terms service verifying locale terms exist.
	 */
	public function __construct(
		ArithmeticCaptchaService $captcha,
		ExtraFieldMappingCheckerInterface $extra_mapping_checker,
		?BookingTermsService $terms_service = null
	) {
		$this->captcha               = $captcha;
		$this->extra_mapping_checker = $extra_mapping_checker;
		$this->terms_service         = $terms_service;
	}

	/**
	 * Validates all customer details, service eligibility, mapped extras, terms acceptance, AND consumes single-use CAPTCHA.
	 *
	 * @param array<string, mixed> $input   Untrusted submission map.
	 * @param ServiceRecord        $service Selected service record.
	 * @param FormContext          $context Verified opaque caller form context.
	 * @return PublicBookingDetailsRequest
	 * @throws PublicBookingValidationException When CAPTCHA, service state, fields, eligibility, extras, or terms fail.
	 */
	public function validate_submission(
		array $input,
		ServiceRecord $service,
		FormContext $context
	): PublicBookingDetailsRequest {
		if ( ! $service->is_active() ) {
			throw PublicBookingValidationException::service_unavailable();
		}

		$raw_challenge = self::pick_field( $input, SingleUseCaptchaBinding::PARAM_CHALLENGE_ID, 'captchaChallengeId' );
		$raw_answer    = self::pick_field( $input, SingleUseCaptchaBinding::PARAM_ANSWER, 'captchaAnswer' );

		$challenge_id = is_string( $raw_challenge ) ? trim( $raw_challenge ) : '';
		$answer       = is_string( $raw_answer ) || is_int( $raw_answer ) ? trim( (string) $raw_answer ) : '';

		$captcha_outcome = $this->captcha->verify_and_consume_values( $context, $challenge_id, $answer );
		if ( true !== $captcha_outcome ) {
			$message = $captcha_outcome instanceof SafeErrorEnvelope ? $captcha_outcome->message() : null;
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static localized message from SafeErrorEnvelope.
			throw PublicBookingValidationException::captcha_invalid( $message );
		}

		return $this->validate_details( $input, $service );
	}

	/**
	 * Validates names, normalized mobile, whole-year age, gender, service eligibility, mapped published extras, and terms acceptance.
	 *
	 * @param array<string, mixed> $input   Untrusted booking detail map.
	 * @param ServiceRecord        $service Selected service record.
	 * @return PublicBookingDetailsRequest
	 * @throws PublicBookingValidationException When service is inactive or any field/eligibility/extra/terms check fails.
	 */
	public function validate_details( array $input, ServiceRecord $service ): PublicBookingDetailsRequest {
		if ( ! $service->is_active() ) {
			throw PublicBookingValidationException::service_unavailable();
		}

		$field_errors = [];

		$raw_locale = $input['locale'] ?? null;
		$locale     = null;
		if ( ! is_string( $raw_locale ) || ! Localization::is_supported_locale( trim( $raw_locale ) ) ) {
			$field_errors['locale'] = Localization::translate( 'Unsupported booking locale.' );
		} else {
			$locale = trim( $raw_locale );
		}

		$first_name = $this->validate_name_field(
			self::pick_field( $input, 'first_name', 'firstName' ),
			'first_name',
			$field_errors
		);
		$last_name  = $this->validate_name_field(
			self::pick_field( $input, 'last_name', 'lastName' ),
			'last_name',
			$field_errors
		);

		$normalized_mobile = $this->validate_mobile_field(
			$input['mobile'] ?? null,
			$field_errors
		);

		$age = $this->validate_age_field(
			$input['age'] ?? null,
			$service,
			$field_errors
		);

		$gender = $this->validate_gender_field(
			$input['gender'] ?? null,
			$service,
			$field_errors
		);

		$extras = $this->validate_extras_field(
			$input['extras'] ?? [],
			$service,
			$field_errors
		);

		$terms_accepted = $this->validate_terms_field(
			self::pick_field( $input, 'terms_accepted', 'termsAccepted' ),
			$locale,
			$field_errors
		);

		if (
			[] !== $field_errors
			|| null === $locale
			|| null === $first_name
			|| null === $last_name
			|| null === $normalized_mobile
			|| null === $age
			|| null === $gender
			|| ! $terms_accepted
		) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static localized field messages only, never user values.
			throw PublicBookingValidationException::validation_error( $field_errors );
		}

		return new PublicBookingDetailsRequest(
			$locale,
			$first_name,
			$last_name,
			$normalized_mobile,
			$age,
			$gender,
			$extras,
			true
		);
	}

	/**
	 * Validates first or last name (non-empty single-line string <= 191 chars without control chars).
	 *
	 * @param mixed                 $raw_value    Untrusted input value.
	 * @param string                $field_key    Canonical field key.
	 * @param array<string, string> $field_errors Accumulator for safe errors.
	 * @return string|null
	 */
	private function validate_name_field( $raw_value, string $field_key, array &$field_errors ): ?string {
		if ( ! is_string( $raw_value ) ) {
			$field_errors[ $field_key ] = Localization::translate( 'Name is required.' );

			return null;
		}

		if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $raw_value ) ) {
			$field_errors[ $field_key ] = Localization::translate( 'Name contains invalid characters.' );

			return null;
		}

		$trimmed = trim( $raw_value );
		if ( '' === $trimmed ) {
			$field_errors[ $field_key ] = Localization::translate( 'Name is required.' );

			return null;
		}

		$len = function_exists( 'mb_strlen' ) ? mb_strlen( $trimmed, 'UTF-8' ) : strlen( $trimmed );
		if ( $len > LocalizedNameSet::MAX_LENGTH ) {
			$field_errors[ $field_key ] = Localization::translate( 'Name exceeds maximum allowed length.' );

			return null;
		}

		return $trimmed;
	}

	/**
	 * Validates and normalizes mobile phone into canonical E.164.
	 *
	 * @param mixed                 $raw_value    Untrusted mobile input.
	 * @param array<string, string> $field_errors Accumulator for safe errors.
	 * @return NormalizedMobile|null
	 */
	private function validate_mobile_field( $raw_value, array &$field_errors ): ?NormalizedMobile {
		if ( ! is_string( $raw_value ) ) {
			$field_errors['mobile'] = Localization::translate( 'A valid mobile phone number is required.' );

			return null;
		}

		try {
			return NormalizedMobile::from_input( $raw_value );
		} catch ( DidarAdapterException $exception ) {
			unset( $exception );
			$field_errors['mobile'] = Localization::translate( 'Please enter a valid mobile phone number.' );

			return null;
		}
	}

	/**
	 * Validates whole-number age (Latin, Persian, or Arabic-Indic digits) and inclusive service age eligibility.
	 *
	 * @param mixed                 $raw_value    Untrusted age input.
	 * @param ServiceRecord         $service      Selected service.
	 * @param array<string, string> $field_errors Accumulator for safe errors.
	 * @return int|null
	 */
	private function validate_age_field( $raw_value, ServiceRecord $service, array &$field_errors ): ?int {
		if ( is_int( $raw_value ) ) {
			$age = $raw_value;
		} elseif ( is_string( $raw_value ) ) {
			if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $raw_value ) ) {
				$field_errors['age'] = Localization::translate( 'Age must be a whole number.' );

				return null;
			}

			$normalized = NumeralShaper::normalize_digits_to_ascii( trim( $raw_value ) );
			if ( '' === $normalized || ! ctype_digit( $normalized ) ) {
				$field_errors['age'] = Localization::translate( 'Age must be a whole number.' );

				return null;
			}

			$age = (int) $normalized;
		} else {
			$field_errors['age'] = Localization::translate( 'Age must be a whole number.' );

			return null;
		}

		if ( $age < ServiceRecord::MIN_ALLOWED_AGE || $age > ServiceRecord::MAX_ALLOWED_AGE ) {
			$field_errors['age'] = Localization::translate( 'Age must be between 0 and 150.' );

			return null;
		}

		if ( ! $service->is_age_eligible( $age ) ) {
			$field_errors['age'] = Localization::translate( 'Age does not meet the eligibility requirements for this service.' );

			return null;
		}

		return $age;
	}

	/**
	 * Validates customer gender and service gender eligibility.
	 *
	 * @param mixed                 $raw_value    Untrusted gender input.
	 * @param ServiceRecord         $service      Selected service.
	 * @param array<string, string> $field_errors Accumulator for safe errors.
	 * @return string|null Canonical 'male' or 'female'.
	 */
	private function validate_gender_field( $raw_value, ServiceRecord $service, array &$field_errors ): ?string {
		if ( ! is_string( $raw_value ) ) {
			$field_errors['gender'] = Localization::translate( 'Please select a valid gender.' );

			return null;
		}

		$trimmed = trim( $raw_value );
		$lower   = strtolower( $trimmed );

		if ( ServiceRecord::GENDER_MALE === $lower || 'مرد' === $trimmed ) {
			$normalized = ServiceRecord::GENDER_MALE;
		} elseif ( ServiceRecord::GENDER_FEMALE === $lower || 'زن' === $trimmed ) {
			$normalized = ServiceRecord::GENDER_FEMALE;
		} else {
			$field_errors['gender'] = Localization::translate( 'Please select a valid gender.' );

			return null;
		}

		if ( ! $service->is_gender_eligible( $normalized ) ) {
			$field_errors['gender'] = Localization::translate( 'Selected gender is not eligible for this service.' );

			return null;
		}

		return $normalized;
	}

	/**
	 * Validates extra fields strictly against mapped published text extras for the selected service.
	 *
	 * @param mixed                 $raw_extras   Untrusted extras input.
	 * @param ServiceRecord         $service      Selected service.
	 * @param array<string, string> $field_errors Accumulator for safe errors.
	 * @return array<string, string>
	 */
	private function validate_extras_field( $raw_extras, ServiceRecord $service, array &$field_errors ): array {
		if ( null === $raw_extras ) {
			$raw_extras = [];
		}

		if ( ! is_array( $raw_extras ) ) {
			$field_errors['extras'] = Localization::translate( 'Invalid additional details format.' );

			return [];
		}

		$published_extras = $service->published_extras( $this->extra_mapping_checker );
		$published_by_key = [];
		foreach ( $published_extras as $extra ) {
			$published_by_key[ $extra->key() ] = $extra;
		}

		foreach ( $raw_extras as $raw_key => $raw_val ) {
			if ( ! is_string( $raw_key ) ) {
				$field_errors['extras'] = Localization::translate( 'Invalid additional detail key.' );
				continue;
			}

			$trimmed_key = trim( $raw_key );
			if (
				'' === $trimmed_key
				|| in_array( strtolower( $trimmed_key ), self::FORBIDDEN_EXTRA_KEYS, true )
				|| ! isset( $published_by_key[ $trimmed_key ] )
			) {
				$field_errors[ 'extras.' . $trimmed_key ] = Localization::translate( 'Unrecognized or unpublished additional field.' );
			}
		}

		$validated = [];
		foreach ( $published_by_key as $key => $extra_def ) {
			if ( ! array_key_exists( $key, $raw_extras ) ) {
				if ( $extra_def->is_required() ) {
					$field_errors[ 'extras.' . $key ] = Localization::translate( 'This required field cannot be empty.' );
				}
				continue;
			}

			$raw_val = $raw_extras[ $key ];
			if ( ! is_string( $raw_val ) ) {
				$field_errors[ 'extras.' . $key ] = Localization::translate( 'Field value must be text.' );
				continue;
			}

			if ( 1 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $raw_val ) ) {
				$field_errors[ 'extras.' . $key ] = Localization::translate( 'Field contains invalid characters.' );
				continue;
			}

			$trimmed_val = trim( $raw_val );
			if ( $extra_def->is_required() && '' === $trimmed_val ) {
				$field_errors[ 'extras.' . $key ] = Localization::translate( 'This required field cannot be empty.' );
				continue;
			}

			if ( '' !== $trimmed_val ) {
				$validated[ $key ] = $trimmed_val;
			}
		}

		return $validated;
	}

	/**
	 * Validates local terms acceptance without persisting acceptance state.
	 *
	 * @param mixed                 $raw_terms    Untrusted terms acceptance input.
	 * @param string|null           $locale       Validated locale or null.
	 * @param array<string, string> $field_errors Accumulator for safe errors.
	 * @return bool
	 */
	private function validate_terms_field( $raw_terms, ?string $locale, array &$field_errors ): bool {
		$accepted = false;

		if ( true === $raw_terms || 1 === $raw_terms ) {
			$accepted = true;
		} elseif ( is_string( $raw_terms ) ) {
			$norm     = strtolower( trim( $raw_terms ) );
			$accepted = in_array( $norm, [ '1', 'true', 'yes', 'on' ], true );
		}

		if ( ! $accepted ) {
			$field_errors['terms_accepted'] = Localization::translate( 'You must accept the booking terms to continue.' );

			return false;
		}

		if ( null !== $this->terms_service && null !== $locale ) {
			if ( null === $this->terms_service->get_terms_for_locale( $locale ) ) {
				$field_errors['terms_accepted'] = Localization::translate( 'Booking terms are not configured for this language.' );

				return false;
			}
		}

		return true;
	}

	/**
	 * Selects canonical snake_case parameter or camelCase REST alias if absent.
	 *
	 * @param array<string, mixed> $input     Input array.
	 * @param string               $snake_key Primary snake_case key.
	 * @param string|null          $camel_key Optional camelCase alias.
	 * @return mixed
	 */
	private static function pick_field( array $input, string $snake_key, ?string $camel_key = null ) {
		if ( array_key_exists( $snake_key, $input ) ) {
			return $input[ $snake_key ];
		}

		if ( null !== $camel_key && array_key_exists( $camel_key, $input ) ) {
			return $input[ $camel_key ];
		}

		return null;
	}
}
