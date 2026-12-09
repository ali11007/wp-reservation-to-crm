<?php
/**
 * Request DTO for Didar Create Person operation (IMP-027).
 *
 * @package MahanClinic\Booking\Didar\Adapter
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\Adapter;

/**
 * Encapsulates approved Create Person fields (Type="Person", FirstName, LastName, MobilePhone, optional OwnerId).
 */
final class CreatePersonRequest {

	/**
	 * Documented Didar Contact type discriminator for a person.
	 *
	 * @var string
	 */
	public const CONTACT_TYPE = 'Person';

	/**
	 * Customer first name.
	 *
	 * @var string
	 */
	private string $first_name;

	/**
	 * Customer last name.
	 *
	 * @var string
	 */
	private string $last_name;

	/**
	 * Normalized E.164 mobile phone.
	 *
	 * @var string
	 */
	private string $mobile_phone;

	/**
	 * Optional configured owner ID (may be supplied later by server transport settings).
	 *
	 * @var string|null
	 */
	private ?string $owner_id;

	/**
	 * Constructor.
	 *
	 * @param string      $first_name   Customer first name.
	 * @param string      $last_name    Customer last name.
	 * @param string      $mobile_phone Normalized mobile phone.
	 * @param string|null $owner_id     Optional Didar owner runtime ID.
	 * @throws DidarAdapterException When required fields are empty or contain control characters.
	 */
	public function __construct(
		string $first_name,
		string $last_name,
		string $mobile_phone,
		?string $owner_id = null
	) {
		$this->first_name   = self::validate_required_text( $first_name, 'first_name' );
		$this->last_name    = self::validate_required_text( $last_name, 'last_name' );
		$this->mobile_phone = self::validate_required_text( $mobile_phone, 'mobile_phone' );
		$this->owner_id     = null !== $owner_id ? self::validate_required_text( $owner_id, 'owner_id' ) : null;
	}

	/**
	 * Returns first name.
	 *
	 * @return string
	 */
	public function first_name(): string {
		return $this->first_name;
	}

	/**
	 * Returns last name.
	 *
	 * @return string
	 */
	public function last_name(): string {
		return $this->last_name;
	}

	/**
	 * Returns mobile phone.
	 *
	 * @return string
	 */
	public function mobile_phone(): string {
		return $this->mobile_phone;
	}

	/**
	 * Returns optional owner ID override or null when supplied by server transport config.
	 *
	 * @return string|null
	 */
	public function owner_id(): ?string {
		return $this->owner_id;
	}

	/**
	 * Builds the documented Didar Contact save payload using only approved fields.
	 *
	 * @param string|null $fallback_owner_id Configured owner ID used when request owner_id is null.
	 * @return array{Contact:array{Type:string,FirstName:string,LastName:string,MobilePhone:string,OwnerId:string}}
	 * @throws DidarAdapterException When no non-empty owner ID is available.
	 */
	public function to_didar_payload( ?string $fallback_owner_id = null ): array {
		$resolved_owner = $this->owner_id;
		if ( null === $resolved_owner ) {
			if ( null === $fallback_owner_id ) {
				throw DidarAdapterException::invalid_request( 'Didar CreatePerson requires a non-empty owner_id.' );
			}

			$resolved_owner = self::validate_required_text( $fallback_owner_id, 'owner_id' );
		}

		return [
			'Contact' => [
				'Type'        => self::CONTACT_TYPE,
				'FirstName'   => $this->first_name,
				'LastName'    => $this->last_name,
				'MobilePhone' => $this->mobile_phone,
				'OwnerId'     => $resolved_owner,
			],
		];
	}

	/**
	 * Validates non-empty single-line text without control characters.
	 *
	 * @param string $value Raw value.
	 * @param string $label Safe field identifier.
	 * @return string Trimmed value.
	 * @throws DidarAdapterException When empty or containing control characters.
	 */
	private static function validate_required_text( string $value, string $label ): string {
		$trimmed = trim( $value );
		if ( '' === $trimmed || 1 === preg_match( '/[\x00-\x1F\x7F]/', $trimmed ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed safe field identifier only.
			throw DidarAdapterException::invalid_request( sprintf( 'Didar CreatePerson %s must be a non-empty string without control characters.', $label ) );
		}

		return $trimmed;
	}
}
