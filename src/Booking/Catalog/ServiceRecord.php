<?php
/**
 * Immutable Service domain entity matching mc_services (BR-004 / BR-015 / BR-023 / Service catalog).
 *
 * @package MahanClinic\Booking\Booking\Catalog
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Catalog;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Uuid;

/**
 * Represents a clinic service with localized names, inclusive age/gender eligibility rules, and canonical text-only extras.
 */
final class ServiceRecord {

	/**
	 * Gender rule allowing any customer gender.
	 *
	 * @var string
	 */
	public const GENDER_ANY = 'any';

	/**
	 * Gender rule restricting service to male customers.
	 *
	 * @var string
	 */
	public const GENDER_MALE = 'male';

	/**
	 * Gender rule restricting service to female customers.
	 *
	 * @var string
	 */
	public const GENDER_FEMALE = 'female';

	/**
	 * Allowlisted gender_rule ENUM values in mc_services.
	 *
	 * @var string[]
	 */
	public const ALLOWED_GENDER_RULES = [
		self::GENDER_ANY,
		self::GENDER_MALE,
		self::GENDER_FEMALE,
	];

	/**
	 * Minimum valid whole-year human age.
	 *
	 * @var int
	 */
	public const MIN_ALLOWED_AGE = 0;

	/**
	 * Maximum valid whole-year human age.
	 *
	 * @var int
	 */
	public const MAX_ALLOWED_AGE = 150;

	/**
	 * 16-byte binary service UUID.
	 *
	 * @var string
	 */
	private string $service_id_binary;

	/**
	 * Canonical hyphenated service UUID string.
	 *
	 * @var string
	 */
	private string $service_id;

	/**
	 * Explicit three-locale service names.
	 *
	 * @var LocalizedNameSet
	 */
	private LocalizedNameSet $names;

	/**
	 * Whether the service is active.
	 *
	 * @var bool
	 */
	private bool $is_active;

	/**
	 * Optional WordPress media attachment ID for service thumbnail.
	 *
	 * @var int|null
	 */
	private ?int $thumbnail_id;

	/**
	 * Gender eligibility rule ('any', 'male', 'female').
	 *
	 * @var string
	 */
	private string $gender_rule;

	/**
	 * Inclusive minimum age or null.
	 *
	 * @var int|null
	 */
	private ?int $min_age;

	/**
	 * Inclusive maximum age or null.
	 *
	 * @var int|null
	 */
	private ?int $max_age;

	/**
	 * Canonical text-only extra field definitions indexed by stable key.
	 *
	 * @var array<string, ServiceExtraField>
	 */
	private array $extras;

	/**
	 * UTC creation timestamp.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $created_at;

	/**
	 * UTC update timestamp.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $updated_at;

	/**
	 * Constructor.
	 *
	 * @param string              $service_id_binary 16-byte binary UUID.
	 * @param LocalizedNameSet    $names             Explicit localized names.
	 * @param bool                $is_active         Active flag.
	 * @param string              $gender_rule       One of 'any', 'male', 'female'.
	 * @param int|null            $min_age           Inclusive min age or null.
	 * @param int|null            $max_age           Inclusive max age or null.
	 * @param ServiceExtraField[] $extras            Canonical extra field definitions.
	 * @param DateTimeImmutable   $created_at        UTC creation timestamp.
	 * @param DateTimeImmutable   $updated_at        UTC update timestamp.
	 * @param int|null            $thumbnail_id      Optional WordPress image attachment ID.
	 * @throws CatalogValidationException When UUID, gender rule, age bounds, thumbnail ID, or duplicate extra keys are invalid.
	 */
	public function __construct(
		string $service_id_binary,
		LocalizedNameSet $names,
		bool $is_active,
		string $gender_rule,
		?int $min_age,
		?int $max_age,
		array $extras,
		DateTimeImmutable $created_at,
		DateTimeImmutable $updated_at,
		?int $thumbnail_id = null
	) {
		if ( ! Uuid::is_valid_binary( $service_id_binary ) ) {
			throw new CatalogValidationException( 'Service ID must be a 16-byte binary UUID.' );
		}

		if ( null !== $thumbnail_id && $thumbnail_id < 1 ) {
			throw new CatalogValidationException( 'Service thumbnail attachment ID must be a positive integer.' );
		}

		if ( ! in_array( $gender_rule, self::ALLOWED_GENDER_RULES, true ) ) {
			throw new CatalogValidationException( 'Invalid service gender rule.' );
		}

		self::validate_age_bounds( $min_age, $max_age );

		$indexed_extras = [];
		foreach ( $extras as $extra ) {
			if ( ! $extra instanceof ServiceExtraField ) {
				throw new CatalogValidationException( 'Service extras must be ServiceExtraField instances.' );
			}

			$key = $extra->key();
			if ( isset( $indexed_extras[ $key ] ) ) {
				throw new CatalogValidationException( 'Duplicate service extra field key.' );
			}

			$indexed_extras[ $key ] = $extra;
		}

		$utc                     = new DateTimeZone( 'UTC' );
		$this->service_id_binary = $service_id_binary;
		$this->service_id        = Uuid::from_binary( $service_id_binary );
		$this->names             = $names;
		$this->is_active         = $is_active;
		$this->thumbnail_id      = $thumbnail_id;
		$this->gender_rule       = $gender_rule;
		$this->min_age           = $min_age;
		$this->max_age           = $max_age;
		$this->extras            = $indexed_extras;
		$this->created_at        = $created_at->setTimezone( $utc );
		$this->updated_at        = $updated_at->setTimezone( $utc );
	}

