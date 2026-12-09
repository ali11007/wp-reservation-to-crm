<?php
/**
 * Request DTO for Didar Create Deal operation enforcing valid PersonId and omitting unapproved properties (IMP-027).
 *
 * @package MahanClinic\Booking\Didar\Adapter
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\Adapter;

/**
 * Encapsulates documented Create Deal fields (Title, PersonId, OwnerId, PipelineId, PipelineStageId, Fields) without SourceId, Description, or DealItems.
 */
final class CreateDealRequest {

	/**
	 * Prohibited Deal properties/local controls that must never enter Didar Deal.Fields.
	 *
	 * @var string[]
	 */
	private const DISALLOWED_FIELD_KEYS = [
		'sourceid',
		'source_id',
		'description',
		'dealitems',
		'deal_items',
		'terms',
		'terms_accepted',
		'captcha',
		'captcha_token',
		'captcha_answer',
	];

	/**
	 * Formatted Deal title.
	 *
	 * @var string
	 */
	private string $title;

	/**
	 * Validated non-empty Didar Person ID.
	 *
	 * @var string
	 */
	private string $person_id;

	/**
	 * Custom field map keyed by technical Didar field key.
	 *
	 * @var array<string, string>
	 */
	private array $fields;

	/**
	 * Optional configured owner ID override.
	 *
	 * @var string|null
	 */
	private ?string $owner_id;

	/**
	 * Optional configured pipeline ID override.
	 *
	 * @var string|null
	 */
	private ?string $pipeline_id;

	/**
	 * Optional configured pipeline stage ID override.
	 *
	 * @var string|null
	 */
	private ?string $pipeline_stage_id;

	/**
	 * Constructor.
	 *
	 * @param string                $title             Formatted Deal title.
	 * @param string                $person_id         Non-empty Didar Person ID.
	 * @param array<string, string> $fields            Custom field map keyed by Didar field key.
	 * @param string|null           $owner_id          Optional Didar owner runtime ID.
	 * @param string|null           $pipeline_id       Optional Didar pipeline runtime ID.
	 * @param string|null           $pipeline_stage_id Optional Didar pipeline stage runtime ID.
	 * @throws DidarAdapterException When PersonId/Title is empty, IDs are invalid, or Fields contain invalid keys/values.
	 */
	public function __construct(
		string $title,
		string $person_id,
		array $fields = [],
		?string $owner_id = null,
		?string $pipeline_id = null,
		?string $pipeline_stage_id = null
	) {
		$this->title             = self::validate_required_single_line( $title, 'title' );
		$this->person_id         = self::validate_required_single_line( $person_id, 'person_id' );
		$this->fields            = self::validate_fields( $fields );
		$this->owner_id          = null !== $owner_id ? self::validate_required_single_line( $owner_id, 'owner_id' ) : null;
		$this->pipeline_id       = null !== $pipeline_id ? self::validate_required_single_line( $pipeline_id, 'pipeline_id' ) : null;
		$this->pipeline_stage_id = null !== $pipeline_stage_id ? self::validate_required_single_line( $pipeline_stage_id, 'pipeline_stage_id' ) : null;
	}

	/**
	 * Returns Deal title.
	 *
	 * @return string
	 */
	public function title(): string {
		return $this->title;
	}

	/**
	 * Returns non-empty Didar Person ID.
	 *
	 * @return string
	 */
	public function person_id(): string {
		return $this->person_id;
	}

	/**
	 * Returns custom field values keyed by Didar technical field key.
	 *
	 * @return array<string, string>
	 */
	public function fields(): array {
		return $this->fields;
	}

	/**
	 * Returns optional owner ID override.
	 *
	 * @return string|null
	 */
	public function owner_id(): ?string {
		return $this->owner_id;
	}

	/**
	 * Returns optional pipeline ID override.
	 *
	 * @return string|null
	 */
	public function pipeline_id(): ?string {
		return $this->pipeline_id;
	}

	/**
	 * Returns optional pipeline stage ID override.
	 *
	 * @return string|null
	 */
	public function pipeline_stage_id(): ?string {
		return $this->pipeline_stage_id;
	}

