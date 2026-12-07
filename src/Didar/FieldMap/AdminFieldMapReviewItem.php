<?php
/**
 * Admin review item representing the compatibility status of one approved Didar field mapping (SEC-005).
 *
 * @package MahanClinic\Booking\Didar\FieldMap
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\FieldMap;

/**
 * Exposes safe administrator diagnostics per field without exposing Didar technical mapping IDs or secrets.
 */
final class AdminFieldMapReviewItem {

	/**
	 * Compatibility status constants.
	 */
	public const STATUS_COMPATIBLE                 = 'compatible';
	public const STATUS_MISSING                    = 'missing';
	public const STATUS_INCOMPATIBLE_TYPE          = 'incompatible_type';
	public const STATUS_INCOMPATIBLE_REQUIRED_FLAG = 'incompatible_required_flag';
	public const STATUS_UNAPPROVED_DIDAR_KEY       = 'unapproved_didar_key';
	public const STATUS_DUPLICATE_DIDAR_KEY        = 'duplicate_didar_key';

	/**
	 * Canonical local field key.
	 *
	 * @var string
	 */
	private string $local_key;

	/**
	 * Documented Didar field title from metadata.
	 *
	 * @var string
	 */
	private string $didar_title;

	/**
	 * Expected Didar ControlType from approved registry.
	 *
	 * @var string
	 */
	private string $required_expected_type;

	/**
	 * Persisted expected_type in DB, or null when missing.
	 *
	 * @var string|null
	 */
	private ?string $actual_expected_type;

	/**
	 * Whether this mapping is required before public booking can enable.
	 *
	 * @var bool
	 */
	private bool $is_required;

	/**
	 * Whether this field is one of the fixed Release 1 mappings.
	 *
	 * @var bool
	 */
	private bool $is_fixed;

	/**
	 * Compatibility status code.
	 *
	 * @var string
	 */
	private string $status;

	/**
	 * Explicit UTC ISO 8601 verification timestamp, or null when unseeded.
	 *
	 * @var string|null
	 */
	private ?string $verified_at_utc;

	/**
	 * Constructor.
	 *
	 * @param string      $local_key              Canonical local field key.
	 * @param string      $didar_title            Documented field title.
	 * @param string      $required_expected_type Required ControlType from registry.
	 * @param string|null $actual_expected_type   Stored ControlType or null.
	 * @param bool        $is_required            Mandatory flag.
	 * @param bool        $is_fixed               Fixed Release 1 flag.
	 * @param string      $status                 One of self::STATUS_*.
	 * @param string|null $verified_at_utc        UTC ISO timestamp or null.
	 */
	public function __construct(
		string $local_key,
		string $didar_title,
		string $required_expected_type,
		?string $actual_expected_type,
		bool $is_required,
		bool $is_fixed,
		string $status,
		?string $verified_at_utc
	) {
		$this->local_key              = $local_key;
		$this->didar_title            = $didar_title;
		$this->required_expected_type = $required_expected_type;
		$this->actual_expected_type   = $actual_expected_type;
		$this->is_required            = $is_required;
		$this->is_fixed               = $is_fixed;
		$this->status                 = $status;
		$this->verified_at_utc        = $verified_at_utc;
	}

	/**
	 * Returns canonical local key.
	 *
	 * @return string
	 */
	public function local_key(): string {
		return $this->local_key;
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
	 * Returns required ControlType from approved registry.
	 *
	 * @return string
	 */
	public function required_expected_type(): string {
		return $this->required_expected_type;
	}

	/**
	 * Returns persisted ControlType or null when missing.
	 *
	 * @return string|null
	 */
	public function actual_expected_type(): ?string {
		return $this->actual_expected_type;
	}

	/**
	 * Returns whether this field map is mandatory for booking.
	 *
	 * @return bool
	 */
	public function is_required(): bool {
		return $this->is_required;
	}

	/**
	 * Returns whether this definition belongs to Release 1 fixed fields.
	 *
	 * @return bool
	 */
	public function is_fixed(): bool {
		return $this->is_fixed;
	}

	/**
	 * Returns compatibility status code.
	 *
	 * @return string
	 */
	public function status(): string {
		return $this->status;
	}

	/**
	 * Returns whether this mapping row is compatible.
	 *
	 * @return bool
	 */
	public function is_compatible(): bool {
		return self::STATUS_COMPATIBLE === $this->status;
	}

	/**
	 * Returns explicit UTC ISO 8601 verification timestamp, or null when missing.
	 *
	 * @return string|null
	 */
	public function verified_at_utc(): ?string {
		return $this->verified_at_utc;
	}

	/**
	 * Serializes non-secret admin diagnostic representation (mapping IDs omitted).
	 *
	 * @return array{
	 *     local_key:string,
	 *     didar_title:string,
	 *     required_expected_type:string,
	 *     actual_expected_type:?string,
	 *     is_required:bool,
	 *     is_fixed:bool,
	 *     status:string,
	 *     verified_at_utc:?string
	 * }
	 */
	public function to_array(): array {
		return [
			'local_key'              => $this->local_key,
			'didar_title'            => $this->didar_title,
			'required_expected_type' => $this->required_expected_type,
			'actual_expected_type'   => $this->actual_expected_type,
			'is_required'            => $this->is_required,
			'is_fixed'               => $this->is_fixed,
			'status'                 => $this->status,
			'verified_at_utc'        => $this->verified_at_utc,
		];
	}
}