	/**
	 * Hydrates a ServiceRecord from a mc_services database row.
	 *
	 * @param array<string, mixed> $row Database row.
	 * @return self
	 * @throws CatalogValidationException When required columns or fields_json are invalid.
	 */
	public static function from_row( array $row ): self {
		foreach ( [ 'service_id', 'name_fa', 'name_ar', 'name_en', 'is_active', 'gender_rule', 'fields_json', 'created_at', 'updated_at' ] as $col ) {
			if ( ! array_key_exists( $col, $row ) || null === $row[ $col ] ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed schema column identifier.
				throw new CatalogValidationException( sprintf( 'Missing required mc_services column "%s".', $col ) );
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}

		$min_age = array_key_exists( 'min_age', $row ) && null !== $row['min_age'] ? (int) $row['min_age'] : null;
		$max_age = array_key_exists( 'max_age', $row ) && null !== $row['max_age'] ? (int) $row['max_age'] : null;

		$decoded_extras = json_decode( (string) $row['fields_json'], true );
		if ( ! is_array( $decoded_extras ) ) {
			throw new CatalogValidationException( 'Stored mc_services.fields_json must be a valid JSON array.' );
		}

		$extras = [];
		foreach ( $decoded_extras as $raw_extra ) {
			if ( ! is_array( $raw_extra ) ) {
				throw new CatalogValidationException( 'Invalid entry in mc_services.fields_json.' );
			}
			$extras[] = ServiceExtraField::from_array( $raw_extra );
		}

		$thumbnail_id = array_key_exists( 'thumbnail_id', $row ) && null !== $row['thumbnail_id'] ? (int) $row['thumbnail_id'] : null;

		return new self(
			(string) $row['service_id'],
			new LocalizedNameSet(
				(string) $row['name_fa'],
				(string) $row['name_ar'],
				(string) $row['name_en']
			),
			1 === (int) $row['is_active'],
			(string) $row['gender_rule'],
			$min_age,
			$max_age,
			$extras,
			InstantCodec::parse_db_utc( (string) $row['created_at'] ),
			InstantCodec::parse_db_utc( (string) $row['updated_at'] ),
			$thumbnail_id
		);
	}

	/**
	 * Validates inclusive whole-year min_age / max_age bounds.
	 *
	 * @param int|null $min_age Inclusive minimum age or null.
	 * @param int|null $max_age Inclusive maximum age or null.
	 * @return void
	 * @throws CatalogValidationException When bounds are out of range or min_age > max_age.
	 */
	public static function validate_age_bounds( ?int $min_age, ?int $max_age ): void {
		if ( null !== $min_age && ( $min_age < self::MIN_ALLOWED_AGE || $min_age > self::MAX_ALLOWED_AGE ) ) {
			throw new CatalogValidationException( 'Service minimum age must be between 0 and 150.' );
		}

		if ( null !== $max_age && ( $max_age < self::MIN_ALLOWED_AGE || $max_age > self::MAX_ALLOWED_AGE ) ) {
			throw new CatalogValidationException( 'Service maximum age must be between 0 and 150.' );
		}

		if ( null !== $min_age && null !== $max_age && $min_age > $max_age ) {
			throw new CatalogValidationException( 'Service minimum age cannot exceed maximum age.' );
		}
	}

	/**
	 * Returns 16-byte binary service UUID.
	 *
	 * @return string
	 */
	public function service_id_binary(): string {
		return $this->service_id_binary;
	}

	/**
	 * Returns canonical hyphenated service UUID string.
	 *
	 * @return string
	 */
	public function service_id(): string {
		return $this->service_id;
	}

	/**
	 * Returns explicit three-locale service names.
	 *
	 * @return LocalizedNameSet
	 */
	public function names(): LocalizedNameSet {
		return $this->names;
	}

	/**
	 * Returns whether service is active.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return $this->is_active;
	}

	/**
	 * Returns optional WordPress image attachment ID for the service thumbnail.
	 *
	 * @return int|null
	 */
	public function thumbnail_id(): ?int {
		return $this->thumbnail_id;
	}

	/**
	 * Returns gender eligibility rule ('any', 'male', or 'female').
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
	 * Returns all configured extra field definitions.
	 *
	 * @return ServiceExtraField[]
	 */
	public function extras(): array {
		return array_values( $this->extras );
	}

	/**
	 * Returns only extra fields marked public (and optionally verified against a mapping checker).
	 *
	 * @param ExtraFieldMappingCheckerInterface|null $mapping_checker Optional mapping-publication verifier.
	 * @return ServiceExtraField[]
	 */
	public function published_extras( ?ExtraFieldMappingCheckerInterface $mapping_checker = null ): array {
		$published = [];

		foreach ( $this->extras as $extra ) {
			if ( ! $extra->is_public() ) {
				continue;
			}

			if ( null !== $mapping_checker && ! $mapping_checker->is_extra_key_mapped_and_compatible( $extra->key() ) ) {
				continue;
			}

			$published[] = $extra;
		}

		return $published;
	}

	/**
	 * Serializes configured extras into canonical JSON for mc_services.fields_json.
	 *
	 * @return string
	 * @throws CatalogValidationException When JSON encoding fails.
	 */
	public function serialize_fields_json(): string {
		$items = array_map(
			static function ( ServiceExtraField $field ): array {
				return $field->to_array();
			},
			array_values( $this->extras )
		);

		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure-PHP fallback when WordPress wp_json_encode() is unavailable.
		$json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $items ) : json_encode( $items );
		if ( ! is_string( $json ) ) {
			throw new CatalogValidationException( 'Failed to encode service extra field schema.' );
		}

		return $json;
	}

