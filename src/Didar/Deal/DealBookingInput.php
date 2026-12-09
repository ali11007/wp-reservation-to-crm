<?php
/**
 * Ephemeral validated customer booking input DTO for Didar Deal payload mapping (IMP-030).
 *
 * @package MahanClinic\Booking\Didar\Deal
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\Deal;

use MahanClinic\Booking\Booking\Catalog\ServiceRecord;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapException;
use MahanClinic\Booking\Didar\Person\NormalizedMobile;

/**
 * Holds ephemeral customer values in memory only (never persisted; excludes terms and CAPTCHA).
 */
final class DealBookingInput {

	/**
	 * Disallowed control keys that must never enter Deal mapping.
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
	 * Trimmed non-empty customer first name.
	 *
	 * @var string
	 */
	private string $first_name;

	/**
	 * Trimmed non-empty customer last name.
	 *
	 * @var string
	 */
	private string $last_name;

	/**
	 * Normalized E.164 mobile phone string.
	 *
	 * @var string
	 */
	private string $normalized_mobile_e164;

	/**
	 * Customer whole-year age (0..150).
	 *
	 * @var int
	 */
	private int $age;

	/**
	 * Canonical customer gender ('male' or 'female').
	 *
	 * @var string
	 */
	private string $gender;

	/**
	 * Ephemeral extra text values keyed by stable local extra key.
	 *
	 * @var array<string, string>
	 */
	private array $extras;

	/**
	 * Constructor.
	 *
	 * @param string                $first_name   Customer first name.
	 * @param string                $last_name    Customer last name.
	 * @param string                $mobile_input Raw or normalized E.164 mobile phone.
	 * @param int                   $age          Whole-year age (0..150).
	 * @param string                $gender       Canonical gender ('male'/'female') or Persian ('مرد'/'زن').
	 * @param array<string, string> $extras       Optional text-only extra field values keyed by local key.
	 * @throws DidarFieldMapException When any input value fails validation or contains forbidden keys.
	 */
	public function __construct(
		string $first_name,
		string $last_name,
		string $mobile_input,
		int $age,
		string $gender,
		array $extras = []
	) {
		$this->first_name             = self::validate_name( $first_name, 'first_name' );
		$this->last_name              = self::validate_name( $last_name, 'last_name' );
		$this->normalized_mobile_e164 = NormalizedMobile::from_input( $mobile_input )->e164();

		if ( $age < ServiceRecord::MIN_ALLOWED_AGE || $age > ServiceRecord::MAX_ALLOWED_AGE ) {
			throw new DidarFieldMapException( 'Customer age must be a whole number between 0 and 150.' );
		}

		$this->age    = $age;
		$this->gender = self::normalize_gender( $gender );
		$this->extras = self::validate_extras( $extras );
	}

	/**
	 * Returns trimmed first name.
	 *
	 * @return string
	 */
	public function first_name(): string {
		return $this->first_name;
	}

	/**
	 * Returns trimmed last name.
	 *
	 * @return string
	 */
	public function last_name(): string {
		return $this->last_name;
	}

	/**
	 * Returns normalized E.164 mobile string.
	 *
	 * @return string
	 */
	public function normalized_mobile_e164(): string {
		return $this->normalized_mobile_e164;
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
	 * Returns Persian DropDown label ('مرد' or 'زن') required by Didar Deal field.
	 *
	 * @return string
	 */
	public function persian_gender_label(): string {
		return ServiceRecord::GENDER_MALE === $this->gender ? 'مرد' : 'زن';
	}

	/**
	 * Returns Latin-digit age string required by Didar Deal field.
	 *
	 * @return string
	 */
	public function latin_age_string(): string {
		return (string) $this->age;
	}

	/**
	 * Returns validated ephemeral extra field values keyed by local key.
	 *
	 * @return array<string, string>
	 */
	public function extras(): array {
		return $this->extras;
	}

	/**
	 * Validates non-empty single-line customer name without control characters.
	 *
	 * @param string $value Raw name input.
	 * @param string $field Safe field identifier.
	 * @return string Trimmed name.
	 * @throws DidarFieldMapException When empty or containing control characters.
	 */
	private static function validate_name( string $value, string $field ): string {
		if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed safe field identifier only.
			throw new DidarFieldMapException( sprintf( 'Customer %s contains invalid control characters.', $field ) );
		}

		$trimmed = trim( $value );
		if ( '' === $trimmed ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed safe field identifier only.
			throw new DidarFieldMapException( sprintf( 'Customer %s cannot be empty.', $field ) );
		}

		return $trimmed;
	}

	/**
	 * Normalizes canonical or Persian gender input into 'male' or 'female'.
	 *
	 * @param string $gender Raw gender input.
	 * @return string 'male' or 'female'.
	 * @throws DidarFieldMapException When gender value is unrecognized.
	 */
	private static function normalize_gender( string $gender ): string {
		$trimmed = trim( $gender );
		$lower   = strtolower( $trimmed );

		if ( ServiceRecord::GENDER_MALE === $lower || 'مرد' === $trimmed ) {
			return ServiceRecord::GENDER_MALE;
		}

		if ( ServiceRecord::GENDER_FEMALE === $lower || 'زن' === $trimmed ) {
			return ServiceRecord::GENDER_FEMALE;
		}

		throw new DidarFieldMapException( 'Customer gender must be male (مرد) or female (زن).' );
	}

	/**
	 * Validates ephemeral extra values and rejects terms, CAPTCHA, or prohibited keys.
	 *
	 * @param array<mixed> $extras Raw extras map.
	 * @return array<string, string>
	 * @throws DidarFieldMapException When keys or values are invalid or forbidden.
	 */
	private static function validate_extras( array $extras ): array {
		$validated = [];

		foreach ( $extras as $raw_key => $raw_value ) {
			if ( ! is_string( $raw_key ) ) {
				throw new DidarFieldMapException( 'Extra field keys must be strings.' );
			}

			$key = trim( $raw_key );
			if ( '' === $key || 1 === preg_match( '/[\x00-\x1F\x7F]/', $key ) ) {
				throw new DidarFieldMapException( 'Extra field keys cannot be empty or contain control characters.' );
			}

			if ( in_array( strtolower( $key ), self::FORBIDDEN_EXTRA_KEYS, true ) ) {
				throw new DidarFieldMapException( 'Terms, CAPTCHA, SourceId, Description, and DealItems cannot enter Didar Deal mapping.' );
			}

			if ( ! is_string( $raw_value ) || 1 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $raw_value ) ) {
				throw new DidarFieldMapException( 'Extra field values must be valid strings.' );
			}

			$validated[ $key ] = trim( $raw_value );
		}

		return $validated;
	}
}
