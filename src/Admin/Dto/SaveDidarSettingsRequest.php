<?php
/**
 * Strict administrator request DTO for saving Didar CRM configuration without SourceId or secret echo (IMP-047).
 *
 * @package MahanClinic\Booking\Admin\Dto
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Dto;

use MahanClinic\Booking\Admin\Http\AdminInputValidationException;
use MahanClinic\Booking\Admin\Http\AdminRequestInput;
use MahanClinic\Booking\Didar\Settings\DidarSettingsRecord;

/**
 * Validates Didar integration settings input strictly while blocking SourceId configuration attempts.
 */
final class SaveDidarSettingsRequest {

	/**
	 * Whether Didar integration should be enabled.
	 *
	 * @var bool
	 */
	private bool $is_enabled;

	/**
	 * Configured Didar HTTPS base URL.
	 *
	 * @var string
	 */
	private string $base_url;

	/**
	 * Optional new plaintext API key (omitted/null retains existing stored ciphertext).
	 *
	 * @var string|null
	 */
	private ?string $api_key;

	/**
	 * Configured Didar shared owner ID.
	 *
	 * @var string
	 */
	private string $owner_id;

	/**
	 * Configured Didar pipeline ID.
	 *
	 * @var string
	 */
	private string $pipeline_id;

	/**
	 * Configured Didar stage ID.
	 *
	 * @var string
	 */
	private string $stage_id;

	/**
	 * Constructor.
	 *
	 * @param bool        $is_enabled  Integration enabled flag.
	 * @param string      $base_url    HTTPS base URL.
	 * @param string|null $api_key     Optional new API key string.
	 * @param string      $owner_id    Owner runtime ID.
	 * @param string      $pipeline_id Pipeline runtime ID.
	 * @param string      $stage_id    Stage runtime ID.
	 */
	public function __construct(
		bool $is_enabled,
		string $base_url,
		?string $api_key,
		string $owner_id,
		string $pipeline_id,
		string $stage_id
	) {
		$this->is_enabled  = $is_enabled;
		$this->base_url    = $base_url;
		$this->api_key     = $api_key;
		$this->owner_id    = $owner_id;
		$this->pipeline_id = $pipeline_id;
		$this->stage_id    = $stage_id;
	}

	/**
	 * Parses and strictly validates Didar settings write payload.
	 *
	 * @param AdminRequestInput $input Request input reader.
	 * @return self
	 * @throws AdminInputValidationException When SourceId is supplied, unexpected keys exist, or required fields are invalid.
	 */
	public static function from_input( AdminRequestInput $input ): self {
		if ( $input->has( 'source_id' ) || $input->has( 'SourceId' ) || $input->has( 'sourceId' ) ) {
			throw new AdminInputValidationException(
				'SourceId is out of scope and cannot be configured.',
				'mc_didar_source_id_forbidden',
				400,
				'source_id'
			);
		}

		foreach ( array_keys( $input->body_params() ) as $raw_key ) {
			if ( is_string( $raw_key ) && 1 === preg_match( '/source_?id/i', $raw_key ) ) {
				throw new AdminInputValidationException(
					'SourceId is out of scope and cannot be configured.',
					'mc_didar_source_id_forbidden',
					400,
					'source_id'
				);
			}
		}

		$input->assert_allowed_body_keys(
			[
				'is_enabled',
				'base_url',
				'api_key',
				'owner_id',
				'pipeline_id',
				'stage_id',
			]
		);

		$is_enabled  = $input->require_bool( 'is_enabled' );
		$base_url    = $input->optional_string( 'base_url' ) ?? DidarSettingsRecord::DEFAULT_BASE_URL;
		$api_key     = $input->optional_string( 'api_key' );
		$owner_id    = $input->optional_string( 'owner_id' ) ?? '';
		$pipeline_id = $input->optional_string( 'pipeline_id' ) ?? '';
		$stage_id    = $input->optional_string( 'stage_id' ) ?? '';

		if ( $is_enabled ) {
			if ( '' === trim( $base_url ) ) {
				throw new AdminInputValidationException( 'Didar base_url is required when enabling integration.', 'mc_admin_invalid_input', 400, 'base_url' );
			}
			if ( '' === trim( $owner_id ) ) {
				throw new AdminInputValidationException( 'Didar owner_id is required when enabling integration.', 'mc_admin_invalid_input', 400, 'owner_id' );
			}
			if ( '' === trim( $pipeline_id ) ) {
				throw new AdminInputValidationException( 'Didar pipeline_id is required when enabling integration.', 'mc_admin_invalid_input', 400, 'pipeline_id' );
			}
			if ( '' === trim( $stage_id ) ) {
				throw new AdminInputValidationException( 'Didar stage_id is required when enabling integration.', 'mc_admin_invalid_input', 400, 'stage_id' );
			}
		}

		return new self(
			$is_enabled,
			$base_url,
			$api_key,
			$owner_id,
			$pipeline_id,
			$stage_id
		);
	}

	/**
	 * Converts validated DTO to the array expected by DidarSettingsService::save_settings().
	 *
	 * @return array<string, mixed>
	 */
	public function to_service_input(): array {
		$payload = [
			'is_enabled'  => $this->is_enabled,
			'base_url'    => $this->base_url,
			'owner_id'    => $this->owner_id,
			'pipeline_id' => $this->pipeline_id,
			'stage_id'    => $this->stage_id,
		];

		if ( null !== $this->api_key && '' !== trim( $this->api_key ) ) {
			$payload['api_key'] = $this->api_key;
		}

		return $payload;
	}
}
