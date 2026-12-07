<?php
/**
 * Persisted Didar field-map entity matching mc_didar_field_map (server-side only; mapping IDs never leave server).
 *
 * @package MahanClinic\Booking\Didar\FieldMap
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\FieldMap;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Support\Time\InstantCodec;

/**
 * Represents one row of mc_didar_field_map.
 */
final class DidarFieldMapRecord {

	/**
	 * Maximum VARCHAR(100) local_key length.
	 *
	 * @var int
	 */
	public const MAX_LOCAL_KEY_LENGTH = 100;

	/**
	 * Maximum VARCHAR(191) didar_key length.
	 *
	 * @var int
	 */
	public const MAX_DIDAR_KEY_LENGTH = 191;

	/**
	 * Maximum VARCHAR(32) expected_type length.
	 *
	 * @var int
	 */
	public const MAX_EXPECTED_TYPE_LENGTH = 32;

	/**
	 * Canonical local field key.
	 *
	 * @var string
	 */
	private string $local_key;

	/**
	 * Didar technical Deal custom-field key.
	 *
	 * @var string
	 */
	private string $didar_key;

	/**
	 * Persisted Didar ControlType string.
	 *
	 * @var string
	 */
	private string $expected_type;

	/**
	 * Whether mapping is marked required in DB.
	 *
	 * @var bool
	 */
	private bool $is_required;

	/**
	 * Explicit UTC metadata verification timestamp.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $verified_at;

	/**
	 * Explicit UTC creation timestamp.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $created_at;

	/**
	 * Explicit UTC update timestamp.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $updated_at;

	/**
	 * Constructor.
	 *
	 * @param string            $local_key     Canonical local field key.
	 * @param string            $didar_key     Didar technical key.
	 * @param string            $expected_type Expected ControlType.
	 * @param bool              $is_required   Required flag.
	 * @param DateTimeImmutable $verified_at   UTC verification timestamp.
	 * @param DateTimeImmutable $created_at    UTC creation timestamp.
	 * @param DateTimeImmutable $updated_at    UTC update timestamp.
	 */
	public function __construct(
		string $local_key,
		string $didar_key,
		string $expected_type,
		bool $is_required,
		DateTimeImmutable $verified_at,
		DateTimeImmutable $created_at,
		DateTimeImmutable $updated_at
	) {
		$utc                 = new DateTimeZone( 'UTC' );
		$this->local_key     = $local_key;
		$this->didar_key     = $didar_key;
		$this->expected_type = $expected_type;
		$this->is_required   = $is_required;
		$this->verified_at   = $verified_at->setTimezone( $utc );
		$this->created_at    = $created_at->setTimezone( $utc );
		$this->updated_at    = $updated_at->setTimezone( $utc );
	}

	/**
	 * Hydrates a DidarFieldMapRecord from an associative mc_didar_field_map database row.
	 *
	 * Preserves incompatible stored control types or keys so readiness evaluation can mark booking disabled rather than crashing.
	 *
	 * @param array<string, mixed> $row Database row.
	 * @return self
	 * @throws DidarFieldMapException When required columns are missing.
	 */
	public static function from_row( array $row ): self {
		foreach ( [ 'local_key', 'didar_key', 'expected_type', 'is_required', 'verified_at', 'created_at', 'updated_at' ] as $col ) {
			if ( ! array_key_exists( $col, $row ) || null === $row[ $col ] ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed schema column identifier.
				throw new DidarFieldMapException( sprintf( 'Missing required mc_didar_field_map column "%s".', $col ) );
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}

		return new self(
			trim( (string) $row['local_key'] ),
			trim( (string) $row['didar_key'] ),
			trim( (string) $row['expected_type'] ),
			1 === (int) $row['is_required'],
			InstantCodec::parse_db_utc( (string) $row['verified_at'] ),
			InstantCodec::parse_db_utc( (string) $row['created_at'] ),
			InstantCodec::parse_db_utc( (string) $row['updated_at'] )
		);
	}

	/**
	 * Validates canonical local field key syntax and schema length.
	 *
	 * @param string $local_key Raw local key.
	 * @return string Validated key.
	 * @throws DidarFieldMapException When invalid or exceeding 100 chars.
	 */
	public static function validate_local_key( string $local_key ): string {
		$trimmed = trim( $local_key );
		if ( strlen( $trimmed ) > self::MAX_LOCAL_KEY_LENGTH || 1 !== preg_match( '/^[a-z][a-z0-9_]{1,99}$/', $trimmed ) ) {
			throw new DidarFieldMapException( 'Didar map local_key must match ^[a-z][a-z0-9_]{1,99}$.' );
		}

		return $trimmed;
	}

	/**
	 * Validates Didar custom-field technical key syntax and schema length.
	 *
	 * @param string $didar_key Raw Didar field key.
	 * @return string Validated key.
	 * @throws DidarFieldMapException When empty, too long, or containing unsafe/whitespace characters.
	 */
	public static function validate_didar_key( string $didar_key ): string {
		$trimmed = trim( $didar_key );
		if ( '' === $trimmed || strlen( $trimmed ) > self::MAX_DIDAR_KEY_LENGTH ) {
			throw new DidarFieldMapException( 'Didar map didar_key must be between 1 and 191 characters.' );
		}

		if ( 1 !== preg_match( '/^[A-Za-z0-9_.-]+$/', $trimmed ) ) {
			throw new DidarFieldMapException( 'Didar map didar_key contains invalid characters.' );
		}

		return $trimmed;
	}

	/**
	 * Validates expected Didar ControlType value before persistence.
	 *
	 * @param string $expected_type ControlType string.
	 * @return string Validated type.
	 * @throws DidarFieldMapException When unsupported or exceeding 32 chars.
	 */
	public static function validate_expected_type( string $expected_type ): string {
		$trimmed = trim( $expected_type );
		if ( strlen( $trimmed ) > self::MAX_EXPECTED_TYPE_LENGTH || ! in_array( $trimmed, ApprovedFieldDefinition::SUPPORTED_CONTROL_TYPES, true ) ) {
			throw new DidarFieldMapException( 'Unsupported Didar map expected_type.' );
		}

		return $trimmed;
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
	 * Returns Didar technical Deal field key (server-side only).
	 *
	 * @return string
	 */
	public function didar_key(): string {
		return $this->didar_key;
	}

	/**
	 * Returns persisted expected ControlType string.
	 *
	 * @return string
	 */
	public function expected_type(): string {
		return $this->expected_type;
	}

	/**
	 * Returns whether map is marked required.
	 *
	 * @return bool
	 */
	public function is_required(): bool {
		return $this->is_required;
	}

	/**
	 * Returns UTC metadata verification timestamp.
	 *
	 * @return DateTimeImmutable
	 */
	public function verified_at(): DateTimeImmutable {
		return $this->verified_at;
	}

	/**
	 * Returns UTC creation timestamp.
	 *
	 * @return DateTimeImmutable
	 */
	public function created_at(): DateTimeImmutable {
		return $this->created_at;
	}

	/**
	 * Returns UTC update timestamp.
	 *
	 * @return DateTimeImmutable
	 */
	public function updated_at(): DateTimeImmutable {
		return $this->updated_at;
	}
}
