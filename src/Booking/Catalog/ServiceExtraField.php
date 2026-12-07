<?php
/**
 * Immutable canonical text-only service extra field definition (BR-004 / BR-015 / BR-023 / Service catalog).
 *
 * @package MahanClinic\Booking\Booking\Catalog
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Catalog;

/**
 * Represents one text-input service extra with stable key, localized labels, required flag, and publication state.
 */
final class ServiceExtraField {

	/**
	 * Supported input type in Release 1+ (text-only extras).
	 *
	 * @var string
	 */
	public const TYPE_TEXT = 'text';

	/**
	 * Allowed schema keys per service-catalog.md (no help text or placeholder modeled).
	 *
	 * @var string[]
	 */
	private const ALLOWED_SCHEMA_KEYS = [
		'key',
		'type',
		'labels',
		'required',
		'is_public',
	];

	/**
	 * Core booking/form keys that extras may never collide with.
	 *
	 * @var string[]
	 */
	private const RESERVED_FIELD_KEYS = [
		'first_name',
		'last_name',
		'mobile',
		'phone',
		'age',
		'gender',
		'service_id',
		'doctor_id',
		'slot_id',
		'hold_id',
		'terms',
		'terms_accepted',
		'captcha',
		'captcha_challenge_id',
		'captcha_answer',
		'form_token',
	];

	/**
	 * Stable canonical field key.
	 *
	 * @var string
	 */
	private string $key;

	/**
	 * Explicit three-locale labels.
	 *
	 * @var LocalizedNameSet
	 */
	private LocalizedNameSet $labels;

	/**
	 * Whether the field is required when published.
	 *
	 * @var bool
	 */
	private bool $required;

	/**
	 * Whether the field is marked public (permitted only when mapped to a compatible Didar Deal field).
	 *
	 * @var bool
	 */
	private bool $is_public;

	/**
	 * Constructor.
	 *
	 * @param string           $key       Stable canonical key (^[a-z][a-z0-9_]{1,63}$).
	 * @param LocalizedNameSet $labels    Explicit fa/ar/en labels.
	 * @param bool             $required  Required flag.
	 * @param bool             $is_public Publication flag (requires mapping check at domain boundary).
	 * @throws CatalogValidationException When key is malformed or reserved.
	 */
	public function __construct(
		string $key,
		LocalizedNameSet $labels,
		bool $required = false,
		bool $is_public = false
	) {
		$normalized_key = trim( $key );
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{1,63}$/', $normalized_key ) ) {
			throw new CatalogValidationException( 'Service extra field key must match ^[a-z][a-z0-9_]{1,63}$.' );
		}

		if ( in_array( $normalized_key, self::RESERVED_FIELD_KEYS, true ) ) {
			throw new CatalogValidationException( 'Service extra field key collides with a reserved booking field.' );
		}

		$this->key       = $normalized_key;
		$this->labels    = $labels;
		$this->required  = $required;
		$this->is_public = $is_public;
	}

	/**
	 * Builds and strictly validates a ServiceExtraField from an array definition.
	 *
	 * @param array<string, mixed> $input Field definition array.
	 * @return self
	 * @throws CatalogValidationException When type is non-text, unknown properties (e.g. placeholder/help_text) exist, or labels/booleans are invalid.
	 */
	public static function from_array( array $input ): self {
		foreach ( array_keys( $input ) as $prop ) {
			if ( ! is_string( $prop ) || ! in_array( $prop, self::ALLOWED_SCHEMA_KEYS, true ) ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Safe schema error without echoing user data.
				throw new CatalogValidationException( 'Service extra field schema contains unsupported properties.' );
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}

		if ( ! isset( $input['key'] ) || ! is_string( $input['key'] ) ) {
			throw new CatalogValidationException( 'Service extra field requires a string key.' );
		}

		$type = $input['type'] ?? self::TYPE_TEXT;
		if ( ! is_string( $type ) || self::TYPE_TEXT !== $type ) {
			throw new CatalogValidationException( 'Service extra fields must be text-only (type "text").' );
		}

		if ( ! isset( $input['labels'] ) || ! is_array( $input['labels'] ) ) {
			throw new CatalogValidationException( 'Service extra field requires explicit fa/ar/en labels.' );
		}

		if ( isset( $input['required'] ) && ! is_bool( $input['required'] ) ) {
			throw new CatalogValidationException( 'Service extra field "required" must be a boolean.' );
		}

		if ( isset( $input['is_public'] ) && ! is_bool( $input['is_public'] ) ) {
			throw new CatalogValidationException( 'Service extra field "is_public" must be a boolean.' );
		}

		return new self(
			$input['key'],
			LocalizedNameSet::from_array( $input['labels'] ),
			(bool) ( $input['required'] ?? false ),
			(bool) ( $input['is_public'] ?? false )
		);
	}

	/**
	 * Returns stable field key.
	 *
	 * @return string
	 */
	public function key(): string {
		return $this->key;
	}

	/**
	 * Returns field type ('text').
	 *
	 * @return string
	 */
	public function type(): string {
		return self::TYPE_TEXT;
	}

	/**
	 * Returns localized labels.
	 *
	 * @return LocalizedNameSet
	 */
	public function labels(): LocalizedNameSet {
		return $this->labels;
	}

	/**
	 * Returns whether the extra field is required.
	 *
	 * @return bool
	 */
	public function is_required(): bool {
		return $this->required;
	}

	/**
	 * Returns whether the extra field is marked public.
	 *
	 * @return bool
	 */
	public function is_public(): bool {
		return $this->is_public;
	}

	/**
	 * Serializes the extra definition for canonical fields_json storage.
	 *
	 * @return array{key:string,type:string,labels:array{fa:string,ar:string,en:string},required:bool,is_public:bool}
	 */
	public function to_array(): array {
		return [
			'key'       => $this->key,
			'type'      => self::TYPE_TEXT,
			'labels'    => $this->labels->to_array(),
			'required'  => $this->required,
			'is_public' => $this->is_public,
		];
	}
}
