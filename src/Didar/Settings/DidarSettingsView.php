<?php
/**
 * Secret-free administrator view DTO for Didar settings (API key and SourceId are never present).
 *
 * @package MahanClinic\Booking\Didar\Settings
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\Settings;

/**
 * Exposes safe Didar configuration status to authorized administrators without rendering secrets or API keys.
 */
final class DidarSettingsView {

	/**
	 * Whether Didar booking integration is enabled.
	 *
	 * @var bool
	 */
	private bool $is_enabled;

	/**
	 * Configured HTTPS base URL.
	 *
	 * @var string
	 */
	private string $base_url;

	/**
	 * Whether an encrypted API key is currently stored (boolean indicator only; key never rendered).
	 *
	 * @var bool
	 */
	private bool $has_api_key;

	/**
	 * Key version of the stored ciphertext.
	 *
	 * @var int
	 */
	private int $key_version;

	/**
	 * Configured shared owner ID.
	 *
	 * @var string
	 */
	private string $owner_id;

	/**
	 * Configured pipeline ID.
	 *
	 * @var string
	 */
	private string $pipeline_id;

	/**
	 * Configured stage ID.
	 *
	 * @var string
	 */
	private string $stage_id;

	/**
	 * Whether all required settings are complete (local configuration gate only).
	 *
	 * @var bool
	 */
	private bool $is_complete;

	/**
	 * Optional explicit UTC ISO 8601 updated timestamp.
	 *
	 * @var string|null
	 */
	private ?string $updated_at_utc;

	/**
	 * Constructor.
	 *
	 * @param bool        $is_enabled     Enabled state.
	 * @param string      $base_url       HTTPS base URL.
	 * @param bool        $has_api_key    Whether encrypted key is persisted.
	 * @param int         $key_version    Encryption key version.
	 * @param string      $owner_id       Owner runtime ID.
	 * @param string      $pipeline_id    Pipeline runtime ID.
	 * @param string      $stage_id       Stage runtime ID.
	 * @param bool        $is_complete    Local completeness status.
	 * @param string|null $updated_at_utc UTC update timestamp or null.
	 */
	public function __construct(
		bool $is_enabled,
		string $base_url,
		bool $has_api_key,
		int $key_version,
		string $owner_id,
		string $pipeline_id,
		string $stage_id,
		bool $is_complete,
		?string $updated_at_utc
	) {
		$this->is_enabled     = $is_enabled;
		$this->base_url       = $base_url;
		$this->has_api_key    = $has_api_key;
		$this->key_version    = $key_version;
		$this->owner_id       = $owner_id;
		$this->pipeline_id    = $pipeline_id;
		$this->stage_id       = $stage_id;
		$this->is_complete    = $is_complete;
		$this->updated_at_utc = $updated_at_utc;
	}

	/**
	 * Returns whether Didar integration is enabled.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return $this->is_enabled;
	}

	/**
	 * Returns configured HTTPS base URL.
	 *
	 * @return string
	 */
	public function base_url(): string {
		return $this->base_url;
	}

	/**
	 * Returns whether an encrypted API key is stored (never the key itself).
	 *
	 * @return bool
	 */
	public function has_api_key(): bool {
		return $this->has_api_key;
	}

	/**
	 * Returns encryption key version.
	 *
	 * @return int
	 */
	public function key_version(): int {
		return $this->key_version;
	}

	/**
	 * Returns configured owner ID.
	 *
	 * @return string
	 */
	public function owner_id(): string {
		return $this->owner_id;
	}

	/**
	 * Returns configured pipeline ID.
	 *
	 * @return string
	 */
	public function pipeline_id(): string {
		return $this->pipeline_id;
	}

	/**
	 * Returns configured stage ID.
	 *
	 * @return string
	 */
	public function stage_id(): string {
		return $this->stage_id;
	}

	/**
	 * Returns whether required configuration is complete.
	 *
	 * @return bool
	 */
	public function is_complete(): bool {
		return $this->is_complete;
	}

	/**
	 * Returns explicit UTC ISO 8601 update timestamp, or null when unconfigured.
	 *
	 * @return string|null
	 */
	public function updated_at_utc(): ?string {
		return $this->updated_at_utc;
	}

	/**
	 * Serializes the safe admin view without API key, ciphertext, or SourceId.
	 *
	 * @return array{
	 *     is_enabled:bool,
	 *     base_url:string,
	 *     has_api_key:bool,
	 *     key_version:int,
	 *     owner_id:string,
	 *     pipeline_id:string,
	 *     stage_id:string,
	 *     is_complete:bool,
	 *     updated_at_utc:?string
	 * }
	 */
	public function to_array(): array {
		return [
			'is_enabled'     => $this->is_enabled,
			'base_url'       => $this->base_url,
			'has_api_key'    => $this->has_api_key,
			'key_version'    => $this->key_version,
			'owner_id'       => $this->owner_id,
			'pipeline_id'    => $this->pipeline_id,
			'stage_id'       => $this->stage_id,
			'is_complete'    => $this->is_complete,
			'updated_at_utc' => $this->updated_at_utc,
		];
	}
}