	/**
	 * Builds the documented Didar Deal save payload omitting SourceId, Description, and DealItems.
	 *
	 * @param string|null $fallback_owner_id          Configured owner ID used when request owner_id is null.
	 * @param string|null $fallback_pipeline_id       Configured pipeline ID used when request pipeline_id is null.
	 * @param string|null $fallback_pipeline_stage_id Configured stage ID used when request pipeline_stage_id is null.
	 * @return array{Deal:array{Title:string,PersonId:string,OwnerId:string,PipelineId:string,PipelineStageId:string,Fields:array<string,string>}}
	 * @throws DidarAdapterException When required runtime IDs are missing.
	 */
	public function to_didar_payload(
		?string $fallback_owner_id = null,
		?string $fallback_pipeline_id = null,
		?string $fallback_pipeline_stage_id = null
	): array {
		$resolved_owner    = self::resolve_runtime_id( $this->owner_id, $fallback_owner_id, 'owner_id' );
		$resolved_pipeline = self::resolve_runtime_id( $this->pipeline_id, $fallback_pipeline_id, 'pipeline_id' );
		$resolved_stage    = self::resolve_runtime_id( $this->pipeline_stage_id, $fallback_pipeline_stage_id, 'pipeline_stage_id' );

		return [
			'Deal' => [
				'Title'           => $this->title,
				'PersonId'        => $this->person_id,
				'OwnerId'         => $resolved_owner,
				'PipelineId'      => $resolved_pipeline,
				'PipelineStageId' => $resolved_stage,
				'Fields'          => $this->fields,
			],
		];
	}

	/**
	 * Resolves and validates a required runtime ID from request override or transport fallback.
	 *
	 * @param string|null $preferred Request value.
	 * @param string|null $fallback  Transport configuration fallback.
	 * @param string      $label     Safe field identifier.
	 * @return string
	 * @throws DidarAdapterException When both are null or empty/invalid.
	 */
	private static function resolve_runtime_id( ?string $preferred, ?string $fallback, string $label ): string {
		if ( null !== $preferred ) {
			return $preferred;
		}

		if ( null === $fallback ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed safe field identifier only.
			throw DidarAdapterException::invalid_request( sprintf( 'Didar CreateDeal requires a non-empty %s.', $label ) );
		}

		return self::validate_required_single_line( $fallback, $label );
	}

	/**
	 * Validates non-empty single-line text without control characters.
	 *
	 * @param string $value Raw value.
	 * @param string $label Safe field identifier.
	 * @return string Trimmed value.
	 * @throws DidarAdapterException When empty or containing control characters.
	 */
	private static function validate_required_single_line( string $value, string $label ): string {
		$trimmed = trim( $value );
		if ( '' === $trimmed || 1 === preg_match( '/[\x00-\x1F\x7F]/', $trimmed ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed safe field identifier only.
			throw DidarAdapterException::invalid_request( sprintf( 'Didar CreateDeal %s must be a non-empty string without control characters.', $label ) );
		}

		return $trimmed;
	}

	/**
	 * Validates Deal.Fields keys and string values while blocking prohibited keys.
	 *
	 * @param array<mixed> $fields Candidate custom field map.
	 * @return array<string, string>
	 * @throws DidarAdapterException When keys or values violate Deal field constraints.
	 */
	private static function validate_fields( array $fields ): array {
		$validated = [];

		foreach ( $fields as $raw_key => $raw_value ) {
			if ( ! is_string( $raw_key ) ) {
				throw DidarAdapterException::invalid_request( 'Didar CreateDeal field keys must be non-empty strings.' );
			}

			$key = trim( $raw_key );
			if ( '' === $key || 1 === preg_match( '/[\x00-\x1F\x7F]/', $key ) ) {
				throw DidarAdapterException::invalid_request( 'Didar CreateDeal field keys cannot be empty or contain control characters.' );
			}

			if ( in_array( strtolower( $key ), self::DISALLOWED_FIELD_KEYS, true ) ) {
				throw DidarAdapterException::invalid_request( 'Didar CreateDeal fields cannot include SourceId, Description, DealItems, terms, or CAPTCHA values.' );
			}

			if ( ! is_string( $raw_value ) ) {
				throw DidarAdapterException::invalid_request( 'Didar CreateDeal field values must be strings.' );
			}

			if ( 1 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $raw_value ) ) {
				throw DidarAdapterException::invalid_request( 'Didar CreateDeal field values cannot contain disallowed control characters.' );
			}

			$validated[ $key ] = $raw_value;
		}

		return $validated;
	}
}
