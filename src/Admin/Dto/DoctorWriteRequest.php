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
 * Validates doctor write payload fields (`names`, `is_active`, optional `thumbnail_id`) strictly.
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
	 * Optional WordPress media attachment ID for thumbnail.
	 *
	 * @var int|null
	 */
	private ?int $thumbnail_id;

	/**
	 * Whether the request payload explicitly included `thumbnail_id`.
	 *
	 * @var bool
	 */
	private bool $has_thumbnail_id;

	/**
	 * Constructor.
	 *
	 * @param array{fa:string, ar:string, en:string} $names            Three-locale names map.
	 * @param bool                                   $is_active        Active flag.
	 * @param int|null                               $thumbnail_id     Optional WordPress image attachment ID.
	 * @param bool                                   $has_thumbnail_id Whether `thumbnail_id` was supplied.
	 */
	public function __construct(
		array $names,
		bool $is_active,
		?int $thumbnail_id = null,
		bool $has_thumbnail_id = false
	) {
		$this->names            = $names;
		$this->is_active        = $is_active;
		$this->thumbnail_id     = $thumbnail_id;
		$this->has_thumbnail_id = $has_thumbnail_id;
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
		$input->assert_allowed_body_keys( [ 'names', 'is_active', 'thumbnail_id' ] );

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

		$has_thumbnail_id = $input->has( 'thumbnail_id' );
		$thumbnail_id     = $has_thumbnail_id ? $input->optional_nullable_int( 'thumbnail_id' ) : null;
		if ( null !== $thumbnail_id && $thumbnail_id < 1 ) {
			throw new AdminInputValidationException( 'Thumbnail attachment ID must be a positive integer.', 'mc_admin_invalid_input', 400, 'thumbnail_id' );
		}

		return new self( $names, $is_active, $thumbnail_id, $has_thumbnail_id );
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

	/**
	 * Returns optional WordPress image attachment ID.
	 *
	 * @return int|null
	 */
	public function thumbnail_id(): ?int {
		return $this->thumbnail_id;
	}

	/**
	 * Returns true when the payload explicitly included `thumbnail_id`.
	 *
	 * @return bool
	 */
	public function has_thumbnail_id(): bool {
		return $this->has_thumbnail_id;
	}
}
