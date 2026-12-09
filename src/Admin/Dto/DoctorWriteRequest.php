<?php
/**
 * Strict administrator request DTO for creating or updating a doctor (IMP-047).
 *
 * @package MahanClinic\Booking\Admin\Dto
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Dto;

use MahanClinic\Booking\Admin\Http\AdminInputValidationException;
use MahanClinic\Booking\Admin\Http\AdminRequestInput;

/**
 * Validates doctor write payload fields (`names`, `is_active`) strictly.
 */
final class DoctorWriteRequest {

	/**
	 * Localized doctor names (`fa`, `ar`, `en`).
	 *
	 * @var array{fa:string, ar:string, en:string}
	 */
	private array $names;

	/**
	 * Active eligibility flag.
	 *
	 * @var bool
	 */
	private bool $is_active;

	/**
	 * Constructor.
	 *
	 * @param array{fa:string, ar:string, en:string} $names     Three-locale names map.
	 * @param bool                                   $is_active Active flag.
	 */
	public function __construct( array $names, bool $is_active ) {
		$this->names     = $names;
		$this->is_active = $is_active;
	}

	/**
	 * Parses and strictly validates an administrator doctor write request.
	 *
	 * @param AdminRequestInput $input     Request input reader.
	 * @param bool              $is_update Whether this request updates an existing doctor.
	 * @return self
	 * @throws AdminInputValidationException When schema or field types are invalid.
	 */
	public static function from_input( AdminRequestInput $input, bool $is_update = false ): self {
		$input->assert_allowed_body_keys( [ 'names', 'is_active' ] );

		$names = $input->require_locale_map( 'names' );
		foreach ( $names as $locale => $value ) {
			if ( '' === trim( $value ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Locale identifier only.
				throw new AdminInputValidationException( sprintf( 'Doctor name for "%s" cannot be empty.', $locale ), 'mc_admin_invalid_input', 400, 'names' );
			}
		}

		$is_active = $is_update
			? $input->require_bool( 'is_active' )
			: $input->optional_bool( 'is_active', true );

		return new self( $names, $is_active );
	}

	/**
	 * Returns validated localized names map.
	 *
	 * @return array{fa:string, ar:string, en:string}
	 */
	public function names(): array {
		return $this->names;
	}

	/**
	 * Returns validated active flag.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return $this->is_active;
	}
}
