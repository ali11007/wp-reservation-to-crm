<?php
/**
 * Immutable definition of one developer-approved Didar Deal custom field mapping.
 *
 * @package MahanClinic\Booking\Didar\FieldMap
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\FieldMap;

/**
 * Describes an approved local-key -> Didar Deal field contract without exposing runtime credentials.
 */
final class ApprovedFieldDefinition {

	/**
	 * Supported Didar ControlType: single-line text input.
	 *
	 * @var string
	 */
	public const TYPE_TEXTBOX = 'TextBox';

	/**
	 * Supported Didar ControlType: multi-line text area.
	 *
	 * @var string
	 */
	public const TYPE_TEXTAREA = 'TextArea';

	/**
	 * Supported Didar ControlType: enumerated dropdown.
	 *
	 * @var string
	 */
	public const TYPE_DROPDOWN = 'DropDown';

	/**
	 * All Deal custom-field ControlTypes supported by Release 1 mappings.
	 *
	 * @var string[]
	 */
	public const SUPPORTED_CONTROL_TYPES = [
		self::TYPE_TEXTBOX,
		self::TYPE_TEXTAREA,
		self::TYPE_DROPDOWN,
	];

	/**
	 * Canonical local field key.
	 *
	 * @var string
	 */
	private string $local_key;

	/**
	 * Approved Didar technical custom-field key used in Deal.Fields (for example Field_8783_0_23).
	 *
	 * @var string
	 */
	private string $didar_key;

	/**
	 * Documented Didar field title in Persian metadata (for admin review diagnostics).
	 *
	 * @var string
	 */
	private string $didar_title;

	/**
	 * Required Didar ControlType (TextBox, TextArea, DropDown).
	 *
	 * @var string
	 */
	private string $expected_type;

	/**
	 * Whether this mapping is mandatory before public booking can be enabled.
	 *
	 * @var bool
	 */
	private bool $is_required;

	/**
	 * Whether this definition belongs to the fixed Release 1 core set rather than a post-Release-1 extra.
	 *
	 * @var bool
	 */
	private bool $is_fixed;

	/**
	 * Allowed discrete options when expected_type is DropDown.
	 *
	 * @var string[]
	 */
	private array $allowed_options;

	/**
	 * Constructor.
	 *
	 * @param string   $local_key       Canonical local field key.
	 * @param string   $didar_key       Approved Didar technical key.
	 * @param string   $didar_title     Didar field metadata title.
	 * @param string   $expected_type   Expected Didar ControlType.
	 * @param bool     $is_required     Whether mapping is required for booking readiness.
	 * @param bool     $is_fixed        Whether mapping is part of fixed Release 1 fields.
	 * @param string[] $allowed_options Allowed dropdown option labels.
	 * @throws DidarFieldMapException When identifiers or control types violate invariants.
	 */
	public function __construct(
		string $local_key,
		string $didar_key,
		string $didar_title,
		string $expected_type,
		bool $is_required,
		bool $is_fixed,
		array $allowed_options = []
	) {
		$norm_local = DidarFieldMapRecord::validate_local_key( $local_key );
		$norm_didar = DidarFieldMapRecord::validate_didar_key( $didar_key );
		$norm_title = trim( $didar_title );

		if ( ! in_array( $expected_type, self::SUPPORTED_CONTROL_TYPES, true ) ) {
			throw new DidarFieldMapException( 'Unsupported Didar field ControlType.' );
		}

		if ( '' === $norm_title ) {
			throw new DidarFieldMapException( 'Didar field title cannot be empty.' );
		}

		if ( ! $is_fixed && ( $is_required || self::TYPE_TEXTBOX !== $expected_type ) ) {
			throw new DidarFieldMapException( 'Post-Release-1 service extras must map to optional Deal TextBox fields.' );
		}

		$clean_options = [];
		foreach ( $allowed_options as $option ) {
			if ( ! is_string( $option ) || '' === trim( $option ) ) {
				throw new DidarFieldMapException( 'Approved dropdown options must be non-empty strings.' );
			}
			$clean_options[] = trim( $option );
		}

		if ( self::TYPE_DROPDOWN === $expected_type && [] === $clean_options ) {
			throw new DidarFieldMapException( 'DropDown field mappings require explicit allowed options.' );
		}

		$this->local_key       = $norm_local;
		$this->didar_key       = $norm_didar;
		$this->didar_title     = $norm_title;
		$this->expected_type   = $expected_type;
		$this->is_required     = $is_required;
		$this->is_fixed        = $is_fixed;
		$this->allowed_options = $clean_options;
	}

	/**
	 * Convenience constructor for a future approved optional Deal TextBox service extra mapping.
	 *
	 * @param string $local_key   Canonical service extra field key.
	 * @param string $didar_key   Approved Didar technical key.
	 * @param string $didar_title Didar field metadata title.
	 * @return self
	 */
	public static function for_optional_extra( string $local_key, string $didar_key, string $didar_title ): self {
		return new self(
			$local_key,
			$didar_key,
			$didar_title,
			self::TYPE_TEXTBOX,
			false,
			false,
			[]
		);
	}

	/**
	 * Returns canonical local field key.
	 *
	 * @return string
	 */
	public function local_key(): string {
		return $this->local_key;
	}

	/**
	 * Returns approved Didar Deal custom-field key (server-side only).
	 *
	 * @return string
	 */
	public function didar_key(): string {
		return $this->didar_key;
	}

	/**
	 * Returns documented Didar field title.
	 *
	 * @return string
	 */
	public function didar_title(): string {
		return $this->didar_title;
	}

	/**
	 * Returns expected Didar ControlType.
	 *
	 * @return string
	 */
	public function expected_type(): string {
		return $this->expected_type;
	}

	/**
	 * Returns whether this map is mandatory before booking can be enabled.
	 *
	 * @return bool
	 */
	public function is_required(): bool {
		return $this->is_required;
	}

	/**
	 * Returns whether this definition is one of the fixed Release 1 mappings.
	 *
	 * @return bool
	 */
	public function is_fixed(): bool {
		return $this->is_fixed;
	}

	/**
	 * Returns allowed option strings for DropDown fields.
	 *
	 * @return string[]
	 */
	public function allowed_options(): array {
		return $this->allowed_options;
	}
}
