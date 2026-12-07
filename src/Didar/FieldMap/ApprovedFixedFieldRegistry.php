<?php
/**
 * Developer-maintained registry of approved fixed Release 1 Didar Deal custom-field mappings (didar-deal-field-mapping.md).
 *
 * @package MahanClinic\Booking\Didar\FieldMap
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\FieldMap;

/**
 * Authoritative code registry of approved Deal field mappings; Release 1 includes no service-specific extras.
 */
final class ApprovedFixedFieldRegistry {

	/**
	 * Approved metadata verification timestamp from clinic custom-field review (UTC).
	 *
	 * @var string
	 */
	public const DEFAULT_VERIFIED_AT_UTC = '2026-12-06 00:00:00.000000';

	/**
	 * Canonical local keys for the 11 fixed Release 1 Deal fields.
	 */
	public const KEY_FIRST_NAME       = 'first_name';
	public const KEY_LAST_NAME        = 'last_name';
	public const KEY_MOBILE           = 'mobile';
	public const KEY_AGE              = 'age';
	public const KEY_GENDER           = 'gender';
	public const KEY_SERVICE_NAME_FA  = 'service_name_fa';
	public const KEY_SERVICE_ID       = 'service_id';
	public const KEY_DOCTOR_NAME_FA   = 'doctor_name_fa';
	public const KEY_DOCTOR_ID        = 'doctor_id';
	public const KEY_APPOINTMENT_DATE = 'appointment_date';
	public const KEY_APPOINTMENT_TIME = 'appointment_time';