	/**
	 * Evaluates inclusive whole-number age eligibility against service min/max bounds.
	 *
	 * @param int $age Customer whole-year age.
	 * @return bool
	 */
	public function is_age_eligible( int $age ): bool {
		if ( $age < self::MIN_ALLOWED_AGE || $age > self::MAX_ALLOWED_AGE ) {
			return false;
		}

		if ( null !== $this->min_age && $age < $this->min_age ) {
			return false;
		}

		if ( null !== $this->max_age && $age > $this->max_age ) {
			return false;
		}

		return true;
	}

	/**
	 * Evaluates customer gender eligibility ('male' or 'female') against service gender_rule.
	 *
	 * @param string $customer_gender Normalized customer gender ('male' or 'female').
	 * @return bool
	 */
	public function is_gender_eligible( string $customer_gender ): bool {
		if ( ! in_array( $customer_gender, [ self::GENDER_MALE, self::GENDER_FEMALE ], true ) ) {
			return false;
		}

		if ( self::GENDER_ANY === $this->gender_rule ) {
			return true;
		}

		return $this->gender_rule === $customer_gender;
	}

	/**
	 * Evaluates combined active, age, and gender eligibility for a customer.
	 *
	 * @param int    $age             Customer whole-year age.
	 * @param string $customer_gender Customer gender ('male' or 'female').
	 * @return bool
	 */
	public function is_customer_eligible( int $age, string $customer_gender ): bool {
		return $this->is_active
			&& $this->is_age_eligible( $age )
			&& $this->is_gender_eligible( $customer_gender );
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
