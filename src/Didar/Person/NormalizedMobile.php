<?php
/**
 * E.164 mobile phone normalizer and Iranian local-format fallback deriver (BR-013 / FR-011 / IMP-029).
 *
 * @package MahanClinic\Booking\Didar\Person
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\Person;

use MahanClinic\Booking\Didar\Adapter\DidarAdapterException;
use MahanClinic\Booking\Logging\DataRetentionPolicy;
use MahanClinic\Booking\Support\Time\NumeralShaper;

/**
 * Normalizes Persian/Arabic/Latin mobile inputs into E.164 and derives Iranian 09xxxxxxxxx fallback only for +989xxxxxxxxx.
 */
final class NormalizedMobile {

	/**
	 * Normalized E.164 mobile number (+[1-9][0-9]{7,14}).
	 *
	 * @var string
	 */
	private string $e164;

	/**
	 * Equivalent Iranian local 09xxxxxxxxx format when E.164 is +989xxxxxxxxx, or null otherwise.
	 *
	 * @var string|null
	 */
	private ?string $iranian_local_format;

	/**
	 * Constructor.
	 *
	 * @param string      $e164                 Normalized E.164 mobile number.
	 * @param string|null $iranian_local_format Equivalent 09xxxxxxxxx format or null.
	 */
	private function __construct( string $e164, ?string $iranian_local_format ) {
		$this->e164                 = $e164;
		$this->iranian_local_format = $iranian_local_format;
	}

	/**
	 * Parses and normalizes raw mobile input into canonical E.164 and optional Iranian 09xxxxxxxxx fallback.
	 *
	 * @param string $raw_input Raw visitor mobile input (Latin, Persian, or Arabic-Indic digits).
	 * @return self
	 * @throws DidarAdapterException When input is empty, malformed, or not a valid E.164 / Iranian mobile number.
	 */
	public static function from_input( string $raw_input ): self {
		if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $raw_input ) ) {
			throw DidarAdapterException::invalid_request( 'Mobile phone number must be a non-empty valid number.' );
		}

		$trimmed = trim( $raw_input );
		if ( '' === $trimmed ) {
			throw DidarAdapterException::invalid_request( 'Mobile phone number must be a non-empty valid number.' );
		}

		$ascii   = NumeralShaper::normalize_digits_to_ascii( $trimmed );
		$compact = str_replace( [ ' ', '-', '(', ')', '.' ], '', $ascii );

		if ( 0 === strncmp( $compact, '00', 2 ) ) {
			$compact = '+' . substr( $compact, 2 );
		} elseif ( 1 === preg_match( '/^09[0-9]{9}$/', $compact ) ) {
			$compact = '+98' . substr( $compact, 1 );
		}

		if (
			! DataRetentionPolicy::is_valid_normalized_mobile( $compact )
			|| 1 === preg_match( '/^\+980/', $compact )
		) {
			throw DidarAdapterException::invalid_request( 'Mobile phone number must be valid E.164 or Iranian 09xxxxxxxxx format.' );
		}

		$iranian_local = null;
		if ( 1 === preg_match( '/^\+989[0-9]{9}$/', $compact ) ) {
			$iranian_local = '0' . substr( $compact, 3 );
		}

		return new self( $compact, $iranian_local );
	}

	/**
	 * Returns canonical E.164 mobile number (e.g. +989121234567).
	 *
	 * @return string
	 */
	public function e164(): string {
		return $this->e164;
	}

	/**
	 * Returns equivalent Iranian 09xxxxxxxxx format only for +989xxxxxxxxx numbers, or null otherwise.
	 *
	 * @return string|null
	 */
	public function iranian_local_format(): ?string {
		return $this->iranian_local_format;
	}

	/**
	 * Returns whether this number has an Iranian 09xxxxxxxxx local lookup fallback.
	 *
	 * @return bool
	 */
	public function has_iranian_local_fallback(): bool {
		return null !== $this->iranian_local_format;
	}
}