	/**
	 * Reserved public/form keys that may never be registered as extra fields.
	 *
	 * @var string[]
	 */
	private const RESERVED_EXTRA_KEYS = [
		'first_name',
		'last_name',
		'mobile',
		'phone',
		'age',
		'gender',
		'service_id',
		'service_name_fa',
		'doctor_id',
		'doctor_name_fa',
		'appointment_date',
		'appointment_time',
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
	 * Fixed Release 1 definitions indexed by local_key.
	 *
	 * @var array<string, ApprovedFieldDefinition>
	 */
	private array $fixed_definitions = [];

	/**
	 * Approved post-Release-1 extra definitions indexed by local_key (empty in Release 1).
	 *
	 * @var array<string, ApprovedFieldDefinition>
	 */
	private array $extra_definitions = [];

	/**
	 * Constructor.
	 *
	 * @param ApprovedFieldDefinition[] $approved_extras Optional post-Release-1 approved extra definitions (empty in Release 1).
	 * @throws DidarFieldMapException When duplicate keys, duplicate didar_keys, or reserved collisions occur.
	 */
	public function __construct( array $approved_extras = [] ) {
		foreach ( self::build_release_1_fixed_definitions() as $definition ) {
			$this->fixed_definitions[ $definition->local_key() ] = $definition;
		}

		$seen_didar_keys = [];
		foreach ( $this->fixed_definitions as $definition ) {
			$didar_lower                     = strtolower( $definition->didar_key() );
			$seen_didar_keys[ $didar_lower ] = $definition->local_key();
		}

		foreach ( $approved_extras as $extra ) {
			if ( ! $extra instanceof ApprovedFieldDefinition ) {
				throw new DidarFieldMapException( 'Approved extra entries must be ApprovedFieldDefinition instances.' );
			}

			if ( $extra->is_fixed() ) {
				throw new DidarFieldMapException( 'Approved extras cannot be registered as fixed Release 1 mappings.' );
			}

			$local_key = $extra->local_key();
			if ( isset( $this->fixed_definitions[ $local_key ] ) || in_array( $local_key, self::RESERVED_EXTRA_KEYS, true ) ) {
				throw new DidarFieldMapException( 'Approved extra key collides with a fixed or reserved booking key.' );
			}

			if ( isset( $this->extra_definitions[ $local_key ] ) ) {
				throw new DidarFieldMapException( 'Duplicate approved extra local key.' );
			}

			$didar_lower = strtolower( $extra->didar_key() );
			if ( isset( $seen_didar_keys[ $didar_lower ] ) ) {
				throw new DidarFieldMapException( 'Approved extra Didar field key must be globally unique.' );
			}

			$seen_didar_keys[ $didar_lower ]       = $local_key;
			$this->extra_definitions[ $local_key ] = $extra;
		}
	}

	/**
	 * Returns all 11 fixed Release 1 Deal mappings indexed by local_key.
	 *
	 * @return array<string, ApprovedFieldDefinition>
	 */
	public function fixed_definitions(): array {
		return $this->fixed_definitions;
	}

	/**
	 * Returns registered post-Release-1 approved extra mappings indexed by local_key (empty in Release 1).
	 *
	 * @return array<string, ApprovedFieldDefinition>
	 */
	public function extra_definitions(): array {
		return $this->extra_definitions;
	}

	/**
	 * Returns all approved definitions (fixed + approved extras) indexed by local_key.
	 *
	 * @return array<string, ApprovedFieldDefinition>
	 */
	public function all_definitions(): array {
		return array_merge( $this->fixed_definitions, $this->extra_definitions );
	}

	/**
	 * Finds an approved definition by local_key.
	 *
	 * @param string $local_key Canonical local key.
	 * @return ApprovedFieldDefinition|null
	 */
	public function find( string $local_key ): ?ApprovedFieldDefinition {
		$trimmed = trim( $local_key );

		return $this->fixed_definitions[ $trimmed ] ?? $this->extra_definitions[ $trimmed ] ?? null;
	}

	/**
	 * Returns whether the key belongs to the 11 required Release 1 fixed fields.
	 *
	 * @param string $local_key Canonical local key.
	 * @return bool
	 */
	public function is_fixed_local_key( string $local_key ): bool {
		return isset( $this->fixed_definitions[ trim( $local_key ) ] );
	}

	/**
	 * Returns whether the key belongs to an explicitly approved post-Release-1 extra definition.
	 *
	 * @param string $local_key Canonical extra field key.
	 * @return bool
	 */
	public function is_approved_extra_key( string $local_key ): bool {
		return isset( $this->extra_definitions[ trim( $local_key ) ] );
	}

	/**
	 * Returns the canonical Release 1 fixed Deal field mappings verbatim from didar-deal-field-mapping.md.
	 *
	 * @return ApprovedFieldDefinition[]
	 */
	private static function build_release_1_fixed_definitions(): array {
		return [
			new ApprovedFieldDefinition(
				self::KEY_FIRST_NAME,
				'Field_8783_0_23',
				'نام',
				ApprovedFieldDefinition::TYPE_TEXTBOX,
				true,
				true
			),
			new ApprovedFieldDefinition(
				self::KEY_LAST_NAME,
				'Field_8783_0_24',
				'نام خانوادگی',
				ApprovedFieldDefinition::TYPE_TEXTBOX,
				true,
				true
			),
			new ApprovedFieldDefinition(
				self::KEY_MOBILE,
				'Field_8783_0_25',
				'موبایل',
				ApprovedFieldDefinition::TYPE_TEXTBOX,
				true,
				true
			),
			new ApprovedFieldDefinition(
				self::KEY_AGE,
				'Field_8783_0_26',
				'سن',
				ApprovedFieldDefinition::TYPE_TEXTBOX,
				true,
				true
			),
			new ApprovedFieldDefinition(
				self::KEY_GENDER,
				'Field_8783_4_27',
				'جنسیت',
				ApprovedFieldDefinition::TYPE_DROPDOWN,
				true,
				true,
				[ 'مرد', 'زن' ]
			),
			new ApprovedFieldDefinition(
				self::KEY_SERVICE_NAME_FA,
				'Field_8783_1_4',
				'شرح خدمت',
				ApprovedFieldDefinition::TYPE_TEXTAREA,
				true,
				true
			),
			new ApprovedFieldDefinition(
				self::KEY_SERVICE_ID,
				'Field_8783_0_28',
				'شناسه خدمت',
				ApprovedFieldDefinition::TYPE_TEXTBOX,
				true,
				true
			),
			new ApprovedFieldDefinition(
				self::KEY_DOCTOR_NAME_FA,
				'Field_8783_0_29',
				'نام پزشک',
				ApprovedFieldDefinition::TYPE_TEXTBOX,
				true,
				true
			),
			new ApprovedFieldDefinition(
				self::KEY_DOCTOR_ID,
				'Field_8783_0_30',
				'شناسه پزشک',
				ApprovedFieldDefinition::TYPE_TEXTBOX,
				true,
				true
			),
			new ApprovedFieldDefinition(
				self::KEY_APPOINTMENT_DATE,
				'Field_8783_0_31',
				'تاریخ نوبت',
				ApprovedFieldDefinition::TYPE_TEXTBOX,
				true,
				true
			),
			new ApprovedFieldDefinition(
				self::KEY_APPOINTMENT_TIME,
				'Field_8783_0_32',
				'ساعت نوبت',
				ApprovedFieldDefinition::TYPE_TEXTBOX,
				true,
				true
			),
		];
	}
}
