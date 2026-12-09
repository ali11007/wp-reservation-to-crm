<?php
/**
 * Request DTO for Didar Find Person by Mobile operation (IMP-027).
 *
 * @package MahanClinic\Booking\Didar\Adapter
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\Adapter;

/**
 * Encapsulates validated MobilePhone lookup input per POST /api/contact/getbyphonenumber contract.
 */
final class FindPersonRequest {

	/**
	 * Mobile phone string in the format to query in Didar (E.164 or Iranian local fallback).
	 *
	 * @var string
	 */
	private string $mobile_phone;

	/**
	 * Constructor.
	 *
	 * @param string $mobile_phone Non-empty mobile phone string without control characters.
	 * @throws DidarAdapterException When mobile phone is empty or contains control characters.
	 */
	public function __construct( string $mobile_phone ) {
		$trimmed = trim( $mobile_phone );
		if ( '' === $trimmed || 1 === preg_match( '/[\x00-\x1F\x7F]/', $trimmed ) ) {
			throw DidarAdapterException::invalid_request( 'Didar FindPerson mobile phone must be a non-empty string without control characters.' );
		}

		$this->mobile_phone = $trimmed;
	}

	/**
	 * Named constructor from mobile phone string.
	 *
	 * @param string $mobile_phone Non-empty mobile phone string.
	 * @return self
	 */
	public static function from_mobile( string $mobile_phone ): self {
		return new self( $mobile_phone );
	}

	/**
	 * Returns the lookup mobile phone string.
	 *
	 * @return string
	 */
	public function mobile_phone(): string {
		return $this->mobile_phone;
	}

	/**
	 * Builds the documented Didar request body shape without credentials.
	 *
	 * @return array{MobilePhone:string}
	 */
	public function to_didar_payload(): array {
		return [
			'MobilePhone' => $this->mobile_phone,
		];
	}
}
