<?php
/**
 * Strict administrator request DTO for creating or updating a service (IMP-047).
 *
 * @package MahanClinic\Booking\Admin\Dto
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Dto;

use MahanClinic\Booking\Admin\Http\AdminInputValidationException;
use MahanClinic\Booking\Admin\Http\AdminRequestInput;
use MahanClinic\Booking\Booking\Catalog\ServiceRecord;

/**
 * Validates service write payload fields (`names`, `is_active`, `gender_rule`, `min_age`, `max_age`, `extras`).
 */
final class ServiceWriteRequest {

	/**
	 * Localized service names (`fa`, `ar`, `en`).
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
	 * Customer gender rule (`any`, `male`, `female`).
	 *
	 * @var string
	 */
	private string $gender_rule;

	/**
	 * Optional inclusive minimum age.
	 *
	 * @var int|null
	 */
	private ?int $min_age;

	/**
	 * Optional inclusive maximum age.
	 *
	 * @var int|null
	 */
	private ?int $max_age;

	/**
	 * Raw structured extra definitions forwarded to domain validation and mapping gate.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $extras;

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
	 * @param array{fa:string, ar:string, en:string} $names            Localized names.
	 * @param bool                                   $is_active        Active flag.
	 * @param string                                 $gender_rule      Gender eligibility rule.
	 * @param int|null                               $min_age          Minimum inclusive age or null.
	 * @param int|null                               $max_age          Maximum inclusive age or null.
	 * @param array<int, array<string, mixed>>       $extras           Text-only extras definitions.
	 * @param int|null                               $thumbnail_id     Optional WordPress image attachment ID.
	 * @param bool                                   $has_thumbnail_id Whether `thumbnail_id` was supplied.
	 */
	public function __construct(
		array $names,
		bool $is_active,
		string $gender_rule,
		?int $min_age,
		?int $max_age,
		array $extras,
		?int $thumbnail_id = null,
		bool $has_thumbnail_id = false
	) {
		$this->names            = $names;
		$this->is_active        = $is_active;
		$this->gender_rule      = $gender_rule;
		$this->min_age          = $min_age;
		$this->max_age          = $max_age;
		$this->extras           = $extras;
		$this->thumbnail_id     = $thumbnail_id;
		$this->has_thumbnail_id = $has_thumbnail_id;
	}

	/**
	 * Parses and strictly validates an administrator service write payload.
	 *
	 * @param AdminRequestInput $input     Request input reader.
	 * @param bool              $is_update Whether request updates an existing service.
	 * @return self
	 * @throws AdminInputValidationException When schema, eligibility rules, or extras structure are invalid.
	 */
	public static function from_input( AdminRequestInput $input, bool $is_update = false ): self {
		$input->assert_allowed_body_keys(
			[
				'names',
				'is_active',
				'gender_rule',
				'min_age',
				'max_age',
				'extras',
				'thumbnail_id',
			]
		);

		$names = $input->require_locale_map( 'names' );
		foreach ( $names as $locale => $value ) {
			if ( '' === trim( $value ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Locale identifier only.
				throw new AdminInputValidationException( sprintf( 'Service name for "%s" cannot be empty.', $locale ), 'mc_admin_invalid_input', 400, 'names' );
			}
		}

		$is_active = $is_update
			? $input->require_bool( 'is_active' )
			: $input->optional_bool( 'is_active', true );

		$gender_rule = $is_update
			? $input->require_non_empty_string( 'gender_rule' )
			: ( $input->optional_string( 'gender_rule' ) ?? ServiceRecord::GENDER_ANY );
		$gender_rule = strtolower( trim( $gender_rule ) );

		if ( ! in_array( $gender_rule, ServiceRecord::ALLOWED_GENDER_RULES, true ) ) {
			throw new AdminInputValidationException( 'Gender rule must be one of: any, male, female.', 'mc_admin_invalid_input', 400, 'gender_rule' );
		}

		$min_age = $input->optional_nullable_int( 'min_age' );
		$max_age = $input->optional_nullable_int( 'max_age' );

		if ( null !== $min_age && ( $min_age < ServiceRecord::MIN_ALLOWED_AGE || $min_age > ServiceRecord::MAX_ALLOWED_AGE ) ) {
			throw new AdminInputValidationException( 'Minimum age must be between 0 and 150.', 'mc_admin_invalid_input', 400, 'min_age' );
		}

		if ( null !== $max_age && ( $max_age < ServiceRecord::MIN_ALLOWED_AGE || $max_age > ServiceRecord::MAX_ALLOWED_AGE ) ) {
			throw new AdminInputValidationException( 'Maximum age must be between 0 and 150.', 'mc_admin_invalid_input', 400, 'max_age' );
		}

		if ( null !== $min_age && null !== $max_age && $min_age > $max_age ) {
			throw new AdminInputValidationException( 'Minimum age cannot exceed maximum age.', 'mc_admin_invalid_input', 400, 'min_age' );
		}

		$raw_extras = $input->optional_array( 'extras' );
		if ( ! self::is_list_array( $raw_extras ) ) {
			throw new AdminInputValidationException( 'Service extras must be a list of extra definitions.', 'mc_admin_invalid_input', 400, 'extras' );
		}

		$extras = [];
		foreach ( $raw_extras as $item ) {
			if ( ! is_array( $item ) ) {
				throw new AdminInputValidationException( 'Each service extra definition must be an object.', 'mc_admin_invalid_input', 400, 'extras' );
			}
			$extras[] = $item;
		}

		$has_thumbnail_id = $input->has( 'thumbnail_id' );
		$thumbnail_id     = $has_thumbnail_id ? $input->optional_nullable_int( 'thumbnail_id' ) : null;
		if ( null !== $thumbnail_id && $thumbnail_id < 1 ) {
			throw new AdminInputValidationException( 'Thumbnail attachment ID must be a positive integer.', 'mc_admin_invalid_input', 400, 'thumbnail_id' );
		}

		return new self( $names, $is_active, $gender_rule, $min_age, $max_age, $extras, $thumbnail_id, $has_thumbnail_id );
	}

	/**
	 * Returns localized names map.
	 *
	 * @return array{fa:string, ar:string, en:string}
	 */
	public function names(): array {
		return $this->names;
	}

	/**
	 * Returns active flag.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return $this->is_active;
	}

	/**
	 * Returns gender rule.
	 *
	 * @return string
	 */
	public function gender_rule(): string {
		return $this->gender_rule;
	}

	/**
	 * Returns inclusive minimum age or null.
	 *
	 * @return int|null
	 */
	public function min_age(): ?int {
		return $this->min_age;
	}

	/**
	 * Returns inclusive maximum age or null.
	 *
	 * @return int|null
	 */
	public function max_age(): ?int {
		return $this->max_age;
	}

	/**
	 * Returns structured extras array.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function extras(): array {
		return $this->extras;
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

	/**
	 * Checks whether an array has sequential 0..n-1 integer keys (PHP 7.4 compatible).
	 *
	 * @param array<int|string, mixed> $values Candidate array.
	 * @return bool
	 */
	private static function is_list_array( array $values ): bool {
		if ( [] === $values ) {
			return true;
		}

		return array_keys( $values ) === range( 0, count( $values ) - 1 );
	}
}
